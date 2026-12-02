<?php

// PT17 helper: one process sending a request at an agreed instant. Prints the resulting id or the error code.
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
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Order\Orders;
use SiloKit\Ecommerce\Payment\Payouts;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;
use SiloKit\Ecommerce\Tests\Doubles\RecordingAuthorization;
use SiloKit\Ecommerce\Wallet\Wallets;

[, $dsn, $user, $password, $operation, $json, $startAt] = $argv;
$a = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
$clock = new Fixture();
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
$policy = new RecordingAuthorization(['CREATE order', 'WITHDRAW payout', 'RELEASE escrow']);
$ledger = new Ledger($clock);
$wallets = new Wallets($ledger, $open, $clock);
$escrows = new Escrows($ledger, $wallets, $policy, $open, $clock);
$work = new PgSiloWork(new SiloTransaction(new PgConnections(['silo_main' => ['dsn' => $dsn, 'username' => $user, 'password' => $password]])), $clock);
$context = new SiloContext(SiloId::of($a['silo']), Principal::persona(Id::of(IdType::Person, $a['person']), Id::of(IdType::Persona, $a['persona'])),
    Id::generate(IdType::Request), Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low),
    ['buyer'], 'silo_main', new DateTimeImmutable());
$key = IdempotencyKey::of($a['key']);

time_sleep_until((float) $startAt);
try {
    echo $work->run($context, fn (WorkTransaction $tx): string => match ($operation) {
        'order' => (new Orders($escrows, $policy, $clock))->create($tx, $context, $a['request'], $key)['order_id'],
        'payout' => (new Payouts($ledger, $wallets, $policy, $open, $open, $clock))->request($tx, $context, $a['request'], $a['evidence'], $key)['payout_id'],
        'release' => $escrows->release($tx, $context, Id::of(IdType::Escrow, $a['escrow']), $a['command'], $a['evidence'], $key)['escrow_leg_id'],
    });
} catch (SiloKitException $e) {
    echo $e->errorCode->value;
} catch (Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage();
}
