<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Money;
use SiloKit\Ecommerce\Payment\Http\Response;
use SiloKit\Ecommerce\Payment\Http\Transport;
use SiloKit\Ecommerce\Payment\Http\TransportFailure;
use SiloKit\Ecommerce\Payment\Paystack\PaystackAdapter;
use SiloKit\Ecommerce\Payment\PayoutDestination;

/**
 * The Paystack adapter against recorded answers shaped like Paystack's documented API (no network).
 * What these answers look like in Paystack's test mode is still to confirm (paystack.md).
 */
final class PaystackAdapterTest extends TestCase
{
    private const ACCOUNT = 'pac_01J00000000000000000000001';
    private const KEY = 'sk_test_0123456789abcdef';
    private const INTENT = 'pin_01J00000000000000000000001';

    /** @var list<array{0: string, 1: string, 2: array<string, string>, 3: ?string}> */
    private array $sent = [];
    /** @var list<Response|TransportFailure> */
    private array $answers = [];
    private string $key = self::KEY;

    private function adapter(): PaystackAdapter
    {
        $http = new class($this) implements Transport {
            public function __construct(private readonly PaystackAdapterTest $test)
            {
            }

            public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): Response
            {
                return $this->test->provider($method, $url, $headers, $body);
            }
        };

        return new PaystackAdapter($http, fn (string $account): string => $this->key,
            static fn (array $intent): array => ['email' => 'payer@example.com', 'callback_url' => 'https://shop.example/paid']);
    }

    /** @internal the recorded provider: records the request, answers the next recorded answer */
    public function provider(string $method, string $url, array $headers, ?string $body): Response
    {
        $this->sent[] = [$method, $url, $headers, $body];
        $next = array_shift($this->answers) ?? throw new \LogicException("Unexpected call {$method} {$url}");
        if ($next instanceof TransportFailure) {
            throw $next;
        }

        return $next;
    }

    private function answer(int $status, array $json): void
    {
        $this->answers[] = new Response($status, json_encode($json, JSON_THROW_ON_ERROR));
    }

    private static function intent(int $amount = 15000, string $currency = 'ZAR'): array
    {
        return ['payment_intent_id' => self::INTENT, 'provider_account_id' => self::ACCOUNT, 'amount' => ['amount' => (string) $amount, 'currency' => $currency]];
    }

    public function testTheDeclarationIsTheApprovedContractFixture(): void
    {
        $dir = getenv('SILOKIT_CONTRACTS_DIR') ?: \dirname(__DIR__, 2) . '/.contracts';
        $file = "{$dir}/fixtures/valid/payment__provider-adapter-declaration__paystack-test.json";
        if (!is_file($file)) {
            self::markTestSkipped('Needs the contracts checkout (SILOKIT_CONTRACTS_DIR).');
        }
        self::assertSame(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), $this->adapter()->declaration());
    }

    public function testSignatureIsHmacSha512OverTheRawBytesWithNoReplayClaim(): void
    {
        $body = '{"event":"charge.success","data":{"id":1}}';
        $signature = hash_hmac('sha512', $body, self::KEY);
        $now = new \DateTimeImmutable();
        self::assertSame(['signature' => 'passed', 'replay_protection' => 'not_supported'], $this->adapter()->verify($body, ['x-paystack-signature' => $signature], self::KEY, $now));
        self::assertSame('failed', $this->adapter()->verify($body . ' ', ['x-paystack-signature' => $signature], self::KEY, $now)['signature'], 'raw bytes, not re-encoded JSON');
        self::assertSame('failed', $this->adapter()->verify($body, ['x-paystack-signature' => hash_hmac('sha256', $body, self::KEY)], self::KEY, $now)['signature']);
        self::assertSame('failed', $this->adapter()->verify($body, [], self::KEY, $now)['signature']);
    }

    public function testCheckoutSendsOurReferenceAndAccountAndNeverALiveKey(): void
    {
        $this->answer(200, ['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => self::INTENT]]);
        $session = $this->adapter()->checkout(self::intent());
        self::assertSame([self::INTENT, 'https://checkout.paystack.com/abc'], [$session->providerReference, $session->redirectUrl]);
        [$method, $url, $headers, $body] = $this->sent[0];
        self::assertSame(['POST', 'https://api.paystack.co/transaction/initialize', 'Bearer ' . self::KEY], [$method, $url, $headers['Authorization']]);
        $sent = json_decode((string) $body, true);
        self::assertSame([15000, 'ZAR', self::INTENT, self::ACCOUNT], [$sent['amount'], $sent['currency'], $sent['reference'], $sent['metadata']['silokit_provider_account_id']]);

        $this->key = 'sk_live_0123456789abcdef';
        try {
            $this->adapter()->checkout(self::intent());
            self::fail('a live key was used');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::RealMoneyBlocked, $e->errorCode);
            self::assertStringNotContainsString('sk_live', $e->getMessage());
        }
        self::assertCount(1, $this->sent, 'refused before any call');
    }

    public function testACheckoutWithoutAnAnswerIsUnknownNeverRetried(): void
    {
        $this->answers[] = new TransportFailure('timeout');
        try {
            $this->adapter()->checkout(self::intent());
            self::fail('no outcome reported');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ProviderOutcomeUnknown, $e->errorCode);
        }
        self::assertCount(1, $this->sent);
    }

    public function testCollectionStatusMapsPaystackAndReportsItsFee(): void
    {
        $this->answer(200, ['status' => true, 'data' => ['reference' => self::INTENT, 'status' => 'success', 'amount' => 15000, 'currency' => 'ZAR', 'fees' => 435, 'paid_at' => '2026-12-04T10:00:00.000Z']]);
        $s = $this->adapter()->collectionStatus(self::ACCOUNT, self::INTENT);
        self::assertSame(['collected', 15000, 435, true], [$s->status, $s->amount?->minor, $s->providerFee?->minor, $s->intoApprovedCustody]);
        self::assertSame('https://api.paystack.co/transaction/verify/' . self::INTENT, $this->sent[0][1]);

        foreach (['abandoned' => 'failed', 'failed' => 'failed', 'ongoing' => 'pending', 'queued' => 'pending', 'reversed' => 'unknown', 'odd' => 'unknown'] as $paystack => $ours) {
            $this->answer(200, ['status' => true, 'data' => ['reference' => self::INTENT, 'status' => $paystack, 'amount' => 15000, 'currency' => 'ZAR']]);
            self::assertSame($ours, $this->adapter()->collectionStatus(self::ACCOUNT, self::INTENT)->status, $paystack);
        }
    }

    public function testAnythingButAClearAnswerIsUnknown(): void
    {
        $this->answer(401, ['status' => false, 'message' => 'Invalid key']);
        $this->answer(404, ['status' => false, 'message' => 'Transaction reference not found']);
        $this->answer(500, ['status' => false]);
        $this->answers[] = new Response(200, 'not json');
        $this->answer(200, ['status' => true, 'data' => ['reference' => 'someone-else', 'status' => 'success', 'amount' => 1, 'currency' => 'ZAR']]);
        $this->answer(200, ['status' => true, 'data' => ['reference' => self::INTENT, 'status' => 'success', 'amount' => '150.00', 'currency' => 'ZAR']]);
        $this->answers[] = new TransportFailure('timeout');
        for ($i = 0; $i < 7; ++$i) {
            self::assertSame('unknown', $this->adapter()->collectionStatus(self::ACCOUNT, self::INTENT)->status, "answer {$i}");
        }
    }

    public function testParseReadsOnlyChargeSuccessAndDerivesAStableEventId(): void
    {
        $body = json_encode(['event' => 'charge.success', 'data' => ['id' => 302961, 'reference' => self::INTENT, 'amount' => 15000, 'currency' => 'ZAR',
            'metadata' => ['silokit_provider_account_id' => self::ACCOUNT]]]);
        $e = $this->adapter()->parse($body);
        self::assertSame(['charge.success:302961', 'collection_confirmed', self::ACCOUNT, self::INTENT, self::INTENT, 15000],
            [$e->eventId, $e->type, $e->providerAccountId, $e->providerReference, $e->paymentIntentId, $e->amount->minor]);

        foreach ([['event' => 'transfer.success', 'data' => ['reference' => 'x']], ['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => self::INTENT, 'amount' => 1, 'currency' => 'ZAR']]] as $other) {
            try {
                $this->adapter()->parse(json_encode($other));
                self::fail('accepted ' . json_encode($other));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMoneyOutNotificationsAreClaimsWithDerivedIds(): void
    {
        $refund = $this->adapter()->parseMoneyOut(json_encode(['event' => 'refund.processed', 'data' => ['id' => 777, 'amount' => 5000, 'currency' => 'ZAR']]));
        self::assertSame(['refund.processed:777', 'refund_succeeded', '777', 5000], [$refund->eventId, $refund->type, $refund->reference, $refund->amount?->minor]);
        $transfer = $this->adapter()->parseMoneyOut(json_encode(['event' => 'transfer.reversed', 'data' => ['reference' => 'pot_01j00000000000000000000001', 'transfer_code' => 'TRF_1', 'amount' => 900, 'currency' => 'ZAR']]));
        self::assertSame(['transfer.reversed:TRF_1', 'payout_reversed'], [$transfer->eventId, $transfer->type]);
    }

    public function testRefundsAreNeverAssumedAndOnlyADefiniteNoIsRefused(): void
    {
        $this->answer(200, ['status' => true, 'data' => ['id' => 4321, 'status' => 'pending']]);
        $ok = $this->adapter()->startRefund(self::ACCOUNT, self::INTENT, Money::of(5000, 'ZAR'), 'rfd_01J00000000000000000000001');
        self::assertSame(['accepted', '4321'], [$ok->outcome, $ok->providerReference]);
        self::assertSame(['transaction' => self::INTENT, 'amount' => 5000], json_decode((string) $this->sent[0][3], true));

        $this->answer(400, ['status' => false, 'message' => 'Transaction has been fully reversed']);
        self::assertSame('refused', $this->adapter()->startRefund(self::ACCOUNT, self::INTENT, Money::of(5000, 'ZAR'), 'r')->outcome);
        foreach ([[401, ['status' => false]], [500, ['status' => false]], [200, ['status' => true, 'data' => []]]] as [$code, $json]) {
            $this->answer($code, $json);
            self::assertSame('unknown', $this->adapter()->startRefund(self::ACCOUNT, self::INTENT, Money::of(5000, 'ZAR'), 'r')->outcome, (string) $code);
        }
        $this->answers[] = new TransportFailure('timeout');
        self::assertSame('unknown', $this->adapter()->startRefund(self::ACCOUNT, self::INTENT, Money::of(5000, 'ZAR'), 'r')->outcome);

        $this->answer(200, ['status' => true, 'data' => ['id' => 4321, 'status' => 'processed', 'amount' => 5000, 'currency' => 'ZAR']]);
        self::assertSame('succeeded', $this->adapter()->refundStatus(self::ACCOUNT, '4321')->status);
    }

    public function testADestinationIsVerifiedThenKeptOnlyAsARecipientCode(): void
    {
        $destination = new PayoutDestination('ZA', 'ZAR', '632005', '1234567890', 'T Mokoena', 'personal', 'identity_number', '9001015009087');
        self::assertSame('****7890', $destination->masked());
        self::assertStringNotContainsString('1234567890', (string) $destination . print_r($destination, true));

        $this->answer(200, ['status' => true, 'data' => ['verified' => true]]);
        $this->answer(201, ['status' => true, 'data' => ['recipient_code' => 'RCP_abc123']]);
        $check = $this->adapter()->verifyDestination(self::ACCOUNT, $destination);
        self::assertSame(['verified', 'RCP_abc123', '****7890'], [$check->status, $check->providerDestinationRef, $check->masked]);
        self::assertSame('identityNumber', json_decode((string) $this->sent[0][3], true)['document_type']);
        self::assertSame('basa', json_decode((string) $this->sent[1][3], true)['type']);

        $this->answer(200, ['status' => true, 'data' => ['verified' => false]]);
        self::assertSame('not_verified', $this->adapter()->verifyDestination(self::ACCOUNT, $destination)->status);
        $this->answers[] = new TransportFailure('timeout');
        self::assertSame('unknown', $this->adapter()->verifyDestination(self::ACCOUNT, $destination)->status);
        self::assertSame('not_supported', $this->adapter()->verifyDestination(self::ACCOUNT,
            new PayoutDestination('NG', 'NGN', '058', '0123456789', 'A B', 'personal', 'passport_number', 'A1'))->status);
    }

    public function testPayoutsCarryOurLowercaseReferenceAndAreReadByIt(): void
    {
        $payout = 'pot_01J00000000000000000000001';
        $this->answer(200, ['status' => true, 'data' => ['reference' => strtolower($payout), 'status' => 'pending', 'transfer_code' => 'TRF_1']]);
        self::assertSame('accepted', $this->adapter()->startPayout(self::ACCOUNT, 'RCP_abc123', Money::of(9000, 'ZAR'), $payout)->outcome);
        $sent = json_decode((string) $this->sent[0][3], true);
        self::assertSame(['balance', 9000, 'RCP_abc123', 'ZAR', strtolower($payout)], [$sent['source'], $sent['amount'], $sent['recipient'], $sent['currency'], $sent['reference']]);

        foreach (['success' => 'succeeded', 'otp' => 'pending', 'blocked' => 'failed', 'reversed' => 'reversed'] as $paystack => $ours) {
            $this->answer(200, ['status' => true, 'data' => ['reference' => strtolower($payout), 'status' => $paystack, 'amount' => 9000, 'currency' => 'ZAR']]);
            self::assertSame($ours, $this->adapter()->payoutStatus(self::ACCOUNT, $payout)->status, $paystack);
        }
        self::assertSame('refused', $this->adapter()->startPayout(self::ACCOUNT, 'not-a-recipient', Money::of(9000, 'ZAR'), $payout)->outcome);
    }

    public function testAPayeeAccountIsASubaccountAndATransferRecipient(): void
    {
        $destination = ['kind' => 'bank_account', 'country' => 'ZA', 'holder_name' => 'Runner A', 'bank_code' => '250655', 'account_number' => '62000006789'];
        $this->answer(201, ['status' => true, 'data' => ['subaccount_code' => 'ACCT_8f4s1eq7ml6rlzj', 'is_verified' => true]]);
        $this->answer(201, ['status' => true, 'data' => ['recipient_code' => 'RCP_t0ki6ar8bq3q8ry']]);
        $r = $this->adapter()->createPayeeAccount(self::ACCOUNT, $destination);
        self::assertSame(['verified', 'ACCT_8f4s1eq7ml6rlzj', 'RCP_t0ki6ar8bq3q8ry', 'Bank ****6789'], [$r->status, $r->providerCode, $r->payoutCode, $r->display]);
        self::assertSame([['POST', 'https://api.paystack.co/subaccount'], ['POST', 'https://api.paystack.co/transferrecipient']],
            array_map(static fn (array $s): array => [$s[0], $s[1]], $this->sent));
        self::assertSame(['type' => 'basa', 'name' => 'Runner A', 'account_number' => '62000006789', 'bank_code' => '250655', 'currency' => 'ZAR'],
            json_decode((string) $this->sent[1][3], true));

        // No recipient: the account still takes split shares; a payout to it is refused until it has one.
        $this->sent = [];
        $this->answer(201, ['status' => true, 'data' => ['subaccount_code' => 'ACCT_abc', 'is_verified' => true]]);
        $this->answer(500, ['status' => false]);
        self::assertSame(['verified', null], [($r = $this->adapter()->createPayeeAccount(self::ACCOUNT, $destination))->status, $r->payoutCode]);
    }
}
