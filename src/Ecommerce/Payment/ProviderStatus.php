<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * A collection's status read from the provider's API (an accepted evidence source, spec 6.7).
 * `unknown` is a timeout or an unreachable provider: never a failure.
 */
final class ProviderStatus
{
    public const STATUSES = ['collected', 'failed', 'pending', 'unknown'];

    public function __construct(
        public readonly string $status,
        public readonly string $providerAccountId,
        public readonly string $providerReference,
        public readonly ?Money $amount,
        public readonly ?string $collectedAt,
        public readonly bool $intoApprovedCustody,
    ) {
        if (!\in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown provider status '{$status}'.");
        }
    }
}
