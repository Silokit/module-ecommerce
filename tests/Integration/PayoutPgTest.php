<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use Opis\JsonSchema\Validator;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Recovery\RecoveryPause;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\Payouts;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Spec 6.7 "Withdraw", 6.9; proof test PT21: no withdrawal without its evidence. */
final class PayoutPgTest extends PgTestCase implements FreezeCheck, RecoveryPause
{
    private Ledger $ledger;
    private Wallets $wallets;
    private Payouts $payouts;
    private Reconciler $reconciler;
    private RecordingAuthorization $policy;
    private SiloContext $owner;
    private array $wallet;
    /** @var array<string, string> */
    public array $frozen = [];
    public bool|\Throwable $pause = false;

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen["{$scope->value}:{$targetRef}"] ?? null;
    }

    public function paused(SiloId $siloId, string $operation): bool
    {
        if ($this->pause instanceof \Throwable) {
            throw $this->pause;
        }

        return $this->pause;
    }

    protected function setUp(): void
    {
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->policy = new RecordingAuthorization(['WITHDRAW payout']);
        $this->payouts = new Payouts($this->ledger, $this->wallets, $this->policy, $this, $this, self::$clock);
        $intents = new PaymentIntents([TestProvider::NAME => new TestProvider()], new Escrows($this->ledger, $this->wallets, $this->policy, $this, self::$clock), $this->policy, self::$clock);
        $this->reconciler = new Reconciler(self::work(), $intents, $this->wallets, fn (SiloId $s): SiloContext => Fixture::context($s->value, ['reconciler']), self::$clock);
        $this->owner = Fixture::context('SILO-W' . strtoupper(bin2hex(random_bytes(3))), ['seller']);
        $this->wallet = $this->tx(fn (WorkTransaction $tx) => $this->wallets->open($tx, $this->owner, $this->owner->principal->personaId, Currency::of('ZAR')));
        $custody = $this->tx(fn (WorkTransaction $tx) => $this->ledger->ensureAccount($tx, $this->owner, 'custody:zar', 'asset', 'custody', Currency::of('ZAR')))['account_id'];
        $this->tx(fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->owner, JournalCommand::fromContract(['transaction_ref' => ['type' => 'sale', 'id' => 's1'],
            'description' => 'proceeds', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $custody, 'direction' => 'debit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']],
                ['account_id' => $this->wallet['available_account_id'], 'direction' => 'credit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']]]])));
        $this->reconciler->run(Fixture::context($this->owner->siloId->value, ['reconciler']));
    }

    private function tx(callable $fn): mixed
    {
        return self::in($this->owner, $fn);
    }

    private static function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode->value;
        }

        return null;
    }

    private function evidence(int $minor, array $override = []): array
    {
        return array_replace(['operation' => 'withdraw', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->owner->siloId->value,
            'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T10:00:00Z', 'source' => 'provider_settlement_record',
            'submitted_by' => 'settlement-import', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', 'w'), 'wallet_id' => $this->wallet['wallet_id'],
            'funds_settled' => true, 'funds_reconciled' => true, 'sufficient_withdrawable_balance' => true, 'destination_verified' => true,
            'destination_ref' => 'bank:acc-001', 'hold_or_freeze' => false, 'kyc_aml' => 'passed', 'kyc_aml_basis' => 'verified identity, test mode',
            'unresolved_provider_outcome' => false], $override);
    }

    private function withdraw(int $minor, array $evidence = [], ?string $key = null, string $destination = 'bank:acc-001'): array
    {
        $ev = $this->evidence($minor, $evidence);

        return $this->tx(fn (WorkTransaction $tx) => $this->payouts->request($tx, $this->owner,
            ['wallet_id' => $this->wallet['wallet_id'], 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'destination_ref' => $destination], $ev,
            IdempotencyKey::of($key ?? bin2hex(random_bytes(10)))));
    }

    private function step(string $method, string $payoutId, ...$args): array
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->payouts->{$method}($tx, $this->owner, Id::of(IdType::Payout, $payoutId), ...$args));
    }

    private function available(): string
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->wallets->projection($tx, $this->owner, Id::of(IdType::Wallet, $this->wallet['wallet_id'])))['balances']['available'];
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        self::assertTrue($v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}")->isValid(), $schema . ': ' . json_encode($doc));
    }

    public function testAWithdrawalReservesSubmitsOnceAndSettles(): void
    {
        self::valid($this->evidence(1), 'schemas/payment/evidence-withdrawal.schema.json');
        $p = $this->withdraw(4000);
        self::valid($p, 'schemas/payment/payout.schema.json');
        self::assertSame(['reserved', 'test', '6000'], [$p['status'], $p['mode'], $this->available()]);
        self::assertSame('submitted', $this->step('submit', $p['payout_id'])['status']);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->step('submit', $p['payout_id'])), 'never submitted twice');
        self::assertSame('succeeded', $this->step('outcome', $p['payout_id'], 'succeeded', 'bank-ref-1')['status']);
        self::assertSame('6000', $this->available());
        $clearing = $this->tx(fn (WorkTransaction $tx) => $this->ledger->accountByCode($tx, 'payout_clearing:zar'))['account_id'];
        self::assertSame('-4000', $this->tx(fn (WorkTransaction $tx) => $this->ledger->balances($tx, [$clearing]))[$clearing]['net']);
        $events = self::$admin->query("SELECT event->>'event_type' AS t, event->>'event_version' AS v, event->'data' AS d FROM silokit_outbox_messages
            WHERE event->'aggregate'->>'id' = '{$p['payout_id']}' ORDER BY (event->'aggregate'->>'sequence')::int")->fetchAll();
        self::assertSame(['PayoutRequested:2', 'PayoutCompleted:1'], array_map(static fn (array $e): string => "{$e['t']}:{$e['v']}", $events), 'D58: PayoutRequested v2');
        foreach ($events as $e) {
            self::valid(json_decode($e['d'], true), "events/{$e['t']}.v{$e['v']}.schema.json");
        }
    }

    /** PT21 */
    public function testWithdrawalWithoutTheRequiredEvidenceIsDenied(): void
    {
        $cases = [
            'VALIDATION_FAILED' => [['wallet_id' => 'not-a-wallet'], ['extra' => 1]],
            'EVIDENCE_INSUFFICIENT' => [['funds_settled' => false], ['funds_reconciled' => false], ['destination_verified' => false],
                ['sufficient_withdrawable_balance' => false], ['source' => 'user_upload'], ['source' => 'manual_with_independent_approval'],
                ['kyc_aml' => 'pending'], ['kyc_aml_basis' => ' '], ['destination_ref' => 'bank:someone-else'], ['wallet_id' => Id::generate(IdType::Wallet)->value],
                ['amount' => ['amount' => '3999', 'currency' => 'ZAR']], ['silo_id' => 'SILO-ELSEWHERE']],
            'FROZEN' => [['hold_or_freeze' => true]],
            'PROVIDER_OUTCOME_UNKNOWN' => [['unresolved_provider_outcome' => true]],
        ];
        foreach ($cases as $code => $list) {
            foreach ($list as $override) {
                self::assertSame($code, self::code(fn () => $this->withdraw(4000, $override)), json_encode($override));
            }
        }
        self::assertSame(['10000', 0], [$this->available(), (int) self::$admin->query("SELECT count(*) FROM ecommerce_payouts WHERE wallet_id = '{$this->wallet['wallet_id']}'")->fetchColumn()]);
    }

    public function testFundsMustBeReconciledByOurOwnRunsNotJustClaimed(): void
    {
        self::$admin->exec("BEGIN; SET LOCAL session_replication_role = replica; UPDATE ecommerce_authorization_balances SET spendable = spendable + 1 WHERE account_id = '{$this->wallet['available_account_id']}'; COMMIT;");
        $this->reconciler->run(Fixture::context($this->owner->siloId->value, ['reconciler'])); // wallet_projection now fails
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->withdraw(1000)), 'the evidence says reconciled; our latest run says otherwise');
        self::$admin->exec("BEGIN; SET LOCAL session_replication_role = replica; UPDATE ecommerce_authorization_balances SET spendable = spendable - 1 WHERE account_id = '{$this->wallet['available_account_id']}'; COMMIT;");
        $this->reconciler->run(Fixture::context($this->owner->siloId->value, ['reconciler']));
        self::assertSame('reserved', $this->withdraw(1000)['status'], 'the latest run counts, even when it completed at the same instant as a failed one');
        self::$clock->now = self::$clock->now->modify('+2 days');
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->withdraw(1000)), 'a stale reconciliation is not good enough');
        $this->reconciler->run(Fixture::context($this->owner->siloId->value, ['reconciler']));
        self::assertSame('reserved', $this->withdraw(1000)['status']);
        self::$clock->now = self::$clock->now->modify('-2 days');
    }

    public function testPolicyRecoveryPauseFreezesAndBalanceAllStopAWithdrawal(): void
    {
        $this->policy->allow = [];
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->withdraw(1000)));
        $this->policy->allow = ['WITHDRAW payout'];
        $this->pause = true;
        self::assertSame('RECOVERY_MODE', self::code(fn () => $this->withdraw(1000)));
        $this->pause = new \RuntimeException('recovery state unavailable');
        self::assertSame('RECOVERY_MODE', self::code(fn () => $this->withdraw(1000)), 'cannot tell: paused');
        $this->pause = false;
        $this->frozen = ['account:' . $this->owner->principal->personaId->value => 'frz_1'];
        self::assertSame('FROZEN', self::code(fn () => $this->withdraw(1000)));
        $this->frozen = [];
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $this->withdraw(10001)));
        self::assertSame(0, (int) self::$admin->query("SELECT count(*) FROM ecommerce_payouts WHERE wallet_id = '{$this->wallet['wallet_id']}'")->fetchColumn(), 'nothing half-written');

        $p = $this->withdraw(1000);
        $this->frozen = ['wallet:' . $this->wallet['wallet_id'] => 'frz_2'];
        self::assertSame('FROZEN', self::code(fn () => $this->step('submit', $p['payout_id'])), 'freezes are checked again at submission');
        $this->frozen = [];
        self::assertSame('cancelled', $this->step('cancel', $p['payout_id'])['status']);
        self::assertSame('10000', $this->available());
    }

    public function testRetriesAreTheSamePayoutAndAnUnknownOutcomeKeepsTheMoneyReserved(): void
    {
        $first = $this->withdraw(2000, [], 'withdraw-key-0000001');
        self::assertSame($first, $this->withdraw(2000, [], 'withdraw-key-0000001'));
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $this->withdraw(2500, [], 'withdraw-key-0000001')));
        self::assertSame('8000', $this->available(), 'reserved once');

        $this->step('submit', $first['payout_id']);
        self::assertSame('unknown', $this->step('outcome', $first['payout_id'], 'unknown')['status']);
        self::assertSame(['8000', false], [$this->available(), $this->reconciler->reconcile($this->owner->siloId)['provider_reconciliation']], 'still reserved; money stays off');
        self::assertSame('failed', $this->step('outcome', $first['payout_id'], 'failed')['status']);
        self::assertSame('10000', $this->available(), 'a confirmed failure releases it');
    }

    public function testTheDatabaseKeepsPayoutsAndReservationsTogether(): void
    {
        $p = $this->withdraw(3000);
        $op = (string) self::$admin->query("SELECT operation_id FROM ecommerce_payouts WHERE payout_id = '{$p['payout_id']}'")->fetchColumn();
        $attempts = [
            'succeeded without consuming the reservation' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_payouts SET status = 'submitted' WHERE payout_id = '{$p['payout_id']}'; UPDATE ecommerce_payouts SET status = 'succeeded' WHERE payout_id = '{$p['payout_id']}'"),
            'reservation released behind the payout' => fn (WorkTransaction $tx) => $this->wallets->release($tx, $this->owner, Id::of(IdType::Operation, $op)),
            'amount changed' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_payouts SET amount_minor = 1 WHERE payout_id = '{$p['payout_id']}'"),
            'evidence reused' => fn (WorkTransaction $tx) => $tx->connection()->exec("INSERT INTO ecommerce_payouts (payout_id, wallet_id, amount_minor, currency, destination_ref, evidence_id, evidence, idempotency_key_hash)
                SELECT '" . Id::generate(IdType::Payout)->value . "', wallet_id, 1, currency, destination_ref, evidence_id, evidence, 'sha256:" . str_repeat('a', 64) . "' FROM ecommerce_payouts WHERE payout_id = '{$p['payout_id']}'"),
            'live mode' => fn (WorkTransaction $tx) => $tx->connection()->exec("INSERT INTO ecommerce_payouts (payout_id, wallet_id, amount_minor, currency, destination_ref, mode, evidence_id, evidence, idempotency_key_hash)
                VALUES ('" . Id::generate(IdType::Payout)->value . "', '{$this->wallet['wallet_id']}', 1, 'ZAR', 'x', 'live', 'evd_" . str_repeat('B', 26) . "', '{\"evidence_id\": \"evd_" . str_repeat('B', 26) . "\", \"operation\": \"withdraw\"}', 'sha256:" . str_repeat('b', 64) . "')"),
        ];
        foreach ($attempts as $what => $fn) {
            try {
                $this->tx($fn);
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Allowed: {$what}");
        }
        self::assertSame('7000', $this->available());

        // An id already used as escrow evidence can't be reused for a withdrawal (planted as the owner, checks off).
        $used = Id::generate(IdType::Evidence)->value;
        self::$admin->exec("BEGIN; SET LOCAL session_replication_role = replica; INSERT INTO ecommerce_evidence (silo_id, evidence_id, operation, escrow_id, amount_minor, currency, record)
            VALUES ('{$this->owner->siloId->value}', '{$used}', 'fund', 'esc_" . str_repeat('C', 26) . "', 1, 'ZAR', '{\"evidence_id\": \"{$used}\", \"operation\": \"fund\"}'); COMMIT;");
        try {
            $this->withdraw(1000, ['evidence_id' => $used]);
            $allowed = true;
        } catch (\PDOException) {
            $allowed = false;
        }
        self::assertFalse($allowed, 'evidence reused across escrow and payout');
    }
}
