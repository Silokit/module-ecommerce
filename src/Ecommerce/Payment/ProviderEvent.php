<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/** What a provider's webhook says happened. A claim only: it is never proof of collection (spec 6.7). */
final class ProviderEvent
{
    public const TYPES = ['collection_confirmed', 'collection_failed', 'collection_pending'];

    public function __construct(
        public readonly string $eventId,
        public readonly string $type,
        public readonly string $providerAccountId,
        public readonly string $providerReference,
        public readonly string $paymentIntentId,
        public readonly Money $amount,
    ) {
    }
}
