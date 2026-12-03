<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Escrow\ConditionalEscrows;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Payment\PaymentIntents;

/**
 * The financial engine's side of ConditionalEscrows (contracts rules gig.*): how module-gigs pays for
 * work. Callers name an escrow, its gig and a key; they never hand in evidence. Release and refund
 * evidence is built here from rows this module just read, then goes through Escrows like any other leg
 * (Policy, freezes, evidence used once, Ledger). Every call checks that the escrow serves that gig and
 * that the actor is the party the step belongs to.
 */
final class GigEscrows implements ConditionalEscrows
{
    public function __construct(
        private readonly Escrows $escrows,
        private readonly PaymentIntents $intents,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
    ) {
    }

    public function open(WorkTransaction $tx, SiloContext $actor, Id $gigId, Id $payerPersonaId, Id $payeePersonaId, Money $expected): array
    {
        if ($gigId->type !== IdType::Gig) {
            throw ContractViolation::validation('A gig escrow names its gig.');
        }

        return $this->escrows->create($tx, $actor, $payerPersonaId, $payeePersonaId, $expected, null, $gigId);
    }

    public function startFunding(WorkTransaction $tx, SiloContext $payer, Id $escrowId, string $provider, Id $providerAccountId): array
    {
        $p = $this->escrows->between($tx, $escrowId);
        if ($p['gig_id'] === null) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Not a gig escrow.');
        }
        $this->mustBe($payer, $p['payer'], 'Only the payer funds the escrow.');

        return $this->intents->create($tx, $payer, $escrowId, $provider, $providerAccountId);
    }

    public function escrow(WorkTransaction $tx, Id $escrowId): array
    {
        return $this->escrows->escrow($tx, $escrowId);
    }

    public function releaseForApproval(WorkTransaction $tx, SiloContext $payer, Id $escrowId, Id $gigId, IdempotencyKey $key): array
    {
        $p = $this->bound($tx, $escrowId, $gigId);
        $this->mustBe($payer, $p['payer'], 'Only the payer approves the work.');
        if (($existing = $this->escrows->legForKey($tx, $escrowId, $key)) !== null) {
            return $existing; // a retried approval: the same leg, nothing moves twice
        }
        [$escrow, $held] = $this->heldEscrow($tx, $escrowId);
        $decision = $this->authorization->authorize(new PolicyRequest($payer, 'APPROVE', 'gig', $gigId->value,
            ['escrow_id' => $escrowId->value, 'is_payer' => true]), sensitive: true);
        $auditId = $tx->audit()->record($payer, 'APPROVE', 'gig', $gigId->value, AuditResult::Success, 'work approved', null,
            ['escrow_id' => $escrowId->value, 'release' => $held->toContract()]);
        $evidenceId = Id::generate(IdType::Evidence)->value;
        $evidence = $this->common('release', $evidenceId, $payer, $held, "gig:{$gigId->value}", $decision->decisionId->value, $auditId, $key) + [
            'escrow_id' => $escrowId->value, 'funding_verified' => true, 'sufficient_held_amount' => true,
            'delivery_or_dispute_condition' => 'delivery_condition_met', 'condition_ref' => $gigId->value,
            'active_freeze' => false, 'unresolved_provider_outcome' => false];

        return $this->escrows->release($tx, $payer, $escrowId,
            ['amount' => $held->toContract(), 'evidence_id' => $evidenceId, 'reason' => 'gig work approved by the client', 'expected_version' => $escrow['version']],
            $evidence, $key);
    }

    public function refundByAgreement(WorkTransaction $tx, SiloContext $payee, Id $escrowId, Id $gigId, string $reason, IdempotencyKey $key): array
    {
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ContractViolation::validation('An agreed refund records a reason of 1–2000 characters.');
        }
        $p = $this->bound($tx, $escrowId, $gigId);
        $this->mustBe($payee, $p['payee'], 'Only the payee agrees to return the money.');
        if (($existing = $this->escrows->legForKey($tx, $escrowId, $key)) !== null) {
            return $existing;
        }
        [$escrow, $held] = $this->heldEscrow($tx, $escrowId);
        $decision = $this->authorization->authorize(new PolicyRequest($payee, 'REFUND', 'escrow', $escrowId->value,
            ['gig_id' => $gigId->value, 'is_payee' => true]), sensitive: true);
        $auditId = $tx->audit()->record($payee, 'AGREE_REFUND', 'gig', $gigId->value, AuditResult::Success, $reason, null,
            ['escrow_id' => $escrowId->value, 'refund' => $held->toContract()]);
        $evidenceId = Id::generate(IdType::Evidence)->value;
        $evidence = $this->common('refund', $evidenceId, $payee, $held, "gig:{$gigId->value}", $decision->decisionId->value, $auditId, $key) + [
            'payment_intent_id' => $p['payment_intent_id'], 'source_funds' => 'escrow_held', 'original_collection_verified' => true,
            'sufficient_refundable_amount' => true, 'destination_is_original_payer' => true, 'alternative_destination_approval' => null,
            'blocked_by_reversal' => false, 'active_freeze' => false, 'unresolved_provider_outcome' => false];

        return $this->escrows->refund($tx, $payee, $escrowId,
            ['amount' => $held->toContract(), 'evidence_id' => $evidenceId, 'reason' => $reason, 'expected_version' => $escrow['version']], $evidence, $key);
    }

    public function openDispute(WorkTransaction $tx, SiloContext $party, Id $escrowId, Id $gigId, string $reason): array
    {
        $p = $this->bound($tx, $escrowId, $gigId);
        if (!\in_array($party->principal->personaId?->value, [$p['payer'], $p['payee']], true)) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Only the client or the worker disputes a gig.');
        }

        return $this->escrows->openDispute($tx, $party, $escrowId, $reason);
    }

    public function cancelUnfunded(WorkTransaction $tx, SiloContext $actor, Id $escrowId, Id $gigId): array
    {
        $p = $this->bound($tx, $escrowId, $gigId);
        $unknown = false;
        if ($p['payment_intent_id'] !== null) {
            $unknown = $this->intents->intent($tx, Id::of(IdType::PaymentIntent, $p['payment_intent_id']))['status'] === 'unknown';
        }

        return $this->escrows->cancel($tx, $actor, $escrowId, $unknown);
    }

    /** @return array{payer: string, payee: string, gig_id: ?string, payment_intent_id: ?string} */
    private function bound(WorkTransaction $tx, Id $escrowId, Id $gigId): array
    {
        $p = $this->escrows->between($tx, $escrowId);
        if ($gigId->type !== IdType::Gig || $p['gig_id'] !== $gigId->value) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'That escrow does not pay for this gig.');
        }

        return $p;
    }

    private function mustBe(SiloContext $actor, string $persona, string $why): void
    {
        if ($actor->principal->personaId?->value !== $persona) {
            throw new SiloKitException(ErrorCode::PolicyDenied, $why);
        }
    }

    /** @return array{0: array<string, mixed>, 1: Money} the escrow, and everything it holds; refused unless HELD with money in it */
    private function heldEscrow(WorkTransaction $tx, Id $escrowId): array
    {
        $escrow = $this->escrows->escrow($tx, $escrowId);
        $held = Money::fromContract(['amount' => $escrow['amounts']['held'], 'currency' => $escrow['amounts']['currency']]);
        if ($escrow['state'] !== 'HELD' || $held->isZero()) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The escrow is {$escrow['state']}; only funded, held money moves.");
        }

        return [$escrow, $held];
    }

    /** @return array<string, mixed> */
    private function common(string $operation, string $evidenceId, SiloContext $actor, Money $amount, string $submittedBy, string $decisionId, string $auditId, IdempotencyKey $key): array
    {
        return ['operation' => $operation, 'evidence_id' => $evidenceId, 'silo_id' => $actor->siloId->value, 'amount' => $amount->toContract(),
            'collected_at' => $this->clock->now()->toString(), 'source' => 'internal_ledger', 'submitted_by' => $submittedBy,
            'independent_approver' => null, 'policy_decision_id' => $decisionId, 'audit_id' => $auditId, 'idempotency_key_hash' => $key->hash()];
    }
}
