<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * One payment provider (spec 6.1, 6.7). Every adapter declares what counts as confirmation, final
 * settlement and remaining reversal risk (contracts payment/provider-adapter-declaration). Provider
 * calls (startCollection, collectionStatus) happen outside any database transaction.
 */
interface ProviderAdapter
{
    public function provider(): string;

    /** @return array<string, mixed> contracts payment/provider-adapter-declaration */
    public function declaration(): array;

    /**
     * The provider's signature over the raw bytes, and replay protection.
     *
     * @param array<string, string> $headers lower-cased names
     * @return array{signature: string, replay_protection: string} each passed | failed | not_supported
     */
    public function verify(string $rawBody, array $headers, string $secret, \DateTimeImmutable $now): array;

    /** @throws \InvalidArgumentException when the body is not one of this provider's events */
    public function parse(string $rawBody): ProviderEvent;

    /** Starts collecting for an intent. @param array<string, mixed> $intent contracts payment/intent @return string provider reference */
    public function startCollection(array $intent): string;

    /** Reads the collection's status from the provider's API. Returns `unknown` rather than guessing. */
    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus;
}
