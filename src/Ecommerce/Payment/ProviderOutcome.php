<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * The answer to starting a refund or a payout (contracts docs/providers/adapter-port.md). `accepted`:
 * the provider took it; `refused`: definitely not done, safe to settle as failed; `unknown`: it may or
 * may not have happened, so it is never started again, only read or reconciled (rule 2).
 */
final class ProviderOutcome
{
    public const OUTCOMES = ['accepted', 'refused', 'unknown'];

    /** @param string|null $reason a short code, never provider text (it may carry personal data) */
    public function __construct(
        public readonly string $outcome,
        public readonly ?string $providerReference = null,
        public readonly ?string $reason = null,
    ) {
        if (!\in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException("Unknown outcome '{$outcome}'.");
        }
    }
}
