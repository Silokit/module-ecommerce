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
 */
final class TestProvider implements ProviderAdapter, SplitAdapter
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

        return new PayeeAccountResult('verified', 'TEST_SUB_' . strtoupper(bin2hex(random_bytes(6))), $display);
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

        return new CheckoutSession($reference, 'https://checkout.test.silokit.invalid/' . $reference);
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

    /** Development and tests: the payer paid a collection in full. */
    public function pay(string $providerReference, Money $amount, string $at): void
    {
        $this->load();
        $pending = $this->collections[$providerReference] ?? throw new \InvalidArgumentException('No such test collection.');
        $this->collections[$providerReference] = new ProviderStatus('collected', $pending->providerAccountId, $providerReference, $amount, $at, true);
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
        file_put_contents($this->stateFile, json_encode(['collections' => $collections, 'shares' => $this->shares, 'refunds' => $this->refunds],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** Test helper: what a signed webhook for $event looks like. @return array{0: string, 1: array<string, string>} body, headers */
    public static function signed(array $event, string $secret, int $timestamp): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);

        return [$body, ['x-silokit-test-signature' => "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$body}", $secret)]];
    }
}
