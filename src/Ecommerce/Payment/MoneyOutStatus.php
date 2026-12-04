<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/** A refund's or payout's status read from the provider's API. `unknown` is never a failure. */
final class MoneyOutStatus
{
    public const STATUSES = ['succeeded', 'pending', 'failed', 'reversed', 'unknown'];

    public function __construct(
        public readonly string $status,
        public readonly string $reference,
        public readonly ?Money $amount = null,
        /** A fee the provider reported for it, where its API gives one; never estimated. */
        public readonly ?Money $providerFee = null,
    ) {
        if (!\in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown status '{$status}'.");
        }
    }
}
