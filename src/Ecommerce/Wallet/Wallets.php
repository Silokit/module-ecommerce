<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Wallet;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;

/**
 * Wallets (spec 6.4, 6.9). A wallet is a persona's pair of Ledger liability accounts, available and
 * reserved. Spending first reserves: under a row lock on the authorization balance, the balance is
 * checked, a Ledger journal moves the amount from available to reserved, and the reservation is
 * recorded, all in the caller's transaction. A reservation is later consumed (the money left, to a
 * counter-account) or released (back to available). Its outcome is decided by the caller: one whose
 * external outcome is unknown stays active (spec 6.5.4).
 *
 * The authorization balance only ever changes through Ledger postings (database trigger) and can't go
 * below zero, so no path can overdraw. Projections are read from the Ledger and never authorize
 * anything. Like the Ledger, Wallets are internal: callers authorize the money movement under Policy.
 * Freezes are checked here too, failing closed (FROZEN when the check can't answer).
 */
final class Wallets
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly FreezeCheck $freezes,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> the wallet record */
    public function open(WorkTransaction $tx, SiloContext $actor, Id $ownerPersonaId, Currency $currency): array
    {
        if ($ownerPersonaId->type !== IdType::Persona) {
            throw ContractViolation::validation('A wallet belongs to a persona.');
        }
        $existing = $this->findByOwner($tx, $ownerPersonaId, $currency);
        if ($existing !== null) {
            return $existing;
        }
        $walletId = Id::generate(IdType::Wallet)->value;
        $available = $this->ledger->openAccount($tx, $actor, "wallet:" . strtolower($walletId) . ":available", 'liability', 'payable', $currency, $ownerPersonaId);
        $reserved = $this->ledger->openAccount($tx, $actor, "wallet:" . strtolower($walletId) . ":reserved", 'liability', 'payable', $currency, $ownerPersonaId);
        $pdo = $tx->connection();
        $pdo->prepare('INSERT INTO ecommerce_wallets (wallet_id, owner_persona_id, currency, available_account_id, reserved_account_id)
            VALUES (:w, :o, :c, :a, :r)')->execute(['w' => $walletId, 'o' => $ownerPersonaId->value, 'c' => $currency->code,
            'a' => $available['account_id'], 'r' => $reserved['account_id']]);
        $pdo->prepare('INSERT INTO ecommerce_authorization_balances (account_id, currency) VALUES (:a, :c)')
            ->execute(['a' => $available['account_id'], 'c' => $currency->code]);

        return $this->wallet($tx, Id::of(IdType::Wallet, $walletId));
    }

    /** @return array<string, mixed>|null */
    public function wallet(WorkTransaction $tx, Id $walletId): ?array
    {
        $q = $tx->connection()->prepare('SELECT wallet_id, silo_id, owner_persona_id, currency, available_account_id, reserved_account_id FROM ecommerce_wallets WHERE wallet_id = :w');
        $q->execute(['w' => $walletId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Reserves $amount for operation $operationId. Idempotent: the same operation, wallet and amount
     * returns the existing reservation; anything else for that operation is a conflict.
     *
     * @return array<string, mixed> contracts wallet/reservation
     * @throws SiloKitException INSUFFICIENT_FUNDS, FROZEN, CURRENCY_MISMATCH, IDEMPOTENCY_CONFLICT
     */
    public function reserve(WorkTransaction $tx, SiloContext $actor, Id $walletId, Money $amount, Id $operationId): array
    {
        if ($operationId->type !== IdType::Operation || $amount->isZero()) {
            throw ContractViolation::validation('A reservation needs an operation id and a positive amount.');
        }
        $existing = $this->reservation($tx, $operationId);
        if ($existing !== null) {
            if ($existing['wallet_id'] === $walletId->value && $existing['amount'] === $amount->toContract()) {
                return $existing;
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This operation already reserved a different amount or wallet.');
        }
        $wallet = $this->wallet($tx, $walletId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown wallet.');
        if ($wallet['currency'] !== $amount->currency->code) {
            throw new SiloKitException(ErrorCode::CurrencyMismatch, 'The amount is not in the wallet\'s currency.');
        }
        FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Wallet, $walletId->value);

        // The authoritative check (spec 6.9): this row lock serializes spending from this wallet.
        $lock = $tx->connection()->prepare('SELECT spendable::text FROM ecommerce_authorization_balances WHERE account_id = :a FOR UPDATE');
        $lock->execute(['a' => $wallet['available_account_id']]);
        $spendable = $lock->fetchColumn();
        if ($spendable === false || bccomp((string) $spendable, (string) $amount->minor, 0) < 0) {
            throw new SiloKitException(ErrorCode::InsufficientFunds, 'Not enough available in this wallet.');
        }

        $journal = $this->ledger->post($tx, $actor, $this->move('reservation', $operationId, "Reserve for {$operationId->value}",
            $wallet['available_account_id'], $wallet['reserved_account_id'], $amount));
        $tx->connection()->prepare('INSERT INTO ecommerce_reservations (operation_id, wallet_id, amount_minor, currency, journal_id)
            VALUES (:o, :w, :m, :c, :j)')->execute(['o' => $operationId->value, 'w' => $walletId->value, 'm' => (string) $amount->minor,
            'c' => $amount->currency->code, 'j' => $journal['journal_id']]);

        return $this->reservation($tx, $operationId);
    }

    /** The reserved money returns to available. @return array<string, mixed> */
    public function release(WorkTransaction $tx, SiloContext $actor, Id $operationId): array
    {
        [$reservation, $wallet] = $this->active($tx, $operationId);

        return $this->settle($tx, $actor, $reservation, 'released', $this->move('reservation_release', $operationId, "Release {$operationId->value}",
            $wallet['reserved_account_id'], $wallet['available_account_id'], Money::fromContract($reservation['amount'])));
    }

    /** The reserved money left the wallet, to $counterAccountId (e.g. a payout clearing account). @return array<string, mixed> */
    public function consume(WorkTransaction $tx, SiloContext $actor, Id $operationId, Id $counterAccountId): array
    {
        [$reservation, $wallet] = $this->active($tx, $operationId);
        if (\in_array($counterAccountId->value, [$wallet['available_account_id'], $wallet['reserved_account_id']], true)) {
            throw ContractViolation::validation('Consumed money leaves the wallet.');
        }

        return $this->settle($tx, $actor, $reservation, 'consumed', $this->move('reservation_consume', $operationId, "Consume {$operationId->value}",
            $wallet['reserved_account_id'], $counterAccountId->value, Money::fromContract($reservation['amount'])));
    }

    /** @return array<string, mixed>|null contracts wallet/reservation */
    public function reservation(WorkTransaction $tx, Id $operationId): ?array
    {
        $q = $tx->connection()->prepare('SELECT operation_id, silo_id, wallet_id, amount_minor::text AS amount, currency, status, journal_id
            FROM ecommerce_reservations WHERE operation_id = :o');
        $q->execute(['o' => $operationId->value]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : ['operation_id' => $r['operation_id'], 'silo_id' => $r['silo_id'], 'wallet_id' => $r['wallet_id'],
            'amount' => ['amount' => $r['amount'], 'currency' => $r['currency']], 'status' => $r['status'], 'journal_id' => $r['journal_id']];
    }

    /**
     * Contracts wallet/projection, read from the Ledger. It never authorizes spending; it reports
     * whether the authorization balance agrees with the Ledger.
     *
     * @return array<string, mixed>
     */
    public function projection(WorkTransaction $tx, SiloContext $viewer, Id $walletId): array
    {
        $w = $this->wallet($tx, $walletId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown wallet.');
        $b = $this->ledger->balances($tx, [$w['available_account_id'], $w['reserved_account_id']]);
        $available = bcsub($b[$w['available_account_id']]['credits'], $b[$w['available_account_id']]['debits'], 0);
        $reserved = bcsub($b[$w['reserved_account_id']]['credits'], $b[$w['reserved_account_id']]['debits'], 0);
        $q = $tx->connection()->prepare('SELECT spendable::text AS spendable, ledger_position::text AS position FROM ecommerce_authorization_balances WHERE account_id = :a');
        $q->execute(['a' => $w['available_account_id']]);
        $auth = $q->fetch(\PDO::FETCH_ASSOC);
        $frozen = $this->frozen($viewer, $walletId);

        return [
            'wallet_id' => $w['wallet_id'],
            'silo_id' => $w['silo_id'],
            'owner_persona_id' => $w['owner_persona_id'],
            'currency' => $w['currency'],
            'balances' => ['available' => $frozen ? '0' : $available, 'reserved' => $reserved, 'frozen' => $frozen ? $available : '0'],
            'ledger_position' => $auth === false ? '0' : $auth['position'],
            'projected_at' => $this->clock->now()->toString(),
            'reconciliation_status' => $auth !== false && $auth['spendable'] === $available ? 'reconciled' : 'discrepancy',
        ];
    }

    /**
     * Wallet accounts whose authorization balance disagrees with the Ledger (spec 6.4: projections
     * are reconciled automatically). Empty when everything agrees.
     *
     * @return list<array{account_id: string, spendable: string, ledger: string}>
     */
    public function discrepancies(WorkTransaction $tx): array
    {
        return $tx->connection()->query("SELECT a.account_id, a.spendable::text AS spendable,
                (COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'credit'), 0)
                 - COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'debit'), 0))::text AS ledger
            FROM ecommerce_authorization_balances a LEFT JOIN ecommerce_journal_lines l ON l.account_id = a.account_id
            GROUP BY a.account_id, a.spendable
            HAVING a.spendable <> COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'credit'), 0)
                                - COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'debit'), 0)
            ORDER BY a.account_id")->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** A freeze that can't be checked shows the balance as frozen (fail closed). */
    private function frozen(SiloContext $viewer, Id $walletId): bool
    {
        try {
            return $this->freezes->blockingFreeze($viewer, FreezeScope::Wallet, $walletId->value) !== null;
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function active(WorkTransaction $tx, Id $operationId): array
    {
        $q = $tx->connection()->prepare("SELECT 1 FROM ecommerce_reservations WHERE operation_id = :o FOR UPDATE");
        $q->execute(['o' => $operationId->value]);
        $reservation = $this->reservation($tx, $operationId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown reservation.');
        if ($reservation['status'] !== 'active') {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The reservation is already {$reservation['status']}.");
        }

        return [$reservation, $this->wallet($tx, Id::of(IdType::Wallet, $reservation['wallet_id']))];
    }

    /** @param array<string, mixed> $reservation @return array<string, mixed> */
    private function settle(WorkTransaction $tx, SiloContext $actor, array $reservation, string $status, JournalCommand $journal): array
    {
        $posted = $this->ledger->post($tx, $actor, $journal);
        $tx->connection()->prepare('UPDATE ecommerce_reservations SET status = :s, settled_journal_id = :j, settled_at = now() WHERE operation_id = :o')
            ->execute(['s' => $status, 'j' => $posted['journal_id'], 'o' => $reservation['operation_id']]);

        return $this->reservation($tx, Id::of(IdType::Operation, $reservation['operation_id']));
    }

    private function move(string $type, Id $operationId, string $description, string $from, string $to, Money $amount): JournalCommand
    {
        return JournalCommand::fromContract(['transaction_ref' => ['type' => $type, 'id' => $operationId->value], 'description' => $description,
            'lines' => [['account_id' => $from, 'direction' => 'debit', 'amount' => $amount->toContract()],
                ['account_id' => $to, 'direction' => 'credit', 'amount' => $amount->toContract()]],
            'reverses_journal_id' => null, 'fx' => null]);
    }

    /** @return array<string, mixed>|null */
    private function findByOwner(WorkTransaction $tx, Id $owner, Currency $currency): ?array
    {
        $q = $tx->connection()->prepare('SELECT wallet_id FROM ecommerce_wallets WHERE owner_persona_id = :o AND currency = :c');
        $q->execute(['o' => $owner->value, 'c' => $currency->code]);
        $id = $q->fetchColumn();

        return $id === false ? null : $this->wallet($tx, Id::of(IdType::Wallet, (string) $id));
    }
}
