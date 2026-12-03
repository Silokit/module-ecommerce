<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Ecommerce\Escrow\EscrowState;

final class EscrowStateTest extends TestCase
{
    private static function held(int $minor = 10000): EscrowState
    {
        $e = new EscrowState(Currency::of('ZAR'));
        $e->initiateFunding();
        $e->fundingVerified($minor);
        $e->hold();

        return $e;
    }

    private static function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode->value;
        }

        return null;
    }

    public function testFundingCanFailAndBeRetriedOnTheSameEscrowAndOnlyEmptyEscrowsClose(): void
    {
        $e = new EscrowState(Currency::of('ZAR'));
        $e->initiateFunding();
        $e->fundingFailed();
        $e->initiateFunding();
        self::assertSame('FUNDING_PENDING', $e->state);
        $e->fundingVerified(500);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->cancel()), 'collected funds');
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->expire()));
        self::assertSame('FUNDED', $e->state);
        self::assertSame('VALIDATION_FAILED', self::code(fn () => (new EscrowState(Currency::of('ZAR')))->fundingVerified(0)));
    }

    public function testAnUnknownLegIsReconciledBeforeAnythingElseMoves(): void
    {
        $e = self::held();
        $e->submitLeg('l1', 'release', 3000);
        $e->legUnknown('l1');
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->legUnknown('l1')));
        self::assertSame('PROVIDER_OUTCOME_UNKNOWN', self::code(fn () => $e->submitLeg('l2', 'refund', 1000)));
        self::assertSame(['3000', '0'], [$e->amounts()['pending_release'], $e->amounts()['pending_refund']]);
        self::assertSame(7000, $e->spendable(), 'money in flight is not spendable');
        $e->legSucceeded('l1'); // reconciled
        self::assertSame(['HELD', '7000', '3000', '0'], [$e->state, $e->amounts()['held'], $e->amounts()['released'], $e->amounts()['pending_release']]);
        $e->submitLeg('l2', 'refund', 7000);
        $e->legSucceeded('l2');
        self::assertSame('SETTLED_SPLIT', $e->state);
    }

    public function testADisputeWithConfirmedNonSubmissionCancelsTheInFlightLeg(): void
    {
        $e = self::held();
        $e->submitLeg('l1', 'release', 10000);
        $e->dispute(nonSubmissionConfirmed: true);
        self::assertSame(['DISPUTED', 'cancelled', '0', 10000], [$e->state, $e->legs()['l1']['status'], $e->amounts()['pending_release'], $e->spendable()]);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->legSucceeded('l1')), 'a cancelled leg never pays');
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->submitLeg('l2', 'release', 1)), 'not while disputed');
        $e->startResolution();
        $e->submitLeg('l2', 'refund', 10000);
        $e->legSucceeded('l2');
        self::assertSame('REFUNDED', $e->state);
    }

    public function testEveryFailedStepLeavesNothingChanged(): void
    {
        $e = self::held();
        $e->submitLeg('l1', 'release', 6000);
        $snapshot = [$e->state, $e->amounts(), $e->legs()];
        foreach ([fn () => $e->submitLeg('l2', 'release', 1), fn () => $e->submitLeg('l1', 'refund', 1), fn () => $e->legSucceeded('nope'),
            fn () => $e->hold(), fn () => $e->dispute(), fn () => $e->withdrawDispute(), fn () => $e->submitLeg('l3', 'sideways', 1)] as $bad) {
            self::assertNotNull(self::code($bad));
            self::assertSame($snapshot, [$e->state, $e->amounts(), $e->legs()]);
        }
    }

    public function testRestoreRejectsBrokenAmountsAndUnknownStates(): void
    {
        $e = self::held();
        $e->submitLeg('l1', 'release', 4000);
        $copy = EscrowState::restore(Currency::of('ZAR'), $e->state, $e->amounts(), $e->legs());
        self::assertSame([$e->state, $e->amounts(), $e->legs()], [$copy->state, $copy->amounts(), $copy->legs()]);
        $broken = ['held' => '9999'] + $e->amounts();
        $this->expectException(\LogicException::class);
        EscrowState::restore(Currency::of('ZAR'), 'HELD', $broken, []);
    }

    public function testUnknownStatesAndInvalidFeesAreRefused(): void
    {
        self::assertSame('VALIDATION_FAILED', self::code(fn () => EscrowState::restore(Currency::of('ZAR'), 'FROZEN_SOLID', ['funded' => 0, 'held' => 0, 'released' => 0,
            'refunded' => 0, 'fee_allocated' => 0, 'reversed' => 0, 'blocked' => 0, 'shortfall' => 0], [])));
        $e = self::held();
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $e->submitLeg('l1', 'release', 1000, 1000)), 'a fee is below its gross');
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $e->submitLeg('l1', 'refund', 1000, 1)), 'refunds carry no fee');
        self::assertSame('VALIDATION_FAILED', self::code(fn () => $e->submitLeg('l1', 'release', 1000, -1)));
    }

    public function testALegIdIsNeverReusedSoNothingIsPaidTwice(): void
    {
        $e = self::held();
        $e->submitLeg('l1', 'release', 4000);
        $e->legSucceeded('l1');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $e->submitLeg('l1', 'release', 4000)));
        self::assertSame(['HELD', 'succeeded', '6000'], [$e->state, $e->legs()['l1']['status'], $e->amounts()['held']]);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $e->legSucceeded('l1')), 'and its success is counted once');
    }

    public function testRestoredDataMustBeConsistentAndClosingNeedsAnEmptyEscrow(): void
    {
        $zero = ['funded' => '0', 'held' => '0', 'released' => '0', 'refunded' => '0', 'fee_allocated' => '0', 'reversed' => '0', 'blocked' => '0', 'shortfall' => '0'];
        $pending = EscrowState::restore(Currency::of('ZAR'), 'FUNDING_PENDING', ['funded' => '500', 'held' => '500'] + $zero, []);
        self::assertSame('INVALID_TRANSITION', self::code(fn () => $pending->cancel()), 'never cancel collected money, however it got there');
        foreach ([
            [['funded' => '0', 'released' => '-1', 'held' => '1'] + $zero, []],
            [['funded' => '100', 'held' => '100'] + $zero, ['l1' => ['kind' => 'release', 'gross' => 101, 'fee' => 0, 'status' => 'submitted']]],
            [['funded' => '100', 'held' => '100', 'blocked' => '101'] + $zero, []],
        ] as [$amounts, $legs]) {
            try {
                EscrowState::restore(Currency::of('ZAR'), 'RELEASE_PENDING', $amounts, $legs);
                $accepted = true;
            } catch (\LogicException) {
                $accepted = false;
            }
            self::assertFalse($accepted, json_encode($amounts));
        }
    }

    public function testAFailedLegCoveringShortfallEndsInTheStateItsHistoryGives(): void
    {
        // Released 3000, a 5000 release in flight, then a 7000 chargeback: 2000 applies, 5000 is shortfall.
        $e = self::held(10_000);
        $e->submitLeg('l1', 'release', 3000);
        $e->legSucceeded('l1');
        $e->submitLeg('l2', 'release', 5000);
        self::assertSame(['applied' => 2000, 'shortfall' => 5000, 'escrow_changed' => true], $e->reversalConfirmed('c1', 7000));
        self::assertSame('RELEASE_PENDING', $e->state);
        self::assertSame(5000, $e->legFailed('l2'), "the failed leg's funds cover the shortfall");
        self::assertSame(['RELEASED', '0', '3000', '7000', '0'], [$e->state, $e->amounts()['held'], $e->amounts()['released'], $e->amounts()['reversed'], $e->amounts()['shortfall']]);

        // The same with an earlier refund: REFUND_PENDING -> REFUNDED.
        $r = self::held(10_000);
        $r->submitLeg('r1', 'refund', 4000);
        $r->legSucceeded('r1');
        $r->submitLeg('r2', 'refund', 6000);
        $r->reversalConfirmed('c1', 6000);
        $r->legFailed('r2');
        self::assertSame('REFUNDED', $r->state);

        // Release and refund before: SETTLED_SPLIT.
        $s = self::held(10_000);
        $s->submitLeg('a', 'release', 2000);
        $s->legSucceeded('a');
        $s->submitLeg('b', 'refund', 2000);
        $s->legSucceeded('b');
        $s->submitLeg('c', 'release', 6000);
        $s->reversalConfirmed('c1', 6000);
        $s->legFailed('c');
        self::assertSame('SETTLED_SPLIT', $s->state);
    }

    public function testBlocksAreKeptPerCaseAndRestored(): void
    {
        $e = self::held(10_000);
        self::assertSame(6000, $e->reversalNotified('c1', 6000));
        self::assertSame(4000, $e->reversalNotified('c2', 9000), 'only what is still unblocked');
        self::assertSame('IDEMPOTENCY_CONFLICT', self::code(fn () => $e->reversalNotified('c1', 1)));
        self::assertSame('INSUFFICIENT_FUNDS', self::code(fn () => $e->submitLeg('l1', 'release', 1)));
        $copy = EscrowState::restore(Currency::of('ZAR'), $e->state, $e->amounts(), $e->legs(), $e->blocks());
        $copy->reversalRejected('c1');
        self::assertSame('4000', $copy->amounts()['blocked']);
        $this->expectException(\LogicException::class);
        EscrowState::restore(Currency::of('ZAR'), $e->state, $e->amounts(), $e->legs(), ['c1' => 6000]);
    }
}
