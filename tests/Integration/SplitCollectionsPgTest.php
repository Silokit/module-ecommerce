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
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Wallet\Wallets;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\PlainProvider;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;

/**
 * D56 on real PostgreSQL: collections split at the provider. Example A of Rankini's R3 (R75: vendor R64.40 held,
 * Rankini R10.60), held and released, settled, refunded before and after release, netted, overdue and written off; and
 * a platform-only collection with no shares (D59), on a provider that splits and on one that cannot.
 */
final class SplitCollectionsPgTest extends PgTestCase implements FreezeCheck
{
    private TestProvider $provider;
    private Ledger $ledger;
    private SplitCollections $splits;
    private SiloContext $op;
    private Id $account;
    /** @var array<string, string> persona id => reason, frozen */
    private array $frozen = [];

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return $this->frozen[$targetRef] ?? null;
    }

    protected function setUp(): void
    {
        self::$clock->now = new \DateTimeImmutable('2026-12-14T10:00:00Z');
        $this->ledger = new Ledger(self::$clock);
        $this->provider = new TestProvider();
        $this->splits = new SplitCollections([TestProvider::NAME => $this->provider], self::work(), $this->ledger, new RecordingAuthorization([
            'CREATE payee_account', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent', 'RELEASE split_share', 'REFUND payment_intent',
            'CREATE receivable', 'WRITE_OFF receivable']), $this, self::$clock);
        $this->op = self::operator('SILO-S' . strtoupper(bin2hex(random_bytes(3))));
        $this->account = Id::generate(IdType::ProviderAccount);
    }

    public function testExampleAHeldShareIsReleasedThenSettled(): void
    {
        $vendor = $this->payee();
        self::valid($vendor, 'payment/payee-account');
        self::assertSame(['verified', 'Bank ****0001'], [$vendor['status'], $vendor['display']]);

        $intent = $this->paid(7500, [[$vendor, 6440, true]]);
        self::valid($intent, 'payment/intent');
        self::assertSame(['verified', '1060'], [$intent['status'], $intent['split']['platform_share']['amount']]);
        [$share] = $this->shares($intent);
        self::valid($share, 'payment/split-share');
        self::assertSame('held', $share['status']);
        self::assertSame(['custody' => '1060', 'agent_clearing' => '6440', 'revenue' => '-1060', 'share' => '-6440'], $this->books($vendor));

        $key = self::key('release-1');
        $released = $this->splits->release($this->op, Id::of(IdType::SplitShare, $share['share_id']), ServiceRef::of('rankini_order', 'ORD-1'), $key);
        self::assertSame('settling', $released['status']);
        self::assertNotNull($released['released_at']);
        self::assertSame($released, $this->splits->release($this->op, Id::of(IdType::SplitShare, $share['share_id']), ServiceRef::of('rankini_order', 'ORD-1'), $key), 'a retry');

        $this->provider->settleShare($this->ref($intent), $this->providerCode($vendor));
        [$settled] = $this->splits->refreshShares($this->op, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']));
        self::assertSame('settled', $settled['status']);
        self::assertSame(['custody' => '1060', 'agent_clearing' => '0', 'revenue' => '-1060', 'share' => '0'], $this->books($vendor), 'the payee was paid at the provider');
    }

    public function testReconciliationChecksEachShareAgainstTheBooksAndTheProvider(): void
    {
        $policy = new RecordingAuthorization([]);
        $wallets = new Wallets($this->ledger, $this, self::$clock);
        $reconciler = new Reconciler(self::work(), new PaymentIntents([TestProvider::NAME => $this->provider], new Escrows($this->ledger, $wallets, $policy, $this, self::$clock),
            $policy, self::$clock), $wallets, fn (SiloId $s): SiloContext => Fixture::context($s->value, ['reconciler']), self::$clock, null, $this->splits);
        $runs = fn (): array => array_column($reconciler->run(Fixture::context($this->op->siloId->value, ['reconciler'])), null, 'type');
        [$a, $b] = [$this->payee(), $this->payee('Vendor B')];
        $first = $this->paid(7500, [[$a, 6440, true]]);
        $second = $this->paid(2000, [[$b, 1000, false]]);
        [$held] = $this->shares($first);
        $settling = $this->shares($second)[0];
        $found = $runs();
        self::valid($found['ledger_integrity'], 'payment/reconciliation-run');
        self::assertSame(['passed', 'passed'], [$found['ledger_integrity']['status'], $found['provider']['status']], json_encode($found, JSON_THROW_ON_ERROR));

        // The provider paid B: the run reads it, the share settles and its books clear.
        $this->provider->settleShare($this->ref($second), $this->providerCode($b));
        self::assertSame(['passed', 'passed'], [$runs()['ledger_integrity']['status'], $runs()['provider']['status']]);
        self::assertSame('settled', $this->shares($second)[0]['status']);

        // A release whose outcome nobody can read stays a discrepancy until it is read.
        $this->provider->moneyOutOutcome = 'unknown';
        $this->splits->release($this->op, Id::of(IdType::SplitShare, $held['share_id']), ServiceRef::of('rankini_order', 'ORD-1'), self::key('rel'));
        $this->provider->unreachable = true;
        $provider = $runs()['provider'];
        self::assertSame('failed', $provider['status']);
        self::assertContains(['reference' => $held['share_id'], 'description' => 'A share\'s release outcome is unknown', 'expected' => ['amount' => '6440', 'currency' => 'ZAR'],
            'actual' => null], $provider['discrepancies']);
        $this->provider->unreachable = false;
        $this->provider->moneyOutOutcome = 'accepted';
        self::assertSame('passed', $runs()['provider']['status'], 'read again: never released, so held');
        self::assertSame('held', $this->shares($first)[0]['status']);

        // The provider paid out a share SiloKit still holds.
        $this->provider->settleShare($this->ref($first), $this->providerCode($a));
        self::assertSame([$held['share_id'], 'A share is held here, but the provider reports settled'],
            [$runs()['provider']['discrepancies'][0]['reference'], $runs()['provider']['discrepancies'][0]['description']]);

        // Books that no longer match the shares.
        $share = $this->account('payee_share:' . strtolower($a['payee_account_id']) . ':zar');
        self::in($this->op, fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->op, JournalCommand::fromContract(['transaction_ref' => ['type' => 'adjustment', 'id' => 'X-1'],
            'description' => 'A wrong adjustment', 'reverses_journal_id' => null, 'fx' => null, 'lines' => [
                ['account_id' => $share, 'direction' => 'debit', 'amount' => ['amount' => '100', 'currency' => 'ZAR']],
                ['account_id' => $this->account('custody:zar'), 'direction' => 'credit', 'amount' => ['amount' => '100', 'currency' => 'ZAR']]]])));
        $ledger = $runs()['ledger_integrity'];
        self::assertSame('failed', $ledger['status']);
        self::assertSame([['reference' => $share, 'description' => 'A payee share account differs from its open shares',
            'expected' => ['amount' => '6440', 'currency' => 'ZAR'], 'actual' => ['amount' => '6340', 'currency' => 'ZAR']]], $ledger['discrepancies']);
    }

    private function account(string $code): string
    {
        return (string) self::in($this->op, fn (WorkTransaction $tx) => $tx->connection()->query("SELECT account_id FROM ecommerce_accounts WHERE code = '{$code}'")->fetchColumn());
    }

    /** D68: a held share blocks a PERSON erasure; once settled, the payee account is de-identified and closed. */
    public function testAnUnsettledShareBlocksErasureAndThePayeeAccountIsDeIdentifiedAfter(): void
    {
        $vendor = $this->payee();
        $persona = Id::of(IdType::Persona, $vendor['persona_id']);
        $finances = new \SiloKit\Ecommerce\Erasure\PersonFinances(self::work());
        self::assertFalse($finances->hasUnsettledFundsFor($this->op, [$persona]), 'a verified account alone holds no money');
        $intent = $this->paid(7500, [[$vendor, 6440, true]]);
        [$share] = $this->shares($intent);
        self::assertTrue($finances->hasUnsettledFundsFor($this->op, [Id::generate(IdType::Persona), $persona]), 'a held share');
        self::assertSame(['wallet_minor' => 0, 'open_escrows' => 0, 'unsettled_shares' => 1, 'payouts_in_flight' => 0, 'open_receivables' => 0],
            self::in($this->op, static fn (WorkTransaction $tx) => $finances->position($tx, $persona->value)));
        $this->splits->release($this->op, Id::of(IdType::SplitShare, $share['share_id']), ServiceRef::of('rankini_order', 'ORD-1'), self::key('release-e'));
        $this->provider->settleShare($this->ref($intent), $this->providerCode($vendor));
        $this->splits->refreshShares($this->op, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']));
        self::assertFalse($finances->hasUnsettledFundsFor($this->op, [$persona]), 'settled');
        self::assertFalse($finances->hasOpenDisputesFor($this->op, [$persona]));

        $eraser = new \SiloKit\Ecommerce\Erasure\EcommercePersonEraser();
        $subject = new \SiloKit\Contracts\Identity\ErasureSubject(Id::generate(IdType::Person), Id::generate(IdType::Tombstone), 'silo', $this->op->siloId,
            [$persona], 'za-popia-2026');
        $report = self::in($this->op, static fn (WorkTransaction $tx) => $eraser->erase($tx, $subject))->toContract($subject);
        self::assertSame([['kind' => 'payee_account', 'erased' => 0, 'de_identified' => 1, 'retained' => 0],
            ['kind' => 'payer_account', 'erased' => 0, 'de_identified' => 0, 'retained' => 0],
            ['kind' => 'financial_record', 'erased' => 0, 'de_identified' => 0, 'retained' => 1]], $report['records'], 'the share is kept');
        $row = self::in($this->op, static fn (WorkTransaction $tx) => $tx->connection()->query("SELECT display, status, provider_code IS NOT NULL AS coded
            FROM ecommerce_payee_accounts WHERE payee_account_id = '{$vendor['payee_account_id']}'")->fetch(\PDO::FETCH_ASSOC));
        self::assertSame(['erased', 'closed', true], array_values($row), 'the provider code is kept for reconciliation');
        $again = self::in($this->op, static fn (WorkTransaction $tx) => $eraser->erase($tx, $subject))->toContract($subject);
        self::assertSame(0, $again['records'][0]['de_identified'], 'safe to repeat');
    }

    public function testAShareThatIsNotHeldStartsSettlingAndAReleaseMovesNothing(): void
    {
        $vendor = $this->payee();
        [$share] = $this->shares($this->paid(7500, [[$vendor, 6440, false]]));
        self::assertSame('settling', $share['status']);

        $after = $this->splits->release($this->op, Id::of(IdType::SplitShare, $share['share_id']), ServiceRef::of('rankini_order', 'ORD-1'), self::key('r'));
        self::assertSame(['settling', null], [$after['status'], $after['released_at']]);
    }

    public function testAnUnknownReleaseStaysReleasingAndIsNeverSentAgain(): void
    {
        $vendor = $this->payee();
        $intent = $this->paid(7500, [[$vendor, 6440, true]]);
        $shareId = Id::of(IdType::SplitShare, $this->shares($intent)[0]['share_id']);
        $this->provider->moneyOutOutcome = 'unknown';
        self::assertSame('releasing', $this->splits->release($this->op, $shareId, ServiceRef::of('rankini_order', 'ORD-1'), self::key('k1'))['status']);
        self::assertSame('releasing', $this->splits->release($this->op, $shareId, ServiceRef::of('rankini_order', 'ORD-1'), self::key('k1'))['status']);
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $this->splits->release($this->op, $shareId, ServiceRef::of('rankini_order', 'ORD-1'), self::key('k2'))));

        // The provider never released it: reading the share brings it back to held, and a new release goes through.
        $this->provider->moneyOutOutcome = 'accepted';
        self::assertSame('held', $this->splits->refreshShares($this->op, Id::of(IdType::PaymentIntent, $intent['payment_intent_id']))[0]['status']);
        self::assertSame('settling', $this->splits->release($this->op, $shareId, ServiceRef::of('rankini_order', 'ORD-1'), self::key('k3'))['status']);
    }

    public function testARefundBeforeReleaseReversesTheHeldShareAndEmptiesTheBooks(): void
    {
        $vendor = $this->payee();
        $intent = $this->paid(7500, [[$vendor, 6440, true]]);
        [$share] = $this->shares($intent);
        $id = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $key = self::key('refund-1');
        $refund = $this->splits->refund($this->op, $id, Money::of(7500, 'ZAR'), 'rejected', Money::of(1060, 'ZAR'), [$share['share_id'] => Money::of(6440, 'ZAR')], $key);
        self::valid($refund, 'payment/refund');
        self::assertSame(['succeeded', 'split_collection'], [$refund['status'], $refund['source']]);
        self::assertSame($refund, $this->splits->refund($this->op, $id, Money::of(7500, 'ZAR'), 'rejected', Money::of(1060, 'ZAR'), [$share['share_id'] => Money::of(6440, 'ZAR')], $key));
        [$after] = $this->shares($intent);
        self::assertSame(['reversed', '6440'], [$after['status'], $after['reversed_amount']['amount']]);
        self::assertSame(['custody' => '0', 'agent_clearing' => '0', 'revenue' => '0', 'share' => '0'], $this->books($vendor));
        self::assertSame([$refund], self::in($this->op, fn (WorkTransaction $tx) => $this->splits->refunds($tx, $id)));

        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->splits->refund($this->op, $id, Money::of(1, 'ZAR'), 'other', Money::of(1, 'ZAR'), [], self::key('refund-2'))),
            'never more than was paid');
    }

    public function testARefundAfterSettlementBecomesAReceivableNettedFromTheNextShare(): void
    {
        $vendor = $this->payee();
        $first = $this->paid(7500, [[$vendor, 6440, false]]);
        [$share] = $this->shares($first);
        $refund = $this->splits->refund($this->op, Id::of(IdType::PaymentIntent, $first['payment_intent_id']), Money::of(1060, 'ZAR'), 'not_delivered',
            Money::of(0, 'ZAR'), [$share['share_id'] => Money::of(1060, 'ZAR')], self::key('refund-1'));
        self::assertSame('succeeded', $refund['status']);
        [$owed] = $this->receivables($vendor);
        self::valid($owed, 'payment/receivable');
        self::assertSame(['open', 'refund_after_settlement', '1060', '0'], [$owed['status'], $owed['reason'], $owed['amount']['amount'], $owed['collected']['amount']]);
        self::assertSame('settling', $this->shares($first)[0]['status'], 'the share stays with the payee');

        $second = $this->paid(7500, [[$vendor, 6440, true]]);
        self::valid($second, 'payment/intent');
        self::assertSame(['5380', '2120', '1060'], [$second['split']['shares'][0]['amount']['amount'], $second['split']['platform_share']['amount'],
            $second['split']['netted'][0]['amount']['amount']]);
        self::assertSame('6440', $second['split']['requested'][0]['amount']['amount'], 'the plan as asked is kept');
        self::assertSame(['collected', '1060'], [$this->receivables($vendor)[0]['status'], $this->receivables($vendor)[0]['collected']['amount']]);
        self::assertSame('0', $this->balance('payee_receivable:' . strtolower($vendor['persona_id']) . ':zar'));
    }

    public function testNettingCanTakeEveryShare(): void
    {
        $vendor = $this->payee();
        self::in($this->op, fn (WorkTransaction $tx) => $this->splits->openReceivable($tx, $this->op, Id::of(IdType::Persona, $vendor['persona_id']), Money::of(900, 'ZAR'),
            'direct_payment_commission', ServiceRef::of('rankini_direct_payment', 'DP-1'), self::$clock->now, self::key('commission-1')));
        $intent = $this->paid(500, [[$vendor, 400, true]]);
        self::valid($intent, 'payment/intent');
        self::assertSame([[], '500'], [$intent['split']['shares'], $intent['split']['platform_share']['amount']]);
        self::assertSame(['open', '400'], [$this->receivables($vendor)[0]['status'], $this->receivables($vendor)[0]['collected']['amount']]);
    }

    public function testAnOverdueReceivableBlocksPayoutsUntilWrittenOff(): void
    {
        $vendor = $this->payee();
        $persona = Id::of(IdType::Persona, $vendor['persona_id']);
        $key = self::key('commission-1');
        $open = fn () => self::in($this->op, fn (WorkTransaction $tx) => $this->splits->openReceivable($tx, $this->op, $persona, Money::of(300, 'ZAR'),
            'direct_payment_commission', ServiceRef::of('rankini_direct_payment', 'DP-1'), new \DateTimeImmutable('2026-12-13T10:00:00Z'), $key));
        $r = $open();
        self::assertSame($r, $open(), 'idempotent');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => self::in($this->op, fn (WorkTransaction $tx) => $this->splits->openReceivable($tx, $this->op, $persona,
            Money::of(301, 'ZAR'), 'direct_payment_commission', ServiceRef::of('rankini_direct_payment', 'DP-1'), new \DateTimeImmutable('2026-12-13T10:00:00Z'), $key))));
        self::assertSame('-300', $this->balance('split_revenue:zar'));

        self::assertFalse(self::in($this->op, fn (WorkTransaction $tx) => $this->splits->payoutsBlocked($tx, $persona)), 'within the grace days');
        self::$clock->now = new \DateTimeImmutable('2026-12-20T10:00:01Z');
        self::assertTrue(self::in($this->op, fn (WorkTransaction $tx) => $this->splits->payoutsBlocked($tx, $persona)));

        $off = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->writeOff($tx, $this->op, Id::of(IdType::Receivable, $r['receivable_id']), 'vendor left the rank'));
        self::assertSame('written_off', $off['status']);
        self::assertFalse(self::in($this->op, fn (WorkTransaction $tx) => $this->splits->payoutsBlocked($tx, $persona)));
        self::assertSame(['300', '0'], [$this->balance('loss:receivables:zar'), $this->balance('payee_receivable:' . strtolower($vendor['persona_id']) . ':zar')]);
    }

    public function testWhatASplitRefuses(): void
    {
        $vendor = $this->payee();
        $refused = $this->payee('REFUSED');
        self::assertSame('refused', $refused['status']);
        $service = ServiceRef::of('rankini_order', 'ORD-9');
        $create = fn (array $shares, int $amount = 7500, string $key = 'k', ?SiloContext $as = null) => self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx,
            $as ?? $this->op, $service, Money::of($amount, 'ZAR'), TestProvider::NAME, $this->account, array_map(static fn (array $s): array => ['payee_account_id' => Id::of(IdType::PayeeAccount,
                $s[0]['payee_account_id']), 'amount' => Money::of($s[1], 'ZAR'), 'hold' => true], $shares), self::key($key)));

        self::assertSame('POLICY_DENIED', self::code(fn () => $create([[$vendor, 6440]], as: Fixture::context($this->op->siloId->value))), 'only the operator service principal');
        self::assertSame('PAYEE_ACCOUNT_REQUIRED', self::code(fn () => $create([[$refused, 6440]])));
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $create([[$vendor, 7501]])));
        $six = array_map(fn (int $i): array => [$this->payee(), 100], range(1, 6));
        self::assertSame('SPLIT_NOT_SUPPORTED', self::code(fn () => $create($six)), 'the test provider takes up to 5 payees');
        $this->frozen[$vendor['persona_id']] = 'investigation';
        self::assertNotNull(self::code(fn () => $create([[$vendor, 6440]])), 'a frozen payee gets no share');
        unset($this->frozen[$vendor['persona_id']]);

        $made = $create([[$vendor, 6440]], key: 'same');
        self::assertSame($made, $create([[$vendor, 6440]], key: 'same'));
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $create([[$vendor, 6000]], key: 'same')));
    }

    public function testAPlatformOnlyCollectionIsAllThePlatformsAndRefundsFromItsShare(): void
    {
        $vendor = $this->payee();
        self::in($this->op, fn (WorkTransaction $tx) => $this->splits->openReceivable($tx, $this->op, Id::of(IdType::Persona, $vendor['persona_id']), Money::of(300, 'ZAR'),
            'direct_payment_commission', ServiceRef::of('rankini_direct_payment', 'DP-1'), self::$clock->now, self::key('commission-1')));
        $intent = $this->paid(10000, []);
        self::valid($intent, 'payment/intent');
        self::assertSame(['verified', [], [], '10000', []], [$intent['status'], $intent['split']['shares'], $intent['split']['requested'],
            $intent['split']['platform_share']['amount'], $intent['split']['netted']]);
        self::assertSame([], $this->shares($intent));
        self::assertSame(['open', '0'], [$this->receivables($vendor)[0]['status'], $this->receivables($vendor)[0]['collected']['amount']], 'no payee, nothing netted');
        self::assertSame(['10000', 'none', '-10300'], [$this->balance('custody:zar'), $this->balance('agent_clearing:zar'), $this->balance('split_revenue:zar')],
            'custody and revenue only (the receivable credited R3 of it earlier)');
        $id = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        self::assertSame([], $this->splits->refreshShares($this->op, $id));
        $fee = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op, ServiceRef::of('rankini_onboarding', 'ONB-3-A1'),
            Money::of(10000, 'ZAR'), TestProvider::NAME, $this->account, [], self::key('fee-page')));
        $page = $this->splits->startCollection($this->op, Id::of(IdType::PaymentIntent, $fee['payment_intent_id']), ['email' => 'payer@example.test']);
        self::assertSame(TestProvider::CHECKOUT_URL . $page['provider_reference'], $page['redirect_url'], 'no shares, and still a page to pay on, as Paystack gives');
        $again = fn (array $shares) => self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op, ServiceRef::of('rankini_onboarding', 'ONB-2-A1'),
            Money::of(10000, 'ZAR'), TestProvider::NAME, $this->account, $shares, self::key('fee-same-key')));
        self::assertSame($again([]), $again([]), 'idempotent');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $again([['payee_account_id' => Id::of(IdType::PayeeAccount, $vendor['payee_account_id']),
            'amount' => Money::of(7000, 'ZAR'), 'hold' => false]])), 'the same key with shares is another intent');

        self::assertSame('VALIDATION_FAILED', self::code(fn () => $this->splits->refund($this->op, $id, Money::of(10000, 'ZAR'), 'other', Money::of(5000, 'ZAR'),
            ['shr_01JV0000000000000000000001' => Money::of(5000, 'ZAR')], self::key('refund-0'))), 'there is no share to take a part from');
        $refund = $this->splits->refund($this->op, $id, Money::of(10000, 'ZAR'), 'other', Money::of(10000, 'ZAR'), [], self::key('refund-1'));
        self::valid($refund, 'payment/refund');
        self::assertSame('succeeded', $refund['status']);
        self::assertSame(['0', '-300'], [$this->balance('custody:zar'), $this->balance('split_revenue:zar')]);
    }

    public function testAProviderThatCannotSplitTakesOnlyPlatformOnlyCollections(): void
    {
        $plain = new PlainProvider($this->provider);
        $splits = new SplitCollections([TestProvider::NAME => $this->provider, PlainProvider::NAME => $plain], self::work(), $this->ledger, new RecordingAuthorization([
            'CREATE payee_account', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent', 'REFUND payment_intent']), $this, self::$clock);
        $vendor = $this->payee();
        $create = fn (array $shares, string $key) => self::in($this->op, fn (WorkTransaction $tx) => $splits->createIntent($tx, $this->op, ServiceRef::of('rankini_onboarding', 'ONB-1-A1'),
            Money::of(10000, 'ZAR'), PlainProvider::NAME, $this->account, $shares, self::key($key)));
        self::assertSame('SPLIT_NOT_SUPPORTED', self::code(fn () => $create([['payee_account_id' => Id::of(IdType::PayeeAccount, $vendor['payee_account_id']),
            'amount' => Money::of(7000, 'ZAR'), 'hold' => false]], 'plain-split')));

        $intent = $create([], 'plain-fee');
        self::assertSame($intent, $create([], 'plain-fee'), 'idempotent');
        $id = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $started = $splits->startCollection($this->op, $id, ['email' => 'payer@example.test']);
        self::assertNull($started['redirect_url'], 'the provider\'s plain collection');
        $this->provider->pay($started['provider_reference'], Money::of(10000, 'ZAR'), '2026-12-14T10:00:00Z');
        self::assertSame('verified', $splits->verify($this->op, $id)['status']);
        self::assertSame('10000', $this->balance('custody:zar'));

        self::assertSame('VALIDATION_FAILED', self::code(fn () => $splits->refund($this->op, $id, Money::of(10000, 'ZAR'), 'other', Money::of(10000, 'ZAR'), [], self::key('plain-refund'))),
            'a provider that cannot refund is refused before anything is recorded');
        self::assertSame([], self::in($this->op, fn (WorkTransaction $tx) => $splits->refunds($tx, $id)));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> a payee account for a new persona */
    private function payee(string $holder = 'Vendor A'): array
    {
        return $this->splits->createPayeeAccount($this->op, Id::generate(IdType::Persona), TestProvider::NAME, $this->account,
            ['kind' => 'bank_account', 'country' => 'ZA', 'holder_name' => $holder, 'bank_code' => '250655', 'account_number' => '62000000001'],
            self::key('payee-' . bin2hex(random_bytes(4))));
    }

    /** A split intent, collected by the payer and verified. @param list<array{0: array<string, mixed>, 1: int, 2: bool}> $shares @return array<string, mixed> */
    private function paid(int $amount, array $shares): array
    {
        $intent = self::in($this->op, fn (WorkTransaction $tx) => $this->splits->createIntent($tx, $this->op, ServiceRef::of('rankini_order', 'ORD-' . bin2hex(random_bytes(3))),
            Money::of($amount, 'ZAR'), TestProvider::NAME, $this->account, array_map(static fn (array $s): array => ['payee_account_id' => Id::of(IdType::PayeeAccount,
                $s[0]['payee_account_id']), 'amount' => Money::of($s[1], 'ZAR'), 'hold' => $s[2]], $shares), self::key('intent-' . bin2hex(random_bytes(4)))));
        $id = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $started = $this->splits->startCollection($this->op, $id, ['email' => 'payer@example.test']);
        $this->provider->pay($started['provider_reference'], Money::of($amount, 'ZAR'), '2026-12-14T10:00:00Z');

        return $this->splits->verify($this->op, $id);
    }

    /** @param array<string, mixed> $intent @return list<array<string, mixed>> */
    private function shares(array $intent): array
    {
        return self::in($this->op, fn (WorkTransaction $tx) => $this->splits->shares($tx, Id::of(IdType::PaymentIntent, $intent['payment_intent_id'])));
    }

    /** @param array<string, mixed> $payee @return list<array<string, mixed>> */
    private function receivables(array $payee): array
    {
        return self::in($this->op, fn (WorkTransaction $tx) => $this->splits->receivables($tx, Id::of(IdType::Persona, $payee['persona_id'])));
    }

    /** @param array<string, mixed> $intent */
    private function ref(array $intent): string
    {
        return (string) self::in($this->op, fn (WorkTransaction $tx) => $tx->connection()->query("SELECT provider_reference FROM ecommerce_payment_intents
            WHERE payment_intent_id = '{$intent['payment_intent_id']}'")->fetchColumn());
    }

    /** @param array<string, mixed> $payee */
    private function providerCode(array $payee): string
    {
        return (string) $payee['provider_code'];
    }

    /** @param array<string, mixed> $payee @return array<string, string> */
    private function books(array $payee): array
    {
        return ['custody' => $this->balance('custody:zar'), 'agent_clearing' => $this->balance('agent_clearing:zar'), 'revenue' => $this->balance('split_revenue:zar'),
            'share' => $this->balance('payee_share:' . strtolower($payee['payee_account_id']) . ':zar')];
    }

    private function balance(string $code): string
    {
        return self::in($this->op, function (WorkTransaction $tx) use ($code): string {
            $a = $this->ledger->accountByCode($tx, $code);

            return $a === null ? 'none' : $this->ledger->balances($tx, [$a['account_id']])[$a['account_id']]['net'];
        });
    }

    /** Idempotency keys are 16–128 characters: a readable name, padded. */
    private static function key(string $name): IdempotencyKey
    {
        return IdempotencyKey::of(str_pad($name, 16, '_'));
    }

    private static function operator(string $silo): SiloContext
    {
        return new SiloContext(SiloId::of($silo), Principal::service(Id::generate(IdType::ServicePrincipal)), Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['operator'], 'silo_main', new \DateTimeImmutable());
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
