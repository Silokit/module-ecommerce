<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use Opis\JsonSchema\Validator;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Spec 12.2.2 / PT22: money stays off after a restore until the books, wallets, escrows and provider agree. */
final class ReconciliationPgTest extends PgTestCase implements FreezeCheck
{
    private TestProvider $provider;
    private Escrows $escrows;
    private PaymentIntents $intents;
    private Reconciler $reconciler;
    private SiloContext $ctx;
    private Id $account;

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    protected function setUp(): void
    {
        $ledger = new Ledger(self::$clock);
        $wallets = new Wallets($ledger, $this, self::$clock);
        $policy = new RecordingAuthorization(['CREATE escrow', 'CREATE payment_intent', 'RECEIVE_WEBHOOK payment_intent', 'RELEASE escrow', 'REFUND escrow']);
        $this->escrows = new Escrows($ledger, $wallets, $policy, $this, self::$clock);
        $this->provider = new TestProvider();
        $this->intents = new PaymentIntents([TestProvider::NAME => $this->provider], $this->escrows, $policy, self::$clock);
        $this->ctx = Fixture::context('SILO-R' . strtoupper(bin2hex(random_bytes(3))));
        $this->reconciler = new Reconciler(self::work(), $this->intents, $wallets, fn (SiloId $s): SiloContext => Fixture::context($s->value, ['reconciler']), self::$clock);
        $this->account = Id::generate(IdType::ProviderAccount);
    }

    private function tx(callable $fn): mixed
    {
        return self::in($this->ctx, $fn);
    }

    /** @return array{0: string, 1: string, 2: string} escrow, intent, provider reference: funded and held */
    private function funded(int $minor = 10000): array
    {
        $e = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, Id::generate(IdType::Persona), Id::generate(IdType::Persona), Money::of($minor, 'ZAR')));
        $i = $this->tx(fn (WorkTransaction $tx) => $this->intents->create($tx, $this->ctx, Id::of(IdType::Escrow, $e['escrow_id']), TestProvider::NAME, $this->account));
        $ref = $this->provider->startCollection($i);
        $this->tx(fn (WorkTransaction $tx) => $this->intents->submitted($tx, $this->ctx, Id::of(IdType::PaymentIntent, $i['payment_intent_id']), $ref));
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::of($minor, 'ZAR'), '2026-12-02T10:00:00Z', true);
        $this->intents->verify(self::work(), $this->ctx, Id::of(IdType::PaymentIntent, $i['payment_intent_id']));

        return [$e['escrow_id'], $i['payment_intent_id'], $ref];
    }

    private function release(string $escrowId, int $minor): void
    {
        $version = $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $escrowId)))['version'];
        $ev = ['operation' => 'release', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->ctx->siloId->value,
            'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T10:00:00Z', 'source' => 'internal_ledger',
            'submitted_by' => 'test', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', 'k'), 'escrow_id' => $escrowId,
            'funding_verified' => true, 'sufficient_held_amount' => true, 'delivery_or_dispute_condition' => 'delivery_confirmed', 'condition_ref' => 'd',
            'active_freeze' => false, 'unresolved_provider_outcome' => false];
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->release($tx, $this->ctx, Id::of(IdType::Escrow, $escrowId),
            ['amount' => $ev['amount'], 'evidence_id' => $ev['evidence_id'], 'reason' => 'r', 'expected_version' => $version], $ev, IdempotencyKey::of(bin2hex(random_bytes(10)))));
    }

    private function reconcile(): array
    {
        return $this->reconciler->reconcile($this->ctx->siloId);
    }

    /** As the owner, with triggers off: how a bad restore or a hand edit could leave the data. */
    private static function tamper(string $sql): void
    {
        self::$admin->exec("BEGIN; SET LOCAL session_replication_role = replica; {$sql}; COMMIT;");
    }

    public function testHealthyBooksPassEveryRunAndEachRunIsRecorded(): void
    {
        [$escrow] = $this->funded();
        $this->release($escrow, 4000);
        self::assertSame(['ledger_reconciliation' => true, 'provider_reconciliation' => true, 'financial_integrity' => true], $this->reconcile());

        $runs = self::$admin->query("SELECT reconciliation_id, silo_id, type, status, started_at, completed_at, discrepancies FROM ecommerce_reconciliation_runs
            WHERE silo_id = '{$this->ctx->siloId->value}' ORDER BY type")->fetchAll();
        self::assertSame(['escrow', 'ledger_integrity', 'provider', 'wallet_projection'], array_column($runs, 'type'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        foreach ($this->reconciler->run(Fixture::context($this->ctx->siloId->value)) as $run) {
            self::assertTrue($v->validate(json_decode((string) json_encode($run)), 'https://silokit.local/contracts/schemas/payment/reconciliation-run.schema.json')->isValid(), json_encode($run));
        }
    }

    public function testTheProviderMustStillAgreeAndUnknownOutcomesMustBeResolved(): void
    {
        [, , $ref] = $this->funded();
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::of(9000, 'ZAR'), '2026-12-02T10:00:00Z', true);
        self::assertSame(['ledger_reconciliation' => true, 'provider_reconciliation' => false, 'financial_integrity' => true], $this->reconcile());
        $this->provider->collections[$ref] = new ProviderStatus('pending', $this->account->value, $ref, Money::of(10000, 'ZAR'), null, false);
        self::assertFalse($this->reconcile()['provider_reconciliation'], 'verified here, but the provider no longer says collected');
        $this->provider->collections[$ref] = new ProviderStatus('collected', $this->account->value, $ref, Money::of(10000, 'ZAR'), '2026-12-02T10:00:00Z', true);
        self::assertTrue($this->reconcile()['provider_reconciliation']);

        [$e3, $i3] = (function () {
            $e = $this->tx(fn (WorkTransaction $tx) => $this->escrows->create($tx, $this->ctx, Id::generate(IdType::Persona), Id::generate(IdType::Persona), Money::of(300, 'ZAR')));
            $i = $this->tx(fn (WorkTransaction $tx) => $this->intents->create($tx, $this->ctx, Id::of(IdType::Escrow, $e['escrow_id']), TestProvider::NAME, $this->account));
            $ref = $this->provider->startCollection($i);
            $this->tx(fn (WorkTransaction $tx) => $this->intents->submitted($tx, $this->ctx, Id::of(IdType::PaymentIntent, $i['payment_intent_id']), $ref));
            $this->provider->collections[$ref] = new ProviderStatus('unknown', $this->account->value, $ref, null, null, false); // this collection only
            $this->intents->verify(self::work(), $this->ctx, Id::of(IdType::PaymentIntent, $i['payment_intent_id']));

            return [$e['escrow_id'], $i['payment_intent_id']];
        })();
        self::assertSame('unknown', self::$admin->query("SELECT status FROM ecommerce_payment_intents WHERE payment_intent_id = '{$i3}'")->fetchColumn());
        self::assertFalse($this->reconcile()['provider_reconciliation'], 'an unknown outcome blocks money');
        $ref3 = (string) self::$admin->query("SELECT provider_reference FROM ecommerce_payment_intents WHERE payment_intent_id = '{$i3}'")->fetchColumn();
        $this->provider->collections[$ref3] = new ProviderStatus('collected', $this->account->value, $ref3, Money::of(300, 'ZAR'), '2026-12-02T10:00:00Z', true);
        self::assertSame(['ledger_reconciliation' => true, 'provider_reconciliation' => true, 'financial_integrity' => true], $this->reconcile(), 'reconciliation resolved it');
        self::assertSame('HELD', $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $e3)))['state']);
    }

    public function testDamageFromABadRestoreIsFoundAndKeepsMoneyOff(): void
    {
        [$escrow] = $this->funded();
        $this->release($escrow, 4000);
        self::assertTrue($this->reconcile()['financial_integrity']);

        $line = self::$admin->query("SELECT l.journal_id, l.line_no FROM ecommerce_journal_lines l JOIN ecommerce_journals j USING (journal_id)
            WHERE j.silo_id = '{$this->ctx->siloId->value}' AND j.transaction_type = 'escrow_leg_settle' ORDER BY l.line_no DESC LIMIT 1")->fetch();
        self::tamper("DELETE FROM ecommerce_journal_lines WHERE journal_id = '{$line['journal_id']}' AND line_no = {$line['line_no']}");
        $r = $this->reconcile();
        self::assertSame([false, false], [$r['ledger_reconciliation'], $r['financial_integrity']], 'a half journal is caught');
        $found = json_decode((string) self::$admin->query("SELECT discrepancies FROM ecommerce_reconciliation_runs WHERE silo_id = '{$this->ctx->siloId->value}'
            AND status = 'failed' ORDER BY completed_at DESC, type LIMIT 4")->fetchColumn(), true);
        self::assertNotEmpty($found);
    }

    public function testEscrowAndWalletDriftAreFound(): void
    {
        [$escrow] = $this->funded();
        $this->release($escrow, 4000);
        self::tamper("UPDATE ecommerce_escrows SET held = 7000, released = 3000 WHERE escrow_id = '{$escrow}'");
        self::tamper("UPDATE ecommerce_authorization_balances SET spendable = spendable + 1 WHERE silo_id = '{$this->ctx->siloId->value}'");
        $runs = array_column($this->reconciler->run(Fixture::context($this->ctx->siloId->value)), null, 'type');
        self::assertSame(['passed', 'failed', 'failed', 'passed'], [$runs['ledger_integrity']['status'], $runs['wallet_projection']['status'], $runs['escrow']['status'], $runs['provider']['status']]);
        self::assertSame([['amount' => '6000', 'currency' => 'ZAR'], ['amount' => '7000', 'currency' => 'ZAR']],
            [$runs['escrow']['discrepancies'][0]['expected'], $runs['escrow']['discrepancies'][0]['actual']]);
        self::assertFalse($this->reconcile()['financial_integrity']);
    }

    public function testIfReconciliationCannotRunMoneyStaysOff(): void
    {
        $broken = new Reconciler(self::work(), $this->intents, new Wallets(new Ledger(self::$clock), $this, self::$clock),
            fn (SiloId $s): SiloContext => throw new \RuntimeException('no principal'), self::$clock);
        self::assertSame(['ledger_reconciliation' => false, 'provider_reconciliation' => false, 'financial_integrity' => false], $broken->reconcile($this->ctx->siloId));
    }

    /** @return array{0: Ledger, 1: string} a ledger and a posted journal on two plain accounts */
    private function plainJournal(string $ref): array
    {
        $ledger = new Ledger(self::$clock);
        [$a, $b] = $this->tx(fn (WorkTransaction $tx) => [
            $ledger->ensureAccount($tx, $this->ctx, 'x_cash', 'asset', 'custody', \SiloKit\Contracts\Money\Currency::of('ZAR'))['account_id'],
            $ledger->ensureAccount($tx, $this->ctx, 'x_owed', 'liability', 'payable', \SiloKit\Contracts\Money\Currency::of('ZAR'))['account_id']]);
        $j = $this->tx(fn (WorkTransaction $tx) => $ledger->post($tx, $this->ctx, \SiloKit\Ecommerce\Ledger\JournalCommand::fromContract([
            'transaction_ref' => ['type' => 'adjust', 'id' => $ref], 'description' => 'x', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $a, 'direction' => 'debit', 'amount' => ['amount' => '500', 'currency' => 'ZAR']],
                ['account_id' => $b, 'direction' => 'credit', 'amount' => ['amount' => '500', 'currency' => 'ZAR']]]])));

        return [$ledger, $j['journal_id']];
    }

    public function testEachKindOfLedgerDamageIsFoundOnItsOwn(): void
    {
        [, $emptied] = $this->plainJournal('e1');
        self::tamper("DELETE FROM ecommerce_journal_lines WHERE journal_id = '{$emptied}'"); // no lines: balanced, but not a journal
        self::assertFalse($this->reconcile()['ledger_reconciliation'], 'a journal without lines');
        self::tamper("INSERT INTO ecommerce_journal_lines (silo_id, journal_id, line_no, account_id, direction, amount_minor, currency)
            SELECT j.silo_id, j.journal_id, n, a.account_id, d, 500, 'ZAR' FROM ecommerce_journals j,
            (VALUES (1, 'x_cash', 'debit'), (2, 'x_owed', 'credit')) v(n, code, d) JOIN ecommerce_accounts a ON a.code = v.code AND a.silo_id = '{$this->ctx->siloId->value}'
            WHERE j.journal_id = '{$emptied}'");
        self::assertTrue($this->reconcile()['ledger_reconciliation'], 'repaired');

        [, $skewed] = $this->plainJournal('e2');
        self::tamper("UPDATE ecommerce_journal_lines SET amount_minor = 499 WHERE journal_id = '{$skewed}' AND line_no = 1"); // two lines, unbalanced
        self::assertFalse($this->reconcile()['ledger_reconciliation'], 'an unbalanced journal');
    }

    public function testARefundWhoseOutcomeIsUnknownKeepsMoneyOff(): void
    {
        [$escrow, $intent] = $this->funded();
        $version = $this->tx(fn (WorkTransaction $tx) => $this->escrows->escrow($tx, Id::of(IdType::Escrow, $escrow)))['version'];
        $ev = ['operation' => 'refund', 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $this->ctx->siloId->value,
            'amount' => ['amount' => '2000', 'currency' => 'ZAR'], 'collected_at' => '2026-12-02T10:00:00Z', 'source' => 'internal_ledger',
            'submitted_by' => 'test', 'independent_approver' => null, 'policy_decision_id' => Id::generate(IdType::Decision)->value,
            'audit_id' => Id::generate(IdType::Audit)->value, 'idempotency_key_hash' => 'sha256:' . hash('sha256', 'r'), 'payment_intent_id' => $intent,
            'source_funds' => 'escrow_held', 'original_collection_verified' => true, 'sufficient_refundable_amount' => true,
            'destination_is_original_payer' => true, 'alternative_destination_approval' => null, 'blocked_by_reversal' => false,
            'active_freeze' => false, 'unresolved_provider_outcome' => false];
        $leg = $this->tx(fn (WorkTransaction $tx) => $this->escrows->refund($tx, $this->ctx, Id::of(IdType::Escrow, $escrow),
            ['amount' => $ev['amount'], 'evidence_id' => $ev['evidence_id'], 'reason' => 'r', 'expected_version' => $version], $ev, IdempotencyKey::of(bin2hex(random_bytes(10)))));
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->legOutcome($tx, $this->ctx, Id::of(IdType::EscrowLeg, $leg['escrow_leg_id']), 'unknown'));
        self::assertSame(['ledger_reconciliation' => true, 'provider_reconciliation' => false, 'financial_integrity' => true], $this->reconcile());
        $this->tx(fn (WorkTransaction $tx) => $this->escrows->legOutcome($tx, $this->ctx, Id::of(IdType::EscrowLeg, $leg['escrow_leg_id']), 'succeeded', 'refund-1'));
        self::assertTrue($this->reconcile()['provider_reconciliation']);
    }

    public function testWalletDriftAloneMeansNoFinancialIntegrity(): void
    {
        [$escrow] = $this->funded();
        $this->release($escrow, 4000);
        self::tamper("UPDATE ecommerce_authorization_balances SET spendable = spendable + 1 WHERE silo_id = '{$this->ctx->siloId->value}'");
        self::assertSame(['ledger_reconciliation' => true, 'provider_reconciliation' => true, 'financial_integrity' => false], $this->reconcile());
    }

    public function testAReversalThatNoLongerMirrorsItsOriginalIsFound(): void
    {
        $ledger = new Ledger(self::$clock);
        [$a, $b] = $this->tx(fn (WorkTransaction $tx) => [
            $ledger->openAccount($tx, $this->ctx, 'x_cash', 'asset', 'custody', \SiloKit\Contracts\Money\Currency::of('ZAR'))['account_id'],
            $ledger->openAccount($tx, $this->ctx, 'x_owed', 'liability', 'payable', \SiloKit\Contracts\Money\Currency::of('ZAR'))['account_id']]);
        $j = $this->tx(fn (WorkTransaction $tx) => $ledger->post($tx, $this->ctx, \SiloKit\Ecommerce\Ledger\JournalCommand::fromContract([
            'transaction_ref' => ['type' => 'adjust', 'id' => 'a1'], 'description' => 'x', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $a, 'direction' => 'debit', 'amount' => ['amount' => '500', 'currency' => 'ZAR']],
                ['account_id' => $b, 'direction' => 'credit', 'amount' => ['amount' => '500', 'currency' => 'ZAR']]]])));
        $r = $this->tx(fn (WorkTransaction $tx) => $ledger->reverse($tx, $this->ctx, Id::of(IdType::Journal, $j['journal_id']), 'mistake'));
        self::assertTrue($this->reconcile()['ledger_reconciliation']);
        self::tamper("UPDATE ecommerce_journal_lines SET amount_minor = 400 WHERE journal_id = '{$r['journal_id']}'"); // still balanced, no longer a mirror
        self::assertFalse($this->reconcile()['ledger_reconciliation']);
    }
}
