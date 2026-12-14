<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment\Paystack;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Money;
use SiloKit\Ecommerce\Payment\CheckoutSession;
use SiloKit\Ecommerce\Payment\DestinationCheck;
use SiloKit\Ecommerce\Payment\Http\Response;
use SiloKit\Ecommerce\Payment\Http\Transport;
use SiloKit\Ecommerce\Payment\Http\TransportFailure;
use SiloKit\Ecommerce\Payment\MoneyOutAdapter;
use SiloKit\Ecommerce\Payment\PayeeAccountResult;
use SiloKit\Ecommerce\Payment\SplitAdapter;
use SiloKit\Ecommerce\Payment\MoneyOutEvent;
use SiloKit\Ecommerce\Payment\MoneyOutStatus;
use SiloKit\Ecommerce\Payment\PayoutDestination;
use SiloKit\Ecommerce\Payment\ProviderAdapter;
use SiloKit\Ecommerce\Payment\ProviderEvent;
use SiloKit\Ecommerce\Payment\ProviderOutcome;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\RedirectCheckout;

/**
 * Paystack, South Africa, ZAR, cards, **test mode only** (contracts docs/providers/paystack.md, design
 * approved D42; declaration fixture payment__provider-adapter-declaration__paystack-test.json).
 *
 * Built from Paystack's public API documentation. Every point paystack.md marks "to confirm" is still
 * unconfirmed: until it is checked in Paystack's test mode this adapter is not called built. In
 * particular refundStatus() reads `GET /refund/{id}`, which paystack.md lists as to confirm.
 *
 * Secret keys come from $secretKey (provider account id → key, from the vault by the account's
 * secret_ref); a key that is not a test key (`sk_test_`) is refused with REAL_MONEY_BLOCKED before any
 * call. Keys, account numbers and provider error text never reach exceptions or logs. Paystack's
 * notifications carry no account, so the collection carries ours in `metadata.silokit_provider_account_id`
 * and it comes back inside the signed body. Amounts are Paystack subunits (cents), integers only.
 */
final class PaystackAdapter implements ProviderAdapter, MoneyOutAdapter, RedirectCheckout, SplitAdapter
{
    public const NAME = 'paystack';
    private const TIMEOUT = 20;
    private const REFERENCE = '/^[A-Za-z0-9_-]{1,100}$/D';

    /**
     * @param \Closure(string): string $secretKey provider account id => secret key
     * @param \Closure(array<string, mixed>): array{email: string, callback_url: string} $payer the payer's email and
     *        the page Paystack returns them to, for an intent (the application knows its payers; SiloKit does not)
     */
    public function __construct(
        private readonly Transport $http,
        private readonly \Closure $secretKey,
        private readonly \Closure $payer,
        private readonly string $baseUrl = 'https://api.paystack.co',
    ) {
    }

    public function provider(): string
    {
        return self::NAME;
    }

    public function declaration(): array
    {
        return [
            'provider' => self::NAME,
            'adapter_version' => '0.1.0',
            'mode' => 'test',
            'countries' => ['ZA'],
            'currencies' => ['ZAR'],
            'payment_methods' => [[
                'method' => 'card',
                'authenticated_confirmation' => "GET /transaction/verify/{reference} with the account's secret key answers data.status success, with amount, currency and reference matching the intent",
                'final_settlement' => "collected into the Paystack balance of the platform's provider account (custody); Paystack settles that balance to the platform's bank account on its settlement schedule",
                'remaining_reversal_risks' => ['card chargeback (charge.dispute.create) after collection', 'a reversal reported by verify (data.status reversed)'],
                'release_evidence' => "a verified collection (provider_api) held in escrow, and the escrow's release condition met; Paystack holds no escrow of its own",
                'withdrawal_evidence' => "GET /transfer/verify/{reference} answers success for the payout's reference, to a destination verified with POST /bank/validate",
                'refund_evidence' => "a refund notification confirmed by reading the collection again; a refund outcome that stays unknown keeps money off until reconciled",
                'timing_and_reconciliation' => 'collections and transfers are read by our reference; refunds have no idempotency key and are never resent; provider reconciliation re-reads every collection, refund and payout still open',
            ]],
            'signature_verification' => "HMAC-SHA512 of the raw body with the account's secret key, hex, header x-paystack-signature, compared in constant time",
            'replay_protection' => 'provider_event_id_only',
            'supports_idempotency' => false,
            'unknown_outcome_recovery' => 'never start an operation again whose outcome is unknown; read the collection or transfer by our reference, or settle a refund by its notification and the collection\'s status',
            'split_collection' => ['supported' => true, 'max_payees' => 1, 'hold_and_release' => 'none', 'refund_from_settled_share' => 'platform_balance'],
            'payout' => ['supported' => true, 'needs_recipient' => true],
        ];
    }

    /** Paystack signs no timestamp: replays are caught by event-id deduplication, so replay protection is not_supported here. */
    public function verify(string $rawBody, array $headers, string $secret, \DateTimeImmutable $now): array
    {
        $given = strtolower($headers['x-paystack-signature'] ?? '');
        if (preg_match('/^[0-9a-f]{128}$/D', $given) !== 1 || $secret === '') {
            return ['signature' => 'failed', 'replay_protection' => 'not_run'];
        }

        return ['signature' => hash_equals(hash_hmac('sha512', $rawBody, $secret), $given) ? 'passed' : 'failed', 'replay_protection' => 'not_supported'];
    }

    public function parse(string $rawBody): ProviderEvent
    {
        [$event, $data] = self::notification($rawBody);
        if ($event !== 'charge.success') {
            throw new \InvalidArgumentException('Not a collection notification.');
        }
        $reference = self::string($data, 'reference');
        $account = $data['metadata']['silokit_provider_account_id'] ?? null;
        if (!\is_string($account) || $account === '') {
            throw new \InvalidArgumentException('A collection notification without our provider account.');
        }

        return new ProviderEvent(self::eventId($event, $data['id'] ?? null, $rawBody), 'collection_confirmed', $account, $reference, $reference,
            self::money($data['amount'] ?? null, $data['currency'] ?? null) ?? throw new \InvalidArgumentException('No amount.'));
    }

    public function parseMoneyOut(string $rawBody): MoneyOutEvent
    {
        [$event, $data] = self::notification($rawBody);
        $account = $data['metadata']['silokit_provider_account_id'] ?? ($data['transaction']['metadata']['silokit_provider_account_id'] ?? '');
        [$type, $reference, $id] = match ($event) {
            'refund.pending', 'refund.processing' => ['refund_pending', self::scalar($data, 'id'), $data['id'] ?? null],
            'refund.processed' => ['refund_succeeded', self::scalar($data, 'id'), $data['id'] ?? null],
            'refund.failed' => ['refund_failed', self::scalar($data, 'id'), $data['id'] ?? null],
            'transfer.success' => ['payout_succeeded', self::string($data, 'reference'), $data['transfer_code'] ?? null],
            'transfer.failed' => ['payout_failed', self::string($data, 'reference'), $data['transfer_code'] ?? null],
            'transfer.reversed' => ['payout_reversed', self::string($data, 'reference'), $data['transfer_code'] ?? null],
            'charge.dispute.create' => ['chargeback_opened', self::string($data['transaction'] ?? [], 'reference'), $data['id'] ?? null],
            default => throw new \InvalidArgumentException('Not a refund, payout or chargeback notification.'),
        };

        return new MoneyOutEvent(self::eventId($event, $id, $rawBody), $type, \is_string($account) ? $account : '', $reference,
            self::money($data['amount'] ?? null, $data['currency'] ?? null));
    }

    public function checkout(array $intent): CheckoutSession
    {
        return $this->initialize($intent, ($this->payer)($intent), []);
    }

    /**
     * D56: one payee per collection, as a Paystack subaccount; the platform share is the transaction charge, and
     * the platform bears Paystack's fee (`bearer` account) until a provider fee policy says otherwise. Paystack
     * settles the subaccount on its own schedule: shares are never held here (`hold_and_release: none`).
     */
    public function splitCheckout(array $intent, array $shares, array $payer): CheckoutSession
    {
        if (\count($shares) !== 1 || preg_match('/^ACCT_[A-Za-z0-9]{1,64}$/D', $shares[0]['provider_code']) !== 1) {
            throw new SiloKitException(ErrorCode::SplitNotSupported, 'This Paystack adapter splits to one subaccount per collection.');
        }
        $amount = Money::fromContract((array) ($intent['amount'] ?? []));
        $payer += ($this->payer)($intent);
        if (isset($payer['return_url'])) {
            $payer['callback_url'] = $payer['return_url'];
        }

        return $this->initialize($intent, $payer, ['subaccount' => $shares[0]['provider_code'],
            'transaction_charge' => $amount->minor - $shares[0]['amount']->minor, 'bearer' => 'account']);
    }

    /**
     * POST /subaccount for a South African bank account; Paystack answers the subaccount code and whether it is verified.
     * D58: then POST /transferrecipient (type basa) with the same details, kept as the payout code, so a supplier payout
     * never sends bank details again. A recipient that is not created leaves the code null: the account still takes split
     * shares, and a payout to it is refused (PAYEE_ACCOUNT_REQUIRED) until it is created again.
     */
    public function createPayeeAccount(string $providerAccountId, array $destination): PayeeAccountResult
    {
        $number = (string) ($destination['account_number'] ?? '');
        $display = PayeeAccountResult::mask('Bank', $number === '' ? '0000' : $number);
        if (($destination['kind'] ?? null) !== 'bank_account' || ($destination['country'] ?? null) !== 'ZA' || $number === '') {
            return new PayeeAccountResult('not_supported', null, $display);
        }
        $answer = $this->call($providerAccountId, 'POST', '/subaccount', [
            'business_name' => (string) ($destination['business_name'] ?? $destination['holder_name']), 'settlement_bank' => (string) $destination['bank_code'],
            'account_number' => $number, 'percentage_charge' => 0,
        ]);
        if ($answer === null || $answer->status >= 500 || \in_array($answer->status, [401, 403, 408, 429], true)) {
            return new PayeeAccountResult('unknown', null, $display);
        }
        $data = self::ok($answer) ? $answer->json()['data'] ?? null : null;
        $code = \is_array($data) ? $data['subaccount_code'] ?? null : null;
        if (!\is_string($code) || preg_match('/^ACCT_[A-Za-z0-9]{1,64}$/D', $code) !== 1) {
            return new PayeeAccountResult($answer->status >= 400 && $answer->status < 500 ? 'refused' : 'unknown', null, $display);
        }

        $recipient = $this->call($providerAccountId, 'POST', '/transferrecipient', [
            'type' => 'basa', 'name' => (string) $destination['holder_name'], 'account_number' => $number,
            'bank_code' => (string) $destination['bank_code'], 'currency' => 'ZAR',
        ]);
        $payoutCode = $recipient !== null && self::ok($recipient) ? $recipient->json()['data']['recipient_code'] ?? null : null;

        return new PayeeAccountResult(($data['is_verified'] ?? false) === true ? 'verified' : 'pending', $code, $display,
            \is_string($payoutCode) && preg_match('/^RCP_[A-Za-z0-9]{1,64}$/D', $payoutCode) === 1 ? $payoutCode : null);
    }

    /** Not offered: Paystack settles a subaccount on its own schedule (declaration `hold_and_release: none`). */
    public function releaseShare(string $providerAccountId, string $collectionReference, string $providerCode, Money $amount, string $shareReference): ProviderOutcome
    {
        return new ProviderOutcome('refused', null, 'not_supported');
    }

    /** No documented way to read one subaccount's share of a transaction: reconciliation reads settlements instead. */
    public function shareStatus(string $providerAccountId, string $collectionReference, string $providerCode): string
    {
        return 'unknown';
    }

    /** @param array<string, mixed> $intent @param array<string, mixed> $payer @param array<string, mixed> $split */
    private function initialize(array $intent, array $payer, array $split): CheckoutSession
    {
        $account = (string) ($intent['provider_account_id'] ?? '');
        $reference = (string) ($intent['payment_intent_id'] ?? '');
        $amount = Money::fromContract((array) ($intent['amount'] ?? []));
        if ($amount->currency->code !== 'ZAR') {
            throw new SiloKitException(ErrorCode::ValidationFailed, 'This Paystack adapter collects ZAR only.');
        }
        if (!\is_string($payer['email'] ?? null) || filter_var($payer['email'], FILTER_VALIDATE_EMAIL) === false
            || !\is_string($payer['callback_url'] ?? null) || !str_starts_with($payer['callback_url'], 'https://')) {
            throw new SiloKitException(ErrorCode::ValidationFailed, 'A Paystack checkout needs the payer\'s email and an HTTPS return page.');
        }
        $answer = $this->call($account, 'POST', '/transaction/initialize', [
            'amount' => $amount->minor, 'currency' => 'ZAR', 'reference' => $reference, 'email' => $payer['email'],
            'callback_url' => $payer['callback_url'], 'metadata' => ['silokit_provider_account_id' => $account, 'payment_intent_id' => $reference],
        ] + $split);
        $url = $answer === null || !self::ok($answer) ? null : ($answer->json()['data']['authorization_url'] ?? null);
        if (!\is_string($url)) {
            // Unknown or refused: the intent's reference is ours, so collectionStatus() settles which.
            throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'Paystack did not start the checkout; read the collection by its reference before trying again.');
        }

        return new CheckoutSession($reference, $url);
    }

    public function startCollection(array $intent): string
    {
        return $this->checkout($intent)->providerReference;
    }

    public function collectionStatus(string $providerAccountId, string $providerReference): ProviderStatus
    {
        $unknown = new ProviderStatus('unknown', $providerAccountId, $providerReference, null, null, false);
        if (preg_match(self::REFERENCE, $providerReference) !== 1) {
            return $unknown;
        }
        $answer = $this->call($providerAccountId, 'GET', '/transaction/verify/' . rawurlencode($providerReference));
        $data = $answer !== null && self::ok($answer) ? $answer->json()['data'] ?? null : null;
        if (!\is_array($data) || ($data['reference'] ?? null) !== $providerReference) {
            return $unknown; // not found, key problem, server error or a mismatched answer: never guessed
        }
        $amount = self::money($data['amount'] ?? null, $data['currency'] ?? null);
        $status = match ($data['status'] ?? null) {
            'success' => 'collected',
            'abandoned', 'failed' => 'failed',
            'ongoing', 'pending', 'processing', 'queued' => 'pending',
            default => 'unknown', // includes `reversed`: a reconciliation finding, never collected
        };
        if ($status === 'collected' && $amount === null) {
            return $unknown;
        }
        $fee = $status === 'collected' && isset($data['fees']) ? self::money($data['fees'], $data['currency']) : null;

        return new ProviderStatus($status, $providerAccountId, $providerReference, $amount,
            $status === 'collected' && \is_string($data['paid_at'] ?? null) ? $data['paid_at'] : null, $status === 'collected', $fee);
    }

    /**
     * Paystack has no idempotency for refunds: never call this again for a refund whose outcome was
     * unknown. $refundReference is ours, for the caller's records; Paystack identifies the refund by the
     * id this outcome reports.
     */
    public function startRefund(string $providerAccountId, string $collectionReference, Money $amount, string $refundReference): ProviderOutcome
    {
        if ($amount->currency->code !== 'ZAR' || $amount->isZero() || preg_match(self::REFERENCE, $collectionReference) !== 1) {
            return new ProviderOutcome('refused', null, 'invalid_request');
        }
        $answer = $this->call($providerAccountId, 'POST', '/refund', ['transaction' => $collectionReference, 'amount' => $amount->minor]);

        return self::started($answer, static fn (array $data): ?string => isset($data['id']) && (\is_int($data['id']) || \is_string($data['id'])) ? (string) $data['id'] : null);
    }

    public function refundStatus(string $providerAccountId, string $refundReference): MoneyOutStatus
    {
        if (preg_match('/^[0-9]{1,20}$/D', $refundReference) !== 1) {
            return new MoneyOutStatus('unknown', $refundReference);
        }
        $answer = $this->call($providerAccountId, 'GET', '/refund/' . $refundReference); // to confirm in test mode (paystack.md)
        $data = $answer !== null && self::ok($answer) ? $answer->json()['data'] ?? null : null;
        if (!\is_array($data) || (string) ($data['id'] ?? '') !== $refundReference) {
            return new MoneyOutStatus('unknown', $refundReference);
        }

        return new MoneyOutStatus(match ($data['status'] ?? null) {
            'processed' => 'succeeded',
            'pending', 'processing' => 'pending',
            'failed' => 'failed',
            default => 'unknown',
        }, $refundReference, self::money($data['amount'] ?? null, $data['currency'] ?? null));
    }

    /** POST /bank/validate (South Africa; Paystack charges per successful call), then a transfer recipient for a verified account. */
    public function verifyDestination(string $providerAccountId, PayoutDestination $destination): DestinationCheck
    {
        if ($destination->country !== 'ZA' || $destination->currency !== 'ZAR') {
            return new DestinationCheck('not_supported', null, $destination->masked());
        }
        $answer = $this->call($providerAccountId, 'POST', '/bank/validate', [
            'bank_code' => $destination->bankCode, 'country_code' => 'ZA', 'account_number' => $destination->accountNumber(),
            'account_name' => $destination->holderName, 'account_type' => $destination->accountType,
            'document_type' => match ($destination->documentType) {
                'identity_number' => 'identityNumber', 'passport_number' => 'passportNumber', default => 'businessRegistrationNumber',
            },
            'document_number' => $destination->documentNumber(),
        ]);
        if ($answer === null || $answer->status >= 500 || \in_array($answer->status, [401, 403], true)) {
            return new DestinationCheck('unknown', null, $destination->masked());
        }
        if (!self::ok($answer) || ($answer->json()['data']['verified'] ?? null) !== true) {
            return new DestinationCheck(self::ok($answer) || ($answer->status >= 400 && $answer->status < 500) ? 'not_verified' : 'unknown', null, $destination->masked());
        }
        $recipient = $this->call($providerAccountId, 'POST', '/transferrecipient', [
            'type' => 'basa', 'name' => $destination->holderName, 'account_number' => $destination->accountNumber(),
            'bank_code' => $destination->bankCode, 'currency' => 'ZAR',
        ]);
        $code = $recipient !== null && self::ok($recipient) ? $recipient->json()['data']['recipient_code'] ?? null : null;

        return \is_string($code) && preg_match('/^RCP_[A-Za-z0-9]{1,64}$/D', $code) === 1
            ? new DestinationCheck('verified', $code, $destination->masked())
            : new DestinationCheck('unknown', null, $destination->masked()); // verified, but no recipient yet: check again
    }

    /** $payoutReference is our payout id; Paystack wants it lowercase, 16–100 characters. */
    public function startPayout(string $providerAccountId, string $providerDestinationRef, Money $amount, string $payoutReference): ProviderOutcome
    {
        $reference = strtolower($payoutReference);
        if ($amount->currency->code !== 'ZAR' || $amount->isZero() || preg_match('/^[a-z0-9_-]{16,100}$/D', $reference) !== 1
            || preg_match('/^RCP_[A-Za-z0-9]{1,64}$/D', $providerDestinationRef) !== 1) {
            return new ProviderOutcome('refused', null, 'invalid_request');
        }
        $answer = $this->call($providerAccountId, 'POST', '/transfer', [
            'source' => 'balance', 'amount' => $amount->minor, 'recipient' => $providerDestinationRef, 'currency' => 'ZAR', 'reference' => $reference,
        ]);

        return self::started($answer, static fn (array $data): ?string => ($data['reference'] ?? null) === $reference ? $reference : null);
    }

    public function payoutStatus(string $providerAccountId, string $payoutReference): MoneyOutStatus
    {
        $reference = strtolower($payoutReference);
        if (preg_match('/^[a-z0-9_-]{16,100}$/D', $reference) !== 1) {
            return new MoneyOutStatus('unknown', $payoutReference);
        }
        $answer = $this->call($providerAccountId, 'GET', '/transfer/verify/' . $reference);
        $data = $answer !== null && self::ok($answer) ? $answer->json()['data'] ?? null : null;
        if (!\is_array($data) || ($data['reference'] ?? null) !== $reference) {
            return new MoneyOutStatus('unknown', $payoutReference);
        }

        return new MoneyOutStatus(match ($data['status'] ?? null) {
            'success' => 'succeeded',
            'failed', 'abandoned', 'blocked', 'rejected' => 'failed',
            'reversed' => 'reversed',
            'pending', 'otp', 'received' => 'pending',
            default => 'unknown',
        }, $payoutReference, self::money($data['amount'] ?? null, $data['currency'] ?? null));
    }

    /**
     * Outcome of starting a refund or payout. 2xx with status true: accepted. A 4xx answer with status
     * false, other than a key problem (401, 403): refused, definitely not done. Anything else: unknown.
     *
     * @param \Closure(array<string, mixed>): ?string $reference
     */
    private static function started(?Response $answer, \Closure $reference): ProviderOutcome
    {
        if ($answer === null || $answer->status >= 500 || \in_array($answer->status, [401, 403, 408, 409, 429], true)) {
            return new ProviderOutcome('unknown', null, $answer === null ? 'no_response' : "http_{$answer->status}");
        }
        $json = $answer->json();
        if (self::ok($answer)) {
            $ref = \is_array($json['data'] ?? null) ? $reference($json['data']) : null;

            return $ref === null ? new ProviderOutcome('unknown', null, 'unreadable_answer') : new ProviderOutcome('accepted', $ref);
        }

        return $answer->status >= 400 && $answer->status < 500 && ($json['status'] ?? null) === false
            ? new ProviderOutcome('refused', null, "http_{$answer->status}")
            : new ProviderOutcome('unknown', null, 'unreadable_answer');
    }

    private static function ok(Response $answer): bool
    {
        return $answer->status >= 200 && $answer->status < 300 && ($answer->json()['status'] ?? null) === true;
    }

    /** @param array<string, mixed>|null $body @return Response|null null when no response arrived */
    private function call(string $providerAccountId, string $method, string $path, ?array $body = null): ?Response
    {
        $key = ($this->secretKey)($providerAccountId);
        if (!\is_string($key) || preg_match('/^sk_test_[A-Za-z0-9]{8,200}$/D', $key) !== 1) {
            throw new SiloKitException(ErrorCode::RealMoneyBlocked, 'Only a Paystack test key is accepted while the real-money gate is closed.');
        }
        try {
            return $this->http->request($method, rtrim($this->baseUrl, '/') . $path,
                ['Authorization' => "Bearer {$key}", 'Accept' => 'application/json'] + ($body === null ? [] : ['Content-Type' => 'application/json']),
                $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), self::TIMEOUT);
        } catch (TransportFailure) {
            return null;
        }
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private static function notification(string $rawBody): array
    {
        $json = (new Response(200, $rawBody))->json();
        if (!\is_string($json['event'] ?? null) || !\is_array($json['data'] ?? null)) {
            throw new \InvalidArgumentException('Not a Paystack notification.');
        }

        return [$json['event'], $json['data']];
    }

    /** Paystack notifications carry no event id: derived per paystack.md, else a hash of the raw body. */
    private static function eventId(string $event, mixed $id, string $rawBody): string
    {
        return (\is_int($id) || (\is_string($id) && $id !== '')) ? "{$event}:{$id}" : "{$event}:sha256:" . hash('sha256', $rawBody);
    }

    private static function money(mixed $amount, mixed $currency): ?Money
    {
        if (!\is_int($amount) || $amount < 0 || !\is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return null;
        }
        try {
            return Money::of($amount, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $data */
    private static function string(array $data, string $key): string
    {
        $v = $data[$key] ?? null;
        if (!\is_string($v) || $v === '' || \strlen($v) > 200) {
            throw new \InvalidArgumentException("No {$key}.");
        }

        return $v;
    }

    /** @param array<string, mixed> $data */
    private static function scalar(array $data, string $key): string
    {
        $v = $data[$key] ?? null;

        return \is_int($v) ? (string) $v : self::string($data, $key);
    }
}
