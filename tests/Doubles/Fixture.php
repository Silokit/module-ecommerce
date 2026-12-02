<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Doubles;

use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;

/** Test contexts and a settable clock. Production contexts come only from Core's resolver. */
final class Fixture implements Clock
{
    public \DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new \DateTimeImmutable('2026-12-02T10:00:00Z');
    }

    public function now(): Timestamp
    {
        return Timestamp::fromDateTime($this->now);
    }

    /** @param list<string> $roles */
    public static function context(string $silo, array $roles = ['finance'], string $connection = 'silo_main'): SiloContext
    {
        return new SiloContext(SiloId::of($silo), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)),
            Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), $roles, $connection, new \DateTimeImmutable());
    }
}
