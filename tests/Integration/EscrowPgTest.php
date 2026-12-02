<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use Opis\JsonSchema\Validator;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Spec 6.5, 6.7: stored escrows, held to the Ledger, the contract and the evidence rules. */
final class EscrowPgTest extends PgTestCase implements FreezeCheck
{
    private Ledger $ledger;
    private Wallets $wallets;
    private Escrows $escrows;
    private RecordingAuthorization $policy;
    private SiloContext $ctx;
    private Id $payer;
    private Id $payee;
    /** @var array<string, string> "scope:target" => freeze id */
    public array $frozen = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen["{$scope->value}:{$targetRef}"] ?? null;
    }

    protected function setUp(): void
    {
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->policy = new RecordingAuthorization();
        $this->escrows = new Escrows($this->ledger, $this->wallets, $this->policy, $this, self::$clock);
        $this->ctx = Fixture::context('SILO-E' . strtoupper(bin2hex(random_bytes(3))));
        $this->payer = Id::generate(IdType::Persona);
        $this->payee = Id::generate(IdType::Persona);
    }

    private function tx(callable $fn): mixed
    {
        return self::in($this->ctx, $fn);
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

    private function evidence(string $operation, int $minor, array $extra = []): array
    {
        $base = ['operation' => $operation, 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->ctx->siloId->value,
            'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T09:00:00Z', 'source' => 'provider_api',
            'submitted_by' => 'provider-adapter:test', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', random_bytes(8))];

        return array_replace($base, match ($operation) {
            'fund' => ['payment_intent_id' => '', 'provider_account_id' => Id::generate(IdType::ProviderAccount)->value, 'provider_reference' => 'tx-1',
                'confirmed_into_approved_custody' => true, 'intent_matches' => true, 'account_matches' => true, 'amount_currency_match' => true,
                'unresolved_provider_outcome' => false],
            'release' => ['escrow_id' => '', 'funding_verified' => true, 'sufficient_held_amount' => true, 'delivery_or_dispute_condition' => 'delivery_confirmed',
                'condition_ref' => 'delivery-1', 'active_freeze' => false, 'unresolved_provider_outcome' => false],
            'refund' => ['payment_intent_id' => '', 'source_funds' => 'escrow_held', 'original_collection_verified' => true, 'sufficient_refundable_amount' => true,
                'destination_is_original_payer' => true, 'alternative_destination_approval' => null, 'blocked_by_reversal' => false, 'active_freeze' => false,
                'unresolved_provider_outcome' => false],
        }, $extra);
    }

    /** @return array{0: string, 1: string} escrow id, payment intent id: a held escrow of $minor */
    private function heldEscrow(int $minor = 10000, ?Id $order = null): array
    {
        $pin = Id::generate(IdType::PaymentIntent)->value;
        $id = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, $this->payer, $this->payee, Money::of($minor, 'ZAR'), $order))['escrow_id'];
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->initiateFunding($tx, $this->ctx, Id::of(IdType::Escrow, $id), Id::of(IdType::PaymentIntent, $pin)));
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->verifyFunding($tx, $this->ctx, $this->evidence('fund', $minor, ['payment_intent_id' => $pin])));

        return [$id, $pin];
    }

    private function get(string $id): array
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $id)));
    }

    private function leg(string $kind, string $escrowId, int $minor, ?array $evidence = null, ?string $key = null, ?int $version = null): array
    {
        $evidence ??= $kind === 'release' ? $this->evidence('release', $minor, ['escrow_id' => $escrowId])
            : $this->evidence('refund', $minor, ['payment_intent_id' => $this->pinOf($escrowId)]);
        $command = ['amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'evidence_id' => $evidence['evidence_id'], 'reason' => 'test',
            'expected_version' => $version ?? $this->get($escrowId)['version']];

        return $this->tx(fn (WorkTransaction $tx) => $this->escrows->{$kind}($tx, $this->ctx, Id::of(IdType::Escrow, $escrowId), $command, $evidence,
            IdempotencyKey::of($key ?? bin2hex(random_bytes(10)))));
    }

    private function pinOf(string $escrowId): string
    {
        return (string) self::$admin->query("SELECT payment_intent_id FROM ecommerce_escrows WHERE escrow_id = '{$escrowId}'")->fetchColumn();
    }

    private function outcome(string $legId, string $outcome): array
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->escrows->legOutcome($tx, $this->ctx, Id::of(IdType::EscrowLeg, $legId), $outcome, 'prov-' . $outcome));
    }

    private function amounts(string $id): array
    {
        return array_intersect_key($this->get($id)['amounts'], array_flip(['funded', 'held', 'released', 'refunded', 'pending_release', 'pending_refund']));
    }

    private function walletAvailable(Id $persona): string
    {
        return $this->tx(function (WorkTransaction $tx) use ($persona) {
            $w = $this->wallets->open($tx, $this->ctx, $persona, Currency::of('ZAR'));

            return $this->wallets->projection($tx, $this->ctx, Id::of(IdType::Wallet, $w['wallet_id']))['balances']['available'];
        });
    }

    private function custody(): string
    {
        return $this->tx(function (WorkTransaction $tx) {
            $a = $this->ledger->accountByCode($tx, 'custody:zar')['account_id'];

            return $this->ledger->balances($tx, [$a])[$a]['net'];
        });
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        $r = $v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}");
        self::assertTrue($r->isValid(), $schema . ': ' . json_encode($doc));
    }

    public function testFundHoldAndReleaseToThePayeesWallet(): void
    {
        [$id] = $this->heldEscrow();
        $held = $this->get($id);
        self::valid($held, 'schemas/escrow/escrow.schema.json');
        self::assertSame(['HELD', ['funded' => '10000', 'held' => '10000', 'released' => '0', 'refunded' => '0', 'pending_release' => '0', 'pending_refund' => '0']],
            [$held['state'], $this->amounts($id)]);

        $leg = $this->leg('release', $id, 10000);
        self::valid($leg, 'schemas/escrow/leg.schema.json');
        self::assertSame(['succeeded', 'internal', $this->payee->value], [$leg['status'], $leg['channel'], $leg['beneficiary_ref']]);
        self::assertSame(['RELEASED', '10000'], [$this->get($id)['state'], $this->amounts($id)['released']]);
        self::assertSame(['10000', '10000'], [$this->walletAvailable($this->payee), $this->custody()], 'paid to the wallet; the money is still in custody');

        $events = self::$admin->query("SELECT event->>'event_type' AS t, event->'data' AS d FROM silokit_outbox_messages WHERE event->'aggregate'->>'id' = '{$id}' ORDER BY created_at")->fetchAll();
        self::assertSame(['EscrowFunded', 'EscrowReleased'], array_column($events, 't'));
        foreach ($events as $e) {
            self::valid(json_decode($e['d'], true), "events/{$e['t']}.v1.schema.json");
        }
        foreach (['fund', 'release', 'refund'] as $op) {
            self::valid($this->evidence($op, 5, $op === 'release' ? ['escrow_id' => 'esc_' . str_repeat('A', 26)] : ['payment_intent_id' => 'pin_' . str_repeat('A', 26)]),
                'schemas/payment/evidence-' . ($op === 'fund' ? 'funding' : $op) . '.schema.json');
        }
        self::assertStringContainsString('RELEASE escrow (sensitive)', implode("\n", $this->policy->requests));
    }

    public function testAPartialReleaseThenAProviderRefundSettlesSplit(): void
    {
        [$id] = $this->heldEscrow();
        $this->leg('release', $id, 4000);
        self::assertSame(['HELD', '6000'], [$this->get($id)['state'], $this->amounts($id)['held']]);
        $refund = $this->leg('refund', $id, 6000);
        self::assertSame(['submitted', 'provider', 'REFUND_PENDING', '6000'], [$refund['status'], $refund['channel'], $this->get($id)['state'], $this->amounts($id)['pending_refund']]);

        self::assertSame('unknown', $this->outcome($refund['escrow_leg_id'], 'unknown')['status']);
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->leg('refund', $id, 1)), 'nothing moves while an outcome is unknown');
        self::assertSame('succeeded', $this->outcome($refund['escrow_leg_id'], 'succeeded')['status']); // reconciled
        self::assertSame('SETTLED_SPLIT', $this->get($id)['state']);
        self::assertSame(['funded' => '10000', 'held' => '0', 'released' => '4000', 'refunded' => '6000', 'pending_release' => '0', 'pending_refund' => '0'], $this->amounts($id));
        self::assertSame('4000', $this->custody(), 'the refund left custody');
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->outcome($refund['escrow_leg_id'], 'succeeded')), 'a duplicate callback changes nothing');
    }

    public function testAFailedRefundReturnsTheMoneyToHeld(): void
    {
        [$id] = $this->heldEscrow(5000);
        $refund = $this->leg('refund', $id, 5000);
        $this->outcome($refund['escrow_leg_id'], 'failed');
        self::assertSame(['HELD', '5000', '0'], [$this->get($id)['state'], $this->amounts($id)['held'], $this->amounts($id)['pending_refund']]);
        self::assertSame('5000', $this->custody());
    }

    public function testEvidenceMustBeRealMatchingAndUsedOnce(): void
    {
        $pin = Id::generate(IdType::PaymentIntent)->value;
        $id = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, $this->payer, $this->payee, Money::of(10000, 'ZAR')))['escrow_id'];
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->initiateFunding($tx, $this->ctx, Id::of(IdType::Escrow, $id), Id::of(IdType::PaymentIntent, $pin)));
        $fund = fn (array $extra) => fn () => $this->tx(fn (WorkTransaction $tx) => $this->escrows->verifyFunding($tx, $this->ctx, $this->evidence('fund', 10000, $extra + ['payment_intent_id' => $pin])));
        foreach ([
            'EVIDENCE_INSUFFICIENT' => [['amount' => ['amount' => '9999', 'currency' => 'ZAR']], ['source' => 'webhook_signature'],
                ['source' => 'manual_with_independent_approval'], ['source' => 'manual_with_independent_approval', 'independent_approver' => 'provider-adapter:test'],
                ['intent_matches' => false], ['silo_id' => 'SILO-ELSEWHERE'], ['payment_intent_id' => Id::generate(IdType::PaymentIntent)->value]],
            'PROVIDER_OUTCOME_UNKNOWN' => [['unresolved_provider_outcome' => true]],
            'VALIDATION_FAILED' => [['intent_matches' => 'yes'] + ['extra' => 1]],
        ] as $code => $cases) {
            foreach ($cases as $extra) {
                self::assertSame($code, self::code($fund($extra)), json_encode($extra));
            }
        }
        self::assertSame('FUNDING_PENDING', $this->get($id)['state'], 'nothing was funded');

        $good = $this->evidence('fund', 10000, ['payment_intent_id' => $pin]);
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->verifyFunding($tx, $this->ctx, $good));
        $release = $this->evidence('release', 3000, ['escrow_id' => $id]);
        $this->leg('release', $id, 3000, $release);
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->leg('release', $id, 3000, $release)), 'evidence is used once');
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->leg('release', $id, 1000, $this->evidence('release', 1000, ['escrow_id' => 'esc_' . str_repeat('B', 26)]))));
        self::assertSame('EVIDENCE_INSUFFICIENT', self::code(fn () => $this->leg('refund', $id, 1000, $this->evidence('refund', 1000, ['payment_intent_id' => $pin, 'destination_is_original_payer' => false, 'alternative_destination_approval' => 'appr-1']))),
            'escrow refunds go to the original payer');
        self::assertSame('FROZEN', self::code(fn () => $this->leg('release', $id, 1000, $this->evidence('release', 1000, ['escrow_id' => $id, 'active_freeze' => true]))));
    }

    public function testPolicyVersionsIdempotencyAndFreezesGuardEveryLeg(): void
    {
        $order = Id::generate(IdType::Order);
        [$id] = $this->heldEscrow(10000, $order);
        $this->policy->allow = ['CREATE escrow'];
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->leg('release', $id, 1000)));
        $this->policy->allow = ['CREATE escrow', 'RELEASE escrow', 'REFUND escrow'];
        self::assertSame('CONCURRENCY_CONFLICT', self::code(fn () => $this->leg('release', $id, 1000, null, null, 1)), 'stale expected_version');

        $evidence = $this->evidence('release', 2000, ['escrow_id' => $id]);
        $first = $this->leg('release', $id, 2000, $evidence, 'key-release-000001');
        self::assertSame($first, $this->leg('release', $id, 2000, $evidence, 'key-release-000001'), 'a retried request is the same leg');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $this->leg('release', $id, 2500, null, 'key-release-000001')));
        self::assertSame('2000', $this->amounts($id)['released'], 'paid once');

        $this->frozen['order:' . $order->value] = 'frz_1';
        self::assertSame('FROZEN', self::code(fn () => $this->leg('release', $id, 1000)));
        $this->frozen = ['account:' . $this->payer->value => 'frz_2'];
        self::assertSame('FROZEN', self::code(fn () => $this->leg('refund', $id, 1000)), "the payer's account is frozen");
        self::assertNull(self::code(fn () => $this->leg('release', $id, 1000)), 'the payee is not');
    }

    public function testMoneyAfterCancellationIsUnallocatedAndTheEscrowStaysClosed(): void
    {
        $pin = Id::generate(IdType::PaymentIntent)->value;
        $id = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, $this->payer, $this->payee, Money::of(700, 'ZAR')))['escrow_id'];
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->initiateFunding($tx, $this->ctx, Id::of(IdType::Escrow, $id), Id::of(IdType::PaymentIntent, $pin)));
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->tx(fn (WorkTransaction $tx) => $this->escrows->cancel($tx, $this->ctx, Id::of(IdType::Escrow, $id), true))));
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->cancel($tx, $this->ctx, Id::of(IdType::Escrow, $id)));
        $r = $this->tx(fn (WorkTransaction $tx) => $this->escrows->verifyFunding($tx, $this->ctx, $this->evidence('fund', 700, ['payment_intent_id' => $pin])));
        self::assertSame([true, 'CANCELLED', '0'], [$r['unallocated'], $r['escrow']['state'], $r['escrow']['amounts']['funded']]);
        $net = $this->tx(function (WorkTransaction $tx) {
            $a = $this->ledger->accountByCode($tx, 'unallocated:zar')['account_id'];

            return $this->ledger->balances($tx, [$a])[$a]['net'];
        });
        self::assertSame('-700', $net, 'owed back, through a separately authorized refund');
    }

    /** Nothing can make an escrow and its Ledger disagree, or skip the contract. */
    public function testTheDatabaseHoldsEscrowsToTheLedgerAndTheContract(): void
    {
        [$id] = $this->heldEscrow(3000);
        $e = self::$admin->query("SELECT * FROM ecommerce_escrows WHERE escrow_id = '{$id}'")->fetch();
        $attempts = [
            'held changed without the Ledger' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_escrows SET held = 2000, released = 1000, version = version + 1 WHERE escrow_id = '{$id}'"),
            'money moved out of held without the escrow' => fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->ctx, JournalCommand::fromContract([
                'transaction_ref' => ['type' => 'rogue', 'id' => $id], 'description' => 'x',
                'lines' => [['account_id' => $e['held_account_id'], 'direction' => 'debit', 'amount' => ['amount' => '3000', 'currency' => 'ZAR']],
                    ['account_id' => $e['in_flight_account_id'], 'direction' => 'credit', 'amount' => ['amount' => '3000', 'currency' => 'ZAR']]],
                'reverses_journal_id' => null, 'fx' => null])),
            'state jump' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_escrows SET state = 'RELEASED', version = version + 1 WHERE escrow_id = '{$id}'"),
            'version not bumped' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_escrows SET state = 'HELD' WHERE escrow_id = '{$id}'"),
            'fee before F2' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_escrows SET fee_allocated = 1, version = version + 1 WHERE escrow_id = '{$id}'"),
            'payee swapped' => fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_escrows SET payee_persona_id = '" . Id::generate(IdType::Persona)->value . "', version = version + 1 WHERE escrow_id = '{$id}'"),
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
        $leg = $this->leg('refund', $id, 1000);
        foreach (["UPDATE ecommerce_escrow_legs SET gross_minor = 1 WHERE escrow_leg_id = '{$leg['escrow_leg_id']}'",
            "UPDATE ecommerce_escrow_legs SET status = 'succeeded' WHERE escrow_leg_id = '{$leg['escrow_leg_id']}'",
            "UPDATE ecommerce_escrow_legs SET status = 'approved' WHERE escrow_leg_id = '{$leg['escrow_leg_id']}'",
            "UPDATE ecommerce_evidence SET amount_minor = 1"] as $sql) {
            try {
                $this->tx(fn (WorkTransaction $tx) => $tx->connection()->exec($sql));
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Allowed: {$sql}");
        }
        self::assertSame(['funded' => '3000', 'held' => '3000', 'released' => '0', 'refunded' => '0', 'pending_release' => '0', 'pending_refund' => '1000'], $this->amounts($id));
    }

    private function dispute(string $escrowId, ?SiloContext $who = null): array
    {
        $who ??= $this->asPayer();

        return self::in($who, fn (WorkTransaction $tx) => $this->escrows->openDispute($tx, $who, Id::of(IdType::Escrow, $escrowId), 'item not as described'));
    }

    private function asPayer(): SiloContext
    {
        return new SiloContext($this->ctx->siloId, \SiloKit\Contracts\Context\Principal::persona(Id::generate(IdType::Person), $this->payer), $this->ctx->requestId,
            $this->ctx->correlationId, $this->ctx->security, ['buyer'], $this->ctx->connection, $this->ctx->membershipVerifiedAt);
    }

    private function resolve(string $disputeId, int $release, int $refund): array
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->escrows->resolveDispute($tx, $this->ctx, Id::of(IdType::Dispute, $disputeId),
            ['release_gross' => ['amount' => (string) $release, 'currency' => 'ZAR'], 'refund' => ['amount' => (string) $refund, 'currency' => 'ZAR'], 'reason' => 'split decided']));
    }

    public function testADisputeResolvedSplitReleasesAndRefundsThroughTheSamePath(): void
    {
        $this->policy->allow = ['CREATE escrow', 'DISPUTE escrow', 'APPROVE dispute', 'RELEASE escrow'];
        [$id] = $this->heldEscrow();
        $d = $this->dispute($id);
        self::valid($d, 'schemas/escrow/dispute.schema.json');
        self::assertSame(['in_escrow', 'open', 'DISPUTED', $this->payer->value], [$d['case_type'], $d['status'], $this->get($id)['state'], $d['raised_by_persona_id']]);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->leg('release', $id, 1000)), 'no ordinary legs while disputed');
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $this->resolve($d['dispute_id'], 6000, 5000)));

        $resolved = $this->resolve($d['dispute_id'], 6000, 4000);
        self::valid($resolved, 'schemas/escrow/dispute.schema.json');
        self::assertSame(['resolved', ['amount' => '6000', 'currency' => 'ZAR']], [$resolved['status'], $resolved['resolution']['release_gross']]);
        self::assertSame(['REFUND_PENDING', '6000', '4000'], [$this->get($id)['state'], $this->amounts($id)['released'], $this->amounts($id)['pending_refund']]);
        self::assertSame('6000', $this->walletAvailable($this->payee));
        $refundLeg = self::$admin->query("SELECT escrow_leg_id FROM ecommerce_escrow_legs WHERE escrow_id = '{$id}' AND kind = 'refund'")->fetchColumn();
        $this->outcome($refundLeg, 'succeeded');
        self::assertSame('SETTLED_SPLIT', $this->get($id)['state']);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->resolve($d['dispute_id'], 1, 0)), 'resolved once');
        $types = self::$admin->query("SELECT event->>'event_type' FROM silokit_outbox_messages WHERE event->'aggregate'->>'id' = '{$id}' ORDER BY created_at")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['EscrowFunded', 'DisputeOpened', 'EscrowReleased', 'EscrowRefunded'], $types);
    }

    public function testAWithdrawnDisputeReturnsToHeldAndOnlyOneIsOpenAtATime(): void
    {
        $this->policy->allow = ['CREATE escrow', 'DISPUTE escrow', 'WITHDRAW_DISPUTE dispute', 'RELEASE escrow'];
        [$id] = $this->heldEscrow();
        $d = $this->dispute($id);
        self::assertNotNull(self::code(fn () => $this->dispute($id)), 'one open dispute per escrow');
        try {
            $this->tx(fn (WorkTransaction $tx) => $tx->connection()->exec("INSERT INTO ecommerce_disputes (dispute_id, escrow_id, case_type, raised_by_persona_id, reason)
                VALUES ('" . Id::generate(IdType::Dispute)->value . "', '{$id}', 'in_escrow', '{$this->payee->value}', 'again')"));
            $allowed = true;
        } catch (\PDOException) {
            $allowed = false;
        }
        self::assertFalse($allowed, 'the database allows one open in-escrow dispute per escrow');
        $w = self::in($this->asPayer(), fn (WorkTransaction $tx) => $this->escrows->withdrawDispute($tx, $this->asPayer(), Id::of(IdType::Dispute, $d['dispute_id'])));
        self::valid($w, 'schemas/escrow/dispute.schema.json');
        self::assertSame(['withdrawn', 'HELD'], [$w['status'], $this->get($id)['state']]);
        self::assertStringContainsString('"is_raiser":true', implode("\n", $this->policy->requests));
        self::assertNull(self::code(fn () => $this->leg('release', $id, 10000)), 'business as usual after withdrawal');
    }

    public function testDisputesWaitForPendingProviderLegsAndAfterReleaseOpenALinkedCase(): void
    {
        $this->policy->allow = ['CREATE escrow', 'DISPUTE escrow', 'RELEASE escrow', 'REFUND escrow'];
        [$id] = $this->heldEscrow();
        $refund = $this->leg('refund', $id, 4000);
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->dispute($id)), 'a submitted leg is not cancelled behind the provider\'s back');
        $this->outcome($refund['escrow_leg_id'], 'failed');
        $this->leg('release', $id, 10000);
        $case = $this->dispute($id);
        self::assertSame(['post_release', 'open', 'RELEASED'], [$case['case_type'], $case['status'], $this->get($id)['state']], 'history is not rewritten');
        $this->policy->allow = ['CREATE escrow'];
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->dispute($id)));
        self::assertSame('POLICY_DENIED', self::code(fn () => self::in($this->ctx, fn (WorkTransaction $tx) => $this->escrows->openDispute($tx, $this->ctx, Id::of(IdType::Escrow, $id), 'x'))));
    }
}
