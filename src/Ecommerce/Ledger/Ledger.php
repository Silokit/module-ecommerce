<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Ledger;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Ledger\Direction;
use SiloKit\Contracts\Ledger\JournalLine;
use SiloKit\Contracts\Ledger\JournalRules;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;

/**
 * The Ledger (spec 6.2, 6.3). Internal: it runs inside the caller's WorkTransaction, so a journal
 * commits with the financial state change, its Audit record and its LedgerPosted event, or not at
 * all. Callers (escrow, wallet, payment flows) authorize the money movement under Policy; the
 * Ledger records it, audits it and refuses anything that doesn't balance.
 *
 * Posting is idempotent per business transaction (spec 6.10.1): the same transaction_ref with the
 * same lines returns the journal already posted; different lines are a conflict. Posted journals
 * are never changed: reverse() posts one compensating journal, at most once.
 */
final class Ledger
{
    public const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'];
    public const PURPOSES = ['custody', 'clearing', 'escrow_liability', 'payable', 'fee_payable', 'unallocated_funds',
        'reversal_receivable', 'loss', 'fx_clearing', 'provider_fee_clearing', 'agent_clearing', 'payee_share', 'payee_receivable', 'other'];

    public function __construct(private readonly Clock $clock)
    {
    }

    /** @return array<string, mixed> contracts ledger/account */
    public function openAccount(WorkTransaction $tx, SiloContext $actor, string $code, string $type, string $purpose, Currency $currency, ?Id $ownerPersonaId = null): array
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]{1,99}$/D', $code) !== 1 || !\in_array($type, self::ACCOUNT_TYPES, true) || !\in_array($purpose, self::PURPOSES, true)
            || ($ownerPersonaId !== null && $ownerPersonaId->type !== IdType::Persona)) {
            throw ContractViolation::validation('An account needs a code, a contract type and purpose, and optionally an owning persona.');
        }
        $account = [
            'account_id' => Id::generate(IdType::Account)->value,
            'silo_id' => $actor->siloId->value,
            'code' => $code,
            'type' => $type,
            'purpose' => $purpose,
            'currency' => $currency->code,
            'owner_persona_id' => $ownerPersonaId?->value,
            'status' => 'open',
        ];
        $tx->audit()->record($actor, 'OPEN_ACCOUNT', 'ledger_account', $account['account_id'], AuditResult::Success, null, null, $account);
        $q = $tx->connection()->prepare('INSERT INTO ecommerce_accounts (account_id, code, type, purpose, currency, owner_persona_id)
            VALUES (:account_id, :code, :type, :purpose, :currency, :owner) ON CONFLICT (silo_id, code) DO NOTHING');
        $q->execute(['account_id' => $account['account_id'], 'code' => $code, 'type' => $type, 'purpose' => $purpose,
            'currency' => $currency->code, 'owner' => $account['owner_persona_id']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, "Account code '{$code}' is already in use in this Silo.");
        }

        return $account;
    }

    /**
     * The account with this code, opening it if this Silo doesn't have it yet (shared accounts such as
     * custody). An existing account with a different type, purpose or currency is refused.
     *
     * @return array<string, mixed> contracts ledger/account
     */
    public function ensureAccount(WorkTransaction $tx, SiloContext $actor, string $code, string $type, string $purpose, Currency $currency): array
    {
        $existing = $this->accountByCode($tx, $code);
        if ($existing === null) {
            return $this->openAccount($tx, $actor, $code, $type, $purpose, $currency);
        }
        if ([$existing['type'], $existing['purpose'], $existing['currency']] !== [$type, $purpose, $currency->code]) {
            throw ContractViolation::validation("Account '{$code}' exists with a different type, purpose or currency.");
        }

        return $existing;
    }

    /** @return array<string, mixed>|null contracts ledger/account */
    public function accountByCode(WorkTransaction $tx, string $code): ?array
    {
        $q = $tx->connection()->prepare('SELECT account_id, silo_id, code, type, purpose, currency, owner_persona_id, status FROM ecommerce_accounts WHERE code = :c');
        $q->execute(['c' => $code]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed> contracts ledger/journal */
    public function post(WorkTransaction $tx, SiloContext $actor, JournalCommand $command): array
    {
        if ($command->reversesJournalId !== null) {
            throw ContractViolation::validation('Use reverse() to post a reversal.');
        }
        $existing = $this->findByTransaction($tx, $command->transactionType, $command->transactionId);
        if ($existing !== null) {
            if (self::sameLines($existing['lines'], $command->toContract()['lines']) && $existing['description'] === $command->description && $existing['fx'] == $command->fx) {
                return $existing; // the same business transaction, posted once
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This transaction was already posted with different lines.');
        }

        return $this->write($tx, $actor, $command->transactionType, $command->transactionId, $command->description, $command->lines, null, $command->fx);
    }

    /** @return array<string, mixed> the reversing journal */
    public function reverse(WorkTransaction $tx, SiloContext $actor, Id $journalId, string $reason): array
    {
        if (trim($reason) === '' || mb_strlen($reason) > 500) {
            throw ContractViolation::validation('A reversal records a reason of 1–500 characters.');
        }
        $original = $this->journal($tx, $journalId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown journal.');
        if ($original['reverses_journal_id'] !== null) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'A reversal is not reversed; post a new journal.');
        }
        $already = $this->findReversalOf($tx, $journalId);
        if ($already !== null) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "Journal already reversed by {$already}.");
        }
        $lines = array_map(static fn (array $l): JournalLine => new JournalLine($l['account_id'],
            $l['direction'] === 'debit' ? Direction::Credit : Direction::Debit, Money::fromContract($l['amount'])), $original['lines']);

        return $this->write($tx, $actor, 'reversal', $journalId->value, $reason, $lines, $journalId, $original['fx']);
    }

    /** @return array<string, mixed>|null contracts ledger/journal */
    public function journal(WorkTransaction $tx, Id $journalId): ?array
    {
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_journals WHERE journal_id = :id');
        $q->execute(['id' => $journalId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($tx, $row);
    }

    /**
     * Balances from the posted lines (the Ledger is authoritative; spec 6.4). Net is debits minus
     * credits, as a decimal string: liability and revenue accounts normally have a negative net.
     *
     * @param list<string> $accountIds
     * @return array<string, array{currency: string, debits: string, credits: string, net: string}>
     */
    public function balances(WorkTransaction $tx, array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, \count($accountIds), '?'));
        $q = $tx->connection()->prepare("SELECT a.account_id, a.currency,
                COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'debit'), 0)::text AS debits,
                COALESCE(sum(l.amount_minor) FILTER (WHERE l.direction = 'credit'), 0)::text AS credits
            FROM ecommerce_accounts a LEFT JOIN ecommerce_journal_lines l ON l.account_id = a.account_id
            WHERE a.account_id IN ({$in}) GROUP BY a.account_id, a.currency");
        $q->execute(array_values($accountIds));
        $out = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[$r['account_id']] = ['currency' => $r['currency'], 'debits' => $r['debits'], 'credits' => $r['credits'], 'net' => bcsub($r['debits'], $r['credits'], 0)];
        }

        return $out;
    }

    /**
     * @param list<JournalLine> $lines
     * @param array<string, string>|null $fx
     * @return array<string, mixed>
     */
    private function write(WorkTransaction $tx, SiloContext $actor, string $type, string $id, string $description, array $lines, ?Id $reverses, ?array $fx): array
    {
        JournalRules::assertBalanced($lines, $this->openAccountCurrencies($tx, $lines));

        $journal = [
            'journal_id' => Id::generate(IdType::Journal)->value,
            'silo_id' => $actor->siloId->value,
            'transaction_ref' => ['type' => $type, 'id' => $id],
            'description' => $description,
            'lines' => array_map(static fn (JournalLine $l): array => ['account_id' => $l->accountId, 'direction' => $l->direction->value, 'amount' => $l->amount->toContract()], $lines),
            'reverses_journal_id' => $reverses?->value,
            'fx' => $fx,
            'status' => 'posted',
            'posted_at' => $this->clock->now()->toString(),
            'correlation_id' => $actor->correlationId->value,
        ];
        $journal['audit_id'] = $tx->audit()->record($actor, $reverses === null ? 'POST_JOURNAL' : 'REVERSE_JOURNAL', 'ledger_journal', $journal['journal_id'],
            AuditResult::Success, $reverses === null ? null : $description, null,
            ['journal_id' => $journal['journal_id'], 'transaction_ref' => $journal['transaction_ref'], 'reverses_journal_id' => $journal['reverses_journal_id'], 'lines' => \count($lines)]);

        $pdo = $tx->connection();
        $insert = $pdo->prepare('INSERT INTO ecommerce_journals (journal_id, transaction_type, transaction_id, description, reverses_journal_id, fx, posted_at, correlation_id, audit_id)
            VALUES (:journal_id, :type, :id, :description, :reverses, :fx::jsonb, :posted_at, :correlation_id, :audit_id)
            ON CONFLICT (silo_id, transaction_type, transaction_id) WHERE reverses_journal_id IS NULL DO NOTHING');
        $insert->execute(['journal_id' => $journal['journal_id'], 'type' => $type, 'id' => $id, 'description' => $description,
            'reverses' => $journal['reverses_journal_id'], 'fx' => $fx === null ? null : json_encode($fx, JSON_THROW_ON_ERROR),
            'posted_at' => $journal['posted_at'], 'correlation_id' => $journal['correlation_id'], 'audit_id' => $journal['audit_id']]);
        if ($insert->rowCount() !== 1) {
            // A concurrent request posted this business transaction first; this unit rolls back and the
            // caller's retry returns the journal that won.
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'This transaction is being posted concurrently; retry.');
        }
        $line = $pdo->prepare('INSERT INTO ecommerce_journal_lines (journal_id, line_no, account_id, direction, amount_minor, currency)
            VALUES (:journal_id, :line_no, :account_id, :direction, :amount, :currency)');
        foreach ($lines as $i => $l) {
            $line->execute(['journal_id' => $journal['journal_id'], 'line_no' => $i + 1, 'account_id' => $l->accountId,
                'direction' => $l->direction->value, 'amount' => (string) $l->amount->minor, 'currency' => $l->amount->currency->code]);
        }

        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), 'LedgerPosted', 1, Scope::silo($actor->siloId), 'journal',
            $journal['journal_id'], 1, $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId,
            ['journal_id' => $journal['journal_id'], 'transaction_type' => $type, 'transaction_id' => $id]));

        return $journal;
    }

    /** @param list<JournalLine> $lines @return array<string, string> account_id => currency, open accounts in this Silo only */
    private function openAccountCurrencies(WorkTransaction $tx, array $lines): array
    {
        $ids = array_values(array_unique(array_map(static fn (JournalLine $l): string => $l->accountId, $lines)));
        $in = implode(', ', array_fill(0, \count($ids), '?'));
        // FOR SHARE: an account can't be closed while a journal on it is being posted.
        $q = $tx->connection()->prepare("SELECT account_id, currency, status FROM ecommerce_accounts WHERE account_id IN ({$in}) FOR SHARE");
        $q->execute($ids);
        $currencies = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ($r['status'] !== 'open') {
                throw new SiloKitException(ErrorCode::InvalidTransition, "Account {$r['account_id']} is closed.");
            }
            $currencies[$r['account_id']] = $r['currency'];
        }

        return $currencies; // unknown (or another Silo's) accounts are missing: JournalRules refuses them
    }

    private function findByTransaction(WorkTransaction $tx, string $type, string $id): ?array
    {
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_journals WHERE transaction_type = :t AND transaction_id = :i AND reverses_journal_id IS NULL');
        $q->execute(['t' => $type, 'i' => $id]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($tx, $row);
    }

    private function findReversalOf(WorkTransaction $tx, Id $journalId): ?string
    {
        $q = $tx->connection()->prepare('SELECT journal_id FROM ecommerce_journals WHERE reverses_journal_id = :id');
        $q->execute(['id' => $journalId->value]);
        $id = $q->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(WorkTransaction $tx, array $row): array
    {
        $q = $tx->connection()->prepare('SELECT account_id, direction, amount_minor::text AS amount, currency FROM ecommerce_journal_lines WHERE journal_id = :id ORDER BY line_no');
        $q->execute(['id' => $row['journal_id']]);

        return [
            'journal_id' => $row['journal_id'],
            'silo_id' => $row['silo_id'],
            'transaction_ref' => ['type' => $row['transaction_type'], 'id' => $row['transaction_id']],
            'description' => $row['description'],
            'lines' => array_map(static fn (array $l): array => ['account_id' => $l['account_id'], 'direction' => $l['direction'],
                'amount' => ['amount' => $l['amount'], 'currency' => $l['currency']]], $q->fetchAll(\PDO::FETCH_ASSOC)),
            'reverses_journal_id' => $row['reverses_journal_id'],
            'fx' => $row['fx'] === null ? null : json_decode((string) $row['fx'], true, 8, JSON_THROW_ON_ERROR),
            'status' => 'posted',
            'posted_at' => Timestamp::fromDateTime(new \DateTimeImmutable((string) $row['posted_at']))->toString(),
            'correlation_id' => $row['correlation_id'],
            'audit_id' => $row['audit_id'],
        ];
    }

    /** @param list<array<string, mixed>> $a @param list<array<string, mixed>> $b */
    private static function sameLines(array $a, array $b): bool
    {
        return $a === $b;
    }
}
