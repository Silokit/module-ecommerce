<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use Opis\JsonSchema\Validator;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Escrow\ServiceRef;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Recovery\RecoveryPause;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\Payouts;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\SupplierPayouts;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * D58 on real PostgreSQL: supplier payouts by the operator service principal. Rankini's runner fee (R30) for a
 * delivered order, paid once, to the runner's verified payee account; refused, unknown, netted, overdue, short of
 * funds, many at once, and two requests for one basis at the same instant.
 */
final class SupplierPayoutsPgTest extends PgTestCase implements FreezeCheck, RecoveryPause
{
    private TestProvider $provider;
    private Ledger $ledger;
    private SplitCollections $splits;
    private SupplierPayouts $payouts;
    private RecordingAuthorization $policy;
    private Reconciler $reconciler;
    private SiloContext $op;
    private Id $account;
    /** @var array<string, string> "scope:target" => reason */
    private array $frozen = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen["{$scope->value}:{$targetRef}"] ?? null;
    }

    public function paused(SiloId $siloId, string $operation): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        self::$clock->now = new \DateTimeImmutable('2026-12-14T10:00:00Z');
        $this->ledger = new Ledger(self::$clock);
        $this->provider = new TestProvider();
        $this->policy = new RecordingAuthorization(['CREATE payee_account', 'CREATE receivable', 'PAY_SUPPLIER payout']);
        $this->splits = new SplitCollections([TestProvider::NAME => $this->provider], self::work(), $this->ledger, $this->policy, $this, self::$clock);
        $wallets = new Wallets($this->ledger, $this, self::$clock);
        $withdrawals = new Payouts($this->ledger, $wallets, $this->policy, $this, $this, self::$clock, $this->splits);
        $this->payouts = new SupplierPayouts([TestProvider::NAME => $this->provider], self::work(), $this->ledger, $this->policy, $this, $this, self::$clock,
            $this->splits, $withdrawals);
        $intents = new PaymentIntents([TestProvider::NAME => $this->provider], new Escrows($this->ledger, $wallets, $this->policy, $this, self::$clock), $this->policy, self::$clock);
        $this->reconciler = new Reconciler(self::work(), $intents, $wallets, fn (SiloId $s): SiloContext => Fixture::context($s->value, ['reconciler']), self::$clock,
            $this->payouts);
        $this->op = self::operator('SILO-P' . strtoupper(bin2hex(random_bytes(3))));
        $this->account = Id::generate(IdType::ProviderAccount);
        $this->fund(10000);
        $this->reconciler->run(Fixture::context($this->op->siloId->value, ['reconciler']));
    }

    public function testTheRunnerFeeIsPaidOnceToTheVerifiedAccount(): void
    {
        $runner = $this->payee('Runner A');
        self::valid($runner, 'payment/payee-account');
        self::assertStringStartsWith('TEST_RCP_', (string) $runner['payout_code']);

        $key = self::key('runner-ORD-1001');
        $reserved = $this->request($runner, 3000, 'ORD-1001', $key);
        self::valid($reserved, 'payment/payout');
        self::assertSame(['platform', 'reserved', '0', $runner['payout_code']], [$reserved['source'], $reserved['status'], $reserved['netted']['amount'], $reserved['destination_ref']]);
        self::assertSame(['expense' => '3000', 'payable' => '-3000', 'custody' => '10000'], $this->books($runner));
        self::assertSame([], $this->provider->payoutCalls, 'a request only reserves');
        self::assertSame($reserved, $this->request($runner, 3000, 'ORD-1001', $key), 'a retried request is the same payout');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $this->request($runner, 2000, 'ORD-1001', $key)));
        self::assertSame('PAYOUT_BASIS_PAID', self::code(fn () => $this->request($runner, 3000, 'ORD-1001', self::key('runner-ORD-1001-again'))),
            'a second request for the order, with a new key');
        self::assertStringContainsString('PAY_SUPPLIER payout (sensitive)', implode("\n", $this->policy->requests));

        $id = Id::of(IdType::Payout, $reserved['payout_id']);
        $sent = $this->payouts->send($this->op, $id);
        self::assertSame('submitted', $sent['status'], 'accepted: submitted until read');
        self::assertSame($sent, $this->payouts->send($this->op, $id), 'sending again sends nothing');
        self::assertSame([$reserved['payout_id']], $this->provider->payoutCalls);

        $paid = $this->payouts->refresh($this->op, $id);
        self::assertSame('succeeded', $paid['status']);
        self::assertSame(['expense' => '3000', 'payable' => '0', 'custody' => '7000'], $this->books($runner));
        self::assertSame('PAYOUT_BASIS_PAID', self::code(fn () => $this->request($runner, 3000, 'ORD-1001', self::key('runner-ORD-1001-later'))), 'a paid basis stays paid');
        self::assertSame([$paid], self::in($this->op, fn (WorkTransaction $tx) => $this->payouts->forBasis($tx, ServiceRef::of('rankini_order', 'ORD-1001'), 'runner_delivery')));
        self::assertSame(['PayoutRequested:2', 'PayoutCompleted:1'], $this->events($reserved['payout_id']));
        self::assertSame('runner_delivery', $this->eventData($reserved['payout_id'], 'PayoutCompleted')['basis']['purpose']);

        $other = $this->payee('Runner B');
        self::assertSame('reserved', $this->request($other, 3000, 'ORD-1001', self::key('runner-b-ORD-1001'))['status'], 'another payee for the same basis');
    }

    public function testARefusedPayoutFailsIsReversedAndMayBeRequestedAgain(): void
    {
        $runner = $this->payee();
        $this->provider->payoutOutcome = 'refused';
        $first = $this->request($runner, 3000, 'ORD-2001', self::key('refused-1'));
        $failed = $this->payouts->send($this->op, Id::of(IdType::Payout, $first['payout_id']));
        self::assertSame('failed', $failed['status']);
        self::assertSame(['expense' => '0', 'payable' => '0', 'custody' => '10000'], $this->books($runner));
        self::assertSame('provider_refused', $this->eventData($first['payout_id'], 'PayoutFailed')['reason']);

        $this->provider->payoutOutcome = 'accepted';
        $again = $this->request($runner, 3000, 'ORD-2001', self::key('refused-2'));
        self::assertSame('submitted', $this->payouts->send($this->op, Id::of(IdType::Payout, $again['payout_id']))['status']);
        $this->provider->payoutResult = 'failed';
        self::assertSame('failed', $this->payouts->refresh($this->op, Id::of(IdType::Payout, $again['payout_id']))['status'], 'a failure read later');
        self::assertSame(['expense' => '0', 'payable' => '0', 'custody' => '10000'], $this->books($runner));
    }

    public function testAnUnknownOutcomeIsNeverSentAgainOnlyRead(): void
    {
        $runner = $this->payee();
        $this->provider->payoutOutcome = 'unknown';
        $p = $this->request($runner, 3000, 'ORD-3001', self::key('unknown-1'));
        $id = Id::of(IdType::Payout, $p['payout_id']);
        self::assertSame('unknown', $this->payouts->send($this->op, $id)['status']);
        $this->provider->payoutOutcome = 'accepted';
        self::assertSame('unknown', $this->payouts->send($this->op, $id)['status']);
        self::assertSame('unknown', $this->payouts->refresh($this->op, $id)['status'], 'the provider cannot say yet');
        self::assertSame('PAYOUT_BASIS_PAID', self::code(fn () => $this->request($runner, 3000, 'ORD-3001', self::key('unknown-2'))), 'an unknown outcome holds its basis');

        $discrepancies = array_column($this->reconciler->run(Fixture::context($this->op->siloId->value, ['reconciler'])), null, 'type')['provider']['discrepancies'];
        self::assertContains($p['payout_id'], array_column($discrepancies, 'reference'));

        // The call went through after all: reading it settles it, with no second send.
        $this->provider->receivedPayout($p['payout_id'], (string) $runner['payout_code'], Money::of(3000, 'ZAR'));
        self::assertSame('succeeded', $this->payouts->refresh($this->op, $id)['status']);
        self::assertSame([$p['payout_id']], $this->provider->payoutCalls);
        self::assertSame(['expense' => '3000', 'payable' => '0', 'custody' => '7000'], $this->books($runner));
    }

    public function testOpenReceivablesAreNettedAndCollectedWhenThePayoutSucceeds(): void
    {
        $runner = $this->payee();
        $owed = $this->receivable($runner, 1060, '+7 days');
        $p = $this->request($runner, 3000, 'ORD-4001', self::key('netted-1'));
        self::assertSame('1060', $p['netted']['amount']);
        $this->payouts->send($this->op, Id::of(IdType::Payout, $p['payout_id']));
        self::assertSame('succeeded', $this->payouts->refresh($this->op, Id::of(IdType::Payout, $p['payout_id']))['status']);
        self::assertSame(1940, $this->provider->payouts[$p['payout_id']]['amount'], 'the provider is sent the rest');
        self::assertSame('collected', $this->receivableNow($owed)['status']);
        self::assertSame(['expense' => '3000', 'payable' => '0', 'custody' => '8060'], $this->books($runner));
        self::assertSame('0', $this->balance('payee_receivable:' . strtolower($runner['persona_id']) . ':zar'));
    }

    public function testNettedToNothingSucceedsWithoutAProviderCall(): void
    {
        $runner = $this->payee();
        $owed = $this->receivable($runner, 5000, '+7 days');
        $p = $this->request($runner, 3000, 'ORD-5001', self::key('all-netted'));
        self::assertSame(['succeeded', '3000'], [$p['status'], $p['netted']['amount']]);
        self::assertSame([], $this->provider->payoutCalls);
        self::assertSame(['open', '3000'], [$this->receivableNow($owed)['status'], $this->receivableNow($owed)['collected']['amount']]);
        self::assertSame(['expense' => '3000', 'payable' => '0', 'custody' => '10000'], $this->books($runner));
        self::assertSame('2000', $this->request($runner, 3000, 'ORD-5002', self::key('part-netted'))['netted']['amount'], 'only what is left is netted again');
    }

    public function testAnOverdueReceivableStopsThePayout(): void
    {
        $runner = $this->payee();
        $this->receivable($runner, 500, '-30 days');
        self::assertSame('RECEIVABLE_OVERDUE', self::code(fn () => $this->request($runner, 3000, 'ORD-6001', self::key('overdue-1'))));
    }

    public function testTwoPayoutsCannotSpendTheSameBalance(): void
    {
        $a = $this->payee('Team A');
        $b = $this->payee('Team B');
        self::assertSame('reserved', $this->request($a, 6000, 'TRIP-1', self::key('funds-a'))['status']);
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $this->request($b, 6000, 'TRIP-2', self::key('funds-b'))));
        self::assertSame('reserved', $this->request($b, 4000, 'TRIP-2', self::key('funds-b2'))['status'], 'exactly enough');
    }

    public function testWhatASupplierPayoutRefuses(): void
    {
        $runner = $this->payee();
        $person = Fixture::context($this->op->siloId->value, ['finance']);
        self::assertSame('POLICY_DENIED', self::code(fn () => self::in($person, fn (WorkTransaction $tx) => $this->payouts->request($tx, $person,
            $this->body($runner, 3000, 'ORD-7001'), $this->evidence($runner, 3000, 'ORD-7001'), self::key('person-1')))), 'never a person');
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->request($runner, 3000, 'ORD-7001', self::key('evidence-1'), ['destination_ref' => 'RCP_someone'])));
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->request($runner, 3000, 'ORD-7001', self::key('evidence-2'), ['sufficient_platform_balance' => false])));
        self::assertSame('VALIDATION_FAILED', self::code(fn () => self::in($this->op, fn (WorkTransaction $tx) => $this->payouts->request($tx, $this->op,
            ['payee_account_id' => $runner['payee_account_id'], 'amount' => ['amount' => '3000', 'currency' => 'ZAR']], $this->evidence($runner, 3000, 'ORD-7001'), self::key('shape-1')))));
        $this->frozen['account:' . $runner['persona_id']] = 'investigation';
        self::assertSame('FROZEN', self::code(fn () => $this->request($runner, 3000, 'ORD-7001', self::key('frozen-1'))));
        $this->frozen = [];

        $noRecipient = $this->payeeWithoutPayoutCode();
        self::assertSame('PAYEE_ACCOUNT_REQUIRED', self::code(fn () => $this->request($noRecipient, 3000, 'ORD-7001', self::key('no-recipient'))));
        $this->policy->allow = ['CREATE payee_account'];
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->request($runner, 3000, 'ORD-7001', self::key('no-policy'))));
    }

    public function testManyPayeesEachOnTheirOwn(): void
    {
        $a = $this->payee('Runner A');
        $b = $this->payee('Runner B');
        $this->receivable($b, 500, '-30 days');
        $batch = ['payouts' => [
            ['idempotency_key' => 'batch-runner-a-ORD-8001', 'request' => $this->body($a, 3000, 'ORD-8001'), 'evidence' => $this->evidence($a, 3000, 'ORD-8001')],
            ['idempotency_key' => 'batch-runner-b-ORD-8002', 'request' => $this->body($b, 3000, 'ORD-8002'), 'evidence' => $this->evidence($b, 3000, 'ORD-8002')],
        ]];
        self::valid($batch, 'payment/create-supplier-payouts-request');
        $results = $this->payouts->requestMany($this->op, $batch);
        self::valid($results, 'payment/supplier-payout-results');
        self::assertSame(['reserved', null], [$results['results'][0]['payout']['status'], $results['results'][1]['payout']]);
        self::assertSame('RECEIVABLE_OVERDUE', $results['results'][1]['error']['code'], 'one payee\'s overdue receivable stops only theirs');
        self::assertSame($results['results'][0], $this->payouts->requestMany($this->op, $batch)['results'][0], 'a retried batch');
    }

    public function testTwoRequestsForOneBasisAtTheSameInstantMakeOnePayout(): void
    {
        $runner = $this->payee();
        $at = (string) (microtime(true) + 1.5);
        $procs = $pipes = [];
        foreach (['race-key-one-ORD-9001', 'race-key-two-ORD-9001', 'race-key-three-ORD-9001'] as $key) {
            $args = ['silo' => $this->op->siloId->value, 'principal' => $this->op->principal->id()->value, 'key' => $key, 'account' => $this->account->value,
                'request' => $this->body($runner, 3000, 'ORD-9001'), 'evidence' => $this->evidence($runner, 3000, 'ORD-9001')];
            $procs[] = proc_open([PHP_BINARY, __DIR__ . '/supplier-payout-worker.php', self::dsn(), self::$role,
                self::$password, json_encode($args, JSON_THROW_ON_ERROR), $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
            $pipes[] = $p;
        }
        $out = [];
        foreach ($procs as $i => $proc) {
            $out[] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            proc_close($proc);
        }
        sort($out);
        self::assertSame(['PAYOUT_BASIS_PAID', 'PAYOUT_BASIS_PAID'], \array_slice($out, 0, 2), implode(' | ', $out));
        self::assertStringStartsWith('pot_', $out[2], implode(' | ', $out));
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM ecommerce_supplier_payouts WHERE basis_ref_id = 'ORD-9001'")->fetchColumn());
    }

    // ---------------------------------------------------------------- helpers

    private static function dsn(): string
    {
        return self::withDb((string) getenv('SILOKIT_TEST_PG_DSN'), self::$db);
    }

    /** @param array<string, mixed> $evidence overrides @return array<string, mixed> */
    private function request(array $payee, int $minor, string $order, IdempotencyKey $key, array $evidence = []): array
    {
        return self::in($this->op, fn (WorkTransaction $tx) => $this->payouts->request($tx, $this->op, $this->body($payee, $minor, $order),
            array_replace($this->evidence($payee, $minor, $order), $evidence), $key));
    }

    /** @return array<string, mixed> */
    private function body(array $payee, int $minor, string $order): array
    {
        return ['payee_account_id' => $payee['payee_account_id'], 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'],
            'basis' => ['service_ref' => ['ref_type' => 'rankini_order', 'ref_id' => $order], 'purpose' => 'runner_delivery']];
    }

    /** @return array<string, mixed> contracts payment/evidence-supplier-payout */
    private function evidence(array $payee, int $minor, string $order): array
    {
        $evidence = ['operation' => 'supplier_payout', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->op->siloId->value,
            'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'collected_at' => '2026-12-14T10:00:00Z', 'source' => 'internal_ledger',
            'submitted_by' => $this->op->principal->id()->value, 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', $order),
            'payee_account_id' => $payee['payee_account_id'], 'basis' => $this->body($payee, $minor, $order)['basis'], 'funds_settled' => true, 'funds_reconciled' => true,
            'sufficient_platform_balance' => true, 'destination_verified' => true, 'destination_ref' => (string) ($payee['payout_code'] ?? $payee['provider_code']),
            'hold_or_freeze' => false, 'kyc_aml' => 'passed', 'kyc_aml_basis' => "payee account {$payee['payee_account_id']} verified by the provider",
            'unresolved_provider_outcome' => false];
        self::valid($evidence, 'payment/evidence-supplier-payout');

        return $evidence;
    }

    /** @return array<string, mixed> */
    private function payee(string $holder = 'Runner A'): array
    {
        return $this->splits->createPayeeAccount($this->op, Id::generate(IdType::Persona), TestProvider::NAME, $this->account,
            ['kind' => 'bank_account', 'country' => 'ZA', 'holder_name' => $holder, 'bank_code' => '250655', 'account_number' => '62000000001'],
            self::key('payee-' . bin2hex(random_bytes(4))));
    }

    /** A verified payee account from before D58: no payout recipient at the provider. @return array<string, mixed> */
    private function payeeWithoutPayoutCode(): array
    {
        $id = Id::generate(IdType::PayeeAccount);

        return self::in($this->op, function (WorkTransaction $tx) use ($id): array {
            $tx->connection()->prepare("INSERT INTO ecommerce_payee_accounts (payee_account_id, persona_id, provider, provider_account_id, provider_code, display, status,
                    operator_principal, idempotency_key_hash, verified_at) VALUES (:id, :p, :pr, :a, 'TEST_SUB_OLD', 'Bank ****0001', 'verified', :o, :h, now())")
                ->execute(['id' => $id->value, 'p' => Id::generate(IdType::Persona)->value, 'pr' => TestProvider::NAME, 'a' => $this->account->value,
                    'o' => $this->op->principal->id()->value, 'h' => 'sha256:' . hash('sha256', $id->value)]);

            return $this->splits->payeeAccount($tx, $id);
        });
    }

    /** @return array<string, mixed> */
    private function receivable(array $payee, int $minor, string $due): array
    {
        return self::in($this->op, fn (WorkTransaction $tx) => $this->splits->openReceivable($tx, $this->op, Id::of(IdType::Persona, $payee['persona_id']),
            Money::of($minor, 'ZAR'), 'direct_payment_commission', ServiceRef::of('rankini_order', 'ORD-' . bin2hex(random_bytes(3))),
            self::$clock->now->modify($due), self::key('receivable-' . bin2hex(random_bytes(4)))));
    }

    /** @return array<string, mixed> */
    private function receivableNow(array $receivable): array
    {
        return self::in($this->op, fn (WorkTransaction $tx) => $this->splits->receivable($tx, Id::of(IdType::Receivable, $receivable['receivable_id'])));
    }

    /** The platform's balance at the provider, from a collection already verified. */
    private function fund(int $minor): void
    {
        self::in($this->op, function (WorkTransaction $tx) use ($minor): void {
            $zar = Currency::of('ZAR');
            $custody = $this->ledger->ensureAccount($tx, $this->op, 'custody:zar', 'asset', 'custody', $zar)['account_id'];
            $revenue = $this->ledger->ensureAccount($tx, $this->op, 'split_revenue:zar', 'revenue', 'other', $zar)['account_id'];
            $this->ledger->post($tx, $this->op, JournalCommand::fromContract(['transaction_ref' => ['type' => 'test_funding', 'id' => 'f1'], 'description' => 'platform share',
                'reverses_journal_id' => null, 'fx' => null, 'lines' => [
                    ['account_id' => $custody, 'direction' => 'debit', 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR']],
                    ['account_id' => $revenue, 'direction' => 'credit', 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR']]]]));
        });
    }

    /** @return array<string, string> */
    private function books(array $payee): array
    {
        return ['expense' => $this->balance('supplier_expense:zar', '0'), 'payable' => $this->balance('supplier_payable:' . strtolower($payee['payee_account_id']) . ':zar', '0'),
            'custody' => $this->balance('custody:zar')];
    }

    private function balance(string $code, string $none = 'none'): string
    {
        return self::in($this->op, function (WorkTransaction $tx) use ($code, $none): string {
            $a = $this->ledger->accountByCode($tx, $code);

            return $a === null ? $none : $this->ledger->balances($tx, [$a['account_id']])[$a['account_id']]['net'];
        });
    }

    /** @return list<string> "type:version" of the payout's events, in order */
    private function events(string $payoutId): array
    {
        $q = self::$admin->prepare("SELECT (event->>'event_type') || ':' || (event->>'event_version') FROM silokit_outbox_messages WHERE event->'aggregate'->>'id' = :p
            ORDER BY (event->'aggregate'->>'sequence')::int");
        $q->execute(['p' => $payoutId]);

        return $q->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array<string, mixed> */
    private function eventData(string $payoutId, string $type): array
    {
        $q = self::$admin->prepare("SELECT event->'data' FROM silokit_outbox_messages WHERE event->'aggregate'->>'id' = :p AND event->>'event_type' = :t");
        $q->execute(['p' => $payoutId, 't' => $type]);
        $data = json_decode((string) $q->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
        self::valid($data, "events/{$type}." . ($type === 'PayoutRequested' ? 'v2' : 'v1'));

        return $data;
    }

    private static function key(string $name): IdempotencyKey
    {
        return IdempotencyKey::of(str_pad($name, 16, '_'));
    }

    private static function operator(string $silo): SiloContext
    {
        return new SiloContext(SiloId::of($silo), Principal::service(Id::generate(IdType::ServicePrincipal)), Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['operator'], 'silo_main', new \DateTimeImmutable());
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

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        $path = str_starts_with($schema, 'events/') ? $schema : "schemas/{$schema}";
        $result = $v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$path}.schema.json");
        self::assertTrue($result->isValid(), $schema . ': ' . json_encode($doc));
    }
}
