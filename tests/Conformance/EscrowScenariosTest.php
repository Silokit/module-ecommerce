<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Conformance;

use PHPUnit\Framework\Attributes\DataProvider;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Ecommerce\Escrow\EscrowState;

/**
 * conformance/vectors/escrow-scenarios.json, step by step. Scenarios that need an undecided proposal
 * (F2 fees, F3 chargebacks) aren't skipped: they must be refused at exactly the step that needs it.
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

    /** @param array<string, mixed> $step */
    private static function awaitsDecision(array $step): ?string
    {
        if (str_starts_with($step['op'], 'reversal_')) {
            return 'F3';
        }

        return ($step['op'] === 'submit_leg' && (int) ($step['fee'] ?? 0) !== 0) ? 'F2' : null;
    }

    /** @param array<string, mixed> $scenario */
    #[DataProvider('scenarios')]
    public function testScenario(array $scenario): void
    {
        $escrow = new EscrowState(Currency::of('ZAR'));
        $unallocated = 0;
        $last = \count($scenario['steps']) - 1;
        foreach ($scenario['steps'] as $i => $step) {
            if (($decision = self::awaitsDecision($step)) !== null) {
                self::assertContains($decision, $scenario['proposals'] ?? [], 'only proposal-tagged scenarios may need an undecided feature');
                if ($decision === 'F2') {
                    try {
                        $escrow->submitLeg($step['leg'], $step['kind'], (int) $step['gross'], (int) $step['fee']);
                        self::fail('A leg fee was accepted before F2 is decided.');
                    } catch (SiloKitException $e) {
                        self::assertSame('VALIDATION_FAILED', $e->errorCode->value);
                    }
                } else {
                    self::assertFalse(method_exists($escrow, 'reversalConfirmed') || method_exists($escrow, 'reversalNotified'), 'chargebacks are not modelled before F3');
                }

                return; // the rest of this scenario depends on the decision
            }
            try {
                $unallocated += self::apply($escrow, $step);
                $error = null;
            } catch (SiloKitException $e) {
                $error = $e->errorCode->value;
            }
            self::assertSame($i === $last ? ($scenario['final_step_error'] ?? null) : null, $error, "step {$i} ({$step['op']})");
        }
        self::assertSame([], array_intersect($scenario['proposals'] ?? [], ['F2', 'F3']), 'a scenario tagged F2/F3 must have needed it');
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
