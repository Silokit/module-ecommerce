<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

final class CheckoutSession
{
    public function __construct(public readonly string $providerReference, public readonly string $redirectUrl)
    {
        if (!str_starts_with($redirectUrl, 'https://')) {
            throw new \InvalidArgumentException('A checkout URL is HTTPS.');
        }
    }
}
