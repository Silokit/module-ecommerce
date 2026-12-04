<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * The answer to verifyDestination: `verified` (exists and belongs to the named holder), `not_verified`,
 * `not_supported` (the provider cannot check), or `unknown`. When verified, $providerDestinationRef is
 * what startPayout takes and what is kept, with $masked, instead of the account number.
 */
final class DestinationCheck
{
    public const STATUSES = ['verified', 'not_verified', 'not_supported', 'unknown'];

    public function __construct(
        public readonly string $status,
        public readonly ?string $providerDestinationRef,
        public readonly string $masked,
    ) {
        if (!\in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown status '{$status}'.");
        }
        if (($status === 'verified') !== ($providerDestinationRef !== null)) {
            throw new \InvalidArgumentException('Only a verified destination has a provider reference.');
        }
    }
}
