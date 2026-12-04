<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * The money-out half of the provider port (contracts docs/providers/adapter-port.md, approved D42):
 * refunds, destination checks and payouts. Every call happens outside any database transaction and
 * reports what the provider says; the engine applies it with Policy, evidence and the Ledger. An
 * operation whose outcome is unknown is never started again (rule 2). References are ours (rule 1)
 * where the provider accepts one.
 */
interface MoneyOutAdapter
{
    /** Refunds part or all of a collection. */
    public function startRefund(string $providerAccountId, string $collectionReference, Money $amount, string $refundReference): ProviderOutcome;

    /** @param string $refundReference what startRefund's outcome reported as providerReference */
    public function refundStatus(string $providerAccountId, string $refundReference): MoneyOutStatus;

    public function verifyDestination(string $providerAccountId, PayoutDestination $destination): DestinationCheck;

    /** @param string $providerDestinationRef from a verified DestinationCheck */
    public function startPayout(string $providerAccountId, string $providerDestinationRef, Money $amount, string $payoutReference): ProviderOutcome;

    public function payoutStatus(string $providerAccountId, string $payoutReference): MoneyOutStatus;

    /** @throws \InvalidArgumentException when the body is not a refund, payout or chargeback notification */
    public function parseMoneyOut(string $rawBody): MoneyOutEvent;
}
