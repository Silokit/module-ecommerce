<?php

// D58 helper: one process requesting a supplier payout at an agreed instant. Prints the payout id or the error code.
declare(strict_types=1);

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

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
use SiloKit\Contracts\Recovery\RecoveryPause;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Core\Database\PgConnections;
use SiloKit\Core\Database\SiloTransaction;
use SiloKit\Core\Postgres\PgSiloWork;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Payment\Payouts;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\SupplierPayouts;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

[, $dsn, $user, $password, $json, $startAt] = $argv;
$a = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
$clock = new Fixture();
$clock->now = new DateTimeImmutable('2026-12-14T10:00:00Z');
$open = new class () implements FreezeCheck, RecoveryPause {
    public function blockingFreeze(SiloContext $context, FreezeScope $scope, string $targetRef): ?string
    {
        return null;
    }

    public function paused(SiloId $siloId, string $operation): bool
    {
        return false;
    }
};
$policy = new RecordingAuthorization(['PAY_SUPPLIER payout']);
$ledger = new Ledger($clock);
$work = new PgSiloWork(new SiloTransaction(new PgConnections(['silo_main' => ['dsn' => $dsn, 'username' => $user, 'password' => $password]])), $clock);
$provider = new TestProvider();
$splits = new SplitCollections([TestProvider::NAME => $provider], $work, $ledger, $policy, $open, $clock);
$payouts = new SupplierPayouts([TestProvider::NAME => $provider], $work, $ledger, $policy, $open, $open, $clock, $splits,
    new Payouts($ledger, new Wallets($ledger, $open, $clock), $policy, $open, $open, $clock, $splits));
$operator = new SiloContext(SiloId::of($a['silo']), Principal::service(Id::of(IdType::ServicePrincipal, $a['principal'])), Id::generate(IdType::Request),
    Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), ['operator'], 'silo_main', new DateTimeImmutable());

time_sleep_until((float) $startAt);
try {
    echo $work->run($operator, fn (WorkTransaction $tx): string => $payouts->request($tx, $operator, $a['request'], $a['evidence'], IdempotencyKey::of($a['key']))['payout_id']);
} catch (SiloKitException $e) {
    echo $e->errorCode->value;
}
