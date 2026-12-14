<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Order;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Security\SecurityEvent;
use SiloKit\Contracts\Security\SecuritySignals;
use SiloKit\Contracts\Security\SignalDecision;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Escrow\FundingListener;

/**
 * Products and orders (contracts order/*, order machine; OpenAPI CREATE, SHIP, DELIVER, CONFIRM, CANCEL).
 * Prices come from the catalogue, never from the buyer. Checkout opens the order's escrow (buyer pays,
 * seller is paid); the order becomes paid only when that escrow holds the verified total (funding
 * listener, same transaction; the database checks it too). Confirming delivery releases the escrow to
 * the seller with delivery_confirmed evidence, and the order completes when the escrow is released.
 * New orders are reported to Sniffer Dog (smell 7, order velocity); a block refuses the order.
 */
final class Orders implements FundingListener
{
    public function __construct(
        private readonly Escrows $escrows,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly ?SecuritySignals $signals = null,
    ) {
    }

    /** @return array<string, mixed> contracts order/product */
    public function createProduct(WorkTransaction $tx, SiloContext $actor, string $name, Money $price): array
    {
        if (trim($name) === '' || mb_strlen($name) > 200 || $price->isZero()) {
            throw ContractViolation::validation('A product has a name of 1–200 characters and a positive price.');
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'CREATE', 'product', null), sensitive: false);
        $id = Id::generate(IdType::Product)->value;
        $tx->connection()->prepare('INSERT INTO ecommerce_products (product_id, name, price_minor, currency) VALUES (:id, :n, :p, :c)')
            ->execute(['id' => $id, 'n' => $name, 'p' => (string) $price->minor, 'c' => $price->currency->code]);
        $tx->audit()->record($actor, 'CREATE', 'product', $id, AuditResult::Success, null, null, ['name' => $name, 'price' => $price->toContract()]);

        return $this->product($tx, Id::of(IdType::Product, $id));
    }

    /** @return array<string, mixed> contracts order/product */
    public function product(WorkTransaction $tx, Id $productId): array
    {
        $q = $tx->connection()->prepare('SELECT product_id, silo_id, name, price_minor::text AS price, currency, status, version FROM ecommerce_products WHERE product_id = :id');
        $q->execute(['id' => $productId->value]);
        $p = $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown product.');

        return ['product_id' => $p['product_id'], 'silo_id' => $p['silo_id'], 'name' => $p['name'], 'price' => ['amount' => $p['price'], 'currency' => $p['currency']],
            'pricing_mode' => 'fixed', 'maximum' => null, 'step' => null, // payer-chosen prices are not built here yet
            'status' => $p['status'], 'version' => (int) $p['version']];
    }

    /**
     * Idempotent (proof test PT04): the same buyer, key and request return the order already placed, even
     * when the requests race (they are serialized on the key); the same key with a different request is
     * a conflict.
     *
     * @param array{seller_persona_id: string, lines: list<array{product_id: string, quantity: int}>} $request contracts order/create-request
     * @return array<string, mixed> contracts order/order
     */
    public function create(WorkTransaction $tx, SiloContext $buyer, array $request, IdempotencyKey $key): array
    {
        $buyerId = $buyer->principal->personaId ?? throw new SiloKitException(ErrorCode::PolicyDenied, 'Orders are placed by people.');
        $keys = array_keys($request);
        sort($keys);
        if ($keys !== ['lines', 'seller_persona_id'] || !\is_string($request['seller_persona_id']) || !\is_array($request['lines'])
            || !array_is_list($request['lines']) || $request['lines'] === [] || \count($request['lines']) > 100) {
            throw ContractViolation::validation('An order is {seller_persona_id, lines: 1–100 × {product_id, quantity}}.');
        }
        $seller = Id::of(IdType::Persona, $request['seller_persona_id']);
        if ($seller->equals($buyerId)) {
            throw ContractViolation::validation('Buyer and seller differ.');
        }
        $requestHash = 'sha256:' . hash('sha256', CanonicalJson::encode($request));
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.order:' || :b || ':' || :k, 0))")
            ->execute(['b' => $buyerId->value, 'k' => $key->hash()]);
        $prior = $tx->connection()->prepare('SELECT order_id, request_hash FROM ecommerce_orders WHERE buyer_persona_id = :b AND idempotency_key_hash = :k');
        $prior->execute(['b' => $buyerId->value, 'k' => $key->hash()]);
        if (($found = $prior->fetch(\PDO::FETCH_ASSOC)) !== false) {
            if ($found['request_hash'] !== $requestHash) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different order.');
            }

            return $this->order($tx, Id::of(IdType::Order, $found['order_id'])); // the same request: the same order
        }
        // Sniffer Dog first, before this transaction writes any audit record: a freeze it decides on is
        // audited in its own session, which must not wait on this transaction's audit-stream lock.
        $this->reportOrder($buyer, $buyerId->value);
        $this->authorization->authorize(new PolicyRequest($buyer, 'CREATE', 'order', null, ['seller_persona_id' => $seller->value]), sensitive: true);

        $lines = [];
        $total = null;
        foreach ($request['lines'] as $l) {
            if (!\is_array($l) || array_keys($l) != ['product_id', 'quantity'] && array_keys($l) != ['quantity', 'product_id']
                || !\is_string($l['product_id']) || !\is_int($l['quantity']) || $l['quantity'] < 1 || $l['quantity'] > 100000) {
                throw ContractViolation::validation('A line is {product_id, quantity 1–100000}.');
            }
            $product = $this->product($tx, Id::of(IdType::Product, $l['product_id']));
            if ($product['status'] !== 'active') {
                throw new SiloKitException(ErrorCode::InvalidTransition, "Product {$product['product_id']} is not for sale.");
            }
            $unit = Money::fromContract($product['price']);
            $lineMinor = bcmul((string) $unit->minor, (string) $l['quantity'], 0); // integers only; no floats (6.8)
            if (bccomp($lineMinor, (string) Money::MAX_MINOR, 0) > 0) {
                throw ContractViolation::validation('The line total is too large.');
            }
            $lineTotal = Money::of((int) $lineMinor, $unit->currency);
            $total = $total === null ? $lineTotal : $total->plus($lineTotal);
            $lines[] = [$l['product_id'], $l['quantity'], $unit, $lineTotal];
        }
        $id = Id::generate(IdType::Order)->value;
        $pdo = $tx->connection();
        $pdo->prepare('INSERT INTO ecommerce_orders (order_id, buyer_persona_id, seller_persona_id, total_minor, currency, idempotency_key_hash, request_hash)
            VALUES (:id, :b, :s, :t, :c, :k, :r)')->execute(['id' => $id, 'b' => $buyerId->value, 's' => $seller->value, 't' => (string) $total->minor,
            'c' => $total->currency->code, 'k' => $key->hash(), 'r' => $requestHash]);
        $insert = $pdo->prepare('INSERT INTO ecommerce_order_lines (order_id, line_no, product_id, quantity, unit_price_minor, line_total_minor, currency)
            VALUES (:o, :n, :p, :q, :u, :t, :c)');
        foreach ($lines as $i => [$productId, $quantity, $unit, $lineTotal]) {
            $insert->execute(['o' => $id, 'n' => $i + 1, 'p' => $productId, 'q' => $quantity, 'u' => (string) $unit->minor, 't' => (string) $lineTotal->minor,
                'c' => $unit->currency->code]);
        }
        $tx->audit()->record($buyer, 'CREATE', 'order', $id, AuditResult::Success, null, null, ['seller' => $seller->value, 'total' => $total->toContract()]);
        $order = $this->order($tx, Id::of(IdType::Order, $id));
        $this->event($tx, $buyer, 'OrderCreated', $order, ['order_id' => $id, 'buyer_persona_id' => $buyerId->value, 'seller_persona_id' => $seller->value,
            'total' => $total->toContract()]);

        return $order;
    }

    /** Opens the order's escrow and waits for payment. @return array<string, mixed> */
    public function checkout(WorkTransaction $tx, SiloContext $buyer, Id $orderId): array
    {
        $o = $this->row($tx, $orderId);
        $escrow = $this->escrows->create($tx, $buyer, Id::of(IdType::Persona, $o['buyer_persona_id']), Id::of(IdType::Persona, $o['seller_persona_id']),
            Money::of((int) $o['total_minor'], $o['currency']), $orderId);

        return $this->move($tx, $buyer, $o, 'awaiting_payment', 'CHECKOUT', ['escrow_id' => $escrow['escrow_id']]);
    }

    public function funded(WorkTransaction $tx, SiloContext $actor, string $escrowId): void
    {
        $q = $tx->connection()->prepare('SELECT order_id FROM ecommerce_orders WHERE escrow_id = :e');
        $q->execute(['e' => $escrowId]);
        $orderId = $q->fetchColumn();
        if ($orderId !== false) {
            $o = $this->row($tx, Id::of(IdType::Order, (string) $orderId));
            if ($o['status'] === 'awaiting_payment') {
                $this->move($tx, $actor, $o, 'paid', 'PAYMENT_VERIFIED');
            }
        }
    }

    public function ship(WorkTransaction $tx, SiloContext $seller, Id $orderId): array
    {
        $o = $this->authorized($tx, $seller, $orderId, 'SHIP');

        return $this->move($tx, $seller, $o, 'shipped', 'SHIP');
    }

    public function deliver(WorkTransaction $tx, SiloContext $actor, Id $orderId): array
    {
        $o = $this->authorized($tx, $actor, $orderId, 'DELIVER');
        $order = $this->move($tx, $actor, $o, 'delivered', 'DELIVER');
        $this->event($tx, $actor, 'OrderDelivered', $order, ['order_id' => $o['order_id'], 'delivered_by_persona_id' => $this->persona($actor)]);

        return $order;
    }

    /**
     * The buyer confirms delivery: the order is confirmed and its escrow released to the seller, with
     * delivery_confirmed evidence; once released, the order completes.
     */
    public function confirm(WorkTransaction $tx, SiloContext $buyer, Id $orderId, IdempotencyKey $key): array
    {
        $o = $this->authorized($tx, $buyer, $orderId, 'CONFIRM', $decision);
        $order = $this->move($tx, $buyer, $o, 'confirmed', 'CONFIRM');
        $auditId = $tx->audit()->record($buyer, 'CONFIRM', 'order', $o['order_id'], AuditResult::Success, 'delivery_confirmed');
        $this->event($tx, $buyer, 'OrderConfirmed', $order, ['order_id' => $o['order_id'], 'confirmed_by_persona_id' => $this->persona($buyer)]);

        $escrow = $this->escrows->escrow($tx, Id::of(IdType::Escrow, $o['escrow_id']));
        $held = ['amount' => $escrow['amounts']['held'], 'currency' => $escrow['amounts']['currency']];
        $evidenceId = Id::generate(IdType::Evidence)->value;
        $this->escrows->release($tx, $buyer, Id::of(IdType::Escrow, $o['escrow_id']),
            ['amount' => $held, 'evidence_id' => $evidenceId, 'reason' => 'delivery confirmed by the buyer', 'expected_version' => $escrow['version']],
            ['operation' => 'release', 'evidence_id' => $evidenceId, 'silo_id' => $buyer->siloId->value, 'amount' => $held,
                'collected_at' => $this->clock->now()->toString(), 'source' => 'internal_ledger', 'submitted_by' => "order:{$o['order_id']}",
                'independent_approver' => null, 'policy_decision_id' => $decision, 'audit_id' => $auditId, 'idempotency_key_hash' => $key->hash(),
                'escrow_id' => $o['escrow_id'], 'funding_verified' => true, 'sufficient_held_amount' => true,
                'delivery_or_dispute_condition' => 'delivery_confirmed', 'condition_ref' => $o['order_id'], 'active_freeze' => false,
                'unresolved_provider_outcome' => false],
            $key);

        return $this->settle($tx, $buyer, $orderId);
    }

    /** Before payment: cancels the order and its escrow (refused while a funding outcome is unknown). */
    public function cancel(WorkTransaction $tx, SiloContext $actor, Id $orderId): array
    {
        $o = $this->authorized($tx, $actor, $orderId, 'CANCEL');
        if (!\in_array($o['status'], ['created', 'awaiting_payment'], true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'After payment an order ends through a refund, not a cancellation.');
        }
        if ($o['escrow_id'] !== null) {
            $this->escrows->cancel($tx, $actor, Id::of(IdType::Escrow, $o['escrow_id']), $this->fundingUnknown($tx, $o['escrow_id']));
        }

        return $this->move($tx, $actor, $o, 'cancelled', 'CANCEL');
    }

    /** Brings the order in line with its escrow's outcome: released -> completed, fully refunded -> cancelled. */
    public function settle(WorkTransaction $tx, SiloContext $actor, Id $orderId): array
    {
        $o = $this->row($tx, $orderId);
        if ($o['escrow_id'] === null) {
            return $this->order($tx, $orderId);
        }
        $state = $this->escrows->escrow($tx, Id::of(IdType::Escrow, $o['escrow_id']))['state'];
        if ($state === 'RELEASED' && $o['status'] === 'confirmed') {
            return $this->move($tx, $actor, $o, 'completed', 'SETTLEMENT_FINISHED');
        }
        if ($state === 'REFUNDED' && \in_array($o['status'], ['paid', 'shipped', 'delivered', 'confirmed'], true)) {
            return $this->move($tx, $actor, $o, 'cancelled', 'FULLY_REFUNDED');
        }

        return $this->order($tx, $orderId);
    }

    /** @return array<string, mixed> contracts order/order */
    public function order(WorkTransaction $tx, Id $orderId): array
    {
        $o = $this->row($tx, $orderId, false);
        $q = $tx->connection()->prepare('SELECT product_id, quantity, unit_price_minor::text AS unit, line_total_minor::text AS total, currency
            FROM ecommerce_order_lines WHERE order_id = :id ORDER BY line_no');
        $q->execute(['id' => $orderId->value]);

        return ['order_id' => $o['order_id'], 'silo_id' => $o['silo_id'], 'buyer_persona_id' => $o['buyer_persona_id'], 'seller_persona_id' => $o['seller_persona_id'],
            'lines' => array_map(static fn (array $l): array => ['product_id' => $l['product_id'], 'quantity' => (int) $l['quantity'],
                'unit_price' => ['amount' => $l['unit'], 'currency' => $l['currency']], 'line_total' => ['amount' => $l['total'], 'currency' => $l['currency']]],
                $q->fetchAll(\PDO::FETCH_ASSOC)),
            'total' => ['amount' => $o['total_minor'], 'currency' => $o['currency']], 'status' => $o['status'], 'version' => (int) $o['version'],
            'created_at' => Timestamp::fromDateTime(new \DateTimeImmutable($o['created_at']))->toString(),
            'updated_at' => Timestamp::fromDateTime(new \DateTimeImmutable($o['updated_at']))->toString()];
    }

    /** @return array<string, mixed> */
    private function authorized(WorkTransaction $tx, SiloContext $actor, Id $orderId, string $action, ?string &$decisionId = null): array
    {
        $o = $this->row($tx, $orderId);
        $me = $actor->principal->personaId?->value;
        $decisionId = $this->authorization->authorize(new PolicyRequest($actor, $action, 'order', $o['order_id'],
            ['is_buyer' => $me === $o['buyer_persona_id'], 'is_seller' => $me === $o['seller_persona_id']]), sensitive: true)->decisionId->value;

        return $o;
    }

    /** @param array<string, mixed> $o @param array<string, string> $set @return array<string, mixed> */
    private function move(WorkTransaction $tx, SiloContext $actor, array $o, string $to, string $action, array $set = []): array
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_orders SET status = :s, version = version + 1, escrow_id = COALESCE(:e, escrow_id)
            WHERE order_id = :id AND version = :v');
        $q->execute(['s' => $to, 'e' => $set['escrow_id'] ?? null, 'id' => $o['order_id'], 'v' => $o['version']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The order changed concurrently; retry.');
        }
        $tx->audit()->record($actor, $action, 'order', $o['order_id'], AuditResult::Success, null, ['status' => $o['status']], ['status' => $to] + $set);

        return $this->order($tx, Id::of(IdType::Order, $o['order_id']));
    }

    /** @return array<string, mixed> */
    private function row(WorkTransaction $tx, Id $orderId, bool $lock = true): array
    {
        $q = $tx->connection()->prepare('SELECT *, total_minor::text AS total_minor FROM ecommerce_orders WHERE order_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $orderId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown order.');
    }

    private function fundingUnknown(WorkTransaction $tx, string $escrowId): bool
    {
        $q = $tx->connection()->prepare("SELECT 1 FROM ecommerce_payment_intents WHERE escrow_id = :e AND status = 'unknown'");
        $q->execute(['e' => $escrowId]);

        return $q->fetchColumn() !== false;
    }

    private function persona(SiloContext $actor): string
    {
        return $actor->principal->personaId?->value ?? throw new SiloKitException(ErrorCode::PolicyDenied, 'This step is taken by a person.');
    }

    private function reportOrder(SiloContext $buyer, string $buyerId): void
    {
        $ip = $buyer->security->ip;
        if ($this->signals === null || $ip === null || $ip === '') {
            return;
        }
        try {
            $decision = SecurityEvent::orderCreated($buyerId, $ip, $buyer->security->deviceId)->reportTo($this->signals, $buyer->siloId);
        } catch (\Throwable) {
            return; // placing an order moves no money; Sniffer Dog being down doesn't stop shopping
        }
        if ($decision === SignalDecision::Block) {
            throw new SiloKitException(ErrorCode::RateLimited, 'Too many orders; try again later.');
        }
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $data */
    private function event(WorkTransaction $tx, SiloContext $actor, string $type, array $order, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, 1, Scope::silo($actor->siloId), 'order', $order['order_id'], $order['version'],
            $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId, $data));
    }
}
