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
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Escrow\FundingListener;

/**
 * Payment intents (spec 6.1, 6.7; contracts payment/intent and its machine). An intent collects the
 * escrow's expected amount (never an amount from the caller) through one provider account, in test
 * mode only. Collection is confirmed only by reading the provider's API (verify()): a webhook can ask
 * for that, never replace it. A confirmed collection funds the escrow with provider_api evidence; money
 * for a closed intent or escrow becomes unallocated funds. A timeout is unknown, never a failure.
 */
final class PaymentIntents
{
    /** @param array<string, ProviderAdapter> $adapters by provider name */
    public function __construct(
        private readonly array $adapters,
        private readonly Escrows $escrows,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly ?FundingListener $listener = null,
        private ?SplitCollections $split = null,
    ) {
    }

    /** Split intents (D56) share this table and its webhooks; their collection is applied by the split engine. */
    public function withSplitCollections(SplitCollections $split): void
    {
        $this->split = $split;
    }

    /** @return array<string, mixed> contracts payment/intent */
    public function create(WorkTransaction $tx, SiloContext $actor, Id $escrowId, string $provider, Id $providerAccountId, ?Timestamp $expiresAt = null): array
    {
        $adapter = $this->adapter($provider);
        if ($adapter->declaration()['mode'] !== 'test') {
            throw new SiloKitException(ErrorCode::RealMoneyBlocked, 'Live payments are technically blocked (spec 19).');
        }
        if ($providerAccountId->type !== IdType::ProviderAccount) {
            throw ContractViolation::validation('A provider account id is required.');
        }
        $escrow = $this->escrows->escrow($tx, $escrowId);
        if (!\in_array($escrow['expected']['currency'], $adapter->declaration()['currencies'], true)) {
            throw ContractViolation::validation("{$provider} does not collect {$escrow['expected']['currency']}.");
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'CREATE', 'payment_intent', null, ['escrow_id' => $escrow['escrow_id']]), sensitive: true);
        $id = Id::generate(IdType::PaymentIntent);
        $tx->connection()->prepare('INSERT INTO ecommerce_payment_intents (payment_intent_id, escrow_id, order_id, amount_minor, currency, provider,
                provider_account_id, mode, expires_at) VALUES (:id, :e, :o, :m, :c, :p, :a, \'test\', :x)')
            ->execute(['id' => $id->value, 'e' => $escrow['escrow_id'], 'o' => $escrow['order_id'], 'm' => $escrow['expected']['amount'],
                'c' => $escrow['expected']['currency'], 'p' => $provider, 'a' => $providerAccountId->value, 'x' => $expiresAt?->toString()]);
        $this->escrows->initiateFunding($tx, $actor, $escrowId, $id);
        $tx->audit()->record($actor, 'CREATE', 'payment_intent', $id->value, AuditResult::Success, null, null,
            ['escrow_id' => $escrow['escrow_id'], 'amount' => $escrow['expected'], 'provider' => $provider]);

        return $this->intent($tx, $id);
    }

    /**
     * contracts payment/create-intent-request: pay for an order. Only the order's buyer, only while it
     * awaits payment; the escrow and the amount come from the order, never from the caller.
     *
     * @param array{order_id: string, provider: string, provider_account_id: string} $request
     * @return array<string, mixed> contracts payment/intent
     */
    public function createForOrder(WorkTransaction $tx, SiloContext $buyer, array $request): array
    {
        $keys = array_keys($request);
        sort($keys);
        if ($keys !== ['order_id', 'provider', 'provider_account_id']) {
            throw ContractViolation::validation('A payment request is {order_id, provider, provider_account_id}.');
        }
        $orderId = Id::of(IdType::Order, (string) $request['order_id']);
        $q = $tx->connection()->prepare('SELECT status, buyer_persona_id, escrow_id FROM ecommerce_orders WHERE order_id = :o');
        $q->execute(['o' => $orderId->value]);
        $order = $q->fetch(\PDO::FETCH_ASSOC);
        if ($order === false) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown order.');
        }
        if ($order['buyer_persona_id'] !== $buyer->principal->personaId?->value) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Only the buyer pays for an order.');
        }
        if ($order['status'] !== 'awaiting_payment' || $order['escrow_id'] === null) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The order is {$order['status']}; check out first.");
        }

        return $this->create($tx, $buyer, Id::of(IdType::Escrow, (string) $order['escrow_id']), (string) $request['provider'],
            Id::of(IdType::ProviderAccount, (string) $request['provider_account_id']));
    }

    /** The provider accepted the collection (its reference recorded): created -> pending. @return array<string, mixed> */
    public function submitted(WorkTransaction $tx, SiloContext $actor, Id $intentId, string $providerReference): array
    {
        if (trim($providerReference) === '' || \strlen($providerReference) > 200) {
            throw ContractViolation::validation('A provider reference is required.');
        }
        $row = $this->row($tx, $intentId, true);
        $this->transition($tx, $actor, $row, 'pending', ['provider_reference' => $providerReference]);

        return $this->intent($tx, $intentId);
    }

    /**
     * Reads the provider's API outside any transaction, then applies what it says in one (spec 6.9).
     *
     * @return array<string, mixed> the intent afterwards
     */
    public function verify(SiloWork $work, SiloContext $actor, Id $intentId): array
    {
        $row = $work->run($actor, fn (WorkTransaction $tx): array => $this->row($tx, $intentId, false));
        if ($row['escrow_id'] === null) {
            return $this->splitEngine()->verify($actor, $intentId);
        }
        if ($row['provider_reference'] === null) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'The collection has not been submitted to the provider.');
        }
        $status = $this->adapter($row['provider'])->collectionStatus($row['provider_account_id'], $row['provider_reference']);

        return $work->run($actor, fn (WorkTransaction $tx): array => $this->apply($tx, $actor, $intentId, $status));
    }

    /** @return array<string, mixed> the intent afterwards */
    public function apply(WorkTransaction $tx, SiloContext $actor, Id $intentId, ProviderStatus $status): array
    {
        $row = $this->row($tx, $intentId, true);
        if ($row['escrow_id'] === null) {
            return $this->splitEngine()->apply($tx, $actor, $intentId, $status);
        }
        if ($status->providerAccountId !== $row['provider_account_id'] || $status->providerReference !== $row['provider_reference']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The provider answered for another account or collection.');
        }
        $open = \in_array($row['status'], ['pending', 'unknown'], true);
        switch ($status->status) {
            case 'collected':
                $amount = Money::of((int) $row['amount_minor'], $row['currency']);
                if ($status->amount === null || !$status->amount->equals($amount) || !$status->intoApprovedCustody || $status->collectedAt === null) {
                    throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The provider reports a different amount, currency or custody.');
                }
                $seen = $tx->connection()->prepare("SELECT 1 FROM ecommerce_evidence WHERE operation = 'fund' AND record->>'payment_intent_id' = :p AND record->>'provider_reference' = :r");
                $seen->execute(['p' => $row['payment_intent_id'], 'r' => $row['provider_reference']]);
                if ($seen->fetchColumn() !== false) {
                    return $this->intent($tx, $intentId); // this collection was already applied, once
                }
                $decision = $this->authorization->authorize(new PolicyRequest($actor, 'RECEIVE_WEBHOOK', 'payment_intent', $row['payment_intent_id'],
                    ['provider' => $row['provider']]), sensitive: true);
                $auditId = $tx->audit()->record($actor, 'VERIFY_COLLECTION', 'payment_intent', $row['payment_intent_id'], AuditResult::Success, null, null,
                    ['provider_reference' => $row['provider_reference'], 'amount' => $amount->toContract(), 'source' => 'provider_api']);
                if ($open) {
                    $this->transition($tx, $actor, $row, 'verified', ['settlement_status' => 'collected']);
                }
                // Funds the escrow; for a closed intent or escrow the money becomes unallocated (6.5.5).
                $funded = $this->escrows->verifyFunding($tx, $actor, $this->evidence($actor, $row, $status, $amount, $decision->decisionId->value, $auditId));
                if (!$funded['unallocated']) {
                    $this->listener?->funded($tx, $actor, $row['escrow_id']); // e.g. the order becomes paid, in this transaction
                }
                break;
            case 'failed':
                if ($open) {
                    $this->transition($tx, $actor, $row, 'failed');
                    $this->escrows->fundingFailed($tx, $actor, Id::of(IdType::Escrow, $row['escrow_id']));
                }
                break;
            case 'unknown':
                if ($row['status'] === 'pending') {
                    $this->transition($tx, $actor, $row, 'unknown'); // a timeout is never a failure
                }
                break;
            case 'pending':
                if ($row['status'] === 'unknown') {
                    $this->transition($tx, $actor, $row, 'pending');
                }
                break;
        }

        return $this->intent($tx, $intentId);
    }

    /** @return array<string, mixed> contracts payment/intent */
    public function intent(WorkTransaction $tx, Id $intentId): array
    {
        $r = $this->row($tx, $intentId, false);
        if ($r['escrow_id'] === null) {
            return $this->splitEngine()->intent($tx, $intentId);
        }

        return ['payment_intent_id' => $r['payment_intent_id'], 'silo_id' => $r['silo_id'], 'order_id' => $r['order_id'], 'escrow_id' => $r['escrow_id'],
            'amount' => ['amount' => $r['amount_minor'], 'currency' => $r['currency']], 'provider' => $r['provider'], 'provider_account_id' => $r['provider_account_id'],
            'mode' => $r['mode'], 'status' => $r['status'], 'settlement_status' => $r['settlement_status'],
            'created_at' => Timestamp::fromDateTime(new \DateTimeImmutable($r['created_at']))->toString(),
            'expires_at' => $r['expires_at'] === null ? null : Timestamp::fromDateTime(new \DateTimeImmutable($r['expires_at']))->toString(),
            'provider_fee' => null, 'service_ref' => null, 'split' => null];
    }

    private function splitEngine(): SplitCollections
    {
        return $this->split ?? throw ContractViolation::validation('This intent is a split collection, and split collections are not set up.');
    }

    /** @return array<string, mixed> */
    public function row(WorkTransaction $tx, Id $intentId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_payment_intents WHERE payment_intent_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $intentId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown payment intent.') : $row;
    }

    public function adapter(string $provider): ProviderAdapter
    {
        return $this->adapters[$provider] ?? throw ContractViolation::validation("No adapter for provider '{$provider}'.");
    }

    /** @param array<string, mixed> $row @param array<string, string> $set */
    private function transition(WorkTransaction $tx, SiloContext $actor, array $row, string $to, array $set = []): void
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_payment_intents SET status = :s, provider_reference = COALESCE(:ref, provider_reference),
            settlement_status = COALESCE(:st, settlement_status) WHERE payment_intent_id = :id AND status = :from');
        $q->execute(['s' => $to, 'ref' => $set['provider_reference'] ?? null, 'st' => $set['settlement_status'] ?? null,
            'id' => $row['payment_intent_id'], 'from' => $row['status']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The payment intent changed concurrently; retry.');
        }
        $tx->audit()->record($actor, 'PAYMENT_STATUS', 'payment_intent', $row['payment_intent_id'], AuditResult::Success, null,
            ['status' => $row['status']], ['status' => $to] + $set);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> contracts payment/evidence-funding */
    private function evidence(SiloContext $actor, array $row, ProviderStatus $status, Money $amount, string $decisionId, string $auditId): array
    {
        return ['operation' => 'fund', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $actor->siloId->value,
            'amount' => $amount->toContract(), 'collected_at' => $status->collectedAt, 'source' => 'provider_api',
            'submitted_by' => "provider:{$row['provider']}", 'independent_approver' => null,
            'policy_decision_id' => $decisionId, 'audit_id' => $auditId,
            'idempotency_key_hash' => 'sha256:' . hash('sha256', "collection:{$row['provider']}:{$row['provider_account_id']}:{$row['provider_reference']}"),
            'payment_intent_id' => $row['payment_intent_id'], 'provider_account_id' => $row['provider_account_id'], 'provider_reference' => $row['provider_reference'],
            'confirmed_into_approved_custody' => true, 'intent_matches' => true, 'account_matches' => true, 'amount_currency_match' => true,
            'unresolved_provider_outcome' => false];
    }
}
