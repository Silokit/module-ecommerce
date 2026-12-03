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
use SiloKit\Contracts\Security\SecuritySignals;
use SiloKit\Contracts\Security\SignalDecision;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Order\Orders;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Payment\WebhookSecrets;
use SiloKit\Ecommerce\Payment\Webhooks;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Orders from catalogue to completion, through payment, escrow and the Ledger. */
final class OrderPgTest extends PgTestCase implements FreezeCheck, WebhookSecrets, SecuritySignals
{
    private Ledger $ledger;
    private Wallets $wallets;
    private Escrows $escrows;
    private Orders $orders;
    private PaymentIntents $intents;
    private Webhooks $webhooks;
    private TestProvider $provider;
    private RecordingAuthorization $policy;
    private string $silo;
    private SiloContext $buyer;
    private SiloContext $seller;
    private SiloContext $system;
    private Id $account;
    private string $secret;
    public SignalDecision $signal = SignalDecision::Allow;
    /** @var list<string> */
    public array $signalled = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    public function secret(string $secretRef): string
    {
        return $this->secret;
    }

    public function observe(string $type, ?SiloId $siloId, array $attributes, ?Money $amount = null): SignalDecision
    {
        $this->signalled[] = $type . ' ' . implode(',', array_keys($attributes));

        return $this->signal;
    }

    private function person(array $roles): SiloContext
    {
        return new SiloContext(SiloId::of($this->silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext('198.51.100.20', 'device-1', AuthenticationAssurance::MultiFactor, RiskLevel::Low), $roles, 'silo_main', new \DateTimeImmutable());
    }

    protected function setUp(): void
    {
        $this->silo = 'SILO-O' . strtoupper(bin2hex(random_bytes(3)));
        $this->secret = bin2hex(random_bytes(24));
        $this->buyer = $this->person(['buyer']);
        $this->seller = $this->person(['seller']);
        $this->system = Fixture::context($this->silo, ['payments']);
        $this->policy = new RecordingAuthorization(['CREATE product', 'CREATE order', 'CREATE escrow', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent',
            'SHIP order', 'DELIVER order', 'CONFIRM order', 'RELEASE escrow', 'CANCEL order', 'DISPUTE escrow', 'APPROVE dispute', 'REFUND escrow']);
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->escrows = new Escrows($this->ledger, $this->wallets, $this->policy, $this, self::$clock);
        $this->orders = new Orders($this->escrows, $this->policy, self::$clock, $this);
        $this->provider = new TestProvider();
        $this->intents = new PaymentIntents([TestProvider::NAME => $this->provider], $this->escrows, $this->policy, self::$clock, $this->orders);
        $this->webhooks = new Webhooks($this->intents, $this, self::$clock, $this);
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

    private function product(int $minor, string $currency = 'ZAR'): string
    {
        return $this->as($this->seller, fn ($tx, $who) => $this->orders->createProduct($tx, $who, 'Vetkoek box', Money::of($minor, $currency)))['product_id'];
    }

    private function order(array $lines, ?string $key = null): array
    {
        return $this->as($this->buyer, fn ($tx, $who) => $this->orders->create($tx, $who, ['seller_persona_id' => $this->seller->principal->personaId->value, 'lines' => $lines],
            IdempotencyKey::of($key ?? bin2hex(random_bytes(10)))));
    }

    private function id(array $order): Id
    {
        return Id::of(IdType::Order, $order['order_id']);
    }

    /** Checkout and pay through the test provider: returns the order, now paid. */
    private function pay(array $order): array
    {
        $this->as($this->buyer, fn ($tx, $who) => $this->orders->checkout($tx, $who, $this->id($order)));
        $pay = ['order_id' => $order['order_id'], 'provider' => TestProvider::NAME, 'provider_account_id' => $this->account->value];
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->as($this->seller, fn ($tx, $who) => $this->intents->createForOrder($tx, $who, $pay))), 'only the buyer pays');
        $intent = $this->as($this->buyer, fn ($tx, $who) => $this->intents->createForOrder($tx, $who, $pay));
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->as($this->buyer, fn ($tx, $who) => $this->intents->createForOrder($tx, $who, $pay))),
            'one payment attempt at a time');
        $ref = $this->provider->startCollection($intent);
        $this->as($this->system, fn ($tx, $who) => $this->intents->submitted($tx, $who, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']), $ref));
        [$body, $headers] = TestProvider::signed(['id' => 'evt_' . bin2hex(random_bytes(5)), 'type' => 'collection_confirmed', 'account' => $this->account->value,
            'reference' => $ref, 'merchant_reference' => $intent['payment_intent_id'], 'amount' => $order['total']], $this->secret, self::$clock->now->getTimestamp());
        $route = ['endpoint_ref' => Id::generate(IdType::WebhookEndpoint)->value, 'silo_id' => $this->silo, 'provider' => TestProvider::NAME,
            'provider_account_id' => $this->account->value, 'integration_config_ref' => 'cfg', 'secret_ref' => 'vault://payments/webhooks', 'status' => 'active'];
        self::assertSame('recorded_no_effect', $this->as($this->system, fn ($tx, $who) => $this->webhooks->process($tx, $who, $route, $body, $headers))['outcome']);
        self::assertSame('awaiting_payment', $this->get($order)['status'], 'the webhook alone does not pay the order');
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::fromContract($order['total']), '2026-12-02T10:00:00Z', true);
        $this->intents->verify(self::work(), $this->system, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']));

        return $this->get($order);
    }

    private function get(array $order): array
    {
        return $this->as($this->buyer, fn ($tx) => $this->orders->order($tx, $this->id($order)));
    }

    public function testFromCatalogueToCompletionWithTheSellerPaidInTheirWallet(): void
    {
        $a = $this->product(4500);
        $b = $this->product(1000);
        $order = $this->order([['product_id' => $a, 'quantity' => 2], ['product_id' => $b, 'quantity' => 1]]);
        self::valid($order, 'schemas/order/order.schema.json');
        self::valid($this->as($this->buyer, fn ($tx) => $this->orders->product($tx, Id::of(IdType::Product, $a))), 'schemas/order/product.schema.json');
        self::assertSame([['amount' => '10000', 'currency' => 'ZAR'], 'created'], [$order['total'], $order['status']], 'prices from the catalogue: 2 x 45.00 + 10.00');
        self::assertSame(['order_created account,ip,device'], $this->signalled, 'reported to Sniffer Dog for order velocity');

        self::assertSame('paid', $this->pay($order)['status']);
        $this->as($this->seller, fn ($tx, $who) => $this->orders->ship($tx, $who, $this->id($order)));
        $this->as($this->seller, fn ($tx, $who) => $this->orders->deliver($tx, $who, $this->id($order)));
        $done = $this->as($this->buyer, fn ($tx, $who) => $this->orders->confirm($tx, $who, $this->id($order), IdempotencyKey::of('confirm-order-000001')));
        self::assertSame('completed', $done['status']);
        self::valid($done, 'schemas/order/order.schema.json');

        $sellerWallet = $this->as($this->seller, function ($tx, $who) {
            $w = $this->wallets->open($tx, $who, $this->seller->principal->personaId, Currency::of('ZAR'));

            return $this->wallets->projection($tx, $who, Id::of(IdType::Wallet, $w['wallet_id']))['balances']['available'];
        });
        self::assertSame('10000', $sellerWallet);
        $events = self::$admin->query("SELECT event->>'event_type' AS t, event->'data' AS d FROM silokit_outbox_messages WHERE silo_id = '{$this->silo}' ORDER BY created_at, event->>'event_id'")->fetchAll();
        foreach (['OrderCreated', 'EscrowFunded', 'OrderDelivered', 'OrderConfirmed', 'EscrowReleased'] as $type) {
            self::assertContains($type, array_column($events, 't'));
        }
        foreach ($events as $e) {
            self::valid(json_decode($e['d'], true), "events/{$e['t']}.v1.schema.json");
        }
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->as($this->buyer, fn ($tx, $who) => $this->orders->cancel($tx, $who, $this->id($order)))));
    }

    public function testCancellingBeforePaymentClosesTheEscrowAndAFullRefundCancelsAPaidOrder(): void
    {
        $p = $this->product(700);
        $early = $this->order([['product_id' => $p, 'quantity' => 1]]);
        $this->as($this->buyer, fn ($tx, $who) => $this->orders->checkout($tx, $who, $this->id($early)));
        self::assertSame('cancelled', $this->as($this->buyer, fn ($tx, $who) => $this->orders->cancel($tx, $who, $this->id($early)))['status']);
        self::assertSame('CANCELLED', self::$admin->query("SELECT e.state FROM ecommerce_escrows e JOIN ecommerce_orders o ON o.escrow_id = e.escrow_id WHERE o.order_id = '{$early['order_id']}'")->fetchColumn());

        $paid = $this->pay($this->order([['product_id' => $p, 'quantity' => 1]]));
        $escrowId = Id::of(IdType::Escrow, (string) self::$admin->query("SELECT escrow_id FROM ecommerce_orders WHERE order_id = '{$paid['order_id']}'")->fetchColumn());
        $dispute = $this->as($this->buyer, fn ($tx, $who) => $this->escrows->openDispute($tx, $who, $escrowId, 'never arrived'));
        $this->as($this->system, fn ($tx, $who) => $this->escrows->resolveDispute($tx, $who, Id::of(IdType::Dispute, $dispute['dispute_id']),
            ['release_gross' => ['amount' => '0', 'currency' => 'ZAR'], 'refund' => ['amount' => '700', 'currency' => 'ZAR'], 'reason' => 'refund in full']));
        $leg = (string) self::$admin->query("SELECT escrow_leg_id FROM ecommerce_escrow_legs WHERE escrow_id = '{$escrowId->value}' AND kind = 'refund'")->fetchColumn();
        $this->as($this->system, fn ($tx, $who) => $this->escrows->legOutcome($tx, $who, Id::of(IdType::EscrowLeg, $leg), 'succeeded', 'refund-1'));
        self::assertSame('cancelled', $this->as($this->system, fn ($tx, $who) => $this->orders->settle($tx, $who, $this->id($paid)))['status']);
    }

    public function testPricesTotalsAndPartiesAreTheServersAndOrderVelocityIsEnforced(): void
    {
        $p = $this->product(1000);
        $usd = $this->product(500, 'USD');
        foreach ([
            'VALIDATION_FAILED' => [['product_id' => $p, 'quantity' => 1, 'unit_price' => ['amount' => '1', 'currency' => 'ZAR']]],
            'CURRENCY_MISMATCH' => [['product_id' => $p, 'quantity' => 1], ['product_id' => $usd, 'quantity' => 1]],
        ] as $code => $lines) {
            self::assertSame($code, self::code(fn () => $this->order($lines)));
        }
        $huge = $this->product(999_999_999_999_999);
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->order([['product_id' => $huge, 'quantity' => 100000]])), 'no overflow');
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->as($this->buyer, fn ($tx, $who) => $this->orders->create($tx, $who,
            ['seller_persona_id' => $this->buyer->principal->personaId->value, 'lines' => [['product_id' => $p, 'quantity' => 1]]], IdempotencyKey::of('self-order-0000001')))), 'no buying from yourself');
        $this->signal = SignalDecision::Block;
        self::assertSame('RATE_LIMITED', self::code(fn () => $this->order([['product_id' => $p, 'quantity' => 1]])));
    }

    /** PT04 */
    public function testADuplicateOrderRequestIsTheSameOrder(): void
    {
        $p = $this->product(1000);
        $first = $this->order([['product_id' => $p, 'quantity' => 2]], 'order-key-00000001');
        self::assertSame($first, $this->order([['product_id' => $p, 'quantity' => 2]], 'order-key-00000001'));
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $this->order([['product_id' => $p, 'quantity' => 3]], 'order-key-00000001')));
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM ecommerce_orders WHERE buyer_persona_id = '{$first['buyer_persona_id']}'")->fetchColumn());
        self::assertSame(['order_created account,ip,device'], $this->signalled, 'reported to Sniffer Dog once');
        self::assertNotSame($first['order_id'], $this->order([['product_id' => $p, 'quantity' => 2]], 'order-key-00000002')['order_id'], 'a new key is a new order');
    }

    public function testTheDatabaseKeepsOrdersHonest(): void
    {
        $p = $this->product(1000);
        $order = $this->order([['product_id' => $p, 'quantity' => 3]]);
        $this->as($this->buyer, fn ($tx, $who) => $this->orders->checkout($tx, $who, $this->id($order)));
        $id = $order['order_id'];
        foreach ([
            'paid without verified money' => "UPDATE ecommerce_orders SET status = 'paid', version = version + 1 WHERE order_id = '{$id}'",
            'total changed' => "UPDATE ecommerce_orders SET total_minor = 1, version = version + 1 WHERE order_id = '{$id}'",
            'line changed' => "UPDATE ecommerce_order_lines SET quantity = 1 WHERE order_id = '{$id}'",
            'line added later' => "INSERT INTO ecommerce_order_lines (order_id, line_no, product_id, quantity, unit_price_minor, line_total_minor, currency) VALUES ('{$id}', 9, '{$p}', 1, 1000, 1000, 'ZAR')",
            'order without lines' => "INSERT INTO ecommerce_orders (order_id, buyer_persona_id, seller_persona_id, total_minor, currency) VALUES ('" . Id::generate(IdType::Order)->value . "', '{$order['buyer_persona_id']}', '{$order['seller_persona_id']}', 5, 'ZAR')",
            'wrong line total' => "INSERT INTO ecommerce_order_lines (order_id, line_no, product_id, quantity, unit_price_minor, line_total_minor, currency) VALUES ('{$id}', 9, '{$p}', 2, 1000, 1000, 'ZAR')",
        ] as $what => $sql) {
            try {
                $this->as($this->buyer, fn ($tx) => $tx->connection()->exec($sql));
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Allowed: {$what}");
        }
        self::assertSame(['awaiting_payment', '3000'], [$this->get($order)['status'], $this->get($order)['total']['amount']]);
        try {
            $this->as($this->buyer, function ($tx) use ($order, $p) {
                $other = Id::generate(IdType::Order)->value;
                $tx->connection()->exec("INSERT INTO ecommerce_orders (order_id, buyer_persona_id, seller_persona_id, total_minor, currency)
                    VALUES ('{$other}', '{$order['buyer_persona_id']}', '{$order['seller_persona_id']}', 1000, 'ZAR')");
                $tx->connection()->exec("INSERT INTO ecommerce_order_lines (order_id, line_no, product_id, quantity, unit_price_minor, line_total_minor, currency)
                    VALUES ('{$other}', 1, '{$p}', 2, 1000, 1000, 'ZAR')"); // the total matches this line, but 2 x 10.00 is not 10.00
            });
            $allowed = true;
        } catch (\PDOException) {
            $allowed = false;
        }
        self::assertFalse($allowed, 'Allowed: a line total that is not quantity x unit price');

        self::$admin->exec("UPDATE ecommerce_products SET status = 'archived' WHERE product_id = '{$p}'");
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $this->order([['product_id' => $p, 'quantity' => 1]])), 'archived products are not for sale');
    }
}
