<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/** Webhook secrets from the vault, by reference (spec 3.4.1 step 2). Never stored by this module. */
interface WebhookSecrets
{
    /** @throws \RuntimeException when the secret can't be retrieved */
    public function secret(string $secretRef): string;
}
