<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * The only provider this module ships: test mode, no network, no real money (spec 6.6, 19). Webhooks
 * are signed with HMAC-SHA256 over "<timestamp>.<raw body>" in the `x-silokit-test-signature` header
 * ("t=<unix>,v1=<hex>"), accepted within a 5-minute window. Its "API" is an in-memory ledger of
 * collections that tests set, so outcomes, timeouts and mismatches can all be exercised.
 *
 * Splits (D56): payee accounts, split collections whose shares it holds and releases by API, and refunds. Given a
 * state file (development only), its "API" survives between requests, so a web app's checkout can be paid on a
 * page of its own (`pay()`).
 *
 * Payouts (D58): to a payee account's payout code. Accepted payouts answer `$payoutResult` when read; every call is
 * counted in `$payoutCalls`, so tests can see a payout is never sent twice.
 *
 * Payer accounts (D75): a test wallet per link, with a test balance kept here only. The payer approves the link on a
 * page the application stands in (`approveLink()`), and approves a collection from it (`pay()`), which debits the test
 * balance or fails when it is short; a refund of that collection credits it back. `topUp()` is the test provider's own
 * top-up. Nothing outside this class ever holds the balance.
 */
final class TestProvider implements ProviderAdapter, SplitAdapter, PayoutAdapter, RedirectCheckout, PayerAccountAdapter
{
    public const NAME = 'silokit_test';
    private const WINDOW = 300;

    /** @var array<string, ProviderStatus> provider reference => what the provider's API would answer */
    public array $collections = [];
    public bool $unreachable = false;
    /** @var array<string, array<string, array{amount: int, currency: string, status: string}>> reference => provider code => share */
    public array $shares = [];
    /** @var array<string, string> refund reference => succeeded | pending | failed */
    public array $refunds = [];
    /** What a refund or a release answers: accepted, refused or unknown. */
    public string $moneyOutOutcome = 'accepted';
    /** @var array<string, array{code: string, amount: int, currency: string, status: string}> payout reference => payout */
    public array $payouts = [];
    /** What starting a payout answers: accepted, refused or unknown. */
    public string $payoutOutcome = 'accepted';
    /** What reading an accepted payout answers: succeeded, pending, failed or reversed. */
    public string $payoutResult = 'succeeded';
    /** @var list<string> every payout reference startPayout was called with, in order */
    public array $payoutCalls = [];
    /** @var array<string, array{status: string, ref: string|null, display: string|null}> link reference => link */
    public array $links = [];
    /** @var array<string, array{minor: int, currency: string, linked: bool}> account reference => test wallet */
    public array $wallets = [];
    /** @var array<string, string> collection reference => the account reference it is collected from */
    public array $collectedFrom = [];
    /** The page a payer links a test wallet on: nobody serves it; an application stands its own test page in. */
    public const LINK_URL = 'https://wallet.test.silokit.invalid/link/';

    public function __construct(private readonly ?string $stateFile = null)
    {
        $this->load();
    }

    public function provider(): string
    {
        return self::NAME;
    }

    public function declaration(): array
    {
        return [
            'provider' => self::NAME, 'adapter_version' => '0.1.0', 'mode' => 'test', 'countries' => ['ZA'], 'currencies' => ['ZAR', 'USD'],
            'payment_methods' => [[
                'method' => 'test_card',
                'authenticated_confirmation' => 'collection status read from the test provider API after a signed webhook',
                'final_settlement' => 'collected into the test custody account (no real money)',
                'remaining_reversal_risks' => [],
                'release_evidence' => 'verified funding held in escrow and the release conditions met',
                'withdrawal_evidence' => 'not supported in test mode',
                'refund_evidence' => 'original collection verified through the test provider API',
                'timing_and_reconciliation' => 'synchronous; unknown outcomes are reconciled by reading the API again',
            ]],
            'signature_verification' => 'HMAC-SHA256 over "<timestamp>.<raw body>", header x-silokit-test-signature',
            'replay_protection' => 'timestamp_window',
            'supports_idempotency' => true,
            'unknown_outcome_recovery' => 'read collection status by provider reference; never retry a collection blindly',
            'split_collection' => ['supported' => true, 'max_payees' => 5, 'hold_and_release' => 'api', 'refund_from_settled_share' => 'platform_balance'],
            'payout' => ['supported' => true, 'needs_recipient' => true],
            'payer_accounts' => ['supported' => true, 'link' => 'redirect', 'balance_read' => true, 'collect' => 'push',
                'top_up' => ['instructions' => 'Test mode: top up the test wallet on the test provider\'s page.'],
                'cash_out' => ['instructions' => 'Test mode: cash out of the test wallet on the test provider\'s page.']],
        ];
    }

    public function verify(string $rawBody, array $headers, string $secret, \DateTimeImmutable $now): array
    {
        $header = $headers['x-silokit-test-signature'] ?? '';
        if (preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/D', $header, $m) !== 1 || $secret === '') {
            return ['signature' => 'failed', 'replay_protection' => 'not_run'];
        }
        $ok = hash_equals(hash_hmac('sha256', "{$m[1]}.{$rawBody}", $secret), $m[2]);

        return ['signature' => $ok ? 'passed' : 'failed',
            'replay_protection' => !$ok ? 'not_run' : (abs($now->getTimestamp() - (int) $m[1]) <= self::WINDOW ? 'passed' : 'failed')];
    }

    public function parse(string $rawBody): ProviderEvent
    {
        $e = json_decode($rawBody, true, 8);
        if (!\is_array($e) || !\in_array($e['type'] ?? null, ProviderEvent::TYPES, true)) {
            throw new \InvalidArgumentException('Not a test provider event.');
        }
        foreach (['id', 'account', 'reference', 'merchant_reference'] as $k) {
            if (!\is_string($e[$k] ?? null) || $e[$k] === '') {
                throw new \InvalidArgumentException("Test provider event without {$k}.");
            }
        }

        return new ProviderEvent($e['id'], $e['type'], $e['account'], $e['reference'], $e['merchant_reference'], Money::fromContract((array) ($e['amount'] ?? [])));
    }

    public function startCollection(array $intent): string
    {
        $this->load();
        $reference = 'test_' . bin2hex(random_bytes(8));
        $this->collections[$reference] = new ProviderStatus('pending', $intent['provider_account_id'], $reference, null, null, false);
        $this->save();

        return $reference;
    }

    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus
    {
        $this->load();
        if ($this->unreachable) {
            return new ProviderStatus('unknown', $providerAccountId, $providerReference, null, null, false);
        }

        return $this->collections[$providerReference] ?? new ProviderStatus('unknown', $providerAccountId, $providerReference, null, null, false);
    }

    public function createPayeeAccount(string $providerAccountId, array $destination): PayeeAccountResult
    {
        $number = (string) ($destination['account_number'] ?? $destination['merchant_code'] ?? '0000');
        $display = PayeeAccountResult::mask(($destination['kind'] ?? '') === 'merchant_code' ? 'Merchant' : 'Bank', $number);
        if ($this->unreachable) {
            return new PayeeAccountResult('unknown', null, $display);
        }
        if (($destination['holder_name'] ?? '') === 'REFUSED') {
            return new PayeeAccountResult('refused', null, $display);
        }

        return new PayeeAccountResult('verified', 'TEST_SUB_' . strtoupper(bin2hex(random_bytes(6))), $display, 'TEST_RCP_' . strtoupper(bin2hex(random_bytes(6))));
    }

    /** The test checkout page's address for a collection: nobody serves it; an application stands its own test page in. */
    public const CHECKOUT_URL = 'https://checkout.test.silokit.invalid/';

    /** A collection with no shares (D59) gets a checkout page too, as Paystack's does: the payer has somewhere to pay. */
    public function checkout(array $intent): CheckoutSession
    {
        $reference = $this->startCollection($intent);

        return new CheckoutSession($reference, self::CHECKOUT_URL . $reference);
    }

    public function splitCheckout(array $intent, array $shares, array $payer): CheckoutSession
    {
        $reference = $this->startCollection($intent);
        $this->load();
        foreach ($shares as $s) {
            $this->shares[$reference][$s['provider_code']] = ['amount' => $s['amount']->minor, 'currency' => $s['amount']->currency->code,
                'status' => $s['hold'] ? 'held' : 'settling'];
        }
        $this->save();

        return new CheckoutSession($reference, self::CHECKOUT_URL . $reference);
    }

    public function releaseShare(string $providerAccountId, string $collectionReference, string $providerCode, Money $amount, string $shareReference): ProviderOutcome
    {
        $this->load();
        if ($this->unreachable || $this->moneyOutOutcome === 'unknown') {
            return new ProviderOutcome('unknown', null, 'no_response');
        }
        $share = $this->shares[$collectionReference][$providerCode] ?? null;
        if ($this->moneyOutOutcome === 'refused' || $share === null || $share['status'] !== 'held' || $share['amount'] !== $amount->minor) {
            return new ProviderOutcome('refused', null, 'not_held');
        }
        $this->shares[$collectionReference][$providerCode]['status'] = 'settling';
        $this->save();

        return new ProviderOutcome('accepted', $shareReference);
    }

    public function shareStatus(string $providerAccountId, string $collectionReference, string $providerCode): string
    {
        $this->load();

        return $this->unreachable ? 'unknown' : $this->shares[$collectionReference][$providerCode]['status'] ?? 'unknown';
    }

    public function startRefund(string $providerAccountId, string $collectionReference, Money $amount, string $refundReference): ProviderOutcome
    {
        $this->load();
        if ($this->unreachable || $this->moneyOutOutcome === 'unknown') {
            return new ProviderOutcome('unknown', null, 'no_response');
        }
        if ($this->moneyOutOutcome === 'refused' || !isset($this->collections[$collectionReference])) {
            return new ProviderOutcome('refused', null, 'invalid_request');
        }
        $this->refunds[$refundReference] = 'succeeded';
        $from = $this->collectedFrom[$collectionReference] ?? null;
        if ($from !== null && isset($this->wallets[$from])) {
            $this->wallets[$from]['minor'] += $amount->minor;
        }
        foreach ($this->shares[$collectionReference] ?? [] as $code => $share) {
            if ($share['status'] === 'held' && $amount->minor >= $share['amount']) {
                $this->shares[$collectionReference][$code]['status'] = 'reversed';
            }
        }
        $this->save();

        return new ProviderOutcome('accepted', $refundReference);
    }

    public function refundStatus(string $providerAccountId, string $refundReference): MoneyOutStatus
    {
        $this->load();

        return new MoneyOutStatus($this->unreachable ? 'unknown' : $this->refunds[$refundReference] ?? 'unknown', $refundReference);
    }

    public function startPayout(string $providerAccountId, string $providerDestinationRef, Money $amount, string $payoutReference): ProviderOutcome
    {
        $this->load();
        $this->payoutCalls[] = $payoutReference;
        if ($this->unreachable || $this->payoutOutcome === 'unknown') {
            $this->save();

            return new ProviderOutcome('unknown', null, 'no_response');
        }
        if ($this->payoutOutcome === 'refused' || !str_starts_with($providerDestinationRef, 'TEST_RCP_') || isset($this->payouts[$payoutReference])) {
            $this->save();

            return new ProviderOutcome('refused', null, 'invalid_request');
        }
        $this->payouts[$payoutReference] = ['code' => $providerDestinationRef, 'amount' => $amount->minor, 'currency' => $amount->currency->code, 'status' => 'pending'];
        $this->save();

        return new ProviderOutcome('accepted', $payoutReference);
    }

    public function payoutStatus(string $providerAccountId, string $payoutReference): MoneyOutStatus
    {
        $this->load();
        $p = $this->payouts[$payoutReference] ?? null;
        if ($this->unreachable || $p === null) {
            return new MoneyOutStatus('unknown', $payoutReference);
        }
        $status = $p['status'] === 'pending' ? $this->payoutResult : $p['status'];

        return new MoneyOutStatus($status, $payoutReference, Money::of($p['amount'], $p['currency']));
    }

    /** Tests: the provider received a payout whose answer was lost (the call timed out after it went through). */
    public function receivedPayout(string $payoutReference, string $code, Money $amount): void
    {
        $this->load();
        $this->payouts[$payoutReference] = ['code' => $code, 'amount' => $amount->minor, 'currency' => $amount->currency->code, 'status' => 'pending'];
        $this->save();
    }

    /**
     * Development and tests: the payer paid a collection in full. From a test wallet (D75), the payer approved the
     * push: the balance is debited, or the collection fails when the balance is short or the wallet is unlinked.
     */
    public function pay(string $providerReference, Money $amount, string $at): void
    {
        $this->load();
        $pending = $this->collections[$providerReference] ?? throw new \InvalidArgumentException('No such test collection.');
        $from = $this->collectedFrom[$providerReference] ?? null;
        if ($from !== null) {
            $w = $this->wallets[$from] ?? null;
            if ($w === null || !$w['linked'] || $w['currency'] !== $amount->currency->code || $w['minor'] < $amount->minor) {
                $this->collections[$providerReference] = new ProviderStatus('failed', $pending->providerAccountId, $providerReference, null, null, false);
                $this->save();

                return;
            }
            $this->wallets[$from]['minor'] -= $amount->minor;
        }
        $this->collections[$providerReference] = new ProviderStatus('collected', $pending->providerAccountId, $providerReference, $amount, $at, true);
        $this->save();
    }

    // ---------------------------------------------------------------- payer accounts (D75)

    public function startLink(string $providerAccountId, string $reference, string $returnUrl): CheckoutSession
    {
        $this->load();
        $link = 'test_link_' . bin2hex(random_bytes(8));
        $this->links[$link] = ['status' => 'pending', 'ref' => null, 'display' => null];
        $this->save();

        return new CheckoutSession($link, self::LINK_URL . $link . '?return=' . rawurlencode($returnUrl));
    }

    public function linkStatus(string $providerAccountId, string $linkReference): PayerLinkResult
    {
        $this->load();
        $l = $this->links[$linkReference] ?? null;
        if ($this->unreachable || $l === null) {
            return new PayerLinkResult('unknown', null, null);
        }

        return new PayerLinkResult($l['status'], $l['ref'], $l['display']);
    }

    public function balance(string $providerAccountId, string $providerRef): ?Money
    {
        $this->load();
        $w = $this->wallets[$providerRef] ?? null;
        if ($this->unreachable || $w === null || !$w['linked']) {
            return null;
        }

        return Money::of($w['minor'], $w['currency']);
    }

    public function collectFrom(array $intent, string $providerRef, array $shares): string
    {
        $reference = $this->startCollection($intent);
        $this->load();
        $this->collectedFrom[$reference] = $providerRef;
        foreach ($shares as $s) {
            $this->shares[$reference][$s['provider_code']] = ['amount' => $s['amount']->minor, 'currency' => $s['amount']->currency->code,
                'status' => $s['hold'] ? 'held' : 'settling'];
        }
        $this->save();

        return $reference;
    }

    public function unlink(string $providerAccountId, string $providerRef): void
    {
        $this->load();
        if (isset($this->wallets[$providerRef])) {
            $this->wallets[$providerRef]['linked'] = false;
            $this->save();
        }
    }

    /** Development and tests: the payer approved the link on the provider's page; a test wallet with this balance. */
    public function approveLink(string $linkReference, Money $balance, string $last4 = '4521'): void
    {
        $this->load();
        $this->links[$linkReference] ?? throw new \InvalidArgumentException('No such test link.');
        $ref = 'TEST_WAL_' . strtoupper(bin2hex(random_bytes(6)));
        $this->links[$linkReference] = ['status' => 'linked', 'ref' => $ref, 'display' => 'Test wallet •••' . substr($last4, -4)];
        $this->wallets[$ref] = ['minor' => $balance->minor, 'currency' => $balance->currency->code, 'linked' => true];
        $this->save();
    }

    /** Development and tests: the payer refused the link on the provider's page. */
    public function refuseLink(string $linkReference): void
    {
        $this->load();
        $this->links[$linkReference] ?? throw new \InvalidArgumentException('No such test link.');
        $this->links[$linkReference] = ['status' => 'refused', 'ref' => null, 'display' => null];
        $this->save();
    }

    /** Development and tests: the payer topped the test wallet up at the test provider (P6: never through SiloKit). */
    public function topUp(string $providerRef, Money $amount): void
    {
        $this->load();
        $this->wallets[$providerRef] ?? throw new \InvalidArgumentException('No such test wallet.');
        $this->wallets[$providerRef]['minor'] += $amount->minor;
        $this->save();
    }

    /** Tests: the provider paid a share out to its payee. */
    public function settleShare(string $providerReference, string $providerCode): void
    {
        $this->load();
        $this->shares[$providerReference][$providerCode]['status'] = 'settled';
        $this->save();
    }

    private function load(): void
    {
        if ($this->stateFile === null || !is_file($this->stateFile)) {
            return;
        }
        $state = json_decode((string) file_get_contents($this->stateFile), true) ?: [];
        $this->collections = [];
        foreach ($state['collections'] ?? [] as $ref => $c) {
            $this->collections[$ref] = new ProviderStatus($c['status'], $c['account'], $ref, $c['amount'] === null ? null : Money::fromContract($c['amount']),
                $c['at'], $c['custody']);
        }
        $this->shares = $state['shares'] ?? [];
        $this->refunds = $state['refunds'] ?? [];
        $this->payouts = $state['payouts'] ?? [];
        $this->payoutCalls = $state['payout_calls'] ?? [];
        $this->links = $state['links'] ?? [];
        $this->wallets = $state['wallets'] ?? [];
        $this->collectedFrom = $state['collected_from'] ?? [];
    }

    private function save(): void
    {
        if ($this->stateFile === null) {
            return;
        }
        $collections = [];
        foreach ($this->collections as $ref => $c) {
            $collections[$ref] = ['status' => $c->status, 'account' => $c->providerAccountId, 'amount' => $c->amount?->toContract(), 'at' => $c->collectedAt,
                'custody' => $c->intoApprovedCustody];
        }
        is_dir(\dirname($this->stateFile)) || mkdir(\dirname($this->stateFile), 0775, true);
        file_put_contents($this->stateFile, json_encode(['collections' => $collections, 'shares' => $this->shares, 'refunds' => $this->refunds,
            'payouts' => $this->payouts, 'payout_calls' => $this->payoutCalls, 'links' => $this->links, 'wallets' => $this->wallets,
            'collected_from' => $this->collectedFrom],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** Test helper: what a signed webhook for $event looks like. @return array{0: string, 1: array<string, string>} body, headers */
    public static function signed(array $event, string $secret, int $timestamp): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);

        return [$body, ['x-silokit-test-signature' => "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$body}", $secret)]];
    }
}
