<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * Paying out (contracts docs/providers/adapter-port.md; D42, D58): what the engine calls once a payout is
 * submitted, outside any transaction. References are ours: the payout id. An unknown outcome is never started
 * again, only read (rule 2). What the provider can do is in its declaration's `payout`.
 */
interface PayoutAdapter
{
    /** @param string $providerDestinationRef a verified destination's reference, or a payee account's payout code */
    public function startPayout(string $providerAccountId, string $providerDestinationRef, Money $amount, string $payoutReference): ProviderOutcome;

    public function payoutStatus(string $providerAccountId, string $payoutReference): MoneyOutStatus;
}
