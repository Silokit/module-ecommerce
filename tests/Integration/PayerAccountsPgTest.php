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
use SiloKit\Contracts\Identity\ErasureSubject;
use SiloKit\Contracts\Identity\PersonEraser;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Erasure\EcommercePersonEraser;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PayerAccounts;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;

/**
 * D75 on real PostgreSQL: a PERSONA links a test wallet at the provider, reads its balance (never stored), pays a split
 * collection from it with a push approval, gets a refund back into it, and unlinks it; one linked account per provider;
 * only the PERSON acts on it; erasure unlinks it.
 */
final class PayerAccountsPgTest extends PgTestCase implements FreezeCheck
{
    private TestProvider $provider;
    private PayerAccounts $payers;
    private SplitCollections $splits;
    private SiloContext $op;
    private Id $account;
    private string $silo;
    /** @var array<string, string> */
    private array $frozen = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen[$targetRef] ?? null;
    }

    protected function setUp(): void
    {
        self::$clock->now = new \DateTimeImmutable('2026-12-29T10:00:00Z');
        $this->provider = new TestProvider();
        $policy = new RecordingAuthorization(['CREATE payer_account', 'READ payer_account', 'UPDATE payer_account', 'COUNT payer_account', 'CREATE payee_account',
            'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent', 'REFUND payment_intent', 'RELEASE split_share']);
        $this->payers = new PayerAccounts([TestProvider::NAME => $this->provider], self::work(), $policy, $this, self::$clock);
        $this->splits = new SplitCollections([TestProvider::NAME => $this->provider], self::work(), new Ledger(self::$clock), $policy, $this, self::$clock,
            SplitCollections::DEFAULT_GRACE_DAYS, $this->payers);
        $this->silo = 'SILO-W' . strtoupper(bin2hex(random_bytes(3)));
        $this->op = new SiloContext(SiloId::of($this->silo), Principal::service(Id::generate(IdType::ServicePrincipal)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['operator'], 'silo_main', new \DateTimeImmutable());
        $this->account = Id::generate(IdType::ProviderAccount);
    }

    public function testLinkReadPayRefundAndUnlink(): void
    {
        $me = $this->person();
        $linked = $this->link($me, Money::of(20000, 'ZAR'));
        self::valid($linked, 'payment/payer-account');
        self::assertSame(['linked', 'Test wallet •••4521'], [$linked['status'], $linked['display']]);
        $id = Id::of(IdType::PayerAccount, $linked['payer_account_id']);
        self::assertSame('20000', $this->payers->balance($me, $id)->toContract()['amount']);
        $stored = self::$admin->query("SELECT row_to_json(a)::text FROM ecommerce_payer_accounts a WHERE payer_account_id = '{$id->value}'")->fetchColumn();
        self::assertStringNotContainsString('20000', (string) $stored, 'the balance is never stored');
        self::assertSame(['balance_read' => true, 'collect' => 'push'], array_intersect_key((array) $this->payers->options(TestProvider::NAME), ['balance_read' => 1, 'collect' => 1]));

        // A split collection from the wallet: no redirect; the payer approves the push; the balance is debited.
        $vendor = $this->splits->createPayeeAccount($this->op, Id::generate(IdType::Persona), TestProvider::NAME, $this->account,
            ['kind' => 'bank_account', 'country' => 'ZA', 'holder_name' => 'Vendor', 'bank_code' => '250655', 'account_number' => '62000000001'], self::key('payee'));
        $intent = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op, ServiceRef::of('rankini_order', 'ZA-1'),
            Money::of(7500, 'ZAR'), TestProvider::NAME, $this->account, [['payee_account_id' => Id::of(IdType::PayeeAccount, $vendor['payee_account_id']),
                'amount' => Money::of(6440, 'ZAR'), 'hold' => true]], self::key('intent-1'), $id));
        self::valid($intent, 'payment/intent');
        self::assertSame($id->value, $intent['payer_account_id']);
        $pid = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $started = $this->splits->startCollection($this->op, $pid, []);
        self::assertNull($started['redirect_url'], 'a push: no page to send the payer to');
        $this->provider->pay($started['provider_reference'], Money::of(7500, 'ZAR'), '2026-12-29T10:01:00Z');
        self::assertSame('verified', $this->splits->verify($this->op, $pid)['status']);
        self::assertSame('12500', $this->payers->balance($me, $id)->toContract()['amount']);

        [$share] = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->shares($tx, $pid));
        $this->splits->refund($this->op, $pid, Money::of(7500, 'ZAR'), 'cancelled', Money::of(1060, 'ZAR'), [$share['share_id'] => Money::of(6440, 'ZAR')], self::key('refund-1'));
        self::assertSame('20000', $this->payers->balance($me, $id)->toContract()['amount'], 'the refund went back to the wallet');

        // Too little in the wallet: the collection fails at the provider.
        $short = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op, ServiceRef::of('rankini_order', 'ZA-2'),
            Money::of(30000, 'ZAR'), TestProvider::NAME, $this->account, [], self::key('intent-2'), $id));
        $sid = Id::of(IdType::PaymentIntent, $short['payment_intent_id']);
        $s = $this->splits->startCollection($this->op, $sid, []);
        $this->provider->pay($s['provider_reference'], Money::of(30000, 'ZAR'), '2026-12-29T10:02:00Z');
        self::assertSame('failed', $this->splits->verify($this->op, $sid)['status']);

        $unlinked = $this->payers->unlink($me, $id);
        self::valid($unlinked, 'payment/payer-account');
        self::assertSame('unlinked', $unlinked['status']);
        self::assertSame($unlinked, $this->payers->unlink($me, $id), 'unlinking twice changes nothing');
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->payers->balance($me, $id)));
        self::assertSame('VALIDATION_FAILED', self::code(fn () => self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op,
            ServiceRef::of('rankini_order', 'ZA-3'), Money::of(100, 'ZAR'), TestProvider::NAME, $this->account, [], self::key('intent-3'), $id))));
        self::assertNull(self::$admin->query("SELECT provider_ref FROM ecommerce_payer_accounts WHERE payer_account_id = '{$id->value}'")->fetchColumn());
    }

    public function testOneLinkedPerProviderOnlyThePersonAndRefusals(): void
    {
        $me = $this->person();
        $first = $this->link($me, Money::of(100, 'ZAR'));
        $second = $this->link($me, Money::of(200, 'ZAR'), 'second');
        $linked = self::in($me, fn (WorkTransaction $tx) => $this->payers->linked($tx, $me->principal->personaId));
        self::assertSame([$second['payer_account_id']], array_column($linked, 'payer_account_id'));
        self::assertSame('unlinked', self::in($me, fn (WorkTransaction $tx) => $this->payers->payerAccount($tx, Id::of(IdType::PayerAccount, $first['payer_account_id'])))['status']);

        $id = Id::of(IdType::PayerAccount, $second['payer_account_id']);
        $other = $this->person();
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->payers->balance($other, $id)), 'another person');
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->payers->balance($this->op, $id)), 'a service');
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->payers->startLink($other, $me->principal->personaId, TestProvider::NAME, $this->account,
            'https://app.example/return', self::key('steal'))), 'linking for someone else');

        $start = $this->payers->startLink($me, $me->principal->personaId, TestProvider::NAME, $this->account, 'https://app.example/return', self::key('refused'));
        self::assertSame(['payer_account_id' => $start['payer_account_id'], 'redirect_url' => null],
            $this->payers->startLink($me, $me->principal->personaId, TestProvider::NAME, $this->account, 'https://app.example/return', self::key('refused')), 'a retry');
        $pending = Id::of(IdType::PayerAccount, $start['payer_account_id']);
        self::assertSame('linking', $this->payers->completeLink($me, $pending)['status'], 'not yet approved');
        $this->provider->refuseLink($this->linkRef($pending));
        $refused = $this->payers->completeLink($me, $pending);
        self::valid($refused, 'payment/payer-account');
        self::assertSame('refused', $refused['status']);

        $this->provider->unreachable = true;
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->payers->balance($me, $id)));
        $this->provider->unreachable = false;

        // §5: the operator counts them by provider and status, nothing more; a person may not.
        $counts = $this->payers->counts($this->op);
        self::assertSame([['provider' => TestProvider::NAME, 'status' => 'linked', 'count' => 1], ['provider' => TestProvider::NAME, 'status' => 'refused', 'count' => 1],
            ['provider' => TestProvider::NAME, 'status' => 'unlinked', 'count' => 1]], $counts);
        self::assertSame('POLICY_DENIED', self::code(fn () => $this->payers->counts($me)), 'a person');
    }

    public function testErasureUnlinks(): void
    {
        $me = $this->person();
        $linked = $this->link($me, Money::of(500, 'ZAR'));
        $report = self::in($this->op, fn (WorkTransaction $tx) => (new EcommercePersonEraser())->erase($tx,
            $this->subject($me)));
        $row = self::$admin->query("SELECT status, display, provider_ref, link_reference FROM ecommerce_payer_accounts WHERE payer_account_id = '{$linked['payer_account_id']}'")->fetch();
        self::assertSame(['status' => 'unlinked', 'display' => 'erased', 'provider_ref' => null, 'link_reference' => null], $row);
        self::assertNotNull($report);
        self::in($this->op, fn (WorkTransaction $tx) => (new EcommercePersonEraser())->erase($tx, $this->subject($me)));
    }

    /** @return array<string, mixed> */
    private function link(SiloContext $person, Money $balance, string $name = 'link'): array
    {
        $start = $this->payers->startLink($person, $person->principal->personaId, TestProvider::NAME, $this->account, 'https://app.example/return', self::key($name . bin2hex(random_bytes(3))));
        self::assertStringStartsWith(TestProvider::LINK_URL, (string) $start['redirect_url']);
        $id = Id::of(IdType::PayerAccount, $start['payer_account_id']);
        $this->provider->approveLink($this->linkRef($id), $balance);

        return $this->payers->completeLink($person, $id);
    }

    private function subject(SiloContext $me): ErasureSubject
    {
        return new ErasureSubject($me->principal->personId, Id::generate(IdType::Tombstone), PersonEraser::SILO, SiloId::of($this->silo),
            [$me->principal->personaId], 'retention-test');
    }

    private function linkRef(Id $id): string
    {
        return (string) self::$admin->query("SELECT link_reference FROM ecommerce_payer_accounts WHERE payer_account_id = '{$id->value}'")->fetchColumn();
    }

    private function person(): SiloContext
    {
        return new SiloContext(SiloId::of($this->silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['client'], 'silo_main', new \DateTimeImmutable());
    }

    private static function key(string $name): IdempotencyKey
    {
        return IdempotencyKey::of(str_pad($name, 16, '_'));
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
        $result = $v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/schemas/{$schema}.schema.json");
        self::assertTrue($result->isValid(), $schema . ': ' . json_encode($doc));
    }
}
