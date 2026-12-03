<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Conformance;

use PHPUnit\Framework\Attributes\DataProvider;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Ecommerce\Escrow\EscrowState;

/**
 * conformance/vectors/escrow-scenarios.json, step by step. F2 (fees) and F3 (chargebacks) were approved
 * on 3 Dec 2026: fee scenarios run in full. Chargeback steps are reported incomplete, never passed,
 * until reversals are built.
 */
final class EscrowScenariosTest extends ContractsTestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function scenarios(): iterable
    {
        foreach (self::json('conformance/vectors/escrow-scenarios.json')['scenarios'] as $s) {
            yield $s['name'] => [$s];
        }
    }


    /** @param array<string, mixed> $scenario */
    #[DataProvider('scenarios')]
    public function testScenario(array $scenario): void
    {
        $escrow = new EscrowState(Currency::of('ZAR'));
        $unallocated = 0;
        $last = \count($scenario['steps']) - 1;
        foreach ($scenario['steps'] as $i => $step) {
            if (str_starts_with($step['op'], 'reversal_') && !method_exists($escrow, 'reversalNotified')) {
                self::assertContains('F3', $scenario['amendments'] ?? [], 'only F3-tagged scenarios have reversals');
                self::markTestIncomplete('F3 chargebacks are approved but not built yet.');
            }
            try {
                $unallocated += self::apply($escrow, $step);
                $error = null;
            } catch (SiloKitException $e) {
                $error = $e->errorCode->value;
            }
            self::assertSame($i === $last ? ($scenario['final_step_error'] ?? null) : null, $error, "step {$i} ({$step['op']})");
        }
        self::assertSame($scenario['expect']['state'], $escrow->state);
        $amounts = $escrow->amounts();
        foreach ($scenario['expect']['amounts'] as $k => $v) {
            self::assertSame((string) $v, $amounts[$k], $k);
        }
        self::assertSame($scenario['expect']['unallocated'] ?? 0, $unallocated);
    }

    /** @param array<string, mixed> $step @return int unallocated */
    private static function apply(EscrowState $e, array $step): int
    {
        switch ($step['op']) {
            case 'initiate_funding': $e->initiateFunding(); break;
            case 'funding_failed': $e->fundingFailed(); break;
            case 'cancel': $e->cancel((bool) ($step['funding_outcome_unknown'] ?? false)); break;
            case 'expire': $e->expire((bool) ($step['funding_outcome_unknown'] ?? false)); break;
            case 'funding_verified': return $e->fundingVerified((int) $step['amount']);
            case 'hold': $e->hold(); break;
            case 'submit_leg': $e->submitLeg($step['leg'], $step['kind'], (int) $step['gross'], (int) ($step['fee'] ?? 0)); break;
            case 'leg_succeeded': $e->legSucceeded($step['leg']); break;
            case 'leg_failed': $e->legFailed($step['leg']); break;
            case 'leg_unknown': $e->legUnknown($step['leg']); break;
            case 'dispute': $e->dispute((bool) ($step['non_submission_confirmed'] ?? false)); break;
            case 'start_resolution': $e->startResolution(); break;
            case 'withdraw_dispute': $e->withdrawDispute(); break;
            default: self::fail("Unknown op {$step['op']}");
        }

        return 0;
    }
}
