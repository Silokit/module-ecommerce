<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/** What a provider's notification claims about a refund or payout. Only a reason to read the status (rule 3). */
final class MoneyOutEvent
{
    public const TYPES = ['refund_pending', 'refund_succeeded', 'refund_failed', 'payout_succeeded', 'payout_failed', 'payout_reversed', 'chargeback_opened'];

    public function __construct(
        public readonly string $eventId,
        public readonly string $type,
        public readonly string $providerAccountId,
        /** our payout reference, the provider's refund id, or the disputed collection's reference */
        public readonly string $reference,
        public readonly ?Money $amount,
    ) {
        if (!\in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown event type '{$type}'.");
        }
    }
}
