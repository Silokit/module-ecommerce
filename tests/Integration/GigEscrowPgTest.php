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
use SiloKit\Ecommerce\Escrow\GigEscrows;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * contracts rules gig.*: module-gigs pays for work through ConditionalEscrows. The caller never supplies
 * evidence; releases are bound to the escrow's gig and to the party whose step it is.
 */
final class GigEscrowPgTest extends PgTestCase implements FreezeCheck
{
    private Wallets $wallets;
    private Escrows $escrows;
    private GigEscrows $gigs;
    private PaymentIntents $intents;
    private TestProvider $provider;
    private RecordingAuthorization $policy;
    private string $silo;
    private SiloContext $client;
    private SiloContext $worker;
    private SiloContext $stranger;
    private SiloContext $system;
    private Id $account;
    /** @var array<string, string> scope:target => freeze id */
    private array $frozen = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen["{$scope->value}:{$targetRef}"] ?? null;
    }

    private function person(): SiloContext
    {
        return new SiloContext(SiloId::of($this->silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['member'], 'silo_main', new \DateTimeImmutable());
    }

    protected function setUp(): void
    {
        $this->silo = 'SILO-G' . strtoupper(bin2hex(random_bytes(3)));
        [$this->client, $this->worker, $this->stranger] = [$this->person(), $this->person(), $this->person()];
        $this->system = Fixture::context($this->silo, ['payments']);
        $this->policy = new RecordingAuthorization(['CREATE escrow', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent', 'APPROVE gig', 'RELEASE escrow', 'REFUND escrow', 'DISPUTE escrow']);
        $ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($ledger, $this, self::$clock);
        $this->escrows = new Escrows($ledger, $this->wallets, $this->policy, $this, self::$clock);
        $this->provider = new TestProvider();
        $this->intents = new PaymentIntents([TestProvider::NAME => $this->provider], $this->escrows, $this->policy, self::$clock);
        $this->gigs = new GigEscrows($this->escrows, $this->intents, $this->policy, self::$clock);
        $this->account = Id::generate(IdType::ProviderAccount);
    }

    private function as(SiloContext $who, callable $fn): mixed
    {
        return self::in($who, fn (WorkTransaction $tx) => $fn($tx, $who));
    }

    private static function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode->value; // ContractViolation included: VALIDATION_FAILED
        }

        return null;
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        self::assertTrue($v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}")->isValid(), $schema . ': ' . json_encode($doc));
    }

    /** @return array{0: Id, 1: Id} a gig id and its escrow, opened by the client for the worker */
    private function open(int $minor = 5000): array
    {
        $gig = Id::generate(IdType::Gig);
        $escrow = $this->as($this->client, fn ($tx, $who) => $this->gigs->open($tx, $who, $gig, $this->client->principal->personaId, $this->worker->principal->personaId, Money::of($minor, 'ZAR')));
        self::valid($escrow, 'schemas/escrow/escrow.schema.json');
        self::assertSame([$gig->value, null], [$escrow['gig_id'], $escrow['order_id']]);

        return [$gig, Id::of(IdType::Escrow, $escrow['escrow_id'])];
    }

    /** The client funds through the test provider and the payment is verified: the escrow is HELD. */
    private function fund(Id $escrow, int $minor = 5000): void
    {
        $intent = $this->as($this->client, fn ($tx, $who) => $this->gigs->startFunding($tx, $who, $escrow, TestProvider::NAME, $this->account));
        $ref = $this->provider->startCollection($intent);
        $pin = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $this->as($this->system, fn ($tx, $who) => $this->intents->submitted($tx, $who, $pin, $ref));
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::of($minor, 'ZAR'), '2026-12-02T10:00:00Z', true);
        $this->intents->verify(self::work(), $this->system, $pin);
        self::assertSame('HELD', $this->as($this->client, fn ($tx) => $this->gigs->escrow($tx, $escrow))['state']);
    }

    private function available(SiloContext $who): string
    {
        return $this->as($who, function ($tx, $me) {
            $w = $this->wallets->open($tx, $me, $me->principal->personaId, Currency::of('ZAR'));

            return $this->wallets->projection($tx, $me, Id::of(IdType::Wallet, $w['wallet_id']))['balances']['available'];
        });
    }

    public function testApprovalReleasesEverythingHeldToTheWorkerOnceWithEngineBuiltEvidence(): void
    {
        [$gig, $escrow] = $this->open();
        $this->fund($escrow);
        $key = IdempotencyKey::of('approve-gig-0000001');
        $leg = $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who, $escrow, $gig, $key));
        self::valid($leg, 'schemas/escrow/leg.schema.json');
        self::assertSame(['release', 'succeeded', ['amount' => '5000', 'currency' => 'ZAR']], [$leg['kind'], $leg['status'], $leg['gross']]);
        self::assertSame('RELEASED', $this->as($this->client, fn ($tx) => $this->gigs->escrow($tx, $escrow))['state']);
        self::assertSame('5000', $this->available($this->worker));

        $again = $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who, $escrow, $gig, $key));
        self::assertSame($leg['escrow_leg_id'], $again['escrow_leg_id'], 'a retried approval is the same leg');
        self::assertSame('5000', $this->available($this->worker), 'paid once');

        $evidence = self::$admin->query("SELECT record FROM ecommerce_evidence WHERE escrow_id = '{$escrow->value}' AND operation = 'release'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $evidence);
        $record = json_decode((string) $evidence[0], true);
        self::assertSame(['delivery_condition_met', $gig->value, "gig:{$gig->value}", 'internal_ledger'],
            [$record['delivery_or_dispute_condition'], $record['condition_ref'], $record['submitted_by'], $record['source']]);
        self::valid($record, 'schemas/payment/evidence-release.schema.json');
        self::assertContains('APPROVE gig (sensitive) {"escrow_id":"' . $escrow->value . '","is_payer":true}', $this->policy->requests);
    }

    public function testReleasesAreBoundToTheGigAndThePayer(): void
    {
        [$gig, $escrow] = $this->open();
        [$otherGig] = $this->open();
        $this->fund($escrow);
        $release = fn (SiloContext $who, Id $forGig) => self::code(fn () => $this->as($who, fn ($tx, $me) => $this->gigs->releaseForApproval($tx, $me, $escrow, $forGig, IdempotencyKey::of(bin2hex(random_bytes(10))))));

        self::assertSame('POLICY_DENIED', $release($this->client, $otherGig), 'another gig cannot release this escrow');
        self::assertSame('POLICY_DENIED', $release($this->worker, $gig), 'the worker cannot approve their own work');
        self::assertSame('POLICY_DENIED', $release($this->stranger, $gig));
        self::assertSame('HELD', $this->as($this->client, fn ($tx) => $this->gigs->escrow($tx, $escrow))['state'], 'nothing moved');
        self::assertSame('0', $this->available($this->worker));

        $orderEscrow = $this->as($this->client, fn ($tx, $who) => $this->escrows->create($tx, $who, $this->client->principal->personaId, $this->worker->principal->personaId,
            Money::of(100, 'ZAR'), Id::generate(IdType::Order)));
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->startFunding($tx, $who,
            Id::of(IdType::Escrow, $orderEscrow['escrow_id']), TestProvider::NAME, $this->account))), 'an order escrow is not reachable through the gig port');
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who,
            Id::of(IdType::Escrow, $orderEscrow['escrow_id']), $gig, IdempotencyKey::of('order-escrow-release')))));
    }

    public function testNothingMovesBeforeFundingAndAFreezeOnTheWorkerRollsTheApprovalBack(): void
    {
        [$gig, $escrow] = $this->open();
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->worker, fn ($tx, $who) => $this->gigs->startFunding($tx, $who, $escrow, TestProvider::NAME, $this->account))),
            'only the payer funds');
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who, $escrow, $gig, IdempotencyKey::of('too-early-approve')))));

        $this->fund($escrow);
        $this->frozen['account:' . $this->worker->principal->personaId->value] = 'frz_01J00000000000000000000001';
        self::assertSame('FROZEN', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who, $escrow, $gig, IdempotencyKey::of('frozen-approve-01')))));
        self::assertSame(0, (int) self::$admin->query("SELECT count(*) FROM silokit_audit_records WHERE silo_id = '{$this->silo}' AND record->>'action' = 'APPROVE' AND record->'resource'->>'type' = 'gig'")->fetchColumn(),
            'the approval rolled back with the refused release');
        unset($this->frozen['account:' . $this->worker->principal->personaId->value]);
        self::assertSame('succeeded', $this->as($this->client, fn ($tx, $who) => $this->gigs->releaseForApproval($tx, $who, $escrow, $gig, IdempotencyKey::of('frozen-approve-01')))['status']);
    }

    public function testTheWorkerCanAgreeToRefundAndEitherPartyCanDispute(): void
    {
        [$gig, $escrow] = $this->open();
        $this->fund($escrow);
        $refund = fn (SiloContext $who) => $this->as($who, fn ($tx, $me) => $this->gigs->refundByAgreement($tx, $me, $escrow, $gig, 'could not do the work', IdempotencyKey::of('agreed-refund-0001')));
        self::assertSame('POLICY_DENIED', self::code(fn () => $refund($this->client)), 'the client cannot refund themselves');
        $leg = $refund($this->worker);
        self::assertSame(['refund', 'submitted'], [$leg['kind'], $leg['status']], 'a refund is a provider leg: in flight until the provider answers');
        self::assertSame($leg['escrow_leg_id'], $refund($this->worker)['escrow_leg_id'], 'retried: the same leg');

        [$gig2, $escrow2] = $this->open();
        $this->fund($escrow2);
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->stranger, fn ($tx, $who) => $this->gigs->openDispute($tx, $who, $escrow2, $gig2, 'not mine'))));
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->worker, fn ($tx, $who) => $this->gigs->openDispute($tx, $who, $escrow2, $gig, 'wrong gig'))));
        self::assertSame('open', $this->as($this->worker, fn ($tx, $who) => $this->gigs->openDispute($tx, $who, $escrow2, $gig2, 'client went silent'))['status']);
        self::assertSame('DISPUTED', $this->as($this->client, fn ($tx) => $this->gigs->escrow($tx, $escrow2))['state']);
    }

    public function testCancellingAnUnfundedGigEscrowAndTheOnePurposeRule(): void
    {
        [$gig, $escrow] = $this->open();
        [$otherGig] = $this->open();
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->cancelUnfunded($tx, $who, $escrow, $otherGig))));
        self::assertSame('CANCELLED', $this->as($this->client, fn ($tx, $who) => $this->gigs->cancelUnfunded($tx, $who, $escrow, $gig))['state']);

        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->gigs->open($tx, $who, $gig,
            $this->client->principal->personaId, $this->client->principal->personaId, Money::of(100, 'ZAR')))), 'the worker is never the client');
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->as($this->client, fn ($tx, $who) => $this->escrows->create($tx, $who,
            $this->client->principal->personaId, $this->worker->principal->personaId, Money::of(100, 'ZAR'), Id::generate(IdType::Order), Id::generate(IdType::Gig)))));
        $refused = static function (string $sql): string {
            try {
                self::$admin->exec($sql);
            } catch (\PDOException $e) {
                return $e->getMessage();
            }
            self::fail("the database accepted: {$sql}");
        };
        self::assertStringContainsString('keeps the gig it pays for', $refused("UPDATE ecommerce_escrows SET gig_id = '{$otherGig->value}' WHERE escrow_id = '{$escrow->value}'"));
        self::assertStringContainsString('keeps the gig it pays for', $refused("UPDATE ecommerce_escrows SET gig_id = NULL WHERE escrow_id = '{$escrow->value}'"));
        self::assertStringContainsString('ecommerce_escrows_one_purpose', $refused("INSERT INTO ecommerce_escrows (silo_id, escrow_id, order_id, gig_id, payer_persona_id,
                payee_persona_id, currency, expected_minor, funding_account_id, held_account_id, in_flight_account_id)
            SELECT silo_id, 'esc_01J00000000000000000000009', 'ord_01J00000000000000000000001', gig_id, payer_persona_id, payee_persona_id, currency,
                expected_minor, funding_account_id, held_account_id, in_flight_account_id FROM ecommerce_escrows WHERE escrow_id = '{$escrow->value}'"));
    }
}
