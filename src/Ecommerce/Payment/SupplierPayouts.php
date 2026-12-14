<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Escrow\ServiceRef;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Payment\PayoutRule;
use SiloKit\Contracts\Payment\SupplierPayouts as SupplierPayoutsPort;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Recovery\RecoveryPause;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Escrow\Evidence;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;

/**
 * Supplier payouts (D58, amendment v12.1.24): the platform pays a payee's verified payee account from its own money,
 * for a basis, driven by the application's operator service principal under Policy PAY_SUPPLIER (sensitive). Machine
 * payout.v1, as withdrawals. The Ledger:
 *
 *     reserved    Dr supplier_expense:<cur>              Cr supplier_payable:<payee account>:<cur>   (the amount)
 *     succeeded   Dr supplier_payable (the amount)        Cr custody (what is sent), Cr payee_receivable (what netting took)
 *     failed      the reserving journal, reversed
 *
 * Never twice: one live payout per basis and payee account (PAYOUT_BASIS_PAID), held by the database too. A request
 * reserves only; send() commits `submitted` and then calls the provider once, outside any transaction. An unknown
 * outcome is never sent again: refresh() reads it.
 */
final class SupplierPayouts implements SupplierPayoutsPort
{
    public const MAX_BATCH = 100;
    private const IN_FLIGHT = "('requested', 'reserved', 'submitted', 'unknown')";

    /** @param array<string, ProviderAdapter&PayoutAdapter> $adapters by provider name */
    public function __construct(
        private readonly array $adapters,
        private readonly SiloWork $work,
        private readonly Ledger $ledger,
        private readonly Authorization $authorization,
        private readonly FreezeCheck $freezes,
        private readonly RecoveryPause $recovery,
        private readonly Clock $clock,
        private readonly SplitCollections $splits,
        private readonly Payouts $withdrawals,
    ) {
    }

    public function request(WorkTransaction $tx, SiloContext $operator, array $request, array $evidence, IdempotencyKey $key): array
    {
        $this->operator($operator);
        [$payeeAccountId, $amount, $basis] = self::parse($request);
        $silo = $operator->siloId->value;
        $principal = $operator->principal->id()->value;
        // One request per key at a time, then one per basis and payee, then one funds check per currency: always in this order.
        $this->lock($tx, "supplier-payout:{$silo}:{$principal}:{$key->hash()}");
        $existing = $this->byKey($tx, $principal, $key);
        if ($existing !== null) {
            if ([$existing['payee_account_id'], $existing['amount'], $existing['basis']] === [$payeeAccountId->value, $amount->toContract(), $basis]) {
                return $existing; // a retried request: the same payout
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different payout.');
        }
        $this->lock($tx, "supplier-payout-basis:{$silo}:{$basis['service_ref']['ref_type']}:{$basis['service_ref']['ref_id']}:{$basis['purpose']}:{$payeeAccountId->value}");
        $this->lock($tx, "platform-funds:{$silo}:{$amount->currency->code}");

        $payee = $this->splits->payeeAccount($tx, $payeeAccountId);
        $this->authorization->authorize(new PolicyRequest($operator, 'PAY_SUPPLIER', 'payout', null, ['payee_account_id' => $payee['payee_account_id'],
            'persona_id' => $payee['persona_id'], 'basis' => $basis, 'amount' => $amount->toContract()]), sensitive: true);
        if ($this->paused($operator)) {
            throw new SiloKitException(ErrorCode::RecoveryMode, 'Payouts are paused until recovery checks pass.');
        }
        $destination = $this->destination($payee);

        $evidenced = Evidence::validate($evidence, 'supplier_payout', $operator);
        if ($evidence['payee_account_id'] !== $payee['payee_account_id'] || !$evidenced->equals($amount) || $evidence['basis'] != $basis
            || $evidence['destination_ref'] !== $destination) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The supplier payout evidence does not match this request.');
        }
        if (!$this->withdrawals->recentlyReconciled($tx)) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Funds are not reconciled: the latest reconciliation runs must all have passed.');
        }
        FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $payee['persona_id']);
        $persona = Id::of(IdType::Persona, $payee['persona_id']);
        if ($this->splits->payoutsBlocked($tx, $persona)) {
            throw new SiloKitException(ErrorCode::ReceivableOverdue, 'An overdue receivable stops payouts until it is paid.');
        }
        PayoutRule::basisAllowed($this->live($tx, $basis, $payee['payee_account_id']), $basis, $payee['payee_account_id']);
        $net = PayoutRule::net($amount->minor, $this->splits->nettable($tx, [$payee['persona_id']], $amount->currency), $payee['persona_id']);
        if ($net['send'] > 0) {
            PayoutRule::platformFunds($this->custody($tx, $amount->currency), $this->inFlight($tx, $amount->currency), $net['send']);
        }

        $payoutId = Id::generate(IdType::Payout)->value;
        $netted = $amount->minor - $net['send'];
        $tx->connection()->prepare('INSERT INTO ecommerce_supplier_payouts (payout_id, payee_account_id, payee_persona_id, basis_ref_type, basis_ref_id,
                basis_purpose, amount_minor, netted_minor, currency, destination_ref, provider, provider_account_id, evidence_id, evidence, operator_principal,
                idempotency_key_hash) VALUES (:p, :pya, :psn, :rt, :ri, :pu, :m, :n, :c, :d, :pr, :pac, :e, :ev::jsonb, :o, :h)')
            ->execute(['p' => $payoutId, 'pya' => $payee['payee_account_id'], 'psn' => $payee['persona_id'], 'rt' => $basis['service_ref']['ref_type'],
                'ri' => $basis['service_ref']['ref_id'], 'pu' => $basis['purpose'], 'm' => (string) $amount->minor, 'n' => (string) $netted,
                'c' => $amount->currency->code, 'd' => $destination, 'pr' => $payee['provider'], 'pac' => $payee['provider_account_id'],
                'e' => $evidence['evidence_id'], 'ev' => json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'o' => $principal, 'h' => $key->hash()]);
        foreach ($net['netted'] as $n) {
            $tx->connection()->prepare('INSERT INTO ecommerce_payout_nettings (receivable_id, payout_id, amount_minor) VALUES (:r, :p, :m)')
                ->execute(['r' => $n['receivable_id'], 'p' => $payoutId, 'm' => (string) $n['amount']]);
        }
        $journal = $this->ledger->post($tx, $operator, JournalCommand::fromContract(['transaction_ref' => ['type' => 'supplier_payout', 'id' => $payoutId],
            'description' => "Supplier payout: {$basis['purpose']}", 'reverses_journal_id' => null, 'fx' => null, 'lines' => [
                self::line($this->ledger->ensureAccount($tx, $operator, 'supplier_expense:' . strtolower($amount->currency->code), 'expense', 'other', $amount->currency)['account_id'],
                    'debit', $amount),
                self::line($this->payableAccount($tx, $operator, $payee, $amount->currency), 'credit', $amount)]]));
        $this->move($tx, $operator, $payoutId, 'requested', 'reserved', ['reserve_journal_id' => $journal['journal_id']]);
        $payout = $this->payout($tx, Id::of(IdType::Payout, $payoutId));
        $this->event($tx, $operator, 'PayoutRequested', 2, $payoutId, 1, ['payout_id' => $payoutId, 'source' => 'platform', 'wallet_id' => null,
            'payee_account_id' => $payout['payee_account_id'], 'basis' => $basis, 'amount' => $payout['amount'], 'netted' => $payout['netted']]);
        if (!$net['provider_call']) {
            // Netted to nothing: the payout succeeds here, without a provider call.
            $this->move($tx, $operator, $payoutId, 'reserved', 'submitted');
            $this->settle($tx, $operator, $this->row($tx, Id::of(IdType::Payout, $payoutId)), null);
            $payout = $this->payout($tx, Id::of(IdType::Payout, $payoutId));
        }

        return $payout;
    }

    public function requestMany(SiloContext $operator, array $requests): array
    {
        $this->operator($operator);
        $items = $requests['payouts'] ?? null;
        if (array_keys($requests) !== ['payouts'] || !\is_array($items) || !array_is_list($items) || $items === [] || \count($items) > self::MAX_BATCH) {
            throw ContractViolation::validation('A batch is {payouts: [...]} with 1–' . self::MAX_BATCH . ' requests.');
        }
        foreach ($items as $item) {
            $keys = \is_array($item) ? array_keys($item) : [];
            sort($keys);
            if ($keys !== ['evidence', 'idempotency_key', 'request'] || !\is_string($item['idempotency_key']) || !\is_array($item['request']) || !\is_array($item['evidence'])
                || preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $item['idempotency_key']) !== 1) {
                throw ContractViolation::validation('Each batch item is {idempotency_key, request, evidence}, with a key of 16–128 characters [A-Za-z0-9_-].');
            }
        }
        $results = [];
        foreach ($items as $item) {
            try {
                $payout = $this->work->run($operator, fn (WorkTransaction $tx): array => $this->request($tx, $operator, $item['request'], $item['evidence'],
                    IdempotencyKey::of($item['idempotency_key'])));
                $results[] = ['idempotency_key' => $item['idempotency_key'], 'payout' => $payout, 'error' => null];
            } catch (SiloKitException $e) {
                $results[] = ['idempotency_key' => $item['idempotency_key'], 'payout' => null, 'error' => ['code' => $e->errorCode->value, 'message' => $e->getMessage()]];
            }
        }

        return ['results' => $results];
    }

    public function send(SiloContext $operator, Id $payoutId): array
    {
        $this->operator($operator);
        [$payout, $row] = $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $payoutId): array {
            $p = $this->row($tx, $payoutId);
            if ($p['status'] !== 'reserved') {
                return [$this->payout($tx, $payoutId), null]; // already sent, or ended: never a second submission
            }
            FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $p['payee_persona_id']);
            if ($this->paused($operator)) {
                throw new SiloKitException(ErrorCode::RecoveryMode, 'Payouts are paused until recovery checks pass.');
            }
            $this->move($tx, $operator, $p['payout_id'], 'reserved', 'submitted');

            return [$this->payout($tx, $payoutId), $p];
        });
        if ($row === null) {
            return $payout;
        }
        $send = Money::of((int) $row['amount_minor'] - (int) $row['netted_minor'], $row['currency']);
        try {
            $outcome = $this->adapter($row['provider'])->startPayout($row['provider_account_id'], $row['destination_ref'], $send, $row['payout_id']);
        } catch (\Throwable) {
            $outcome = new ProviderOutcome('unknown', null, 'no_response');
        }

        return $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $payoutId, $outcome): array {
            $p = $this->row($tx, $payoutId);
            if ($p['status'] === 'submitted') {
                match ($outcome->outcome) {
                    'refused' => $this->fail($tx, $operator, $p, 'provider_refused', null),
                    'accepted' => $this->move($tx, $operator, $p['payout_id'], 'submitted', 'submitted', ['provider_reference' => $outcome->providerReference ?? $p['payout_id']]),
                    default => $this->move($tx, $operator, $p['payout_id'], 'submitted', 'unknown'),
                };
            }

            return $this->payout($tx, $payoutId);
        });
    }

    public function refresh(SiloContext $operator, Id $payoutId): array
    {
        $row = $this->work->run($operator, fn (WorkTransaction $tx): array => $this->row($tx, $payoutId, false));
        if (!\in_array($row['status'], ['submitted', 'unknown'], true)) {
            return $this->work->run($operator, fn (WorkTransaction $tx): array => $this->payout($tx, $payoutId));
        }
        try {
            $status = $this->adapter($row['provider'])->payoutStatus($row['provider_account_id'], $row['payout_id']);
        } catch (\Throwable) {
            $status = new MoneyOutStatus('unknown', $row['payout_id']);
        }

        return $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $payoutId, $status): array {
            $p = $this->row($tx, $payoutId);
            if (\in_array($p['status'], ['submitted', 'unknown'], true)) {
                $sent = Money::of((int) $p['amount_minor'] - (int) $p['netted_minor'], $p['currency']);
                match (true) {
                    // A success for another amount is not this payout's success: it stays open for reconciliation.
                    $status->status === 'succeeded' && ($status->amount === null || $status->amount->equals($sent)) => $this->settle($tx, $operator, $p, $status->reference),
                    $status->status === 'failed' => $this->fail($tx, $operator, $p, 'provider_failed', $status->reference),
                    $status->status === 'reversed' => $this->fail($tx, $operator, $p, 'provider_reversed', $status->reference),
                    default => null, // pending or unknown: read again later, never sent again
                };
            }

            return $this->payout($tx, $payoutId);
        });
    }

    public function payout(WorkTransaction $tx, Id $payoutId): array
    {
        $p = $this->row($tx, $payoutId, false);

        return ['payout_id' => $p['payout_id'], 'silo_id' => $p['silo_id'], 'source' => 'platform', 'wallet_id' => null,
            'payee_account_id' => $p['payee_account_id'], 'basis' => self::basis($p), 'amount' => ['amount' => $p['amount_minor'], 'currency' => $p['currency']],
            'netted' => ['amount' => $p['netted_minor'], 'currency' => $p['currency']], 'destination_ref' => $p['destination_ref'],
            'status' => $p['status'], 'mode' => $p['mode']];
    }

    public function forBasis(WorkTransaction $tx, ServiceRef $serviceRef, string $purpose): array
    {
        $q = $tx->connection()->prepare('SELECT payout_id FROM ecommerce_supplier_payouts WHERE basis_ref_type = :t AND basis_ref_id = :i AND basis_purpose = :p
            ORDER BY created_at, payout_id');
        $q->execute(['t' => $serviceRef->refType, 'i' => $serviceRef->refId, 'p' => $purpose]);

        return array_map(fn (string $id): array => $this->payout($tx, Id::of(IdType::Payout, $id)), $q->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Payouts the provider has not finished with (submitted or unknown), for a sweep or the reconciler to refresh.
     *
     * @return list<string> payout ids, oldest first
     */
    public function open(WorkTransaction $tx): array
    {
        return $tx->connection()->query("SELECT payout_id FROM ecommerce_supplier_payouts WHERE status IN ('submitted', 'unknown') ORDER BY created_at, payout_id")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Succeeded payouts that went to the provider, for the reconciler to check against its transfers.
     *
     * @return list<array{payout_id: string, provider: string, provider_account_id: string, sent: Money}>
     */
    public function paid(WorkTransaction $tx): array
    {
        $rows = $tx->connection()->query("SELECT payout_id, provider, provider_account_id, (amount_minor - netted_minor)::text AS sent, currency
            FROM ecommerce_supplier_payouts WHERE status = 'succeeded' AND amount_minor > netted_minor ORDER BY payout_id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => ['payout_id' => $r['payout_id'], 'provider' => $r['provider'], 'provider_account_id' => $r['provider_account_id'],
            'sent' => Money::of((int) $r['sent'], $r['currency'])], $rows);
    }

    /** @internal for the reconciler: the provider's answer for one payout. */
    public function providerStatus(string $provider, string $providerAccountId, string $payoutId): MoneyOutStatus
    {
        return $this->adapter($provider)->payoutStatus($providerAccountId, $payoutId);
    }

    // ---------------------------------------------------------------- internals

    /** The payable is settled: the money left custody, and what netting took collects the receivables. @param array<string, mixed> $p */
    private function settle(WorkTransaction $tx, SiloContext $actor, array $p, ?string $providerReference): void
    {
        $currency = Currency::of($p['currency']);
        $amount = Money::of((int) $p['amount_minor'], $currency);
        $send = (int) $p['amount_minor'] - (int) $p['netted_minor'];
        $q = $tx->connection()->prepare('SELECT n.receivable_id, n.amount_minor::text AS amount, r.account_id FROM ecommerce_payout_nettings n
            JOIN ecommerce_receivables r ON r.receivable_id = n.receivable_id WHERE n.payout_id = :p AND n.applied_journal_id IS NULL ORDER BY n.receivable_id FOR UPDATE OF r');
        $q->execute(['p' => $p['payout_id']]);
        $nettings = $q->fetchAll(\PDO::FETCH_ASSOC);
        $credits = [];
        if ($send > 0) {
            $credits[] = self::line($this->splits->custodyAccount($tx, $actor, $currency), 'credit', Money::of($send, $currency));
        }
        foreach ($nettings as $n) {
            $credits[] = self::line($n['account_id'], 'credit', Money::of((int) $n['amount'], $currency));
        }
        $payable = $this->ledger->accountByCode($tx, self::payableCode($p['payee_account_id'], $currency))
            ?? throw new SiloKitException(ErrorCode::InternalError, 'The payout has no payable.');
        $journal = $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'supplier_payout_paid', 'id' => $p['payout_id']],
            'description' => "Supplier payout paid: {$p['basis_purpose']}", 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [self::line($payable['account_id'], 'debit', $amount), ...$credits]]));
        foreach ($nettings as $n) {
            $tx->connection()->prepare('UPDATE ecommerce_payout_nettings SET applied_journal_id = :j WHERE receivable_id = :r AND payout_id = :p')
                ->execute(['j' => $journal['journal_id'], 'r' => $n['receivable_id'], 'p' => $p['payout_id']]);
            $this->splits->collectReceivable($tx, $actor, $n['receivable_id'], (int) $n['amount'], 'netted from a supplier payout');
        }
        $this->move($tx, $actor, $p['payout_id'], $p['status'], 'succeeded', ['settle_journal_id' => $journal['journal_id'], 'provider_reference' => $providerReference]);
        $this->event($tx, $actor, 'PayoutCompleted', 1, $p['payout_id'], 2, ['payout_id' => $p['payout_id'], 'amount' => $amount->toContract(),
            'journal_id' => $journal['journal_id'], 'source' => 'platform', 'payee_account_id' => $p['payee_account_id'], 'basis' => self::basis($p)]);
    }

    /** The provider definitely did not pay: the reservation is reversed and the basis may be requested again. @param array<string, mixed> $p */
    private function fail(WorkTransaction $tx, SiloContext $actor, array $p, string $reason, ?string $providerReference): void
    {
        $this->ledger->reverse($tx, $actor, Id::of(IdType::Journal, $p['reserve_journal_id']), "Supplier payout failed: {$reason}");
        $this->move($tx, $actor, $p['payout_id'], $p['status'], 'failed', ['provider_reference' => $providerReference]);
        $this->event($tx, $actor, 'PayoutFailed', 1, $p['payout_id'], 2, ['payout_id' => $p['payout_id'], 'source' => 'platform',
            'payee_account_id' => $p['payee_account_id'], 'basis' => self::basis($p), 'amount' => ['amount' => $p['amount_minor'], 'currency' => $p['currency']],
            'reason' => $reason]);
    }

    /** @return array{0: Id, 1: Money, 2: array{service_ref: array{ref_type: string, ref_id: string}, purpose: string}} */
    private static function parse(array $request): array
    {
        $keys = array_keys($request);
        sort($keys);
        $basis = $request['basis'] ?? null;
        $ref = \is_array($basis) ? $basis['service_ref'] ?? null : null;
        if ($keys !== ['amount', 'basis', 'payee_account_id'] || !\is_string($request['payee_account_id']) || !\is_array($request['amount'])
            || !\is_array($basis) || !\is_array($ref) || array_diff(array_keys($basis), ['service_ref', 'purpose']) !== [] || \count($basis) !== 2
            || array_diff(array_keys($ref), ['ref_type', 'ref_id']) !== [] || \count($ref) !== 2
            || !\is_string($basis['purpose']) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $basis['purpose']) !== 1) {
            throw ContractViolation::validation('A supplier payout request is {payee_account_id, amount, basis: {service_ref, purpose}}.');
        }
        $service = ServiceRef::fromContract($ref);
        $amount = Money::fromContract($request['amount']);
        if ($amount->minor <= 0) {
            throw ContractViolation::validation('A payout is a positive amount.');
        }

        return [Id::of(IdType::PayeeAccount, $request['payee_account_id']), $amount,
            ['service_ref' => ['ref_type' => $service->refType, 'ref_id' => $service->refId], 'purpose' => $basis['purpose']]];
    }

    /** Where the provider pays: the payout code, or (a provider without recipients) the payee account's own code. @param array<string, mixed> $payee */
    private function destination(array $payee): string
    {
        if ($payee['status'] !== 'verified') {
            throw new SiloKitException(ErrorCode::PayeeAccountRequired, 'Payouts go to a verified payee account only.');
        }
        $adapter = $this->adapters[$payee['provider']] ?? null;
        $declared = $adapter?->declaration()['payout'] ?? null;
        if (!$adapter instanceof PayoutAdapter || !\is_array($declared) || ($declared['supported'] ?? false) !== true) {
            throw new SiloKitException(ErrorCode::PayeeAccountRequired, "{$payee['provider']} cannot pay out to this payee account.");
        }
        if (($declared['needs_recipient'] ?? false) === true && $payee['payout_code'] === null) {
            throw new SiloKitException(ErrorCode::PayeeAccountRequired, 'This payee account has no payout recipient at the provider yet.');
        }

        return (string) ($payee['payout_code'] ?? $payee['provider_code']);
    }

    /** @param array<string, mixed> $basis @return list<array{basis: array<string, mixed>, payee_account_id: string, status: string}> */
    private function live(WorkTransaction $tx, array $basis, string $payeeAccountId): array
    {
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_supplier_payouts WHERE basis_ref_type = :t AND basis_ref_id = :i AND basis_purpose = :p
            AND payee_account_id = :a');
        $q->execute(['t' => $basis['service_ref']['ref_type'], 'i' => $basis['service_ref']['ref_id'], 'p' => $basis['purpose'], 'a' => $payeeAccountId]);

        return array_map(static fn (array $r): array => ['basis' => self::basis($r), 'payee_account_id' => $r['payee_account_id'], 'status' => $r['status']],
            $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** The platform's balance at the provider: custody's net, never below nothing. */
    private function custody(WorkTransaction $tx, Currency $currency): int
    {
        $a = $this->ledger->accountByCode($tx, 'custody:' . strtolower($currency->code));

        return $a === null ? 0 : max(0, (int) $this->ledger->balances($tx, [$a['account_id']])[$a['account_id']]['net']);
    }

    /** What platform payouts not yet ended will send. */
    private function inFlight(WorkTransaction $tx, Currency $currency): int
    {
        $q = $tx->connection()->prepare('SELECT COALESCE(sum(amount_minor - netted_minor), 0)::text FROM ecommerce_supplier_payouts
            WHERE currency = :c AND status IN ' . self::IN_FLIGHT);
        $q->execute(['c' => $currency->code]);

        return (int) $q->fetchColumn();
    }

    /** @param array<string, mixed> $payee */
    private function payableAccount(WorkTransaction $tx, SiloContext $actor, array $payee, Currency $currency): string
    {
        $code = self::payableCode($payee['payee_account_id'], $currency);
        $existing = $this->ledger->accountByCode($tx, $code);

        return $existing === null ? $this->ledger->openAccount($tx, $actor, $code, 'liability', 'payable', $currency,
            Id::of(IdType::Persona, $payee['persona_id']))['account_id'] : $existing['account_id'];
    }

    private static function payableCode(string $payeeAccountId, Currency $currency): string
    {
        return 'supplier_payable:' . strtolower($payeeAccountId) . ':' . strtolower($currency->code);
    }

    /** @param array<string, ?string> $set */
    private function move(WorkTransaction $tx, SiloContext $actor, string $payoutId, string $from, string $to, array $set = []): void
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_supplier_payouts SET status = :to, reserve_journal_id = COALESCE(:rj, reserve_journal_id),
            settle_journal_id = COALESCE(:sj, settle_journal_id), provider_reference = COALESCE(provider_reference, :ref) WHERE payout_id = :id AND status = :from');
        $q->execute(['to' => $to, 'rj' => $set['reserve_journal_id'] ?? null, 'sj' => $set['settle_journal_id'] ?? null, 'ref' => $set['provider_reference'] ?? null,
            'id' => $payoutId, 'from' => $from]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The payout changed concurrently; retry.');
        }
        if ($from !== $to) {
            $tx->audit()->record($actor, 'PAY_SUPPLIER', 'payout', $payoutId, AuditResult::Success, $to, ['status' => $from], ['status' => $to]);
        }
    }

    /** @return array<string, mixed> */
    private function row(WorkTransaction $tx, Id $payoutId, bool $lock = true): array
    {
        if ($payoutId->type !== IdType::Payout) {
            throw ContractViolation::validation('Expected a payout id.');
        }
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor, netted_minor::text AS netted_minor FROM ecommerce_supplier_payouts
            WHERE payout_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $payoutId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown supplier payout.');
    }

    /** @return array<string, mixed>|null */
    private function byKey(WorkTransaction $tx, string $principal, IdempotencyKey $key): ?array
    {
        $q = $tx->connection()->prepare('SELECT payout_id FROM ecommerce_supplier_payouts WHERE operator_principal = :o AND idempotency_key_hash = :h');
        $q->execute(['o' => $principal, 'h' => $key->hash()]);
        $id = $q->fetchColumn();

        return $id === false ? null : $this->payout($tx, Id::of(IdType::Payout, (string) $id));
    }

    /** @param array<string, mixed> $r @return array{service_ref: array{ref_type: string, ref_id: string}, purpose: string} */
    private static function basis(array $r): array
    {
        return ['service_ref' => ['ref_type' => $r['basis_ref_type'], 'ref_id' => $r['basis_ref_id']], 'purpose' => $r['basis_purpose']];
    }

    private function lock(WorkTransaction $tx, string $name): void
    {
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.' || :n, 0))")->execute(['n' => $name]);
    }

    private function paused(SiloContext $actor): bool
    {
        try {
            return $this->recovery->paused($actor->siloId, 'payout');
        } catch (\Throwable) {
            return true; // can't tell: paused
        }
    }

    private function adapter(string $provider): PayoutAdapter
    {
        $a = $this->adapters[$provider] ?? throw ContractViolation::validation("No adapter for provider '{$provider}'.");

        return $a instanceof PayoutAdapter ? $a : throw new SiloKitException(ErrorCode::PayeeAccountRequired, "{$provider} cannot pay out.");
    }

    /** Rule payout.supplier: only the application's operator service principal pays suppliers. */
    private function operator(SiloContext $operator): void
    {
        if (!$operator->principal->isService()) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Supplier payouts are made by the application\'s operator service principal.');
        }
    }

    /** @return array{account_id: string, direction: string, amount: array{amount: string, currency: string}} */
    private static function line(string $accountId, string $direction, Money $amount): array
    {
        return ['account_id' => $accountId, 'direction' => $direction, 'amount' => $amount->toContract()];
    }

    /** @param array<string, mixed> $data */
    private function event(WorkTransaction $tx, SiloContext $actor, string $type, int $version, string $payoutId, int $sequence, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, $version, Scope::silo($actor->siloId), 'payout', $payoutId, $sequence,
            $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId, $data));
    }
}
