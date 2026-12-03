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

    public string $state = 'CREATED';
    /** @var array{funded: int, held: int, released: int, refunded: int, fee_allocated: int, reversed: int, blocked: int, shortfall: int} */
    private array $a = ['funded' => 0, 'held' => 0, 'released' => 0, 'refunded' => 0, 'fee_allocated' => 0, 'reversed' => 0, 'blocked' => 0, 'shortfall' => 0];
    /** @var array<string, array{kind: string, gross: int, fee: int, status: string}> */
    private array $legs = [];

    public function __construct(public readonly Currency $currency)
    {
    }

    /** @param array<string, mixed> $amounts contracts escrow/amounts @param array<string, array{kind: string, gross: int, fee: int, status: string}> $legs */
    public static function restore(Currency $currency, string $state, array $amounts, array $legs): self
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

    /** Confirmed failure: the money stays held and the Escrow returns to HELD. */
    public function legFailed(string $legId): void
    {
        $this->inFlightLeg($legId);
        $this->move('leg_settled_or_failed', 'HELD', function () use ($legId): void {
            $this->legs[$legId]['status'] = 'failed';
        });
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
            default => 'REVERSED', // only reachable through F3
        };
    }

    private static function positive(int $minor): void
    {
        if ($minor <= 0) {
            throw ContractViolation::validation('Amounts are positive minor units.');
        }
    }
}
