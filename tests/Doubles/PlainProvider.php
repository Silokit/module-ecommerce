<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Doubles;

use SiloKit\Ecommerce\Payment\ProviderAdapter;
use SiloKit\Ecommerce\Payment\ProviderEvent;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;

/** A provider that only collects: no splits, no refunds, no payouts (D59's "any provider that collects"). It collects through the test provider. */
final class PlainProvider implements ProviderAdapter
{
    public const NAME = 'plain_test';

    public function __construct(private readonly TestProvider $inner)
    {
    }

    public function provider(): string
    {
        return self::NAME;
    }

    public function declaration(): array
    {
        $d = $this->inner->declaration();
        unset($d['split_collection'], $d['payout']);

        return ['provider' => self::NAME] + $d;
    }

    public function verify(string $rawBody, array $headers, string $secret, \DateTimeImmutable $now): array
    {
        return $this->inner->verify($rawBody, $headers, $secret, $now);
    }

    public function parse(string $rawBody): ProviderEvent
    {
        return $this->inner->parse($rawBody);
    }

    public function startCollection(array $intent): string
    {
        return $this->inner->startCollection($intent);
    }

    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus
    {
        return $this->inner->collectionStatus($providerAccountId, $providerReference);
    }
}
