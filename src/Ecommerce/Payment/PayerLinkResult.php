<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * The provider's answer to reading a payer account's link (D75 P2). `linked` carries the provider's reference for
 * the account, usable only with the platform's provider credentials, and a masked display. `pending`: the payer has
 * not finished on the provider's page. `unknown` is never a refusal.
 */
final class PayerLinkResult
{
    public const STATUSES = ['linked', 'pending', 'refused', 'unknown'];

    public function __construct(
        public readonly string $status,
        public readonly ?string $providerRef,
        public readonly ?string $display,
    ) {
        if (!\in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown status '{$status}'.");
        }
        if ($status === 'linked' && ($providerRef === null || $providerRef === '' || \strlen($providerRef) > 200 || $display === null)) {
            throw new \InvalidArgumentException('A linked payer account has the provider\'s reference and a display.');
        }
        if ($display !== null && ($display === '' || mb_strlen($display) > 80 || preg_match('/\d{5,}/', $display) === 1)) {
            throw new \InvalidArgumentException('The display is masked: never five digits in a row.');
        }
    }
}
