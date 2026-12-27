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
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Wallet\Wallets;

/** Spec 6.4, 6.9; proof test PT15. */
final class WalletPgTest extends PgTestCase implements FreezeCheck
{
    private Ledger $ledger;
    private Wallets $wallets;
    private SiloContext $ctx;
    private string $custody;
    private string $payouts;
    private array $wallet;
    /** @var string|null|\Throwable what blockingFreeze answers */
    public mixed $freeze = null;

    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        if ($this->freeze instanceof \Throwable) {
            throw $this->freeze;
        }

        return $scope === FreezeScope::Wallet && $targetRef === ($this->wallet['wallet_id'] ?? null) ? $this->freeze : null;
    }

    protected function setUp(): void
    {
        $this->ledger = new Ledger(self::$clock);
        $this->wallets = new Wallets($this->ledger, $this, self::$clock);
        $this->ctx = Fixture::context('SILO-W' . strtoupper(bin2hex(random_bytes(3))));
        $this->custody = $this->tx(fn (WorkTransaction $tx) => $this->ledger->openAccount($tx, $this->ctx, 'custody', 'asset', 'custody', Currency::of('ZAR')))['account_id'];
        $this->payouts = $this->tx(fn (WorkTransaction $tx) => $this->ledger->openAccount($tx, $this->ctx, 'payout_clearing', 'liability', 'clearing', Currency::of('ZAR')))['account_id'];
        $this->wallet = $this->tx(fn (WorkTransaction $tx) => $this->wallets->open($tx, $this->ctx, Id::generate(IdType::Persona), Currency::of('ZAR')));
        $this->fund(1000);
    }

    private function tx(callable $fn): mixed
    {
        return self::in($this->ctx, $fn);
    }

    private function fund(int $minor, string $ref = 'pay_1'): void
    {
        $this->tx(fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->ctx, JournalCommand::fromContract([
            'transaction_ref' => ['type' => 'payment', 'id' => $ref], 'description' => 'funds in',
            'lines' => [['account_id' => $this->custody, 'direction' => 'debit', 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR']],
                ['account_id' => $this->wallet['available_account_id'], 'direction' => 'credit', 'amount' => ['amount' => (string) $minor, 'currency' => 'ZAR']]],
            'reverses_journal_id' => null, 'fx' => null])));
    }

    private function walletId(): Id
    {
        return Id::of(IdType::Wallet, $this->wallet['wallet_id']);
    }

    private function reserve(int $minor, ?Id $op = null): array
    {
        $op ??= Id::generate(IdType::Operation);

        return $this->tx(fn (WorkTransaction $tx) => $this->wallets->reserve($tx, $this->ctx, $this->walletId(), Money::of($minor, 'ZAR'), $op));
    }

    private function balances(): array
    {
        return $this->tx(fn (WorkTransaction $tx) => $this->wallets->projection($tx, $this->ctx, $this->walletId()))['balances'];
    }

    private static function code(callable $fn): ?ErrorCode
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode;
        }

        return null;
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        self::assertTrue($v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}")->isValid(), $schema . ': ' . json_encode($doc));
    }

    public function testReserveReleaseAndConsumeMoveMoneyThroughTheLedger(): void
    {
        $owner = Id::of(IdType::Persona, $this->wallet['owner_persona_id']);
        self::assertSame($this->wallet, $this->tx(fn (WorkTransaction $tx) => $this->wallets->open($tx, $this->ctx, $owner, Currency::of('ZAR'))), 'one wallet per persona and currency');

        $a = $this->reserve(300);
        self::valid($a, 'schemas/wallet/reservation.schema.json');
        self::assertSame(['active', ['available' => '700', 'reserved' => '300', 'frozen' => '0']], [$a['status'], $this->balances()]);

        $b = $this->reserve(200);
        $released = $this->tx(fn (WorkTransaction $tx) => $this->wallets->release($tx, $this->ctx, Id::of(IdType::Operation, $a['operation_id'])));
        $consumed = $this->tx(fn (WorkTransaction $tx) => $this->wallets->consume($tx, $this->ctx, Id::of(IdType::Operation, $b['operation_id']), Id::of(IdType::Account, $this->payouts)));
        self::assertSame(['released', 'consumed'], [$released['status'], $consumed['status']]);
        self::assertSame(['available' => '800', 'reserved' => '0', 'frozen' => '0'], $this->balances());

        $p = $this->tx(fn (WorkTransaction $tx) => $this->wallets->projection($tx, $this->ctx, $this->walletId()));
        self::valid($p, 'schemas/wallet/projection.schema.json');
        self::assertSame('reconciled', $p['reconciliation_status']);
        foreach ([fn () => $this->tx(fn (WorkTransaction $tx) => $this->wallets->release($tx, $this->ctx, Id::of(IdType::Operation, $a['operation_id']))),
            fn () => $this->tx(fn (WorkTransaction $tx) => $this->wallets->consume($tx, $this->ctx, Id::of(IdType::Operation, $a['operation_id']), Id::of(IdType::Account, $this->payouts)))] as $again) {
            self::assertSame(ErrorCode::InvalidTransition, self::code($again), 'a reservation settles once');
        }
        self::assertSame(ErrorCode::ValidationFailed, self::code(fn () => $this->tx(fn (WorkTransaction $tx) => $this->wallets->consume($tx, $this->ctx,
            Id::of(IdType::Operation, $this->reserve(1)['operation_id']), Id::of(IdType::Account, $this->wallet['available_account_id'])))), 'consumed money leaves the wallet');
        self::assertSame([], $this->tx(fn (WorkTransaction $tx) => $this->wallets->discrepancies($tx)));
    }

    /** D68: money in a wallet, available or reserved, blocks a PERSON erasure (guard no_unsettled_funds). */
    public function testAWalletWithMoneyBlocksErasure(): void
    {
        $finances = new \SiloKit\Ecommerce\Erasure\PersonFinances(self::work());
        $owner = $this->wallet['owner_persona_id'];
        $this->reserve(300);
        self::assertSame(1000, $this->tx(static fn (WorkTransaction $tx) => $finances->position($tx, $owner))['wallet_minor'], '700 available and 300 reserved');
        self::assertTrue($finances->hasUnsettledFundsFor($this->ctx, [Id::of(IdType::Persona, $owner)]));
        self::assertFalse($finances->hasUnsettledFundsFor($this->ctx, [Id::generate(IdType::Persona)]));
    }

    public function testNoOverdraftNoWrongCurrencyAndRetriesAreIdempotent(): void
    {
        self::assertSame(ErrorCode::InsufficientFunds, self::code(fn () => $this->reserve(1001)));
        self::assertSame(ErrorCode::CurrencyMismatch, self::code(fn () => $this->tx(fn (WorkTransaction $tx) => $this->wallets->reserve($tx, $this->ctx, $this->walletId(), Money::of(5, 'USD'), Id::generate(IdType::Operation)))));
        $op = Id::generate(IdType::Operation);
        $first = $this->reserve(400, $op);
        self::assertSame($first, $this->reserve(400, $op), 'a retried reservation is the same reservation');
        self::assertSame(ErrorCode::IdempotencyConflict, self::code(fn () => $this->reserve(401, $op)));
        self::assertSame('600', $this->balances()['available'], 'reserved once');
    }

    public function testAFrozenWalletCantSpendAndAnUnanswerableFreezeCheckStopsMoney(): void
    {
        $this->freeze = 'frz_' . str_repeat('A', 26);
        self::assertSame(ErrorCode::Frozen, self::code(fn () => $this->reserve(10)));
        self::assertSame(['available' => '0', 'reserved' => '0', 'frozen' => '1000'], $this->balances());

        $this->freeze = new SiloKitException(ErrorCode::Frozen, 'Freeze status cannot be verified');
        self::assertSame(ErrorCode::Frozen, self::code(fn () => $this->reserve(10)));
        self::assertSame('1000', $this->balances()['frozen'], 'a projection that cannot check freezes shows them frozen');
        $this->freeze = null;
        self::assertSame('1000', $this->balances()['available']);
    }

    public function testTheDatabaseKeepsAuthorizationBalancesHonest(): void
    {
        $available = $this->wallet['available_account_id'];
        $r = $this->reserve(10)['operation_id'];
        foreach (["UPDATE ecommerce_authorization_balances SET spendable = 999999 WHERE account_id = '{$available}'",
            "UPDATE ecommerce_reservations SET amount_minor = 1 WHERE operation_id = '{$r}'",
            "UPDATE ecommerce_reservations SET status = 'released', settled_journal_id = journal_id, settled_at = now() WHERE operation_id = '{$r}'",
            "INSERT INTO ecommerce_reservations (operation_id, wallet_id, amount_minor, currency, journal_id) SELECT '" . Id::generate(IdType::Operation)->value . "', '{$this->wallet['wallet_id']}', 5, 'ZAR', journal_id FROM ecommerce_journals WHERE transaction_type = 'payment'",
            "UPDATE ecommerce_wallets SET owner_persona_id = owner_persona_id"] as $sql) {
            try {
                $this->tx(fn (WorkTransaction $tx) => $tx->connection()->exec($sql));
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Allowed: {$sql}");
        }
        // Code that skips reserve() and its lock still can't overdraw: the balance can't go below zero.
        try {
            $this->tx(fn (WorkTransaction $tx) => $this->ledger->post($tx, $this->ctx, JournalCommand::fromContract([
                'transaction_ref' => ['type' => 'rogue', 'id' => 'r1'], 'description' => 'bypass',
                'lines' => [['account_id' => $available, 'direction' => 'debit', 'amount' => ['amount' => '991', 'currency' => 'ZAR']],
                    ['account_id' => $this->payouts, 'direction' => 'credit', 'amount' => ['amount' => '991', 'currency' => 'ZAR']]],
                'reverses_journal_id' => null, 'fx' => null])));
            $allowed = true;
        } catch (\PDOException) {
            $allowed = false;
        }
        self::assertFalse($allowed, 'overdrawn without reserve()');
        self::assertSame('990', $this->balances()['available']);
        self::assertSame([], $this->tx(fn (WorkTransaction $tx) => $this->wallets->discrepancies($tx)));
    }

    /** PT15: eight processes reserve 300 each, at the same instant, from 1000. Exactly three succeed. */
    public function testConcurrentSpendingCannotOverdrawOrDoubleReserve(): void
    {
        $dsn = self::withDb((string) getenv('SILOKIT_TEST_PG_DSN'), self::$db);
        $startAt = (string) (microtime(true) + 1.5);
        $procs = [];
        for ($i = 0; $i < 8; ++$i) {
            $procs[] = proc_open([PHP_BINARY, __DIR__ . '/reserve-worker.php', $dsn, self::$role, self::$password, $this->ctx->siloId->value,
                $this->wallet['wallet_id'], '300', 'ZAR', $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outs[] = $pipes;
        }
        $results = [];
        foreach ($procs as $i => $p) {
            $results[] = trim((string) stream_get_contents($outs[$i][1])) . trim((string) stream_get_contents($outs[$i][2]));
            proc_close($p);
        }
        sort($results);
        self::assertSame([...array_fill(0, 5, 'INSUFFICIENT_FUNDS'), 'ok', 'ok', 'ok'], $results);
        self::assertSame(['available' => '100', 'reserved' => '900', 'frozen' => '0'], $this->balances());
        self::assertSame([], $this->tx(fn (WorkTransaction $tx) => $this->wallets->discrepancies($tx)));
    }
}
