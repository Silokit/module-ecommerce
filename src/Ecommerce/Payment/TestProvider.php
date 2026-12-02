<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Money\Money;

/**
 * The only provider this module ships: test mode, no network, no real money (spec 6.6, 19). Webhooks
 * are signed with HMAC-SHA256 over "<timestamp>.<raw body>" in the `x-silokit-test-signature` header
 * ("t=<unix>,v1=<hex>"), accepted within a 5-minute window. Its "API" is an in-memory ledger of
 * collections that tests set, so outcomes, timeouts and mismatches can all be exercised.
 */
final class TestProvider implements ProviderAdapter
{
    public const NAME = 'silokit_test';
    private const WINDOW = 300;

    /** @var array<string, ProviderStatus> provider reference => what the provider's API would answer */
    public array $collections = [];
    public bool $unreachable = false;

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
        $reference = 'test_' . bin2hex(random_bytes(8));
        $this->collections[$reference] = new ProviderStatus('pending', $intent['provider_account_id'], $reference, null, null, false);

        return $reference;
    }

    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus
    {
        if ($this->unreachable) {
            return new ProviderStatus('unknown', $providerAccountId, $providerReference, null, null, false);
        }

        return $this->collections[$providerReference] ?? new ProviderStatus('unknown', $providerAccountId, $providerReference, null, null, false);
    }

    /** Test helper: what a signed webhook for $event looks like. @return array{0: string, 1: array<string, string>} body, headers */
    public static function signed(array $event, string $secret, int $timestamp): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);

        return [$body, ['x-silokit-test-signature' => "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$body}", $secret)]];
    }
}
