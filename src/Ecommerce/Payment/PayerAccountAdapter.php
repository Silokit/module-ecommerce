<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * A provider that links accounts its customers hold, reads their balance and collects from them with the payer's
 * approval on their own channel (D75; declaration `payer_accounts`). Every call happens outside any database
 * transaction. Nothing here moves money into or out of the payer's account but a collection or a refund (P6).
 */
interface PayerAccountAdapter
{
    /** P2: the provider's own sign-in or consent page; $reference is SiloKit's, for the provider to name the link by. */
    public function startLink(string $providerAccountId, string $reference, string $returnUrl): CheckoutSession;

    /** P2: the link as the provider's API reports it, by the provider's link reference. */
    public function linkStatus(string $providerAccountId, string $linkReference): PayerLinkResult;

    /** P3: the balance now, or null when the provider did not answer. Never stored. */
    public function balance(string $providerAccountId, string $providerRef): ?Money;

    /**
     * P4: asks the provider to collect $intent from the linked account; the provider asks the payer to approve on
     * their own channel. Returns the collection's provider reference, read later as any collection.
     *
     * @param array<string, mixed> $intent contracts payment/intent
     * @param list<array{provider_code: string, amount: Money, hold: bool}> $shares
     */
    public function collectFrom(array $intent, string $providerRef, array $shares): string;

    /** P7: tells the provider the link is ended; best effort, the link is ended in SiloKit whatever it answers. */
    public function unlink(string $providerAccountId, string $providerRef): void;
}
