<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/** A provider whose payer pays on the provider's own page: starting a collection gives a URL to send them to. */
interface RedirectCheckout
{
    /** @param array<string, mixed> $intent contracts payment/intent */
    public function checkout(array $intent): CheckoutSession;
}
