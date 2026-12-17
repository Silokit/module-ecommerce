<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Reconciliation;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Recovery\FinancialRecovery;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\SupplierPayouts;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Financial reconciliation (spec 6.4, 12.2.2; contracts payment/reconciliation-run). Four runs:
 * ledger_integrity (every journal has two or more lines and balances per currency; every reversal
 * exactly mirrors its original), wallet_projection (authorization balances equal the Ledger), escrow
 * (each escrow equals its Ledger accounts and open legs) and provider (each verified collection is
 * confirmed again by the provider's API; unknown outcomes are retried, and any that stay unknown, or a
 * refund leg or payout whose outcome is unknown, are discrepancies). Every run is recorded and audited.
 *
 * Collections split at the provider (D56 §2.3, the `split` checks): ledger_integrity also checks each payee's
 * `payee_share` account against the open part of its shares (held, releasing, settling, reversing) and
 * `agent_clearing` against all of them; provider also reads each open share again (as refreshShares) and compares
 * its state with the provider's. They run inside those two runs, not as a run of their own, because the run table's
 * type CHECK cannot be widened (Core's Migrator refuses DROP), as D58 S9 put supplier payouts in `provider`.
 *
 * As Core's FinancialRecovery, it gates money after a restore: payouts and releases stay off until all
 * pass. Anything that can't be computed counts as failed.
 */
final class Reconciler implements FinancialRecovery
{
    /** @param \Closure(SiloId): SiloContext $contextFor the reconciler's own principal in a Silo */
    public function __construct(
        private readonly SiloWork $work,
        private readonly PaymentIntents $intents,
        private readonly Wallets $wallets,
        private readonly \Closure $contextFor,
        private readonly Clock $clock,
        /** D58 S9: supplier payouts are matched against the provider's transfers in the same `provider` run. */
        private readonly ?SupplierPayouts $supplierPayouts = null,
        /** D56 §2.3: shares are read again from the provider in the `provider` run. */
        private readonly ?SplitCollections $splits = null,
    ) {
    }

    public function reconcile(SiloId $siloId): array
    {
        try {
            $runs = array_column($this->run(($this->contextFor)($siloId)), 'status', 'type');
        } catch (\Throwable) {
            return ['ledger_reconciliation' => false, 'provider_reconciliation' => false, 'financial_integrity' => false];
        }

        return [
            'ledger_reconciliation' => $runs['ledger_integrity'] === 'passed',
            'provider_reconciliation' => $runs['provider'] === 'passed',
            'financial_integrity' => $runs['ledger_integrity'] === 'passed' && $runs['wallet_projection'] === 'passed' && $runs['escrow'] === 'passed',
        ];
    }

    /** @return list<array<string, mixed>> contracts payment/reconciliation-run, one per type */
    public function run(SiloContext $context): array
    {
        $runs = [];
        foreach (['ledger_integrity' => $this->ledger(...), 'wallet_projection' => $this->walletProjection(...), 'escrow' => $this->escrows(...)] as $type => $check) {
            $started = $this->clock->now()->toString();
            $runs[] = $this->work->run($context, fn (WorkTransaction $tx): array => $this->record($tx, $context, $type, $started, $check($tx)));
        }
        $started = $this->clock->now()->toString();
        $found = $this->provider($context);
        $runs[] = $this->work->run($context, fn (WorkTransaction $tx): array => $this->record($tx, $context, 'provider', $started, $found));

        return $runs;
    }

    /** @return list<array<string, mixed>> */
    private function ledger(WorkTransaction $tx): array
    {
        $out = [];
        $rows = $tx->connection()->query("SELECT j.journal_id, 'needs at least two lines' AS problem FROM ecommerce_journals j
                LEFT JOIN ecommerce_journal_lines l ON l.journal_id = j.journal_id GROUP BY j.journal_id HAVING count(l.line_no) < 2
            UNION ALL
            SELECT journal_id, 'does not balance in ' || currency FROM ecommerce_journal_lines GROUP BY journal_id, currency
                HAVING sum(CASE direction WHEN 'debit' THEN amount_minor ELSE -amount_minor END) <> 0
            UNION ALL
            SELECT r.journal_id, 'does not mirror ' || r.reverses_journal_id FROM ecommerce_journals r WHERE r.reverses_journal_id IS NOT NULL AND EXISTS (
                (SELECT account_id, CASE direction WHEN 'debit' THEN 'credit' ELSE 'debit' END, amount_minor, currency FROM ecommerce_journal_lines WHERE journal_id = r.reverses_journal_id
                 EXCEPT ALL SELECT account_id, direction, amount_minor, currency FROM ecommerce_journal_lines WHERE journal_id = r.journal_id)
                UNION ALL
                (SELECT account_id, direction, amount_minor, currency FROM ecommerce_journal_lines WHERE journal_id = r.journal_id
                 EXCEPT ALL SELECT account_id, CASE direction WHEN 'debit' THEN 'credit' ELSE 'debit' END, amount_minor, currency FROM ecommerce_journal_lines WHERE journal_id = r.reverses_journal_id))
            ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $out[] = ['reference' => $r['journal_id'], 'description' => "Journal {$r['problem']}", 'expected' => null, 'actual' => null];
        }

        return [...$out, ...$this->splitBooks($tx)];
    }

    /**
     * D56: a payee_share account holds the open part (amount less reversed) of its shares the provider still has;
     * agent_clearing holds them all, per currency. Settled, reversed and cancelled shares hold nothing.
     *
     * @return list<array<string, mixed>>
     */
    private function splitBooks(WorkTransaction $tx): array
    {
        $rows = $tx->connection()->query("WITH open AS (
                SELECT account_id, currency, sum(amount_minor - reversed_minor) AS minor FROM ecommerce_split_shares
                WHERE status IN ('held', 'releasing', 'settling', 'reversing') GROUP BY account_id, currency),
            books AS (
                SELECT a.account_id, a.purpose, a.currency,
                    COALESCE(sum(CASE l.direction WHEN 'credit' THEN l.amount_minor ELSE -l.amount_minor END), 0) AS minor
                FROM ecommerce_accounts a LEFT JOIN ecommerce_journal_lines l ON l.account_id = a.account_id
                WHERE a.purpose IN ('payee_share', 'agent_clearing') GROUP BY a.account_id, a.purpose, a.currency)
            SELECT b.account_id, 'A payee share account differs from its open shares' AS problem, b.currency,
                    COALESCE(o.minor, 0)::text AS expected, b.minor::text AS actual
                FROM books b LEFT JOIN open o ON o.account_id = b.account_id
                WHERE b.purpose = 'payee_share' AND b.minor <> COALESCE(o.minor, 0)
            UNION ALL
            SELECT b.account_id, 'Agent clearing differs from the open shares', b.currency,
                    COALESCE((SELECT sum(minor) FROM open WHERE open.currency = b.currency), 0)::text, (-b.minor)::text
                FROM books b WHERE b.purpose = 'agent_clearing' AND -b.minor <> COALESCE((SELECT sum(minor) FROM open WHERE open.currency = b.currency), 0)
            ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => ['reference' => $r['account_id'], 'description' => $r['problem'],
            'expected' => self::money($r['expected'], $r['currency']), 'actual' => self::money($r['actual'], $r['currency'])], $rows);
    }

    /** @return list<array<string, mixed>> */
    private function walletProjection(WorkTransaction $tx): array
    {
        $currency = $tx->connection()->prepare('SELECT currency FROM ecommerce_accounts WHERE account_id = :a');

        return array_map(function (array $d) use ($currency): array {
            $currency->execute(['a' => $d['account_id']]);
            $c = (string) $currency->fetchColumn();

            return ['reference' => $d['account_id'], 'description' => 'Authorization balance differs from the Ledger',
                'expected' => self::money($d['ledger'], $c), 'actual' => self::money($d['spendable'], $c)];
        }, $this->wallets->discrepancies($tx));
    }

    /** @return list<array<string, mixed>> */
    private function escrows(WorkTransaction $tx): array
    {
        $rows = $tx->connection()->query("SELECT e.escrow_id, e.currency, e.held::text AS held, e.funded::text AS funded,
                (SELECT COALESCE(sum(CASE direction WHEN 'credit' THEN amount_minor ELSE -amount_minor END), 0) FROM ecommerce_journal_lines
                  WHERE account_id IN (e.funding_account_id, e.held_account_id, e.in_flight_account_id))::text AS held_ledger,
                (SELECT COALESCE(sum(amount_minor), 0) FROM ecommerce_journal_lines WHERE account_id = e.funding_account_id AND direction = 'credit')::text AS funded_ledger,
                (SELECT COALESCE(sum(CASE direction WHEN 'credit' THEN amount_minor ELSE -amount_minor END), 0) FROM ecommerce_journal_lines
                  WHERE account_id = e.in_flight_account_id)::text AS in_flight_ledger,
                (SELECT COALESCE(sum(gross_minor), 0) FROM ecommerce_escrow_legs WHERE escrow_id = e.escrow_id AND status IN ('submitted', 'unknown'))::text AS in_flight_legs
            FROM ecommerce_escrows e ORDER BY e.escrow_id")->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            foreach ([['held', 'held_ledger', 'Held differs from its Ledger accounts'], ['funded', 'funded_ledger', 'Funded differs from its funding account'],
                ['in_flight_legs', 'in_flight_ledger', 'Money in flight differs from its open legs']] as [$mine, $ledger, $what]) {
                if ($r[$mine] !== $r[$ledger]) {
                    $out[] = ['reference' => $r['escrow_id'], 'description' => $what, 'expected' => self::money($r[$ledger], $r['currency']), 'actual' => self::money($r[$mine], $r['currency'])];
                }
            }
        }

        return $out;
    }

    /**
     * Provider calls happen outside any transaction (spec 6.9): read what to check, ask, then apply.
     *
     * @return list<array<string, mixed>>
     */
    private function provider(SiloContext $context): array
    {
        [$intents, $legs] = $this->work->run($context, fn (WorkTransaction $tx): array => [
            $tx->connection()->query("SELECT payment_intent_id, provider, provider_account_id, provider_reference, status, amount_minor::text AS amount, currency
                FROM ecommerce_payment_intents WHERE status IN ('verified', 'unknown') ORDER BY payment_intent_id")->fetchAll(\PDO::FETCH_ASSOC),
            $tx->connection()->query("SELECT escrow_leg_id FROM ecommerce_escrow_legs WHERE status = 'unknown'
                UNION ALL SELECT payout_id FROM ecommerce_payouts WHERE status = 'unknown' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN),
        ]);
        $out = [];
        foreach ($intents as $i) {
            $expected = self::money($i['amount'], $i['currency']);
            try {
                $status = $this->intents->adapter($i['provider'])->collectionStatus($i['provider_account_id'], (string) $i['provider_reference']);
            } catch (\Throwable) {
                $out[] = ['reference' => $i['payment_intent_id'], 'description' => 'The provider could not be asked', 'expected' => $expected, 'actual' => null];
                continue;
            }
            if ($i['status'] === 'unknown') {
                try {
                    $after = $this->work->run($context, fn (WorkTransaction $tx): array => $this->intents->apply($tx, $context, Id::of(IdType::PaymentIntent, $i['payment_intent_id']), $status));
                } catch (\Throwable) {
                    $after = ['status' => 'unknown'];
                }
                if ($after['status'] === 'unknown') {
                    $out[] = ['reference' => $i['payment_intent_id'], 'description' => 'The collection outcome is still unknown', 'expected' => $expected, 'actual' => null];
                }
                continue;
            }
            if ($status->status !== 'collected' || $status->amount === null || $status->amount->toContract() !== $expected) {
                $out[] = ['reference' => $i['payment_intent_id'], 'description' => "Verified here, but the provider reports {$status->status}",
                    'expected' => $expected, 'actual' => $status->amount?->toContract()];
            }
        }
        $out = [...$out, ...$this->supplierPayouts($context), ...$this->splitShares($context)];
        foreach ($legs as $leg) {
            $out[] = ['reference' => $leg, 'description' => str_starts_with($leg, 'pot_') ? 'A payout\'s provider outcome is unknown'
                : 'A refund leg\'s provider outcome is unknown', 'expected' => null, 'actual' => null];
        }

        return $out;
    }

    /**
     * Supplier payouts: an open one is read (never sent again) and is a discrepancy while still unknown; a succeeded
     * one must be a success of the same amount at the provider.
     *
     * @return list<array<string, mixed>>
     */
    private function supplierPayouts(SiloContext $context): array
    {
        if ($this->supplierPayouts === null) {
            return [];
        }
        [$open, $paid] = $this->work->run($context, fn (WorkTransaction $tx): array => [$this->supplierPayouts->open($tx), $this->supplierPayouts->paid($tx)]);
        $out = [];
        foreach ($open as $id) {
            try {
                $after = $this->supplierPayouts->refresh($context, Id::of(IdType::Payout, $id));
            } catch (\Throwable) {
                $after = ['status' => 'unknown', 'amount' => null];
            }
            if ($after['status'] === 'unknown') {
                $out[] = ['reference' => $id, 'description' => 'A supplier payout\'s provider outcome is unknown', 'expected' => $after['amount'], 'actual' => null];
            }
        }
        foreach ($paid as $p) {
            try {
                $status = $this->supplierPayouts->providerStatus($p['provider'], $p['provider_account_id'], $p['payout_id']);
            } catch (\Throwable) {
                $out[] = ['reference' => $p['payout_id'], 'description' => 'The provider could not be asked', 'expected' => $p['sent']->toContract(), 'actual' => null];
                continue;
            }
            if ($status->status !== 'succeeded' || ($status->amount !== null && !$status->amount->equals($p['sent']))) {
                $out[] = ['reference' => $p['payout_id'], 'description' => "Paid here, but the provider reports {$status->status}",
                    'expected' => $p['sent']->toContract(), 'actual' => $status->amount?->toContract()];
            }
        }

        return $out;
    }

    /**
     * D56: shares the provider still has. Releasing and settling ones are read again first (refreshShares applies what
     * the provider reports); then each must stand at the provider as it stands here. A release whose outcome is still
     * unknown, a provider that cannot be asked, or any other answer is a discrepancy.
     *
     * @return list<array<string, mixed>>
     */
    private function splitShares(SiloContext $context): array
    {
        if ($this->splits === null) {
            return [];
        }
        $refresh = array_unique(array_column(array_filter($this->work->run($context, fn (WorkTransaction $tx): array => $this->splits->openShares($tx)),
            static fn (array $s): bool => $s['status'] !== 'held'), 'payment_intent_id'));
        foreach ($refresh as $intentId) {
            try {
                $this->splits->refreshShares($context, Id::of(IdType::PaymentIntent, $intentId));
            } catch (\Throwable) {
                // what is left open is compared below
            }
        }
        $out = [];
        foreach ($this->work->run($context, fn (WorkTransaction $tx): array => $this->splits->openShares($tx)) as $s) {
            if ($s['status'] === 'releasing') {
                $out[] = ['reference' => $s['share_id'], 'description' => 'A share\'s release outcome is unknown', 'expected' => $s['amount'], 'actual' => null];
                continue;
            }
            try {
                $seen = $s['provider_code'] === null ? 'unknown'
                    : $this->splits->shareAtProvider($s['provider'], $s['provider_account_id'], $s['provider_reference'], $s['provider_code']);
            } catch (\Throwable) {
                $out[] = ['reference' => $s['share_id'], 'description' => 'The provider could not be asked', 'expected' => $s['amount'], 'actual' => null];
                continue;
            }
            if ($seen !== $s['status']) {
                $out[] = ['reference' => $s['share_id'], 'description' => "A share is {$s['status']} here, but the provider reports {$seen}", 'expected' => $s['amount'], 'actual' => null];
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $discrepancies @return array<string, mixed> */
    private function record(WorkTransaction $tx, SiloContext $context, string $type, string $started, array $discrepancies): array
    {
        $run = ['reconciliation_id' => Id::generate(IdType::Reconciliation)->value, 'silo_id' => $context->siloId->value, 'type' => $type,
            'status' => $discrepancies === [] ? 'passed' : 'failed', 'started_at' => $started, 'completed_at' => $this->clock->now()->toString(),
            'discrepancies' => $discrepancies];
        $tx->connection()->prepare('INSERT INTO ecommerce_reconciliation_runs (reconciliation_id, type, status, started_at, completed_at, discrepancies)
            VALUES (:id, :t, :s, :b, :c, :d::jsonb)')->execute(['id' => $run['reconciliation_id'], 't' => $type, 's' => $run['status'],
            'b' => $started, 'c' => $run['completed_at'], 'd' => json_encode($discrepancies, JSON_THROW_ON_ERROR)]);
        $tx->audit()->record($context, 'RECONCILE', 'reconciliation', $run['reconciliation_id'], $run['status'] === 'passed' ? AuditResult::Success : AuditResult::Failed,
            $type, null, ['status' => $run['status'], 'discrepancies' => \count($discrepancies)]);

        return $run;
    }

    /** @return array{amount: string, currency: string}|null */
    private static function money(string $minor, string $currency): ?array
    {
        // A negative balance can't be written as contract money; the description carries the problem.
        return str_starts_with($minor, '-') ? null : Money::of((int) $minor, $currency)->toContract();
    }
}
