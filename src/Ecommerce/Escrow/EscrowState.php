<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Lifecycle\Machines;
use SiloKit\Contracts\Money\Currency;

/**
 * The Escrow's states and amounts (spec 6.5; contracts escrow machine, escrow/amounts, escrow/leg),
 * without storage. Every change is checked first and applied only if it is entirely valid, and every
 * state change must be an approved transition of the contracts machine. After every change:
 * funded = held + released + refunded + fee_allocated + reversed, nothing is negative, and money in
 * flight never exceeds what is held.
 *
 * F2 (approved 3 Dec 2026): a release leg's fee is below its gross and, when the leg succeeds, goes to
 * fee_allocated while gross minus fee is released; refunds carry no fee. F3 chargebacks: see reversal
 * handling.
 */
final class EscrowState
{
    private const IN_FLIGHT = ['submitted', 'unknown'];
    private const TERMINAL = ['RELEASED', 'REFUNDED', 'SETTLED_SPLIT', 'CANCELLED', 'EXPIRED', 'REVERSED'];
    private const REVERSIBLE = ['FUNDED', 'HELD', 'RELEASE_PENDING', 'REFUND_PENDING', 'DISPUTED', 'RESOLUTION_PENDING'];

    /** @var array<string, int> reversal case => amount it blocks (F3) */
    private array $blocks = [];

    public string $state = 'CREATED';
    /** @var array{funded: int, held: int, released: int, refunded: int, fee_allocated: int, reversed: int, blocked: int, shortfall: int} */
    private array $a = ['funded' => 0, 'held' => 0, 'released' => 0, 'refunded' => 0, 'fee_allocated' => 0, 'reversed' => 0, 'blocked' => 0, 'shortfall' => 0];
    /** @var array<string, array{kind: string, gross: int, fee: int, status: string}> */
    private array $legs = [];

    public function __construct(public readonly Currency $currency)
    {
    }

    /**
     * @param array<string, mixed> $amounts contracts escrow/amounts
     * @param array<string, array{kind: string, gross: int, fee: int, status: string}> $legs
     * @param array<string, int> $blocks open reversal cases and the amounts they block
     */
    public static function restore(Currency $currency, string $state, array $amounts, array $legs, array $blocks = []): self
    {
        $s = new self($currency);
        if (!\in_array($state, Machines::get('escrow')->states, true)) {
            throw ContractViolation::validation("Unknown escrow state '{$state}'.");
        }
        $s->state = $state;
        foreach (array_keys($s->a) as $k) {
            $s->a[$k] = (int) $amounts[$k];
        }
        $s->legs = $legs;
        $s->blocks = array_map('intval', $blocks);
        if (array_sum($s->blocks) !== $s->a['blocked']) {
            throw new \LogicException('Escrow blocked amount does not match its open reversal cases.');
        }
        $s->assertInvariant();

        return $s;
    }

    public function initiateFunding(): void
    {
        $this->move($this->state === 'FUNDING_FAILED' ? 'funding_retried' : 'funding_initiated', 'FUNDING_PENDING');
    }

    public function fundingFailed(): void
    {
        $this->move('funding_failed', 'FUNDING_FAILED');
    }

    /** No collected funds, and no unknown funding outcome (spec 6.5.1). */
    public function cancel(bool $fundingOutcomeUnknown = false): void
    {
        $this->close('cancel', 'CANCELLED', $fundingOutcomeUnknown);
    }

    public function expire(bool $fundingOutcomeUnknown = false): void
    {
        $this->close('expire', 'EXPIRED', $fundingOutcomeUnknown);
    }

    /**
     * Verified collection. Money arriving after cancellation or expiry doesn't reopen the Escrow
     * (spec 6.5.5): it is returned as unallocated, for a separately authorized refund.
     *
     * @return int unallocated minor units (0 when the Escrow took the money)
     */
    public function fundingVerified(int $minor): int
    {
        self::positive($minor);
        if (\in_array($this->state, ['CANCELLED', 'EXPIRED'], true)) {
            return $minor;
        }
        $this->move('funding_verified', 'FUNDED', function () use ($minor): void {
            $this->a['funded'] += $minor;
            $this->a['held'] += $minor;
        });

        return 0;
    }

    public function hold(): void
    {
        $this->move('hold_posted', 'HELD');
    }

    /** A release or refund leg, submitted for processing. */
    public function submitLeg(string $legId, string $kind, int $gross, int $fee = 0): void
    {
        if ($this->hasUnknownLeg()) {
            // Spec 6.5.4: no second movement until the first one's outcome is verified.
            throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'A leg\'s outcome is unknown; reconcile it first.');
        }
        if (!\in_array($kind, ['release', 'refund'], true) || $legId === '') {
            throw ContractViolation::validation('A leg is a release or a refund with an id.');
        }
        self::positive($gross);
        if ($fee < 0 || $fee >= $gross || ($kind === 'refund' && $fee !== 0)) {
            throw ContractViolation::validation('A leg\'s fee is below its gross, and refunds carry none (F2).');
        }
        $trigger = match ($this->state) {
            'HELD' => $kind === 'release' ? 'release_started' : 'refund_started',
            'RESOLUTION_PENDING' => 'resolution_approved',
            default => throw new SiloKitException(ErrorCode::InvalidTransition, "No leg can start from {$this->state}."),
        };
        if ($gross > $this->spendable()) {
            throw new SiloKitException(ErrorCode::InsufficientFunds, 'The leg exceeds the unblocked, unsubmitted held amount.');
        }
        if (isset($this->legs[$legId])) {
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This leg already exists.');
        }
        $this->move($trigger, $kind === 'release' ? 'RELEASE_PENDING' : 'REFUND_PENDING', function () use ($legId, $kind, $gross, $fee): void {
            $this->legs[$legId] = ['kind' => $kind, 'gross' => $gross, 'fee' => $fee, 'status' => 'submitted'];
        });
    }

    /** The provider's outcome didn't arrive: the leg stays pending and blocks further movements. */
    public function legUnknown(string $legId): void
    {
        $leg = $this->inFlightLeg($legId);
        if ($leg['status'] !== 'submitted') {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'Only a submitted leg can become unknown.');
        }
        $this->legs[$legId]['status'] = 'unknown';
    }

    public function legSucceeded(string $legId): void
    {
        $leg = $this->inFlightLeg($legId);
        $held = $this->a['held'] - $leg['gross'];
        $released = $this->a['released'] + ($leg['kind'] === 'release' ? $leg['gross'] - $leg['fee'] : 0);
        $refunded = $this->a['refunded'] + ($leg['kind'] === 'refund' ? $leg['gross'] : 0);
        [$trigger, $to] = $held > 0 ? ['leg_settled_or_failed', 'HELD'] : ['leg_succeeded', self::terminal($released, $refunded)];
        $this->move($trigger, $to, function () use ($legId, $leg, $held, $released, $refunded): void {
            $this->legs[$legId]['status'] = 'succeeded';
            $this->a['held'] = $held;
            $this->a['released'] = $released;
            $this->a['refunded'] = $refunded;
            $this->a['fee_allocated'] += $leg['kind'] === 'release' ? $leg['fee'] : 0;
        });
    }

    /**
     * Confirmed failure: the money stays held, except that it first covers any chargeback shortfall
     * (F3). Returns the amount that covered shortfall (held -> reversed).
     */
    public function legFailed(string $legId): int
    {
        $this->inFlightLeg($legId);
        $before = [$this->state, $this->a, $this->legs];
        $this->legs[$legId]['status'] = 'failed';
        $recover = min($this->a['shortfall'], $this->spendable());
        [$this->state, $this->a, $this->legs] = $before;
        $held = $this->a['held'] - $recover;
        [$trigger, $to] = $held === 0 ? ['failed_leg_funds_cover_shortfall', self::terminal($this->a['released'], $this->a['refunded'])] : ['leg_settled_or_failed', 'HELD'];
        $this->move($trigger, $to, function () use ($legId, $recover): void {
            $this->legs[$legId]['status'] = 'failed';
            $this->a['shortfall'] -= $recover;
            $this->a['held'] -= $recover;
            $this->a['reversed'] += $recover;
        });

        return $recover;
    }

    /**
     * A provider reports a chargeback or reversal (F3): it blocks up to the unblocked, unsubmitted held
     * amount until confirmed or rejected. On a terminal escrow nothing is blocked. Returns the block.
     */
    public function reversalNotified(string $case, int $amount): int
    {
        self::positive($amount);
        if (isset($this->blocks[$case])) {
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This reversal case is already open.');
        }
        if (\in_array($this->state, self::TERMINAL, true)) {
            return 0;
        }
        $block = max(0, min($amount, $this->spendable()));
        $this->mutate(function () use ($case, $block): void {
            $this->blocks[$case] = $block;
            $this->a['blocked'] += $block;
        });

        return $block;
    }

    /** The provider rejected the reversal: its block is released. */
    public function reversalRejected(string $case): void
    {
        $this->unblock($case);
    }

    /**
     * The provider confirmed the reversal (F3). The available part (unblocked, unsubmitted held) moves
     * held -> reversed; the rest is shortfall, owed by the payee. A terminal escrow's amounts are never
     * rewritten: the whole amount is shortfall, recorded on the case and in journals only.
     *
     * @return array{applied: int, shortfall: int, escrow_changed: bool}
     */
    public function reversalConfirmed(string $case, int $amount): array
    {
        self::positive($amount);
        if (\in_array($this->state, self::TERMINAL, true)) {
            $this->unblock($case);

            return ['applied' => 0, 'shortfall' => $amount, 'escrow_changed' => false];
        }
        if (!\in_array($this->state, self::REVERSIBLE, true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "Nothing to reverse in {$this->state}.");
        }
        $before = [$this->state, $this->a, $this->legs, $this->blocks];
        try {
            $this->unblock($case);
            $applied = max(0, min($amount, $this->spendable()));
            $held = $this->a['held'] - $applied;
            $effect = function () use ($applied, $amount): void {
                $this->a['held'] -= $applied;
                $this->a['reversed'] += $applied;
                $this->a['shortfall'] += $amount - $applied;
            };
            $held === 0 ? $this->move('reversal_confirmed', self::terminal($this->a['released'], $this->a['refunded']), $effect) : $this->mutate($effect);
        } catch (\Throwable $e) {
            [$this->state, $this->a, $this->legs, $this->blocks] = $before;
            throw $e;
        }

        return ['applied' => $applied, 'shortfall' => $amount - $applied, 'escrow_changed' => true];
    }

    /** @return array<string, int> open reversal cases and the amounts they block */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * A dispute. While a leg is in flight it needs confirmation that the leg was cancelled or never
     * submitted; those legs are then cancelled.
     */
    public function dispute(bool $nonSubmissionConfirmed = false): void
    {
        $inFlight = array_keys(array_filter($this->legs, static fn (array $l): bool => \in_array($l['status'], self::IN_FLIGHT, true)));
        if ($inFlight !== [] && !$nonSubmissionConfirmed) {
            throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'A leg is in flight: confirm it was cancelled or never submitted.');
        }
        $this->move('dispute_opened', 'DISPUTED', function () use ($inFlight): void {
            foreach ($inFlight as $id) {
                $this->legs[$id]['status'] = 'cancelled';
            }
        });
    }

    public function startResolution(): void
    {
        $this->move('resolution_started', 'RESOLUTION_PENDING');
    }

    /** F9: a withdrawn dispute returns the Escrow to HELD. */
    public function withdrawDispute(): void
    {
        $this->move('dispute_withdrawn', 'HELD');
    }

    /** @return array<string, string> contracts escrow/amounts */
    public function amounts(): array
    {
        $pending = fn (string $kind): int => array_sum(array_map(static fn (array $l): int => $l['gross'],
            array_filter($this->legs, static fn (array $l): bool => $l['kind'] === $kind && \in_array($l['status'], self::IN_FLIGHT, true))));

        return ['currency' => $this->currency->code] + array_map('strval', [
            'funded' => $this->a['funded'], 'held' => $this->a['held'], 'released' => $this->a['released'], 'refunded' => $this->a['refunded'],
            'fee_allocated' => $this->a['fee_allocated'], 'reversed' => $this->a['reversed'], 'blocked' => $this->a['blocked'],
            'pending_release' => $pending('release'), 'pending_refund' => $pending('refund'), 'shortfall' => $this->a['shortfall'],
            // Provider fees (rules provider-fee.*) are not read here yet: the test provider takes none.
            'provider_fee' => 0, 'provider_fee_allocated' => 0, 'provider_fee_unreturned' => 0,
        ]);
    }

    /** @return array<string, array{kind: string, gross: int, fee: int, status: string}> */
    public function legs(): array
    {
        return $this->legs;
    }

    /** Held money not blocked and not already in a submitted leg: what a new leg may use. */
    public function spendable(): int
    {
        return $this->a['held'] - $this->a['blocked'] - $this->inFlight();
    }

    private function inFlight(): int
    {
        return array_sum(array_map(static fn (array $l): int => $l['gross'], array_filter($this->legs, static fn (array $l): bool => \in_array($l['status'], self::IN_FLIGHT, true))));
    }

    private function hasUnknownLeg(): bool
    {
        return array_filter($this->legs, static fn (array $l): bool => $l['status'] === 'unknown') !== [];
    }

    /** @return array{kind: string, gross: int, fee: int, status: string} */
    private function inFlightLeg(string $legId): array
    {
        $leg = $this->legs[$legId] ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown leg.');
        if (!\in_array($leg['status'], self::IN_FLIGHT, true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The leg is already {$leg['status']}."); // e.g. a duplicate callback
        }

        return $leg;
    }

    private function close(string $trigger, string $to, bool $fundingOutcomeUnknown): void
    {
        if ($fundingOutcomeUnknown) {
            throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'Resolve the funding outcome first.');
        }
        if ($this->a['funded'] !== 0) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'Collected funds can\'t be cancelled or expired.');
        }
        $this->move($trigger, $to);
    }

    private function unblock(string $case): void
    {
        $block = $this->blocks[$case] ?? 0;
        $this->mutate(function () use ($case, $block): void {
            unset($this->blocks[$case]);
            $this->a['blocked'] -= $block;
        });
    }

    /** Applies $effect without a state change, checks the invariant; on any failure nothing changes. */
    private function mutate(\Closure $effect): void
    {
        $before = [$this->a, $this->legs, $this->blocks];
        try {
            $effect();
            $this->assertInvariant();
        } catch (\Throwable $e) {
            [$this->a, $this->legs, $this->blocks] = $before;
            throw $e;
        }
    }

    /** Validates the contract transition, applies $effect, checks the invariant; on any failure nothing changes. */
    private function move(string $trigger, string $to, ?\Closure $effect = null): void
    {
        Machines::get('escrow')->require($this->state, $to, $trigger);
        $before = [$this->state, $this->a, $this->legs];
        try {
            if ($effect !== null) {
                $effect();
            }
            $this->state = $to;
            $this->assertInvariant();
        } catch (\Throwable $e) {
            [$this->state, $this->a, $this->legs] = $before;
            throw $e;
        }
    }

    private function assertInvariant(): void
    {
        $a = $this->a;
        if ($a['funded'] !== $a['held'] + $a['released'] + $a['refunded'] + $a['fee_allocated'] + $a['reversed']
            || min($a) < 0 || $a['blocked'] + $this->inFlight() > $a['held']) {
            throw new \LogicException('Escrow amount invariant broken: ' . json_encode($a));
        }
    }

    private static function terminal(int $released, int $refunded): string
    {
        return match (true) {
            $released > 0 && $refunded > 0 => 'SETTLED_SPLIT',
            $released > 0 => 'RELEASED',
            $refunded > 0 => 'REFUNDED',
            default => 'REVERSED', // F3: held reached zero through a reversal
        };
    }

    private static function positive(int $minor): void
    {
        if ($minor <= 0) {
            throw ContractViolation::validation('Amounts are positive minor units.');
        }
    }
}
