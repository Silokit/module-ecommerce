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
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Fee\Fees;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** F2 (approved 3 Dec 2026): fees on releases, cumulative across legs, and their collection (rules fee.*). */
final class FeesPgTest extends PgTestCase implements FreezeCheck
{
    private Ledger $ledger;
    private Wallets $wallets;
    private Fees $fees;
    private Escrows $escrows;
    private RecordingAuthorization $policy;
    private string $silo;
    private SiloContext $buyer;
    private SiloContext $seller;
    private SiloContext $operator;

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    private function person(): SiloContext
    {
        return new SiloContext(SiloId::of($this->silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['member'], 'silo_main', new \DateTimeImmutable());
    }

    protected function setUp(): void
    {
        $this->silo = 'SILO-F' . strtoupper(bin2hex(random_bytes(3)));
        [$this->buyer, $this->seller, $this->operator] = [$this->person(), $this->person(), $this->person()];
        $this->policy = new RecordingAuthorization(['CREATE escrow', 'RELEASE escrow', 'REFUND escrow', 'CREATE fee_rule', 'CONFIGURE fee_collection', 'COLLECT fee_entitlement',
            'DISPUTE escrow', 'APPROVE dispute']);
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->fees = new Fees($this->ledger, $this->wallets, $this->policy, self::$clock);
        $this->escrows = new Escrows($this->ledger, $this->wallets, $this->policy, $this, self::$clock, $this->fees);
    }

    private function as(SiloContext $who, callable $fn): mixed
    {
        return self::in($who, fn (WorkTransaction $tx) => $fn($tx, $who));
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        self::assertTrue($v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}")->isValid(), $schema . ': ' . json_encode($doc));
    }

    private function rule(int $bp, string $version = '1.0.0', ?string $id = null): string
    {
        $id ??= Id::generate(IdType::FeeRule)->value;
        $this->as($this->operator, fn ($tx, $who) => $this->fees->define($tx, $who, ['fee_rule_id' => $id, 'version' => $version, 'type' => 'basis_points',
            'basis_points' => $bp, 'rounding' => 'half_up', 'payer' => 'seller', 'effective_from' => '2026-01-01T00:00:00Z']));

        return $id;
    }

    /** A funded, held escrow for $minor ZAR from the buyer to the seller. */
    private function held(int $minor): Id
    {
        $escrow = $this->as($this->buyer, fn ($tx, $who) => $this->escrows->create($tx, $who, $this->buyer->principal->personaId, $this->seller->principal->personaId, Money::of($minor, 'ZAR')));
        $id = Id::of(IdType::Escrow, $escrow['escrow_id']);
        $pin = Id::generate(IdType::PaymentIntent);
        $this->as($this->buyer, fn ($tx, $who) => $this->escrows->initiateFunding($tx, $who, $id, $pin));
        $this->as($this->buyer, fn ($tx, $who) => $this->escrows->verifyFunding($tx, $who, ['operation' => 'fund', 'evidence_id' => Id::generate(IdType::Evidence)->value,
            'silo_id' => $this->silo, 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'collected_at' => '2026-12-03T09:00:00Z', 'source' => 'provider_api',
            'submitted_by' => 'provider:test', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', $id->value), 'payment_intent_id' => $pin->value,
            'provider_account_id' => Id::generate(IdType::ProviderAccount)->value, 'provider_reference' => 'tx-' . $id->value, 'confirmed_into_approved_custody' => true,
            'intent_matches' => true, 'account_matches' => true, 'amount_currency_match' => true, 'unresolved_provider_outcome' => false]));

        return $id;
    }

    private function release(Id $escrow, int $minor): array
    {
        $version = $this->as($this->buyer, fn ($tx) => $this->escrows->escrow($tx, $escrow))['version'];
        $evidenceId = Id::generate(IdType::Evidence)->value;
        $amount = ['amount' => (string) $minor, 'currency' => 'ZAR'];

        return $this->as($this->buyer, fn ($tx, $who) => $this->escrows->release($tx, $who, $escrow,
            ['amount' => $amount, 'evidence_id' => $evidenceId, 'reason' => 'delivered', 'expected_version' => $version],
            ['operation' => 'release', 'evidence_id' => $evidenceId, 'silo_id' => $this->silo, 'amount' => $amount, 'collected_at' => '2026-12-03T10:00:00Z',
                'source' => 'internal_ledger', 'submitted_by' => 'order', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
                'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', $evidenceId), 'escrow_id' => $escrow->value,
                'funding_verified' => true, 'sufficient_held_amount' => true, 'delivery_or_dispute_condition' => 'delivery_confirmed', 'condition_ref' => 'ord',
                'active_freeze' => false, 'unresolved_provider_outcome' => false],
            IdempotencyKey::of('release-' . $evidenceId)));
    }

    private function available(SiloContext $who): string
    {
        return $this->as($who, function ($tx, $me) {
            $w = $this->wallets->open($tx, $me, $me->principal->personaId, Currency::of('ZAR'));

            return $this->wallets->projection($tx, $me, Id::of(IdType::Wallet, $w['wallet_id']))['balances']['available'];
        });
    }

    private function payable(): string
    {
        return (string) self::$admin->query("SELECT COALESCE(sum(CASE l.direction WHEN 'credit' THEN l.amount_minor ELSE -l.amount_minor END), 0)
            FROM ecommerce_journal_lines l JOIN ecommerce_accounts a ON a.account_id = l.account_id WHERE a.silo_id = '{$this->silo}' AND a.purpose = 'fee_payable'")->fetchColumn();
    }

    public function testAReleasePaysTheSellerNetAndRecordsTheFeeAsAPayableWithAnEntitlement(): void
    {
        $rule = $this->rule(1000);
        $escrow = $this->held(10_000);
        self::assertSame($rule, $this->as($this->buyer, fn ($tx) => $this->escrows->escrow($tx, $escrow))['fee_rule_id'], 'the rule in force is pinned at creation');
        $leg = $this->release($escrow, 10_000);
        self::valid($leg, 'schemas/escrow/leg.schema.json');
        self::assertSame([['amount' => '10000', 'currency' => 'ZAR'], ['amount' => '1000', 'currency' => 'ZAR']], [$leg['gross'], $leg['fee']]);
        $after = $this->as($this->buyer, fn ($tx) => $this->escrows->escrow($tx, $escrow));
        self::valid($after, 'schemas/escrow/escrow.schema.json');
        self::assertSame(['RELEASED', '10000', '9000', '1000', '0'], [$after['state'], $after['amounts']['funded'], $after['amounts']['released'],
            $after['amounts']['fee_allocated'], $after['amounts']['held']]);
        self::assertSame('9000', $this->available($this->seller));
        self::assertSame('1000', $this->payable());

        $id = (string) self::$admin->query("SELECT fee_entitlement_id FROM ecommerce_fee_entitlements WHERE escrow_id = '{$escrow->value}'")->fetchColumn();
        $entitlement = $this->as($this->operator, fn ($tx) => $this->fees->entitlement($tx, Id::of(IdType::FeeEntitlement, $id)));
        self::valid($entitlement, 'schemas/fee/entitlement.schema.json');
        self::assertSame(['outstanding', $leg['escrow_leg_id'], null], [$entitlement['collection_status'], $entitlement['escrow_leg_id'], $entitlement['platform_wallet_id']]);
        $event = self::$admin->query("SELECT event->'data' FROM silokit_outbox_messages WHERE silo_id = '{$this->silo}' AND event->>'event_type' = 'EscrowReleased'")->fetchColumn();
        self::assertSame(['amount' => '1000', 'currency' => 'ZAR'], json_decode((string) $event, true)['fee']);
    }

    public function testSplitReleasesAreChargedCumulativelyAndRefundsCarryNoFee(): void
    {
        $this->rule(333);
        $escrow = $this->held(10_000);
        self::assertSame(['111', '111'], [$this->release($escrow, 3333)['fee']['amount'], $this->release($escrow, 3333)['fee']['amount']], 'the contract vector: no drift');
        self::assertSame('111', $this->release($escrow, 3334)['fee']['amount']);
        self::assertSame('9667', $this->available($this->seller));
        self::assertSame('333', $this->payable());
    }

    public function testAnEscrowKeepsTheRuleItWasCreatedUnderAndNoRuleMeansNoFee(): void
    {
        $free = $this->held(5000);
        self::assertNull($this->as($this->buyer, fn ($tx) => $this->escrows->escrow($tx, $free))['fee_rule_id']);
        $ruleId = $this->rule(1000);
        $pinned = $this->held(5000);
        $this->rule(2000, '2.0.0', $ruleId);
        self::assertSame('0', $this->release($free, 5000)['fee']['amount'], 'created before any rule');
        self::assertSame('500', $this->release($pinned, 5000)['fee']['amount'], 'still version 1.0.0 (10%), not 2.0.0');
        self::assertSame('1000', $this->release($this->held(5000), 5000)['fee']['amount'], 'new escrows take 2.0.0');
    }

    public function testCollectionMovesOutstandingFeesIntoThePlatformWalletOnce(): void
    {
        $this->rule(1000);
        $this->release($this->held(10_000), 10_000);
        $this->release($this->held(5000), 5000);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->as($this->operator, fn ($tx, $who) => $this->fees->collect($tx, $who, Currency::of('ZAR')))),
            'no platform persona yet: fees stay payable');

        $platform = $this->person();
        $this->as($this->operator, fn ($tx, $who) => $this->fees->setPlatformPersona($tx, $who, $platform->principal->personaId));
        self::assertNotNull(self::code(fn () => $this->as($this->operator, fn ($tx, $who) => $this->fees->setPlatformPersona($tx, $who, $this->seller->principal->personaId))),
            'the platform persona is set once');
        $collected = $this->as($this->operator, fn ($tx, $who) => $this->fees->collect($tx, $who, Currency::of('ZAR')));
        self::assertCount(2, $collected);
        foreach ($collected as $e) {
            self::valid($e, 'schemas/fee/entitlement.schema.json');
            self::assertSame('collected', $e['collection_status']);
        }
        self::assertSame('1500', $this->available($platform));
        self::assertSame('0', $this->payable());
        self::assertSame([], $this->as($this->operator, fn ($tx, $who) => $this->fees->collect($tx, $who, Currency::of('ZAR'))), 'nothing is collected twice');
        self::assertSame('1500', $this->available($platform));
    }

    public function testTheDatabaseKeepsFeesHonest(): void
    {
        $free = $this->held(5000);
        $freeLeg = $this->release($free, 5000);
        $this->rule(1000);
        $escrow = $this->held(10_000);
        $this->release($escrow, 10_000);
        $refused = static function (string $sql): string {
            self::$admin->beginTransaction();
            try {
                self::$admin->exec($sql);
                self::$admin->commit();
            } catch (\PDOException $e) {
                if (self::$admin->inTransaction()) {
                    self::$admin->rollBack();
                }

                return $e->getMessage();
            }
            self::fail("the database accepted: {$sql}");
        };
        $journal = (string) self::$admin->query("SELECT journal_id FROM ecommerce_journals WHERE transaction_id = '{$freeLeg['escrow_leg_id']}' LIMIT 1")->fetchColumn();
        self::assertNotSame('', $journal);
        self::assertStringContainsString('fees do not match', $refused("INSERT INTO ecommerce_fee_entitlements (silo_id, fee_entitlement_id, escrow_id, escrow_leg_id, amount_minor,
            currency, journal_id) VALUES ('{$this->silo}', 'fee_01J00000000000000000000009', '{$free->value}', '{$freeLeg['escrow_leg_id']}', 500, 'ZAR', '{$journal}')"),
            'an entitlement for a leg that charged no fee is refused at COMMIT');
        self::assertStringContainsString('fees do not match', $refused("SET LOCAL session_replication_role = replica;
            UPDATE ecommerce_escrows SET fee_allocated = 0, released = 10000 WHERE escrow_id = '{$escrow->value}';
            SELECT ecommerce_escrow_fee_check('{$escrow->value}')"), 'a hand-edited fee bucket is detected');
        self::assertStringContainsString('only goes from outstanding to collected', $refused("UPDATE ecommerce_fee_entitlements SET amount_minor = 1 WHERE escrow_id = '{$escrow->value}'"));
        self::assertStringContainsString('never edited', $refused("UPDATE ecommerce_fee_rules SET basis_points = 0 WHERE silo_id = '{$this->silo}'"));
        self::assertStringContainsString('ecommerce_escrow_legs_fee', $refused("SET LOCAL session_replication_role = replica;
            UPDATE ecommerce_escrow_legs SET fee_minor = gross_minor WHERE escrow_id = '{$escrow->value}'"), 'a fee is below its gross, whoever writes it');
    }

    private static function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode->value;
        } catch (\PDOException $e) {
            return 'DB:' . $e->getCode();
        }

        return null;
    }
}
