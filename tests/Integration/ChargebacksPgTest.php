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
use SiloKit\Ecommerce\Escrow\Shortfalls;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * F3 (approved 3 Dec 2026) and proof test PT19, chargebacks preserve history: a notified chargeback
 * blocks held money, a confirmed one takes what's available and records the rest as shortfall the
 * seller owes, a finished escrow is never rewritten, and a failed leg's money pays shortfall first.
 */
final class ChargebacksPgTest extends PgTestCase implements FreezeCheck
{
    private Ledger $ledger;
    private Wallets $wallets;
    private Escrows $escrows;
    private Shortfalls $shortfalls;
    private string $silo;
    private SiloContext $buyer;
    private SiloContext $seller;
    private SiloContext $provider;
    /** @var array<string, string> */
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
        $this->silo = 'SILO-C' . strtoupper(bin2hex(random_bytes(3)));
        [$this->buyer, $this->seller, $this->provider] = [$this->person(), $this->person(), $this->person()];
        $policy = new RecordingAuthorization(['CREATE escrow', 'RELEASE escrow', 'REFUND escrow', 'RECORD_REVERSAL escrow', 'COLLECT reversal_receivable',
            'WRITE_OFF reversal_receivable']);
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->escrows = new Escrows($this->ledger, $this->wallets, $policy, $this, self::$clock);
        $this->shortfalls = new Shortfalls($this->ledger, $this->wallets, $policy);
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

    private static function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode->value;
        }

        return null;
    }

    /** @return array{0: Id, 1: string} a funded, held escrow and its payment intent id */
    private function held(int $minor): array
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

        return [$id, $pin->value];
    }

    private function leg(Id $escrow, string $kind, int $minor, ?string $pin = null): array
    {
        $version = $this->get($escrow)['version'];
        $evidenceId = Id::generate(IdType::Evidence)->value;
        $amount = ['amount' => (string) $minor, 'currency' => 'ZAR'];
        $common = ['operation' => $kind, 'evidence_id' => $evidenceId, 'silo_id' => $this->silo, 'amount' => $amount, 'collected_at' => '2026-12-03T10:00:00Z',
            'source' => 'internal_ledger', 'submitted_by' => 'order', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', $evidenceId)];
        $evidence = $kind === 'release'
            ? $common + ['escrow_id' => $escrow->value, 'funding_verified' => true, 'sufficient_held_amount' => true, 'delivery_or_dispute_condition' => 'delivery_confirmed',
                'condition_ref' => 'ord', 'active_freeze' => false, 'unresolved_provider_outcome' => false]
            : $common + ['payment_intent_id' => $pin, 'source_funds' => 'escrow_held', 'original_collection_verified' => true, 'sufficient_refundable_amount' => true,
                'destination_is_original_payer' => true, 'alternative_destination_approval' => null, 'blocked_by_reversal' => false, 'active_freeze' => false,
                'unresolved_provider_outcome' => false];
        $command = ['amount' => $amount, 'evidence_id' => $evidenceId, 'reason' => $kind, 'expected_version' => $version];

        return $this->as($this->buyer, fn ($tx, $who) => $kind === 'release'
            ? $this->escrows->release($tx, $who, $escrow, $command, $evidence, IdempotencyKey::of("leg-{$evidenceId}"))
            : $this->escrows->refund($tx, $who, $escrow, $command, $evidence, IdempotencyKey::of("leg-{$evidenceId}")));
    }

    private function get(Id $escrow): array
    {
        return $this->as($this->buyer, fn ($tx) => $this->escrows->escrow($tx, $escrow));
    }

    private function notify(Id $escrow, int $minor, string $ref): array
    {
        $case = $this->as($this->provider, fn ($tx, $who) => $this->escrows->notifyReversal($tx, $who, $escrow, 'chargeback', Money::of($minor, 'ZAR'), $ref, "evt-{$ref}"));
        self::valid($case, 'schemas/escrow/provider-reversal.schema.json');

        return $case;
    }

    private function confirm(array $case): array
    {
        $done = $this->as($this->provider, fn ($tx, $who) => $this->escrows->confirmReversal($tx, $who, Id::of(IdType::Case_, $case['case_id'])));
        self::valid($done, 'schemas/escrow/provider-reversal.schema.json');

        return $done;
    }

    private function owed(): string
    {
        return (string) $this->as($this->seller, fn ($tx, $who) => $this->shortfalls->owed($tx, $who, $this->seller->principal->personaId, Currency::of('ZAR'))->minor);
    }

    private function available(SiloContext $who): string
    {
        return $this->as($who, function ($tx, $me) {
            $w = $this->wallets->open($tx, $me, $me->principal->personaId, Currency::of('ZAR'));

            return $this->wallets->projection($tx, $me, Id::of(IdType::Wallet, $w['wallet_id']))['balances']['available'];
        });
    }

    private function custody(): string
    {
        return (string) self::$admin->query("SELECT COALESCE(sum(CASE l.direction WHEN 'debit' THEN l.amount_minor ELSE -l.amount_minor END), 0)
            FROM ecommerce_journal_lines l JOIN ecommerce_accounts a ON a.account_id = l.account_id WHERE a.silo_id = '{$this->silo}' AND a.purpose = 'custody'")->fetchColumn();
    }

    public function testANotifiedChargebackBlocksReleasesAndAConfirmedOneReversesTheEscrow(): void
    {
        [$escrow] = $this->held(10_000);
        $case = $this->notify($escrow, 10_000, 'cb-1');
        self::assertSame('10000', $this->get($escrow)['amounts']['blocked']);
        self::assertSame($case['case_id'], $this->notify($escrow, 10_000, 'cb-1')['case_id'], 'the provider telling us twice is one case');
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $this->leg($escrow, 'release', 1)), 'blocked money cannot be released');

        $done = $this->confirm($case);
        self::assertSame(['confirmed', '10000', '0'], [$done['status'], $done['applied_to_held']['amount'], $done['shortfall']['amount']]);
        self::assertSame($done, $this->confirm($case), 'confirming twice is the same result');
        $after = $this->get($escrow);
        self::valid($after, 'schemas/escrow/escrow.schema.json');
        self::assertSame(['REVERSED', '0', '10000', '0', '0'], [$after['state'], $after['amounts']['held'], $after['amounts']['reversed'], $after['amounts']['blocked'], $after['amounts']['shortfall']]);
        self::assertSame('0', $this->custody(), 'the money went back to the cardholder');
        foreach (self::$admin->query("SELECT event->'data' FROM silokit_outbox_messages WHERE silo_id = '{$this->silo}' AND event->>'event_type' = 'ProviderReversalRecorded'")
            ->fetchAll(\PDO::FETCH_COLUMN) as $data) {
            self::valid(json_decode((string) $data, true), 'events/ProviderReversalRecorded.v1.schema.json');
        }
    }

    public function testARejectedChargebackReleasesItsBlock(): void
    {
        [$escrow] = $this->held(10_000);
        $case = $this->notify($escrow, 4000, 'cb-2');
        self::assertSame('rejected', $this->as($this->provider, fn ($tx, $who) => $this->escrows->rejectReversal($tx, $who, Id::of(IdType::Case_, $case['case_id'])))['status']);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->confirm($case)));
        self::assertSame('succeeded', $this->leg($escrow, 'release', 10_000)['status']);
        self::assertSame('10000', $this->available($this->seller));
    }

    public function testAChargebackAfterReleaseKeepsHistoryAndTheSellerOwesIt(): void
    {
        [$escrow] = $this->held(10_000);
        $this->leg($escrow, 'release', 10_000);
        $before = $this->get($escrow);
        $journals = (int) self::$admin->query("SELECT count(*) FROM ecommerce_journals WHERE silo_id = '{$this->silo}'")->fetchColumn();

        $done = $this->confirm($this->notify($escrow, 10_000, 'cb-3'));
        self::assertSame(['0', '10000'], [$done['applied_to_held']['amount'], $done['shortfall']['amount']]);
        $after = $this->get($escrow);
        self::assertSame([$before['state'], $before['amounts'], $before['version']], [$after['state'], $after['amounts'], $after['version']], 'a finished escrow is never rewritten');
        self::assertSame($journals + 1, (int) self::$admin->query("SELECT count(*) FROM ecommerce_journals WHERE silo_id = '{$this->silo}'")->fetchColumn(),
            'history only grows: one shortfall journal');
        self::assertSame('10000', $this->owed());

        $collected = $this->as($this->provider, fn ($tx, $who) => $this->shortfalls->collect($tx, $who, $this->seller->principal->personaId, Currency::of('ZAR')));
        self::assertSame(10_000, $collected->minor);
        self::assertSame(['0', '0'], [$this->available($this->seller), $this->owed()]);
    }

    public function testShortfallIsNeverTakenFromAFrozenWalletAndCanBeWrittenOffWithAReason(): void
    {
        [$escrow] = $this->held(10_000);
        $this->leg($escrow, 'release', 8000);
        $done = $this->confirm($this->notify($escrow, 10_000, 'cb-4'));
        self::assertSame(['2000', '8000'], [$done['applied_to_held']['amount'], $done['shortfall']['amount']]);
        self::assertSame('RELEASED', $this->get($escrow)['state']);

        $wallet = $this->as($this->seller, fn ($tx, $who) => $this->wallets->open($tx, $who, $this->seller->principal->personaId, Currency::of('ZAR')))['wallet_id'];
        $this->frozen["wallet:{$wallet}"] = 'frz_01J00000000000000000000001';
        self::assertSame(0, $this->as($this->provider, fn ($tx, $who) => $this->shortfalls->collect($tx, $who, $this->seller->principal->personaId, Currency::of('ZAR')))->minor);
        self::assertSame('8000', $this->owed());
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $this->as($this->provider, fn ($tx, $who) => $this->shortfalls->writeOff($tx, $who,
            $this->seller->principal->personaId, Money::of(8001, 'ZAR'), 'uncollectable'))));
        $this->as($this->provider, fn ($tx, $who) => $this->shortfalls->writeOff($tx, $who, $this->seller->principal->personaId, Money::of(3000, 'ZAR'), 'seller unreachable'));
        self::assertSame('5000', $this->owed());
        self::assertSame('3000', (string) self::$admin->query("SELECT COALESCE(sum(CASE l.direction WHEN 'debit' THEN l.amount_minor ELSE -l.amount_minor END), 0)
            FROM ecommerce_journal_lines l JOIN ecommerce_accounts a ON a.account_id = l.account_id WHERE a.silo_id = '{$this->silo}' AND a.purpose = 'loss'")->fetchColumn());
    }

    public function testAFailedInFlightRefundPaysTheShortfallFirst(): void
    {
        [$escrow, $pin] = $this->held(10_000);
        $refund = $this->leg($escrow, 'refund', 8000, $pin);
        self::assertSame('submitted', $refund['status']);
        $done = $this->confirm($this->notify($escrow, 10_000, 'cb-5'));
        self::assertSame(['2000', '8000'], [$done['applied_to_held']['amount'], $done['shortfall']['amount']]);
        self::assertSame('8000', $this->owed());

        $this->as($this->provider, fn ($tx, $who) => $this->escrows->legOutcome($tx, $who, Id::of(IdType::EscrowLeg, $refund['escrow_leg_id']), 'failed'));
        $after = $this->get($escrow);
        self::assertSame(['REVERSED', '0', '10000', '0'], [$after['state'], $after['amounts']['held'], $after['amounts']['reversed'], $after['amounts']['shortfall']]);
        self::assertSame('0', $this->owed(), 'the returned funds paid the shortfall');
    }

    public function testTheDatabaseKeepsReversalCasesAndBlocksHonest(): void
    {
        [$escrow] = $this->held(10_000);
        $case = $this->notify($escrow, 6000, 'cb-6');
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
        self::assertStringContainsString('open reversal cases block', $refused("SET LOCAL session_replication_role = replica;
            UPDATE ecommerce_provider_reversals SET blocked_minor = 0 WHERE case_id = '{$case['case_id']}'; SELECT ecommerce_escrow_blocks_check('{$escrow->value}')"));
        self::assertStringContainsString('notified to confirmed or rejected, once', $refused("UPDATE ecommerce_provider_reversals SET amount_minor = 1 WHERE case_id = '{$case['case_id']}'"));
        self::assertStringContainsString('never deleted', $refused("DELETE FROM ecommerce_provider_reversals WHERE case_id = '{$case['case_id']}'"));
        self::assertStringContainsString('not an approved contract transition', $refused("UPDATE ecommerce_escrows SET state = 'REVERSED', version = version + 1 WHERE escrow_id = '{$escrow->value}'"),
            'a reversal-only transition needs a reversal');
    }
}
