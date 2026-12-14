<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * The provider's answer to creating a payee account (D56 S7). Only its code and a masked display are kept; an
 * account number never is. `unknown` is never a refusal.
 */
final class PayeeAccountResult
{
    public const STATUSES = ['verified', 'pending', 'refused', 'not_supported', 'unknown'];

    public function __construct(
        public readonly string $status,
        public readonly ?string $providerCode,
        public readonly string $display,
    ) {
        if (!\in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown status '{$status}'.");
        }
        if ($status === 'verified' && ($providerCode === null || $providerCode === '')) {
            throw new \InvalidArgumentException('A verified payee account has the provider\'s code.');
        }
        if ($display === '' || mb_strlen($display) > 80 || preg_match('/\d{5,}/', $display) === 1) {
            throw new \InvalidArgumentException('The display is masked: never five digits in a row.');
        }
    }

    /** "FNB ****6789" from a bank code and an account number, or the merchant code's last digits. */
    public static function mask(string $label, string $number): string
    {
        return trim(mb_substr($label, 0, 40) . ' ****' . substr($number, -4));
    }
}
