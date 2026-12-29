<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Core\Database\Migrator;
use SiloKit\Core\Database\PgConnections;
use SiloKit\Core\Database\SiloTransaction;
use SiloKit\Core\Postgres\PgSiloWork;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;

/**
 * Real PostgreSQL: a throwaway Silo database with Core's Silo migrations, then this module's in its
 * own namespace (as Operations::migrateSiloModule() runs them), and an application role WITHOUT
 * superuser or BYPASSRLS. Tests act only through that role and Core's PgSiloWork.
 */
#[Group('pgsql')]
abstract class PgTestCase extends TestCase
{
    protected static ?\PDO $admin = null;
    protected static string $db;
    protected static string $role;
    protected static string $password;
    protected static Fixture $clock;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('SILOKIT_TEST_PG_DSN');
        if ($dsn === false || $dsn === '') {
            if (getenv('SILOKIT_REQUIRE_PG') === '1') {
                self::fail('SILOKIT_REQUIRE_PG is set but SILOKIT_TEST_PG_DSN is not.');
            }
            self::markTestSkipped('PostgreSQL integration tests need SILOKIT_TEST_PG_DSN.');
        }
        $suffix = bin2hex(random_bytes(4));
        self::$db = "silokit_ecom_{$suffix}";
        self::$role = "silokit_ecomapp_{$suffix}";
        self::$password = bin2hex(random_bytes(12));
        $root = self::connect($dsn);
        $root->exec('CREATE DATABASE ' . self::$db);
        $root->exec('CREATE ROLE ' . self::$role . " LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD '" . self::$password . "'");

        self::$admin = self::connect(self::withDb($dsn, self::$db));
        $core = \dirname(__DIR__, 2) . '/vendor/silokit/module-core/database/migrations/silo';
        (new Migrator())->migrate(self::$admin, $core);
        (new Migrator())->migrate(self::$admin, \dirname(__DIR__, 2) . '/database/migrations/silo', 'module:ecommerce');
        self::$admin->exec('GRANT USAGE ON SCHEMA public TO ' . self::$role);
        self::$admin->exec('GRANT SELECT, INSERT ON ALL TABLES IN SCHEMA public TO ' . self::$role);
        self::$admin->exec('GRANT UPDATE (status) ON ecommerce_accounts TO ' . self::$role);
        self::$admin->exec('GRANT UPDATE ON ecommerce_authorization_balances, ecommerce_reservations, ecommerce_escrows, ecommerce_escrow_legs, ecommerce_evidence, ecommerce_disputes, ecommerce_payment_intents, ecommerce_webhook_events, ecommerce_orders, ecommerce_products, ecommerce_reconciliation_runs, ecommerce_payouts, ecommerce_provider_reversals, ecommerce_payee_accounts, ecommerce_split_shares, ecommerce_receivables, ecommerce_receivable_nettings, ecommerce_split_refunds, ecommerce_supplier_payouts, ecommerce_payout_nettings, ecommerce_payer_accounts TO ' . self::$role);
        self::$admin->exec('GRANT UPDATE (collection_status, collection_journal_id, platform_wallet_id) ON ecommerce_fee_entitlements TO ' . self::$role);
        self::$admin->exec('GRANT UPDATE ON silokit_outbox_messages TO ' . self::$role);
        self::$clock = new Fixture();
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$db)) {
            return;
        }
        self::$admin = null;
        $root = self::connect((string) getenv('SILOKIT_TEST_PG_DSN'));
        $root->exec('DROP DATABASE IF EXISTS ' . self::$db . ' WITH (FORCE)');
        $root->exec('DROP ROLE IF EXISTS ' . self::$role);
    }

    protected static function work(): PgSiloWork
    {
        $dsn = self::withDb((string) getenv('SILOKIT_TEST_PG_DSN'), self::$db);

        return new PgSiloWork(new SiloTransaction(new PgConnections(['silo_main' => ['dsn' => $dsn, 'username' => self::$role, 'password' => self::$password]])), self::$clock);
    }

    /**
     * @template T
     * @param callable(WorkTransaction): T $fn
     * @return T
     */
    protected static function in(SiloContext $context, callable $fn): mixed
    {
        return self::work()->run($context, $fn);
    }

    protected static function connect(string $dsn): \PDO
    {
        return new \PDO($dsn, (string) getenv('SILOKIT_TEST_PG_USER'), (string) getenv('SILOKIT_TEST_PG_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    }

    protected static function withDb(string $dsn, string $db): string
    {
        return preg_match('/dbname=[^;]*/', $dsn) === 1 ? (string) preg_replace('/dbname=[^;]*/', "dbname={$db}", $dsn) : "{$dsn};dbname={$db}";
    }
}
