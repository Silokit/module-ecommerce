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
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Security\SecuritySignals;
use SiloKit\Contracts\Security\SignalDecision;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Payment\WebhookSecrets;
use SiloKit\Ecommerce\Payment\Webhooks;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Spec 3.4.1, 6.1, 6.7: webhooks are verified and recorded; only the provider's API confirms collection. */
final class PaymentPgTest extends PgTestCase implements FreezeCheck, WebhookSecrets, SecuritySignals
{
    /** Generated per test run: no secret is written in the source. */
    private string $webhookSecret;

    private TestProvider $provider;
    private Escrows $escrows;
    private PaymentIntents $intents;
    private Webhooks $webhooks;
    private SiloContext $ctx;
    private Id $account;
    private array $route;
    /** @var list<string> */
    public array $signalled = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    public function secret(string $secretRef): string
    {
        return $secretRef === 'vault://payments/test-webhook' ? $this->webhookSecret : throw new \RuntimeException('no such secret');
    }

    public function observe(string $type, ?SiloId $siloId, array $attributes, ?Money $amount = null): SignalDecision
    {
        $this->signalled[] = $type;

        return SignalDecision::Allow;
    }

    protected function setUp(): void
    {
        $this->webhookSecret = bin2hex(random_bytes(24));
        $ledger = new Ledger(self::$clock);
        $policy = new RecordingAuthorization(['CREATE escrow', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent']);
        $this->escrows = new Escrows($ledger, new Wallets($ledger, $this, self::$clock), $policy, $this, self::$clock);
        $this->provider = new TestProvider();
        $this->intents = new PaymentIntents([TestProvider::NAME => $this->provider], $this->escrows, $policy, self::$clock);
        $this->webhooks = new Webhooks($this->intents, $this, self::$clock, $this);
        $this->ctx = Fixture::context('SILO-P' . strtoupper(bin2hex(random_bytes(3))));
        $this->account = Id::generate(IdType::ProviderAccount);
        $this->route = ['endpoint_ref' => Id::generate(IdType::WebhookEndpoint)->value, 'silo_id' => $this->ctx->siloId->value, 'provider' => TestProvider::NAME,
            'provider_account_id' => $this->account->value, 'integration_config_ref' => 'cfg-test', 'secret_ref' => 'vault://payments/test-webhook', 'status' => 'active'];
    }

    private function tx(callable $fn, ?SiloContext $ctx = null): mixed
    {
        return self::in($ctx ?? $this->ctx, $fn);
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
        self::assertTrue($v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}")->isValid(), $schema . ': ' . json_encode($doc));
    }

    /** @return array{0: string, 1: string, 2: string} escrow id, intent id, provider reference: submitted and pending */
    private function pendingIntent(int $minor = 10000, ?SiloContext $ctx = null): array
    {
        $ctx ??= $this->ctx;
        $escrow = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $ctx, Id::generate(IdType::Persona), Id::generate(IdType::Persona), Money::of($minor, 'ZAR')), $ctx);
        $intent = $this->tx(fn (WorkTransaction $tx) => $this->intents->create($tx, $ctx, Id::of(IdType::Escrow, $escrow['escrow_id']), TestProvider::NAME, $this->account), $ctx);
        $ref = $this->provider->startCollection($intent); // outside any transaction
        $this->tx(fn (WorkTransaction $tx) => $this->intents->submitted($tx, $ctx, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']), $ref), $ctx);

        return [$escrow['escrow_id'], $intent['payment_intent_id'], $ref];
    }

    private function collect(string $ref, int $minor = 10000): void
    {
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::of($minor, 'ZAR'), '2026-12-02T10:00:00Z', true);
    }

    private function webhook(string $intentId, string $ref, array $override = [], ?string $secret = null, ?int $at = null, ?array $route = null): array
    {
        $event = array_replace(['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => 'collection_confirmed', 'account' => $this->account->value, 'reference' => $ref,
            'merchant_reference' => $intentId, 'amount' => ['amount' => '10000', 'currency' => 'ZAR']], $override);
        [$body, $headers] = TestProvider::signed($event, $secret ?? $this->webhookSecret, $at ?? self::$clock->now->getTimestamp());

        return $this->tx(fn (WorkTransaction $tx) => $this->webhooks->process($tx, $this->ctx, $route ?? $this->route, $body, $headers));
    }

    private function verify(string $intentId): array
    {
        return $this->intents->verify(self::work(), $this->ctx, Id::of(IdType::PaymentIntent, $intentId));
    }

    private function state(string $escrowId): string
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $escrowId)))['state'];
    }

    public function testASignedWebhookAsksTheProviderApiWhichFundsTheEscrow(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent();
        self::valid($this->provider->declaration(), 'schemas/payment/provider-adapter-declaration.schema.json');
        self::assertSame('FUNDING_PENDING', $this->state($escrow));
        $this->collect($ref);

        $result = $this->webhook($intent, $ref);
        self::valid($result, 'schemas/payment/webhook-processing-result.schema.json');
        self::assertSame(['recorded_no_effect', null], [$result['outcome'], $result['financial_effect_ref']]);
        self::assertSame(['passed'], array_values(array_unique($result['checks'])));
        self::assertSame('FUNDING_PENDING', $this->state($escrow), 'a webhook alone moves no money (spec 6.7)');

        $verified = $this->verify($intent);
        self::valid($verified, 'schemas/payment/intent.schema.json');
        self::assertSame(['verified', 'collected', 'HELD'], [$verified['status'], $verified['settlement_status'], $this->state($escrow)]);
        $evidence = json_decode((string) self::$admin->query("SELECT record FROM ecommerce_evidence WHERE record->>'payment_intent_id' = '{$intent}'")->fetchColumn(), true);
        self::assertSame(['provider_api', $ref], [$evidence['source'], $evidence['provider_reference']]);
        self::valid($evidence, 'schemas/payment/evidence-funding.schema.json');
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM silokit_audit_records WHERE audit_id = '{$evidence['audit_id']}'")->fetchColumn(), 'evidence points at a real audit record');
        self::assertSame($verified, $this->verify($intent), 'verifying again changes nothing');
    }

    public function testAnythingInvalidIsQuarantinedAndMovesNothing(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent();
        [$otherEscrow, $otherIntent] = $this->pendingIntent(10000, Fixture::context('SILO-ELSEWHERE'));
        $now = self::$clock->now->getTimestamp();
        $cases = [
            'signature_invalid' => fn () => $this->webhook($intent, $ref, [], bin2hex(random_bytes(24))),
            'replayed' => fn () => $this->webhook($intent, $ref, [], null, $now - 301),
            'no_matching_intent_in_this_silo' => fn () => $this->webhook($otherIntent, $ref),
            'provider_account_mismatch' => fn () => $this->webhook($intent, $ref, ['account' => Id::generate(IdType::ProviderAccount)->value]),
            'amount_or_currency_mismatch' => fn () => $this->webhook($intent, $ref, ['amount' => ['amount' => '10000', 'currency' => 'USD']]),
            'unrecognised_event' => fn () => $this->webhook($intent, $ref, ['type' => 'payment_succeeded_trust_me']),
            'route_not_active_for_this_silo' => fn () => $this->webhook($intent, $ref, [], null, null, ['status' => 'revoked'] + $this->route),
        ];
        foreach ($cases as $reason => $send) {
            $r = $send();
            self::assertSame(['quarantined', $reason], [$r['outcome'], $r['quarantine_reason']], $reason);
            self::assertContains('failed', $r['checks'], "{$reason}: the failed check is recorded");
            self::valid($r, 'schemas/payment/webhook-processing-result.schema.json');
        }
        self::assertSame(['webhook_rejected', 'webhook_rejected'], $this->signalled, 'bad signatures and replays are reported to Sniffer Dog');
        self::assertSame(['FUNDING_PENDING', 'pending'], [$this->state($escrow), $this->tx(fn (WorkTransaction $tx) => $this->intents->intent($tx, Id::of(IdType::PaymentIntent, $intent)))['status']]);
        self::assertSame(0, (int) self::$admin->query("SELECT count(*) FROM ecommerce_payment_intents WHERE payment_intent_id = '{$intent}' AND verification_requested_at IS NOT NULL")->fetchColumn());
        self::assertSame(7, (int) self::$admin->query("SELECT count(*) FROM ecommerce_webhook_events WHERE silo_id = '{$this->ctx->siloId->value}' AND status = 'quarantined'")->fetchColumn());
        unset($otherEscrow);
    }

    public function testDuplicatesAreIgnoredAndAppliedOnce(): void
    {
        [, $intent, $ref] = $this->pendingIntent();
        $first = $this->webhook($intent, $ref, ['id' => 'evt_same']);
        $again = $this->webhook($intent, $ref, ['id' => 'evt_same']);
        self::assertSame(['recorded_no_effect', 'duplicate_ignored'], [$first['outcome'], $again['outcome']]);
        $this->collect($ref);
        $this->verify($intent);
        $this->verify($intent);
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM ecommerce_journals WHERE transaction_type = 'escrow_funding' AND silo_id = '{$this->ctx->siloId->value}'")->fetchColumn());
    }

    public function testATimeoutIsUnknownNeverAFailureAndIsReconciled(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent();
        $this->provider->unreachable = true;
        self::assertSame('unknown', $this->verify($intent)['status']);
        self::assertSame('FUNDING_PENDING', $this->state($escrow));
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->tx(fn (WorkTransaction $tx) => $this->escrows->cancel($tx, $this->ctx, Id::of(IdType::Escrow, $escrow), true))));
        $this->provider->unreachable = false;
        $this->collect($ref);
        self::assertSame(['verified', 'HELD'], [$this->verify($intent)['status'], $this->state($escrow)]);
    }

    public function testAConfirmedFailureFailsTheFundingAttempt(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent();
        $this->provider->collections[$ref] = new ProviderStatus('failed', $this->account->value, $ref, null, null, false);
        self::assertSame(['failed', 'FUNDING_FAILED'], [$this->verify($intent)['status'], $this->state($escrow)]);
    }

    public function testTheProviderApiMustAgreeOnAmountAccountAndCustody(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent();
        foreach ([new ProviderStatus('collected', $this->account->value, $ref, Money::of(9999, 'ZAR'), '2026-12-02T10:00:00Z', true),
            new ProviderStatus('collected', $this->account->value, $ref, Money::of(10000, 'ZAR'), '2026-12-02T10:00:00Z', false),
            new ProviderStatus('collected', Id::generate(IdType::ProviderAccount)->value, $ref, Money::of(10000, 'ZAR'), '2026-12-02T10:00:00Z', true)] as $answer) {
            $this->provider->collections[$ref] = $answer;
            self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->verify($intent)));
        }
        self::assertSame('FUNDING_PENDING', $this->state($escrow));
    }

    public function testMoneyForACancelledEscrowIsUnallocatedOnceAndLiveModeIsBlocked(): void
    {
        [$escrow, $intent, $ref] = $this->pendingIntent(500);
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->cancel($tx, $this->ctx, Id::of(IdType::Escrow, $escrow)));
        $this->collect($ref, 500);
        $this->verify($intent);
        $this->verify($intent);
        self::assertSame('CANCELLED', $this->state($escrow));
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM ecommerce_journals WHERE transaction_type = 'late_funding' AND silo_id = '{$this->ctx->siloId->value}'")->fetchColumn());

        $liveProvider = new class () extends TestProviderLive {};
        $intents = new PaymentIntents(['live_psp' => $liveProvider], $this->escrows, new RecordingAuthorization(['CREATE escrow', 'CREATE payment_intent']), self::$clock);
        $e = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, Id::generate(IdType::Persona), Id::generate(IdType::Persona), Money::of(100, 'ZAR')));
        self::assertSame('REAL_MONEY_BLOCKED', self::code(fn () => $this->tx(fn (WorkTransaction $tx) => $intents->create($tx, $this->ctx, Id::of(IdType::Escrow, $e['escrow_id']), 'live_psp', $this->account))));
        try {
            $this->tx(fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_payment_intents SET mode = 'live' WHERE payment_intent_id = '{$intent}'"));
            $allowed = true;
        } catch (\PDOException) {
            $allowed = false;
        }
        self::assertFalse($allowed, 'the database has no live mode');
        $backstops = [
            'a live intent' => "INSERT INTO ecommerce_payment_intents (payment_intent_id, escrow_id, amount_minor, currency, provider, provider_account_id, mode)
                VALUES ('" . Id::generate(IdType::PaymentIntent)->value . "', '{$e['escrow_id']}', 100, 'ZAR', 'live_psp', '{$this->account->value}', 'live')",
            'a second record of a processed provider event' => "INSERT INTO ecommerce_webhook_events (endpoint_ref, provider, provider_account_id, provider_event_id,
                event_type, payload_digest, received_at, status, checks) SELECT endpoint_ref, provider, provider_account_id, provider_event_id, event_type,
                payload_digest, received_at, 'recorded_no_effect', checks FROM ecommerce_webhook_events WHERE status = 'recorded_no_effect' LIMIT 1",
        ];
        self::assertSame('recorded_no_effect', $this->webhook($intent, $ref, ['amount' => ['amount' => '500', 'currency' => 'ZAR']])['outcome']);
        foreach ($backstops as $what => $sql) {
            try {
                $this->tx(fn (WorkTransaction $tx) => $tx->connection()->exec($sql));
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "The database allowed {$what}");
        }
    }
}

/** A provider that declares live mode, to prove it is refused. */
abstract class TestProviderLive implements \SiloKit\Ecommerce\Payment\ProviderAdapter
{
    public function provider(): string
    {
        return 'live_psp';
    }

    public function declaration(): array
    {
        return ['mode' => 'live', 'currencies' => ['ZAR']] + (new TestProvider())->declaration();
    }

    public function verify(string $rawBody, array $headers, string $secret, \DateTimeImmutable $now): array
    {
        return ['signature' => 'failed', 'replay_protection' => 'not_run'];
    }

    public function parse(string $rawBody): \SiloKit\Ecommerce\Payment\ProviderEvent
    {
        throw new \InvalidArgumentException('no');
    }

    public function startCollection(array $intent): string
    {
        throw new \LogicException('never');
    }

    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus
    {
        throw new \LogicException('never');
    }
}
