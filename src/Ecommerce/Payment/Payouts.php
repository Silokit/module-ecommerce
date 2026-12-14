<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Recovery\RecoveryPause;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Escrow\Evidence;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Withdrawals from a wallet (spec 6.7 "Withdraw"; contracts payment/payout and its machine), test mode
 * only. A request needs Policy (WITHDRAW on "payout"), no recovery pause, withdrawal evidence (settled
 * and reconciled funds, a verified destination, no hold or freeze, KYC/AML), and enough in the wallet:
 * the amount is reserved, so concurrent withdrawals can't overdraw. "Funds reconciled" is checked
 * against this module's own runs, not taken on trust. A payout is marked submitted before the provider
 * is called, so a retry or a crash can't send it twice; its outcome then consumes the reservation into
 * payout clearing (succeeded) or releases it (failed). Unknown keeps the money reserved until reconciled.
 */
final class Payouts
{
    /** How old the latest passing reconciliation runs may be for "funds_reconciled". */
    public const RECONCILED_WITHIN_SECONDS = 86400;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly Wallets $wallets,
        private readonly Authorization $authorization,
        private readonly FreezeCheck $freezes,
        private readonly RecoveryPause $recovery,
        private readonly Clock $clock,
        /** D56 rule receivable.overdue: an overdue receivable on the wallet's owner stops their payouts. */
        private readonly ?SplitCollections $receivables = null,
    ) {
    }

    /**
     * @param array{wallet_id: string, amount: array<string, string>, destination_ref: string} $request contracts payment/create-payout-request
     * @param array<string, mixed> $evidence contracts payment/evidence-withdrawal
     * @return array<string, mixed> contracts payment/payout (reserved)
     */
    public function request(WorkTransaction $tx, SiloContext $actor, array $request, array $evidence, IdempotencyKey $key): array
    {
        $keys = array_keys($request);
        sort($keys);
        if ($keys !== ['amount', 'destination_ref', 'wallet_id'] || !\is_string($request['wallet_id']) || !\is_array($request['amount'])
            || !\is_string($request['destination_ref']) || trim($request['destination_ref']) === '') {
            throw ContractViolation::validation('A payout request is {wallet_id, amount, destination_ref}.');
        }
        $walletId = Id::of(IdType::Wallet, $request['wallet_id']);
        $amount = Money::fromContract($request['amount']);
        // Concurrent requests with the same key are serialized here, so the second finds the first's payout (PT17).
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.payout:' || :w || ':' || :k, 0))")
            ->execute(['w' => $walletId->value, 'k' => $key->hash()]);
        $existing = $this->byKey($tx, $walletId, $key);
        if ($existing !== null) {
            if ($existing['amount'] === $amount->toContract() && $existing['destination_ref'] === $request['destination_ref']) {
                return $existing; // a retried request: the same payout
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different payout.');
        }
        $wallet = $this->wallets->wallet($tx, $walletId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown wallet.');
        $this->authorization->authorize(new PolicyRequest($actor, 'WITHDRAW', 'payout', null,
            ['is_owner' => $actor->principal->personaId?->value === $wallet['owner_persona_id'], 'wallet_id' => $wallet['wallet_id']]), sensitive: true);
        if ($this->paused($actor)) {
            throw new SiloKitException(ErrorCode::RecoveryMode, 'Withdrawals are paused until recovery checks pass.');
        }

        $evidenced = Evidence::validate($evidence, 'withdraw', $actor);
        if ($evidence['wallet_id'] !== $wallet['wallet_id'] || !$evidenced->equals($amount) || $evidence['destination_ref'] !== $request['destination_ref']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The withdrawal evidence does not match this request.');
        }
        if (!$this->recentlyReconciled($tx)) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Funds are not reconciled: the latest reconciliation runs must all have passed.');
        }
        FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Account, $wallet['owner_persona_id']);
        if ($wallet['owner_persona_id'] !== null && $this->receivables?->payoutsBlocked($tx, Id::of(IdType::Persona, $wallet['owner_persona_id'])) === true) {
            throw new SiloKitException(ErrorCode::ReceivableOverdue, 'An overdue receivable stops payouts until it is paid.');
        }

        $payoutId = Id::generate(IdType::Payout)->value;
        $tx->connection()->prepare('INSERT INTO ecommerce_payouts (payout_id, wallet_id, amount_minor, currency, destination_ref, evidence_id, evidence, idempotency_key_hash)
            VALUES (:p, :w, :m, :c, :d, :e, :ev::jsonb, :h)')->execute(['p' => $payoutId, 'w' => $wallet['wallet_id'], 'm' => (string) $amount->minor,
            'c' => $amount->currency->code, 'd' => $request['destination_ref'], 'e' => $evidence['evidence_id'],
            'ev' => json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'h' => $key->hash()]);
        $operation = Id::generate(IdType::Operation);
        $this->wallets->reserve($tx, $actor, $walletId, $amount, $operation); // the authoritative balance check, under a row lock (6.9)
        $this->move($tx, $actor, $payoutId, 'requested', 'reserved', ['operation_id' => $operation->value]);
        $payout = $this->payout($tx, Id::of(IdType::Payout, $payoutId));
        $this->event($tx, $actor, 'PayoutRequested', $payoutId, ['payout_id' => $payoutId, 'source' => 'wallet', 'wallet_id' => $wallet['wallet_id'],
            'payee_account_id' => null, 'basis' => null, 'amount' => $amount->toContract(), 'netted' => null], 2);

        return $payout;
    }

    /** Marks the payout submitted, re-checking freezes, BEFORE the provider is called (no second send). */
    public function submit(WorkTransaction $tx, SiloContext $actor, Id $payoutId): array
    {
        $p = $this->row($tx, $payoutId);
        if ($p['status'] !== 'reserved') {
            // Never a second submission, least of all while an outcome is unknown (payout machine rule).
            throw new SiloKitException(ErrorCode::InvalidTransition, "The payout is already {$p['status']}.");
        }
        $owner = $this->wallets->wallet($tx, Id::of(IdType::Wallet, $p['wallet_id']))['owner_persona_id'];
        FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Wallet, $p['wallet_id']);
        FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Account, $owner);
        if ($this->paused($actor)) {
            throw new SiloKitException(ErrorCode::RecoveryMode, 'Withdrawals are paused until recovery checks pass.');
        }
        $this->move($tx, $actor, $p['payout_id'], 'reserved', 'submitted');

        return $this->payout($tx, $payoutId);
    }

    /** The provider's verified answer: succeeded, failed, or unknown (a timeout; never a failure). */
    public function outcome(WorkTransaction $tx, SiloContext $actor, Id $payoutId, string $outcome, ?string $providerReference = null): array
    {
        $p = $this->row($tx, $payoutId);
        if (!\in_array($p['status'], ['submitted', 'unknown'], true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The payout is {$p['status']}.");
        }
        $operation = Id::of(IdType::Operation, (string) $p['operation_id']);
        switch ($outcome) {
            case 'succeeded':
                $currency = Currency::of($p['currency']);
                $clearing = $this->ledger->ensureAccount($tx, $actor, 'payout_clearing:' . strtolower($currency->code), 'liability', 'clearing', $currency)['account_id'];
                $consumed = $this->wallets->consume($tx, $actor, $operation, Id::of(IdType::Account, $clearing));
                $journal = $this->settledJournal($tx, $operation->value);
                $this->move($tx, $actor, $p['payout_id'], $p['status'], 'succeeded', ['provider_reference' => $providerReference]);
                $this->event($tx, $actor, 'PayoutCompleted', $p['payout_id'], ['payout_id' => $p['payout_id'], 'amount' => $consumed['amount'], 'journal_id' => $journal, 'source' => 'wallet']);
                break;
            case 'failed':
                $this->wallets->release($tx, $actor, $operation);
                $this->move($tx, $actor, $p['payout_id'], $p['status'], 'failed', ['provider_reference' => $providerReference]);
                $this->event($tx, $actor, 'PayoutFailed', $p['payout_id'], ['payout_id' => $p['payout_id'], 'source' => 'wallet', 'payee_account_id' => null,
                    'basis' => null, 'amount' => ['amount' => $p['amount_minor'], 'currency' => $p['currency']], 'reason' => 'provider_failed']);
                break;
            case 'unknown':
                if ($p['status'] !== 'submitted') {
                    throw new SiloKitException(ErrorCode::InvalidTransition, 'Only a submitted payout times out.');
                }
                $this->move($tx, $actor, $p['payout_id'], 'submitted', 'unknown', ['provider_reference' => $providerReference]);
                break;
            default:
                throw ContractViolation::validation('A payout outcome is succeeded, failed or unknown.');
        }

        return $this->payout($tx, $payoutId);
    }

    /** Before submission only; the reservation is released. */
    public function cancel(WorkTransaction $tx, SiloContext $actor, Id $payoutId): array
    {
        $p = $this->row($tx, $payoutId);
        if (!\in_array($p['status'], ['requested', 'reserved'], true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'A submitted payout ends with its outcome, not a cancellation.');
        }
        if ($p['operation_id'] !== null) {
            $this->wallets->release($tx, $actor, Id::of(IdType::Operation, $p['operation_id']));
        }
        $this->move($tx, $actor, $p['payout_id'], $p['status'], 'cancelled');

        return $this->payout($tx, $payoutId);
    }

    /** @return array<string, mixed> contracts payment/payout */
    public function payout(WorkTransaction $tx, Id $payoutId): array
    {
        $p = $this->row($tx, $payoutId, false);

        return ['payout_id' => $p['payout_id'], 'silo_id' => $p['silo_id'], 'source' => 'wallet', 'wallet_id' => $p['wallet_id'],
            'payee_account_id' => null, 'basis' => null, 'amount' => ['amount' => $p['amount_minor'], 'currency' => $p['currency']], 'netted' => null,
            'destination_ref' => $p['destination_ref'], 'status' => $p['status'], 'mode' => $p['mode']];
    }

    private function paused(SiloContext $actor): bool
    {
        try {
            return $this->recovery->paused($actor->siloId, 'withdrawal');
        } catch (\Throwable) {
            return true; // can't tell: paused
        }
    }

    /** "funds_reconciled": the latest ledger, wallet, escrow and provider runs all passed within the day. @internal for SupplierPayouts too */
    public function recentlyReconciled(WorkTransaction $tx): bool
    {
        $latest = $tx->connection()->query("SELECT DISTINCT ON (type) type, status, completed_at FROM ecommerce_reconciliation_runs
            WHERE type IN ('ledger_integrity', 'wallet_projection', 'escrow', 'provider') ORDER BY type, recorded_seq DESC")->fetchAll(\PDO::FETCH_ASSOC);
        $since = $this->clock->now()->value->modify('-' . self::RECONCILED_WITHIN_SECONDS . ' seconds');

        return \count($latest) === 4 && array_filter($latest, static fn (array $r): bool => $r['status'] !== 'passed'
            || new \DateTimeImmutable($r['completed_at']) < $since) === [];
    }

    /** @param array<string, ?string> $set */
    private function move(WorkTransaction $tx, SiloContext $actor, string $payoutId, string $from, string $to, array $set = []): void
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_payouts SET status = :to, operation_id = COALESCE(:op, operation_id),
            provider_reference = COALESCE(:ref, provider_reference) WHERE payout_id = :id AND status = :from');
        $q->execute(['to' => $to, 'op' => $set['operation_id'] ?? null, 'ref' => $set['provider_reference'] ?? null, 'id' => $payoutId, 'from' => $from]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The payout changed concurrently; retry.');
        }
        $tx->audit()->record($actor, 'WITHDRAW', 'payout', $payoutId, AuditResult::Success, $to, ['status' => $from], ['status' => $to]);
    }

    /** @return array<string, mixed> */
    private function row(WorkTransaction $tx, Id $payoutId, bool $lock = true): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_payouts WHERE payout_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $payoutId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown payout.');
    }

    /** @return array<string, mixed>|null */
    private function byKey(WorkTransaction $tx, Id $walletId, IdempotencyKey $key): ?array
    {
        $q = $tx->connection()->prepare('SELECT payout_id FROM ecommerce_payouts WHERE wallet_id = :w AND idempotency_key_hash = :h');
        $q->execute(['w' => $walletId->value, 'h' => $key->hash()]);
        $id = $q->fetchColumn();

        return $id === false ? null : $this->payout($tx, Id::of(IdType::Payout, (string) $id));
    }

    private function settledJournal(WorkTransaction $tx, string $operationId): string
    {
        $q = $tx->connection()->prepare('SELECT settled_journal_id FROM ecommerce_reservations WHERE operation_id = :o');
        $q->execute(['o' => $operationId]);

        return (string) $q->fetchColumn();
    }

    /** @param array<string, mixed> $data */
    private function event(WorkTransaction $tx, SiloContext $actor, string $type, string $payoutId, array $data, int $version = 1): void
    {
        $sequence = $type === 'PayoutRequested' ? 1 : 2; // the payout's two events, in order
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, $version, Scope::silo($actor->siloId), 'payout', $payoutId, $sequence,
            $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId, $data));
    }
}
