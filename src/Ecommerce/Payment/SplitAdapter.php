<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * The split half of the provider port (D56; contracts docs/providers/adapter-port.md): payee accounts, collections
 * the provider splits, held shares and refunds. Every call happens outside any database transaction and reports
 * what the provider says; an outcome that is unknown is never started again (rule 2). What the provider can do is
 * in its declaration's `split_collection`.
 */
interface SplitAdapter
{
    /** @param array<string, mixed> $destination contracts payment/create-payee-account-request `destination` */
    public function createPayeeAccount(string $providerAccountId, array $destination): PayeeAccountResult;

    /**
     * Starts a collection the provider splits: each share to its payee's provider code, the rest to the platform.
     *
     * @param array<string, mixed> $intent contracts payment/intent
     * @param list<array{provider_code: string, amount: Money, hold: bool}> $shares as collected (after netting)
     * @param array{email?: string, return_url?: string} $payer
     */
    public function splitCheckout(array $intent, array $shares, array $payer): CheckoutSession;

    /** Releases a held share; only for a declaration with `hold_and_release: api`. */
    public function releaseShare(string $providerAccountId, string $collectionReference, string $providerCode, Money $amount, string $shareReference): ProviderOutcome;

    /** @return string held, settling, settled, reversed or unknown */
    public function shareStatus(string $providerAccountId, string $collectionReference, string $providerCode): string;

    /** Refunds part or all of a collection to its payer. */
    public function startRefund(string $providerAccountId, string $collectionReference, Money $amount, string $refundReference): ProviderOutcome;

    public function refundStatus(string $providerAccountId, string $refundReference): MoneyOutStatus;
}
