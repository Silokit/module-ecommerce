<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Order\Orders;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Proof test PT17: concurrent duplicate requests produce one financial effect. Six processes send the
 * same request, with the same idempotency key, at the same instant; every one of them gets the same
 * result, and the effect happens once. Also PT04 under concurrency for orders.
 */
final class DuplicateRequestsPgTest extends PgTestCase implements FreezeCheck
{
    private const PROCESSES = 6;

    private Ledger $ledger;
    private Wallets $wallets;
    private Escrows $escrows;
    private SiloContext $me;
    private string $silo;

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    protected function setUp(): void
    {
        $this->silo = 'SILO-D' . strtoupper(bin2hex(random_bytes(3)));
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->escrows = new Escrows($this->ledger, $this->wallets, new RecordingAuthorization(['CREATE escrow', 'RELEASE escrow']), $this, self::$clock);
        $this->me = new SiloContext(SiloId::of($this->silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['buyer'], 'silo_main', new \DateTimeImmutable());
    }

    private function tx(callable $fn): mixed
    {
        return self::in($this->me, $fn);
    }

    /** @return list<string> what each process printed */
    private function race(string $operation, array $args): array
    {
        $args += ['silo' => $this->silo, 'person' => $this->me->principal->personId->value, 'persona' => $this->me->principal->personaId->value];
        $dsn = self::withDb((string) getenv('SILOKIT_TEST_PG_DSN'), self::$db);
        $at = (string) (microtime(true) + 1.5);
        $procs = $pipes = [];
        for ($i = 0; $i < self::PROCESSES; ++$i) {
            $procs[] = proc_open([PHP_BINARY, __DIR__ . '/duplicate-worker.php', $dsn, self::$role, self::$password, $operation, json_encode($args, JSON_THROW_ON_ERROR), $at],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
            $pipes[] = $p;
        }
        $out = [];
        foreach ($procs as $i => $proc) {
            $out[] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            proc_close($proc);
        }

        return $out;
    }

    private static function rows(string $sql): int
    {
        return (int) self::$admin->query($sql)->fetchColumn();
    }

    private static function sameResultEverywhere(array $results, string $prefix): string
    {
        self::assertCount(1, array_unique($results), 'every duplicate got the same result: ' . implode(' | ', $results));
        self::assertStringStartsWith($prefix, $results[0]);

        return $results[0];
    }

    public function testSixIdenticalOrderRequestsPlaceOneOrder(): void
    {
        $seller = Fixture::context($this->silo, ['seller']);
        $product = self::in($seller, fn (WorkTransaction $tx) => (new Orders($this->escrows, new RecordingAuthorization(['CREATE product']), self::$clock))
            ->createProduct($tx, $seller, 'Braai pack', Money::of(2500, 'ZAR')))['product_id'];
        $order = self::sameResultEverywhere($this->race('order', ['key' => 'race-order-0000001',
            'request' => ['seller_persona_id' => $seller->principal->personaId->value, 'lines' => [['product_id' => $product, 'quantity' => 2]]]]), 'ord_');
        self::assertSame(1, self::rows("SELECT count(*) FROM ecommerce_orders WHERE silo_id = '{$this->silo}'"));
        self::assertSame(1, self::rows("SELECT count(*) FROM silokit_outbox_messages WHERE silo_id = '{$this->silo}' AND event->>'event_type' = 'OrderCreated'"));
        unset($order);
    }

    public function testSixIdenticalWithdrawalsPayOutOnce(): void
    {
        $wallet = $this->tx(fn (WorkTransaction $tx) => $this->wallets->open($tx, $this->me, $this->me->principal->personaId, Currency::of('ZAR')));
        $custody = $this->tx(fn (WorkTransaction $tx) => $this->ledger->ensureAccount($tx, $this->me, 'custody:zar', 'asset', 'custody', Currency::of('ZAR')))['account_id'];
        $this->tx(fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->me, JournalCommand::fromContract(['transaction_ref' => ['type' => 'sale', 'id' => 'd1'],
            'description' => 'proceeds', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $custody, 'direction' => 'debit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']],
                ['account_id' => $wallet['available_account_id'], 'direction' => 'credit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']]]])));
        $intents = new PaymentIntents([TestProvider::NAME => new TestProvider()], $this->escrows, new RecordingAuthorization([]), self::$clock);
        (new Reconciler(self::work(), $intents, $this->wallets, fn (SiloId $s): SiloContext => Fixture::context($s->value), self::$clock))->run(Fixture::context($this->silo));

        $evidence = ['operation' => 'withdraw', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->silo,
            'amount' => ['amount' => '3000', 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T10:00:00Z', 'source' => 'provider_settlement_record',
            'submitted_by' => 'settlement-import', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', 'race'), 'wallet_id' => $wallet['wallet_id'],
            'funds_settled' => true, 'funds_reconciled' => true, 'sufficient_withdrawable_balance' => true, 'destination_verified' => true,
            'destination_ref' => 'bank:acc-001', 'hold_or_freeze' => false, 'kyc_aml' => 'passed', 'kyc_aml_basis' => 'test mode', 'unresolved_provider_outcome' => false];
        self::sameResultEverywhere($this->race('payout', ['key' => 'race-payout-000001', 'evidence' => $evidence,
            'request' => ['wallet_id' => $wallet['wallet_id'], 'amount' => ['amount' => '3000', 'currency' => 'ZAR'], 'destination_ref' => 'bank:acc-001']]), 'pot_');
        self::assertSame(1, self::rows("SELECT count(*) FROM ecommerce_payouts WHERE silo_id = '{$this->silo}'"));
        self::assertSame('7000', $this->tx(fn (WorkTransaction $tx) => $this->wallets->projection($tx, $this->me, Id::of(IdType::Wallet, $wallet['wallet_id'])))['balances']['available'],
            'reserved once');
    }

    public function testSixIdenticalReleasesReleaseOnce(): void
    {
        $payee = Id::generate(IdType::Persona);
        $escrow = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->me, $this->me->principal->personaId, $payee, Money::of(8000, 'ZAR')))['escrow_id'];
        $pin = Id::generate(IdType::PaymentIntent);
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->initiateFunding($tx, $this->me, Id::of(IdType::Escrow, $escrow), $pin));
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->verifyFunding($tx, $this->me, ['operation' => 'fund', 'evidence_id' => Id::generate(IdType::Evidence)->value,
            'silo_id' => $this->silo, 'amount' => ['amount' => '8000', 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T09:00:00Z', 'source' => 'provider_api',
            'submitted_by' => 'provider:test', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', 'f'), 'payment_intent_id' => $pin->value,
            'provider_account_id' => Id::generate(IdType::ProviderAccount)->value, 'provider_reference' => 'tx-1', 'confirmed_into_approved_custody' => true,
            'intent_matches' => true, 'account_matches' => true, 'amount_currency_match' => true, 'unresolved_provider_outcome' => false]));
        $version = $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $escrow)))['version'];
        $evidence = ['operation' => 'release', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->silo,
            'amount' => ['amount' => '8000', 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T10:00:00Z', 'source' => 'internal_ledger', 'submitted_by' => 'order',
            'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value, 'audit_id' => Id::generate(IdType::Audit)->value,
            'idempotency_key_hash' => 'sha256:' . hash('sha256', 'race'), 'escrow_id' => $escrow, 'funding_verified' => true, 'sufficient_held_amount' => true,
            'delivery_or_dispute_condition' => 'delivery_confirmed', 'condition_ref' => 'ord', 'active_freeze' => false, 'unresolved_provider_outcome' => false];
        self::sameResultEverywhere($this->race('release', ['key' => 'race-release-00001', 'escrow' => $escrow, 'evidence' => $evidence,
            'command' => ['amount' => ['amount' => '8000', 'currency' => 'ZAR'], 'evidence_id' => $evidence['evidence_id'], 'reason' => 'delivered', 'expected_version' => $version]]), 'leg_');
        self::assertSame(1, self::rows("SELECT count(*) FROM ecommerce_escrow_legs WHERE escrow_id = '{$escrow}'"));
        self::assertSame(1, self::rows("SELECT count(*) FROM ecommerce_journals WHERE silo_id = '{$this->silo}' AND transaction_type = 'escrow_leg_settle'"));
        $wallet = $this->tx(fn (WorkTransaction $tx) => $this->wallets->open($tx, $this->me, $payee, Currency::of('ZAR')));
        self::assertSame('8000', $this->tx(fn (WorkTransaction $tx) => $this->wallets->projection($tx, $this->me, Id::of(IdType::Wallet, $wallet['wallet_id'])))['balances']['available'],
            'paid once');
    }
}
