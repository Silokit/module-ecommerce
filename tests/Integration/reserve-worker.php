<?php

// PT15 helper: one process reserving from a wallet at an agreed instant. Prints "ok" or the error code.
declare(strict_types=1);

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Core\Database\PgConnections;
use SiloKit\Core\Database\SiloTransaction;
use SiloKit\Core\Postgres\PgSiloWork;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Wallet\Wallets;

[, $dsn, $user, $password, $silo, $wallet, $amount, $currency, $startAt] = $argv;
$clock = new Fixture();
$wallets = new Wallets(new Ledger($clock), new class () implements FreezeCheck {
    public function blockingFreeze(\SiloKit\Contracts\Context\SiloContext $context, \SiloKit\Contracts\Security\FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }
}, $clock);
$work = new PgSiloWork(new SiloTransaction(new PgConnections(['silo_main' => ['dsn' => $dsn, 'username' => $user, 'password' => $password]])), $clock);
$context = Fixture::context($silo);
time_sleep_until((float) $startAt);
try {
    $work->run($context, fn (WorkTransaction $tx) => $wallets->reserve($tx, $context, Id::of(IdType::Wallet, $wallet), Money::of((int) $amount, $currency), Id::generate(IdType::Operation)));
    echo 'ok';
} catch (SiloKitException $e) {
    echo $e->errorCode->value;
} catch (\Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage();
}
