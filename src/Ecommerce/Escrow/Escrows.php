<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Fee\Fees;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Escrows (spec 6.5, 6.7): EscrowState's rules, stored, with every movement in the Ledger and every
 * step in the caller's transaction. Each Escrow has three Ledger accounts: funding (verified money in),
 * held, and in-flight (legs submitted, outcome pending). The database refuses to commit an Escrow
 * whose amounts differ from those accounts.
 *
 * Money actions are authorized under Policy with the contracts action names (CREATE, RELEASE, REFUND on
 * "escrow"), need the operation's evidence (each piece used once), and check freezes, failing closed.
 * A release pays the payee's wallet inside the platform (release is not withdrawal eligibility). A
 * refund is a provider leg: it stays in flight until the provider's outcome is reported, and while an
 * outcome is unknown nothing else moves. Provider calls happen outside the transaction.
 */
final class Escrows
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Wallets $wallets,
        private readonly Authorization $authorization,
        private readonly FreezeCheck $freezes,
        private readonly Clock $clock,
        private readonly ?Fees $fees = null,
    ) {
    }

    /** @return array<string, mixed> contracts escrow/escrow */
    public function create(WorkTransaction $tx, SiloContext $actor, Id $payer, Id $payee, Money $expected, ?Id $orderId = null, ?Id $gigId = null): array
    {
        if ($payer->type !== IdType::Persona || $payee->type !== IdType::Persona || $payer->equals($payee) || $expected->isZero()
            || ($orderId !== null && $orderId->type !== IdType::Order) || ($gigId !== null && $gigId->type !== IdType::Gig)) {
            throw ContractViolation::validation('An escrow has a payer and a different payee (personas) and a positive expected amount.');
        }
        if ($orderId !== null && $gigId !== null) {
            throw ContractViolation::validation('An escrow pays for one order or one gig, not both.');
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'CREATE', 'escrow', null, $this->parties($actor, $payer, $payee)), sensitive: true);
        $id = Id::generate(IdType::Escrow)->value;
        $code = 'escrow:' . strtolower($id);
        $accounts = [];
        foreach (['funding', 'held', 'in_flight'] as $purpose) {
            $accounts[$purpose] = $this->ledger->openAccount($tx, $actor, "{$code}:{$purpose}", 'liability', 'escrow_liability', $expected->currency)['account_id'];
        }
        $tx->audit()->record($actor, 'CREATE', 'escrow', $id, AuditResult::Success, null, null,
            ['payer' => $payer->value, 'payee' => $payee->value, 'expected' => $expected->toContract(), 'order_id' => $orderId?->value, 'gig_id' => $gigId?->value]);
        $rule = $this->fees?->inForce($tx, $expected->currency); // the fee rule in force now is pinned to this escrow (F2)
        $tx->connection()->prepare('INSERT INTO ecommerce_escrows (escrow_id, order_id, gig_id, fee_rule_id, fee_rule_version, payer_persona_id, payee_persona_id, currency, expected_minor,
                funding_account_id, held_account_id, in_flight_account_id) VALUES (:id, :order, :gig, :fr, :frv, :payer, :payee, :cur, :exp, :f, :h, :i)')
            ->execute(['id' => $id, 'order' => $orderId?->value, 'gig' => $gigId?->value, 'fr' => $rule[0] ?? null, 'frv' => $rule[1] ?? null, 'payer' => $payer->value, 'payee' => $payee->value, 'cur' => $expected->currency->code,
                'exp' => (string) $expected->minor, 'f' => $accounts['funding'], 'h' => $accounts['held'], 'i' => $accounts['in_flight']]);

        return $this->escrow($tx, Id::of(IdType::Escrow, $id));
    }

    public function initiateFunding(WorkTransaction $tx, SiloContext $actor, Id $escrowId, Id $paymentIntentId): array
    {
        if ($paymentIntentId->type !== IdType::PaymentIntent) {
            throw ContractViolation::validation('Funding goes through a payment intent.');
        }
        [$row, $engine] = $this->load($tx, $escrowId);
        if ($row['payment_intent_id'] !== null && $row['payment_intent_id'] !== $paymentIntentId->value) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'A new attempt links to the same escrow and its payment intent.');
        }
        $engine->initiateFunding();

        return $this->save($tx, $actor, $row, $engine, 'FUNDING_INITIATED', ['payment_intent_id' => $paymentIntentId->value]);
    }

    public function fundingFailed(WorkTransaction $tx, SiloContext $actor, Id $escrowId): array
    {
        [$row, $engine] = $this->load($tx, $escrowId);
        $engine->fundingFailed();

        return $this->save($tx, $actor, $row, $engine, 'FUNDING_FAILED');
    }

    public function cancel(WorkTransaction $tx, SiloContext $actor, Id $escrowId, bool $fundingOutcomeUnknown = false): array
    {
        [$row, $engine] = $this->load($tx, $escrowId);
        $engine->cancel($fundingOutcomeUnknown);

        return $this->save($tx, $actor, $row, $engine, 'CANCEL');
    }

    public function expire(WorkTransaction $tx, SiloContext $actor, Id $escrowId, bool $fundingOutcomeUnknown = false): array
    {
        [$row, $engine] = $this->load($tx, $escrowId);
        $engine->expire($fundingOutcomeUnknown);

        return $this->save($tx, $actor, $row, $engine, 'EXPIRE');
    }

    /**
     * Verified collection (spec 6.7 "Fund Escrow"), then the Ledger hold. Money for an Escrow that was
     * cancelled or expired goes to unallocated funds and the Escrow stays closed (6.5.5).
     *
     * @param array<string, mixed> $evidence contracts payment/evidence-funding
     * @return array{escrow: array<string, mixed>, unallocated: bool}
     */
    public function verifyFunding(WorkTransaction $tx, SiloContext $actor, array $evidence): array
    {
        $amount = Evidence::validate($evidence, 'fund', $actor);
        $q = $tx->connection()->prepare('SELECT escrow_id FROM ecommerce_escrows WHERE payment_intent_id = :p');
        $q->execute(['p' => $evidence['payment_intent_id']]);
        $escrowId = $q->fetchColumn();
        if ($escrowId === false) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'No escrow is funded by that payment intent.');
        }
        [$row, $engine] = $this->load($tx, Id::of(IdType::Escrow, (string) $escrowId));
        if ($amount->currency->code !== $row['currency'] || (string) $amount->minor !== $row['expected_minor']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The collected amount or currency does not match the escrow.');
        }
        $this->recordEvidence($tx, $evidence, 'fund', $row['escrow_id'], $amount);
        $currency = Currency::of($row['currency']);
        $custody = $this->ledger->ensureAccount($tx, $actor, 'custody:' . strtolower($currency->code), 'asset', 'custody', $currency)['account_id'];

        if ($engine->fundingVerified($amount->minor) > 0) {
            $unallocated = $this->ledger->ensureAccount($tx, $actor, 'unallocated:' . strtolower($currency->code), 'liability', 'unallocated_funds', $currency)['account_id'];
            $this->post($tx, $actor, 'late_funding', $evidence['evidence_id'], "Late funding for {$row['escrow_id']}", $custody, $unallocated, $amount);
            $tx->audit()->record($actor, 'FUND', 'escrow', $row['escrow_id'], AuditResult::Success, 'late_funding_unallocated', null,
                ['evidence_id' => $evidence['evidence_id'], 'amount' => $amount->toContract()]);

            return ['escrow' => $this->escrow($tx, Id::of(IdType::Escrow, $row['escrow_id'])), 'unallocated' => true];
        }
        $this->post($tx, $actor, 'escrow_funding', $evidence['evidence_id'], "Funding {$row['escrow_id']}", $custody, $row['funding_account_id'], $amount);
        $this->save($tx, $actor, $row, $engine, 'FUND', [], ['evidence_id' => $evidence['evidence_id']]);
        [$row, $engine] = $this->load($tx, Id::of(IdType::Escrow, $row['escrow_id']));
        $engine->hold();
        $this->post($tx, $actor, 'escrow_hold', $row['escrow_id'], "Hold {$row['escrow_id']}", $row['funding_account_id'], $row['held_account_id'], $amount);
        $held = $this->save($tx, $actor, $row, $engine, 'HOLD');
        $this->event($tx, $actor, 'EscrowFunded', $held, ['escrow_id' => $row['escrow_id'], 'amount' => $amount->toContract(), 'evidence_id' => $evidence['evidence_id']]);

        return ['escrow' => $held, 'unallocated' => false];
    }

    /**
     * A release to the payee's wallet (spec 6.7 "Release"): verified funding, enough held, delivery or
     * dispute conditions met, no active freeze. Settles in the same transaction (internal channel).
     *
     * @param array{amount: array<string, string>, evidence_id: string, reason: string, expected_version: int} $command contracts escrow/command-request
     * @param array<string, mixed> $evidence contracts payment/evidence-release
     * @return array<string, mixed> contracts escrow/leg
     */
    public function release(WorkTransaction $tx, SiloContext $actor, Id $escrowId, array $command, array $evidence, IdempotencyKey $key): array
    {
        return $this->leg($tx, $actor, $escrowId, 'release', $command, $evidence, $key);
    }

    /**
     * A refund to the original payer through the provider (spec 6.7): it stays in flight until
     * legOutcome() reports the provider's answer.
     *
     * @param array{amount: array<string, string>, evidence_id: string, reason: string, expected_version: int} $command
     * @param array<string, mixed> $evidence contracts payment/evidence-refund
     * @return array<string, mixed> contracts escrow/leg
     */
    public function refund(WorkTransaction $tx, SiloContext $actor, Id $escrowId, array $command, array $evidence, IdempotencyKey $key): array
    {
        return $this->leg($tx, $actor, $escrowId, 'refund', $command, $evidence, $key);
    }

    /**
     * The provider's verified answer for a submitted leg: succeeded, failed, or unknown (a timeout: it
     * stays pending and blocks further movements until reconciled).
     *
     * @return array<string, mixed> contracts escrow/leg
     */
    public function legOutcome(WorkTransaction $tx, SiloContext $actor, Id $legId, string $outcome, ?string $providerReference = null): array
    {
        $leg = $this->legRow($tx, $legId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown leg.');
        [$row, $engine] = $this->load($tx, Id::of(IdType::Escrow, $leg['escrow_id']));
        $gross = Money::of((int) $leg['gross_minor'], $leg['currency']);
        switch ($outcome) {
            case 'unknown':
                $engine->legUnknown($leg['escrow_leg_id']);
                $this->setLeg($tx, $leg['escrow_leg_id'], 'unknown', $providerReference, 'timeout');
                $this->event($tx, $actor, 'EscrowLegOutcomeUnknown', $this->escrow($tx, Id::of(IdType::Escrow, $row['escrow_id'])),
                    ['escrow_id' => $row['escrow_id'], 'escrow_leg_id' => $leg['escrow_leg_id']]);
                $tx->audit()->record($actor, 'LEG_OUTCOME', 'escrow_leg', $leg['escrow_leg_id'], AuditResult::Success, 'unknown');
                break;
            case 'failed':
                $recovered = $engine->legFailed($leg['escrow_leg_id']);
                $this->post($tx, $actor, 'escrow_leg_return', $leg['escrow_leg_id'], "Leg {$leg['escrow_leg_id']} failed", $row['in_flight_account_id'], $row['held_account_id'], $gross);
                if ($recovered > 0) {
                    // F3: the returned funds first pay down the payee's chargeback shortfall.
                    $this->post($tx, $actor, 'reversal_recovery', $leg['escrow_leg_id'], "Failed leg {$leg['escrow_leg_id']} covers shortfall", $row['held_account_id'],
                        $this->receivable($tx, $actor, $row), Money::of($recovered, $row['currency']));
                }
                $this->setLeg($tx, $leg['escrow_leg_id'], 'failed', $providerReference, 'failed');
                $this->save($tx, $actor, $row, $engine, 'LEG_FAILED', [], ['escrow_leg_id' => $leg['escrow_leg_id']]);
                break;
            case 'succeeded':
                $this->settle($tx, $actor, $row, $engine, $leg, $providerReference);
                break;
            default:
                throw ContractViolation::validation('A leg outcome is succeeded, failed or unknown.');
        }

        return $this->legRecord($tx, $legId);
    }

    /**
     * A provider reports a chargeback or reversal on an escrow's collection (F3; contracts
     * escrow/provider-reversal). It blocks up to the unblocked, unsubmitted held amount until the
     * provider confirms or rejects it. The same provider reference is recorded once per escrow.
     *
     * @return array<string, mixed> contracts escrow/provider-reversal
     */
    public function notifyReversal(WorkTransaction $tx, SiloContext $actor, Id $escrowId, string $type, Money $amount, string $providerReference, string $originalEventRef): array
    {
        if (!\in_array($type, ['chargeback', 'provider_reversal'], true) || trim($providerReference) === '' || trim($originalEventRef) === '' || $amount->isZero()) {
            throw ContractViolation::validation('A reversal is a chargeback or provider_reversal with a positive amount and provider references.');
        }
        [$row, $engine] = $this->load($tx, $escrowId);
        if ($amount->currency->code !== $row['currency']) {
            throw ContractViolation::validation('A reversal is in the escrow\'s currency.');
        }
        $q = $tx->connection()->prepare('SELECT case_id FROM ecommerce_provider_reversals WHERE escrow_id = :e AND provider_reference = :r');
        $q->execute(['e' => $row['escrow_id'], 'r' => $providerReference]);
        if (($existing = $q->fetchColumn()) !== false) {
            return $this->reversal($tx, Id::of(IdType::Case_, (string) $existing)); // the provider told us again
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'RECORD_REVERSAL', 'escrow', $row['escrow_id'], ['type' => $type]), sensitive: true);
        $caseId = Id::generate(IdType::Case_)->value;
        $blocked = $engine->reversalNotified($caseId, $amount->minor);
        $tx->connection()->prepare('INSERT INTO ecommerce_provider_reversals (case_id, escrow_id, type, amount_minor, currency, blocked_minor, provider_reference, original_event_ref)
            VALUES (:id, :e, :t, :m, :c, :b, :r, :o)')->execute(['id' => $caseId, 'e' => $row['escrow_id'], 't' => $type, 'm' => (string) $amount->minor,
            'c' => $amount->currency->code, 'b' => (string) $blocked, 'r' => $providerReference, 'o' => $originalEventRef]);
        if ($blocked > 0) {
            $this->save($tx, $actor, $row, $engine, 'REVERSAL_NOTIFIED', [], ['case_id' => $caseId, 'blocked' => (string) $blocked]);
        } else {
            $tx->audit()->record($actor, 'REVERSAL_NOTIFIED', 'escrow', $row['escrow_id'], AuditResult::Success, null, null, ['case_id' => $caseId, 'blocked' => '0']);
        }
        $case = $this->reversal($tx, Id::of(IdType::Case_, $caseId));
        $this->event($tx, $actor, 'ProviderReversalRecorded', $this->escrow($tx, $escrowId), ['case_id' => $caseId, 'escrow_id' => $row['escrow_id'],
            'status' => 'notified', 'amount' => $amount->toContract(), 'shortfall' => Money::zero($amount->currency)->toContract()]);

        return $case;
    }

    /**
     * The provider confirmed the reversal: the available part leaves held, the rest is shortfall the
     * payee owes (rule chargeback.shortfall). A finished escrow keeps its amounts; the whole amount is
     * shortfall, recorded on the case and in journals only. Money returned to the cardholder leaves
     * custody.
     *
     * @return array<string, mixed> contracts escrow/provider-reversal
     */
    public function confirmReversal(WorkTransaction $tx, SiloContext $actor, Id $caseId): array
    {
        $case = $this->caseRow($tx, $caseId, true);
        if ($case['status'] !== 'notified') {
            return $case['status'] === 'confirmed' ? $this->reversal($tx, $caseId) // already confirmed: the same result
                : throw new SiloKitException(ErrorCode::InvalidTransition, 'A rejected reversal is not confirmed.');
        }
        $escrowId = Id::of(IdType::Escrow, $case['escrow_id']);
        [$row, $engine] = $this->load($tx, $escrowId);
        $this->authorization->authorize(new PolicyRequest($actor, 'RECORD_REVERSAL', 'escrow', $row['escrow_id'], ['case_id' => $case['case_id']]), sensitive: true);
        $amount = Money::of((int) $case['amount_minor'], $case['currency']);
        $result = $engine->reversalConfirmed($case['case_id'], $amount->minor);
        $custody = $this->ledger->ensureAccount($tx, $actor, 'custody:' . strtolower($row['currency']), 'asset', 'custody', $amount->currency)['account_id'];
        $journals = [];
        if ($result['applied'] > 0) {
            $journals[] = $this->post($tx, $actor, 'reversal_applied', $case['case_id'], "Reversal {$case['case_id']} from held", $row['held_account_id'], $custody,
                Money::of($result['applied'], $row['currency']))['journal_id'];
        }
        if ($result['shortfall'] > 0) {
            $journals[] = $this->post($tx, $actor, 'reversal_shortfall', $case['case_id'], "Reversal {$case['case_id']} shortfall owed by the payee",
                $this->receivable($tx, $actor, $row), $custody, Money::of($result['shortfall'], $row['currency']))['journal_id'];
        }
        $tx->connection()->prepare("UPDATE ecommerce_provider_reversals SET status = 'confirmed', blocked_minor = 0, applied_minor = :a, shortfall_minor = :s,
            journal_ids = :j::jsonb WHERE case_id = :id")->execute(['a' => (string) $result['applied'], 's' => (string) $result['shortfall'],
            'j' => json_encode($journals, JSON_THROW_ON_ERROR), 'id' => $case['case_id']]);
        $after = ['case_id' => $case['case_id'], 'applied' => (string) $result['applied'], 'shortfall' => (string) $result['shortfall'], 'journal_ids' => $journals];
        if ($result['escrow_changed'] || (int) $case['blocked_minor'] > 0) {
            $this->save($tx, $actor, $row, $engine, 'REVERSAL_CONFIRMED', [], $after);
        } else {
            $tx->audit()->record($actor, 'REVERSAL_CONFIRMED', 'escrow', $row['escrow_id'], AuditResult::Success, 'after a terminal state: linked case and journals only', null, $after);
        }
        $this->event($tx, $actor, 'ProviderReversalRecorded', $this->escrow($tx, $escrowId), ['case_id' => $case['case_id'], 'escrow_id' => $row['escrow_id'],
            'status' => 'confirmed', 'amount' => $amount->toContract(), 'shortfall' => Money::of($result['shortfall'], $row['currency'])->toContract()]);

        return $this->reversal($tx, $caseId);
    }

    /** The provider rejected the reversal: nothing moves, the block is released. @return array<string, mixed> */
    public function rejectReversal(WorkTransaction $tx, SiloContext $actor, Id $caseId): array
    {
        $case = $this->caseRow($tx, $caseId, true);
        if ($case['status'] !== 'notified') {
            return $case['status'] === 'rejected' ? $this->reversal($tx, $caseId)
                : throw new SiloKitException(ErrorCode::InvalidTransition, 'A confirmed reversal is not rejected.');
        }
        [$row, $engine] = $this->load($tx, Id::of(IdType::Escrow, $case['escrow_id']));
        $this->authorization->authorize(new PolicyRequest($actor, 'RECORD_REVERSAL', 'escrow', $row['escrow_id'], ['case_id' => $case['case_id']]), sensitive: true);
        $engine->reversalRejected($case['case_id']);
        $tx->connection()->prepare("UPDATE ecommerce_provider_reversals SET status = 'rejected', blocked_minor = 0 WHERE case_id = :id")->execute(['id' => $case['case_id']]);
        if ((int) $case['blocked_minor'] > 0) {
            $this->save($tx, $actor, $row, $engine, 'REVERSAL_REJECTED', [], ['case_id' => $case['case_id']]);
        } else {
            $tx->audit()->record($actor, 'REVERSAL_REJECTED', 'escrow', $row['escrow_id'], AuditResult::Success, null, null, ['case_id' => $case['case_id']]);
        }
        $this->event($tx, $actor, 'ProviderReversalRecorded', $this->escrow($tx, Id::of(IdType::Escrow, $case['escrow_id'])), ['case_id' => $case['case_id'],
            'escrow_id' => $case['escrow_id'], 'status' => 'rejected', 'amount' => ['amount' => $case['amount_minor'], 'currency' => $case['currency']],
            'shortfall' => Money::zero($case['currency'])->toContract()]);

        return $this->reversal($tx, $caseId);
    }

    /** @return array<string, mixed> contracts escrow/provider-reversal */
    public function reversal(WorkTransaction $tx, Id $caseId): array
    {
        $c = $this->caseRow($tx, $caseId, false);

        return ['case_id' => $c['case_id'], 'escrow_id' => $c['escrow_id'], 'type' => $c['type'], 'status' => $c['status'],
            'amount' => ['amount' => $c['amount_minor'], 'currency' => $c['currency']],
            'applied_to_held' => ['amount' => $c['applied_minor'], 'currency' => $c['currency']],
            'shortfall' => ['amount' => $c['shortfall_minor'], 'currency' => $c['currency']],
            'provider_reference' => $c['provider_reference'], 'original_event_ref' => $c['original_event_ref'],
            'journal_ids' => json_decode((string) $c['journal_ids'], true, 4, JSON_THROW_ON_ERROR), 'recorded_at' => self::ts($c['recorded_at'])];
    }

    /** @return array<string, mixed> */
    private function caseRow(WorkTransaction $tx, Id $caseId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor, blocked_minor::text AS blocked_minor, applied_minor::text AS applied_minor,
            shortfall_minor::text AS shortfall_minor FROM ecommerce_provider_reversals WHERE case_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $caseId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown reversal case.') : $row;
    }

    /** The escrow payee's reversal receivable: what they owe for chargeback shortfall (rule chargeback.shortfall). @param array<string, mixed> $row */
    private function receivable(WorkTransaction $tx, SiloContext $actor, array $row): string
    {
        return Shortfalls::receivableAccount($this->ledger, $tx, $actor, Id::of(IdType::Persona, $row['payee_persona_id']), Currency::of($row['currency']));
    }

    /**
     * A dispute (spec 6.5.1; contracts DISPUTE on "escrow"). Before release it moves the escrow to
     * DISPUTED; after release or a split settlement it opens a linked post-release case and the escrow
     * doesn't change (6.5.6). While a provider leg is in flight the dispute waits for its outcome: the
     * contracts leg machine has no way to cancel a submitted leg yet (open contract item).
     *
     * @return array<string, mixed> contracts escrow/dispute
     */
    public function openDispute(WorkTransaction $tx, SiloContext $actor, Id $escrowId, string $reason): array
    {
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ContractViolation::validation('A dispute records a reason of 1–2000 characters.');
        }
        $persona = $actor->principal->personaId ?? throw new SiloKitException(ErrorCode::PolicyDenied, 'Disputes are raised by people.');
        [$row, $engine] = $this->load($tx, $escrowId);
        $this->authorization->authorize(new PolicyRequest($actor, 'DISPUTE', 'escrow', $row['escrow_id'],
            $this->parties($actor, Id::of(IdType::Persona, $row['payer_persona_id']), Id::of(IdType::Persona, $row['payee_persona_id']))), sensitive: true);
        $caseType = \in_array($row['state'], ['RELEASED', 'SETTLED_SPLIT'], true) ? 'post_release' : 'in_escrow';
        if ($caseType === 'in_escrow') {
            $engine->dispute(false);
            $this->save($tx, $actor, $row, $engine, 'DISPUTE');
        }
        $id = Id::generate(IdType::Dispute)->value;
        $tx->connection()->prepare('INSERT INTO ecommerce_disputes (dispute_id, escrow_id, case_type, raised_by_persona_id, reason) VALUES (:d, :e, :c, :p, :r)')
            ->execute(['d' => $id, 'e' => $row['escrow_id'], 'c' => $caseType, 'p' => $persona->value, 'r' => $reason]);
        $tx->audit()->record($actor, 'DISPUTE', 'dispute', $id, AuditResult::Success, $reason, null, ['escrow_id' => $row['escrow_id'], 'case_type' => $caseType]);
        $this->event($tx, $actor, 'DisputeOpened', $this->escrow($tx, $escrowId), ['dispute_id' => $id, 'escrow_id' => $row['escrow_id'], 'case_type' => $caseType]);

        return $this->dispute($tx, Id::of(IdType::Dispute, $id));
    }

    /**
     * An approved resolution (contracts APPROVE on "dispute"): part or all of what is held goes to the
     * payee (release, settled to their wallet) and/or back to the payer (refund, through the provider).
     * Its legs take the same path as any other, with evidence recorded from the resolution itself.
     *
     * @param array{release_gross: array<string, string>, refund: array<string, string>, reason: string} $request contracts escrow/resolve-dispute-request
     * @return array<string, mixed> contracts escrow/dispute
     */
    public function resolveDispute(WorkTransaction $tx, SiloContext $actor, Id $disputeId, array $request): array
    {
        $keys = array_keys($request);
        sort($keys);
        if ($keys !== ['reason', 'refund', 'release_gross'] || !\is_string($request['reason']) || trim($request['reason']) === '' || mb_strlen($request['reason']) > 2000
            || !\is_array($request['release_gross']) || !\is_array($request['refund'])) {
            throw ContractViolation::validation('A resolution is {release_gross, refund, reason}.');
        }
        $release = Money::fromContract($request['release_gross']);
        $refund = Money::fromContract($request['refund']);
        $d = $this->disputeRow($tx, $disputeId, true);
        if ($d['case_type'] !== 'in_escrow' || !\in_array($d['status'], ['open', 'under_resolution'], true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'Only an open in-escrow dispute is resolved here.');
        }
        $escrowId = Id::of(IdType::Escrow, $d['escrow_id']);
        [$row, $engine] = $this->load($tx, $escrowId);
        if ($release->currency->code !== $row['currency'] || $refund->currency->code !== $row['currency'] || ($release->isZero() && $refund->isZero())) {
            throw ContractViolation::validation('A resolution allocates a positive amount in the escrow\'s currency.');
        }
        $decision = $this->authorization->authorize(new PolicyRequest($actor, 'APPROVE', 'dispute', $d['dispute_id'],
            $this->parties($actor, Id::of(IdType::Persona, $row['payer_persona_id']), Id::of(IdType::Persona, $row['payee_persona_id']))), sensitive: true);
        if ($row['state'] === 'DISPUTED') {
            $engine->startResolution();
            $this->save($tx, $actor, $row, $engine, 'RESOLUTION_STARTED', [], ['dispute_id' => $d['dispute_id']]);
            $this->setDispute($tx, $d['dispute_id'], 'under_resolution');
            [$row, $engine] = $this->load($tx, $escrowId);
        }
        if ($release->minor + $refund->minor > $engine->spendable()) {
            throw new SiloKitException(ErrorCode::InsufficientFunds, 'The resolution allocates more than is held.');
        }
        $auditId = $tx->audit()->record($actor, 'APPROVE', 'dispute', $d['dispute_id'], AuditResult::Success, $request['reason'], null,
            ['release_gross' => $release->toContract(), 'refund' => $refund->toContract()]);
        foreach (['release' => $release, 'refund' => $refund] as $kind => $amount) {
            if ($amount->isZero()) {
                continue;
            }
            [$row, $engine] = $this->load($tx, $escrowId);
            $this->startLeg($tx, $actor, $escrowId, $row, $engine, $kind, $amount, $this->resolutionEvidence($actor, $row, $d['dispute_id'], $kind, $amount,
                $decision->decisionId->value, $auditId), $decision->decisionId->value, 'sha256:' . hash('sha256', "dispute:{$d['dispute_id']}:{$kind}"), $request['reason']);
        }
        $resolution = ['release_gross' => $release->toContract(), 'refund' => $refund->toContract(), 'decided_by' => $actor->principal->id()->value,
            'policy_decision_id' => $decision->decisionId->value];
        $this->setDispute($tx, $d['dispute_id'], 'resolved', $resolution);

        return $this->dispute($tx, $disputeId);
    }

    /** F9: the dispute is withdrawn; an in-escrow dispute returns the escrow to HELD. @return array<string, mixed> */
    public function withdrawDispute(WorkTransaction $tx, SiloContext $actor, Id $disputeId): array
    {
        $d = $this->disputeRow($tx, $disputeId, true);
        if (!\in_array($d['status'], ['open', 'under_resolution'], true)) {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The dispute is already {$d['status']}.");
        }
        $escrowId = Id::of(IdType::Escrow, $d['escrow_id']);
        [$row, $engine] = $this->load($tx, $escrowId);
        $decision = $this->authorization->authorize(new PolicyRequest($actor, 'WITHDRAW_DISPUTE', 'dispute', $d['dispute_id'],
            $this->parties($actor, Id::of(IdType::Persona, $row['payer_persona_id']), Id::of(IdType::Persona, $row['payee_persona_id']))
            + ['is_raiser' => $actor->principal->personaId?->value === $d['raised_by_persona_id']]), sensitive: true);
        if ($d['case_type'] === 'in_escrow') {
            $engine->withdrawDispute();
            $this->save($tx, $actor, $row, $engine, 'WITHDRAW_DISPUTE', [], ['dispute_id' => $d['dispute_id']]);
        }
        $this->setDispute($tx, $d['dispute_id'], 'withdrawn', null, ['withdrawn_by' => $actor->principal->id()->value, 'policy_decision_id' => $decision->decisionId->value]);
        $tx->audit()->record($actor, 'WITHDRAW_DISPUTE', 'dispute', $d['dispute_id'], AuditResult::Success);
        $this->event($tx, $actor, 'DisputeWithdrawn', $this->escrow($tx, $escrowId), ['dispute_id' => $d['dispute_id'], 'escrow_id' => $d['escrow_id']]);

        return $this->dispute($tx, $disputeId);
    }

    /** @return array<string, mixed> contracts escrow/dispute */
    public function dispute(WorkTransaction $tx, Id $disputeId): array
    {
        $d = $this->disputeRow($tx, $disputeId, false);

        return ['dispute_id' => $d['dispute_id'], 'escrow_id' => $d['escrow_id'], 'case_type' => $d['case_type'], 'raised_by_persona_id' => $d['raised_by_persona_id'],
            'reason' => $d['reason'], 'status' => $d['status'],
            'resolution' => $d['resolution'] === null ? null : json_decode((string) $d['resolution'], true, 8, JSON_THROW_ON_ERROR),
            'withdrawal' => $d['withdrawal'] === null ? null : json_decode((string) $d['withdrawal'], true, 8, JSON_THROW_ON_ERROR)];
    }

    /** The leg an idempotency key already started on this escrow, if any. @return array<string, mixed>|null contracts escrow/leg */
    public function legForKey(WorkTransaction $tx, Id $escrowId, IdempotencyKey $key): ?array
    {
        return $this->legByKey($tx, $escrowId, $key);
    }

    /** @return array{payer: string, payee: string, gig_id: ?string, payment_intent_id: ?string} who an escrow is between and what it serves */
    public function between(WorkTransaction $tx, Id $escrowId): array
    {
        $row = $this->row($tx, $escrowId, false) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown escrow.');

        return ['payer' => $row['payer_persona_id'], 'payee' => $row['payee_persona_id'], 'gig_id' => $row['gig_id'], 'payment_intent_id' => $row['payment_intent_id']];
    }

    /** @return array<string, mixed> contracts escrow/escrow */
    public function escrow(WorkTransaction $tx, Id $escrowId): array
    {
        $row = $this->row($tx, $escrowId, false) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown escrow.');
        $engine = $this->engine($tx, $row);

        return [
            'escrow_id' => $row['escrow_id'],
            'silo_id' => $row['silo_id'],
            'order_id' => $row['order_id'],
            'gig_id' => $row['gig_id'],
            'service' => null, // service escrows (D41) are not built here yet
            'expected' => ['amount' => $row['expected_minor'], 'currency' => $row['currency']],
            'state' => $row['state'],
            'amounts' => $engine->amounts(),
            'fee_rule_id' => $row['fee_rule_id'],
            'provider_fee_policy_id' => null, // provider fee policies are not built here yet
            'version' => (int) $row['version'],
            'open_case_ids' => [],
            'created_at' => self::ts($row['created_at']),
            'updated_at' => self::ts($row['updated_at']),
        ];
    }

    /** @param array<string, mixed> $command @param array<string, mixed> $evidence @return array<string, mixed> */
    private function leg(WorkTransaction $tx, SiloContext $actor, Id $escrowId, string $kind, array $command, array $evidence, IdempotencyKey $key): array
    {
        $keys = array_keys($command);
        sort($keys);
        if ($keys !== ['amount', 'evidence_id', 'expected_version', 'reason']
            || !\is_array($command['amount'] ?? null) || !\is_string($command['evidence_id'] ?? null) || !\is_string($command['reason'] ?? null)
            || trim($command['reason']) === '' || !\is_int($command['expected_version'] ?? null)) {
            throw ContractViolation::validation('A leg request is {amount, evidence_id, reason, expected_version}.');
        }
        $amount = Money::fromContract($command['amount']);
        $existing = $this->legByKey($tx, $escrowId, $key);
        if ($existing !== null) {
            if ($existing['kind'] === $kind && $existing['gross'] === $amount->toContract() && $existing['authorization']['evidence_id'] === $command['evidence_id']) {
                return $existing; // a retried request: the same leg
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different leg.');
        }
        [$row, $engine] = $this->load($tx, $escrowId);
        // A concurrent request with the same key may have committed while this one waited for the escrow lock (PT17).
        $existing = $this->legByKey($tx, $escrowId, $key);
        if ($existing !== null) {
            if ($existing['kind'] === $kind && $existing['gross'] === $amount->toContract() && $existing['authorization']['evidence_id'] === $command['evidence_id']) {
                return $existing;
            }
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different leg.');
        }
        if ($command['expected_version'] !== (int) $row['version']) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The escrow changed; reload it and retry.');
        }
        $decision = $this->authorization->authorize(new PolicyRequest($actor, $kind === 'release' ? 'RELEASE' : 'REFUND', 'escrow', $row['escrow_id'],
            $this->parties($actor, Id::of(IdType::Persona, $row['payer_persona_id']), Id::of(IdType::Persona, $row['payee_persona_id']))), sensitive: true);

        $evidenced = Evidence::validate($evidence, $kind, $actor);
        if ($evidence['evidence_id'] !== $command['evidence_id'] || !$evidenced->equals($amount) || $amount->currency->code !== $row['currency']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The evidence does not match this request.');
        }
        if ($kind === 'release' && $evidence['escrow_id'] !== $row['escrow_id']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The release evidence is for another escrow.');
        }
        if ($kind === 'refund' && ($evidence['source_funds'] !== 'escrow_held' || $evidence['payment_intent_id'] !== $row['payment_intent_id']
            || $evidence['destination_is_original_payer'] !== true)) {
            // Refunds to other destinations need a separate approved flow, not this one.
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'An escrow refund returns held funds to the original payment\'s payer.');
        }
        $legId = $this->startLeg($tx, $actor, $escrowId, $row, $engine, $kind, $amount, $evidence, $decision->decisionId->value, $key->hash(), $command['reason']);

        return $this->legRecord($tx, Id::of(IdType::EscrowLeg, $legId));
    }

    /**
     * The steps every leg takes, whoever asked for it: freezes (fail closed), the engine, the evidence
     * (used once), Audit, the leg, the Ledger move to in-flight, the escrow; a release then settles.
     *
     * @param array<string, mixed> $row @param array<string, mixed> $evidence
     */
    private function startLeg(WorkTransaction $tx, SiloContext $actor, Id $escrowId, array $row, EscrowState $engine, string $kind, Money $amount,
        array $evidence, string $decisionId, string $keyHash, string $reason): string
    {
        $beneficiary = $kind === 'release' ? $row['payee_persona_id'] : $row['payer_persona_id'];
        if ($row['order_id'] !== null) {
            FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Order, $row['order_id']);
        }
        FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Account, $beneficiary);

        $legId = Id::generate(IdType::EscrowLeg)->value;
        $fee = $kind === 'release' ? $this->legFee($tx, $row, $amount) : 0;
        $engine->submitLeg($legId, $kind, $amount->minor, $fee);
        $this->recordEvidence($tx, $evidence, $kind, $row['escrow_id'], $amount);
        $auditId = $tx->audit()->record($actor, $kind === 'release' ? 'RELEASE' : 'REFUND', 'escrow', $row['escrow_id'], AuditResult::Success,
            $reason, null, ['escrow_leg_id' => $legId, 'gross' => $amount->toContract(), 'evidence_id' => $evidence['evidence_id']]);
        $tx->connection()->prepare('INSERT INTO ecommerce_escrow_legs (escrow_leg_id, escrow_id, kind, gross_minor, fee_minor, currency, beneficiary_ref,
                policy_decision_id, evidence_id, channel, audit_id, idempotency_key_hash)
            VALUES (:id, :e, :k, :g, :fee, :c, :b, :d, :ev, :ch, :a, :h)')->execute(['id' => $legId, 'e' => $row['escrow_id'], 'k' => $kind,
            'g' => (string) $amount->minor, 'fee' => (string) $fee, 'c' => $amount->currency->code, 'b' => $beneficiary, 'd' => $decisionId,
            'ev' => $evidence['evidence_id'], 'ch' => $kind === 'release' ? 'internal' : 'provider', 'a' => $auditId, 'h' => $keyHash]);
        $this->setLeg($tx, $legId, 'submitted', null, null);
        $this->post($tx, $actor, 'escrow_leg_submit', $legId, "Leg {$legId}", $row['held_account_id'], $row['in_flight_account_id'], $amount);
        $this->save($tx, $actor, $row, $engine, $kind === 'release' ? 'RELEASE_STARTED' : 'REFUND_STARTED', [], ['escrow_leg_id' => $legId]);

        if ($kind === 'release') {
            [$row, $engine] = $this->load($tx, $escrowId);
            $this->settle($tx, $actor, $row, $engine, $this->legRow($tx, Id::of(IdType::EscrowLeg, $legId)), null);
        }


        return $legId;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $leg */
    private function settle(WorkTransaction $tx, SiloContext $actor, array $row, EscrowState $engine, array $leg, ?string $providerReference): void
    {
        $engine->legSucceeded($leg['escrow_leg_id']);
        $gross = Money::of((int) $leg['gross_minor'], $leg['currency']);
        $fee = Money::of((int) $leg['fee_minor'], $leg['currency']);
        $credits = [];
        if ($leg['kind'] === 'release') {
            $wallet = $this->wallets->open($tx, $actor, Id::of(IdType::Persona, $row['payee_persona_id']), Currency::of($row['currency']));
            FreezeGuard::assertNotFrozen($this->freezes, $actor, FreezeScope::Wallet, $wallet['wallet_id']);
            $credits[] = [$wallet['available_account_id'], $gross->minus($fee)];
            if (!$fee->isZero()) {
                $fees = $this->fees ?? throw new \LogicException('A leg carries a fee but no fee service is configured.');
                $credits[] = [$fees->payableAccount($tx, $actor, $gross->currency), $fee];
            }
        } else {
            $credits[] = [$this->ledger->ensureAccount($tx, $actor, 'custody:' . strtolower($row['currency']), 'asset', 'custody', $gross->currency)['account_id'], $gross];
        }
        $journal = $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'escrow_leg_settle', 'id' => $leg['escrow_leg_id']],
            'description' => "Leg {$leg['escrow_leg_id']} settled", 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $row['in_flight_account_id'], 'direction' => 'debit', 'amount' => $gross->toContract()],
                ...array_map(static fn (array $c): array => ['account_id' => $c[0], 'direction' => 'credit', 'amount' => $c[1]->toContract()], $credits)]]));
        if (!$fee->isZero()) {
            $tx->connection()->prepare('INSERT INTO ecommerce_fee_entitlements (fee_entitlement_id, escrow_id, escrow_leg_id, amount_minor, currency, journal_id)
                VALUES (:id, :e, :l, :m, :c, :j)')->execute(['id' => Id::generate(IdType::FeeEntitlement)->value, 'e' => $row['escrow_id'],
                'l' => $leg['escrow_leg_id'], 'm' => (string) $fee->minor, 'c' => $fee->currency->code, 'j' => $journal['journal_id']]);
        }
        $this->setLeg($tx, $leg['escrow_leg_id'], 'succeeded', $providerReference, 'succeeded');
        $saved = $this->save($tx, $actor, $row, $engine, 'LEG_SUCCEEDED', [], ['escrow_leg_id' => $leg['escrow_leg_id']]);
        $this->event($tx, $actor, $leg['kind'] === 'release' ? 'EscrowReleased' : 'EscrowRefunded', $saved, $leg['kind'] === 'release'
            ? ['escrow_id' => $row['escrow_id'], 'escrow_leg_id' => $leg['escrow_leg_id'], 'gross' => $gross->toContract(),
                'fee' => $fee->toContract(), 'journal_id' => $journal['journal_id'], 'resulting_state' => $saved['state']]
            : ['escrow_id' => $row['escrow_id'], 'escrow_leg_id' => $leg['escrow_leg_id'], 'amount' => $gross->toContract(),
                'journal_id' => $journal['journal_id'], 'resulting_state' => $saved['state']]);
    }

    /** @return array<string, mixed> */
    private function disputeRow(WorkTransaction $tx, Id $disputeId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_disputes WHERE dispute_id = :d' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['d' => $disputeId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown dispute.') : $row;
    }

    /** @param array<string, mixed>|null $resolution @param array<string, mixed>|null $withdrawal */
    private function setDispute(WorkTransaction $tx, string $disputeId, string $status, ?array $resolution = null, ?array $withdrawal = null): void
    {
        $tx->connection()->prepare('UPDATE ecommerce_disputes SET status = :s, resolution = COALESCE(:r::jsonb, resolution), withdrawal = COALESCE(:w::jsonb, withdrawal)
            WHERE dispute_id = :d')->execute(['s' => $status, 'd' => $disputeId,
            'r' => $resolution === null ? null : json_encode($resolution, JSON_THROW_ON_ERROR), 'w' => $withdrawal === null ? null : json_encode($withdrawal, JSON_THROW_ON_ERROR)]);
    }

    /**
     * Evidence for a resolution leg, recorded from facts this module has verified: the escrow was funded
     * from its payment intent, enough is held, the dispute's resolution was approved under Policy.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed> contracts payment/evidence-release or evidence-refund
     */
    private function resolutionEvidence(SiloContext $actor, array $row, string $disputeId, string $kind, Money $amount, string $decisionId, string $auditId): array
    {
        $common = ['operation' => $kind, 'evidence_id' => Id::generate(IdType::Evidence)->value, 'silo_id' => $actor->siloId->value,
            'amount' => $amount->toContract(), 'collected_at' => $this->clock->now()->toString(), 'source' => 'internal_ledger',
            'submitted_by' => "dispute-resolution:{$disputeId}", 'independent_approver' => null, 'policy_decision_id' => $decisionId, 'audit_id' => $auditId,
            'idempotency_key_hash' => 'sha256:' . hash('sha256', "dispute:{$disputeId}:{$kind}")];

        return $common + ($kind === 'release'
            ? ['escrow_id' => $row['escrow_id'], 'funding_verified' => true, 'sufficient_held_amount' => true, 'delivery_or_dispute_condition' => 'dispute_resolution',
                'condition_ref' => $disputeId, 'active_freeze' => false, 'unresolved_provider_outcome' => false]
            : ['payment_intent_id' => $row['payment_intent_id'], 'source_funds' => 'escrow_held', 'original_collection_verified' => true,
                'sufficient_refundable_amount' => true, 'destination_is_original_payer' => true, 'alternative_destination_approval' => null,
                'blocked_by_reversal' => false, 'active_freeze' => false, 'unresolved_provider_outcome' => false]);
    }

    /**
     * The fee for the next release leg under the escrow's pinned rule (rule fee.cumulative): the fee
     * on the cumulative released gross minus the fees already charged. No rule, no fee.
     *
     * @param array<string, mixed> $row
     */
    private function legFee(WorkTransaction $tx, array $row, Money $gross): int
    {
        if ($row['fee_rule_id'] === null) {
            return 0;
        }
        $fees = $this->fees ?? throw new \LogicException('This escrow has a fee rule but no fee service is configured.');
        $rule = $fees->rule($tx, $row['fee_rule_id'], $row['fee_rule_version']);
        if ($rule->currency !== null && $rule->currency->code !== $gross->currency->code) {
            throw ContractViolation::validation('The fee rule is in another currency.');
        }
        $q = $tx->connection()->prepare("SELECT COALESCE(sum(gross_minor), 0)::text, COALESCE(sum(fee_minor), 0)::text FROM ecommerce_escrow_legs
            WHERE escrow_id = :e AND kind = 'release' AND status = 'succeeded'");
        $q->execute(['e' => $row['escrow_id']]);
        [$released, $charged] = $q->fetch(\PDO::FETCH_NUM);

        return $rule->legFee((int) $released, (int) $charged, $gross->minor);
    }

    /** @return array{0: array<string, mixed>, 1: EscrowState} */
    private function load(WorkTransaction $tx, Id $escrowId): array
    {
        $row = $this->row($tx, $escrowId, true) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown escrow.');

        return [$row, $this->engine($tx, $row)];
    }

    /** @return array<string, mixed>|null */
    private function row(WorkTransaction $tx, Id $escrowId, bool $lock): ?array
    {
        $q = $tx->connection()->prepare('SELECT *, expected_minor::text AS expected_minor, funded::text AS funded, held::text AS held,
            released::text AS released, refunded::text AS refunded, fee_allocated::text AS fee_allocated,
            reversed::text AS reversed, blocked::text AS blocked, shortfall::text AS shortfall FROM ecommerce_escrows WHERE escrow_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $escrowId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $row */
    private function engine(WorkTransaction $tx, array $row): EscrowState
    {
        $q = $tx->connection()->prepare('SELECT escrow_leg_id, kind, gross_minor::text AS gross, fee_minor::text AS fee, status FROM ecommerce_escrow_legs
            WHERE escrow_id = :e AND status <> \'approved\' ORDER BY created_at, escrow_leg_id');
        $q->execute(['e' => $row['escrow_id']]);
        $legs = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $l) {
            $legs[$l['escrow_leg_id']] = ['kind' => $l['kind'], 'gross' => (int) $l['gross'], 'fee' => (int) $l['fee'], 'status' => $l['status']];
        }

        $b = $tx->connection()->prepare("SELECT case_id, blocked_minor::text FROM ecommerce_provider_reversals WHERE escrow_id = :e AND status = 'notified'");
        $b->execute(['e' => $row['escrow_id']]);

        return EscrowState::restore(Currency::of($row['currency']), $row['state'], ['funded' => $row['funded'], 'held' => $row['held'],
            'released' => $row['released'], 'refunded' => $row['refunded'], 'fee_allocated' => $row['fee_allocated'], 'reversed' => $row['reversed'],
            'blocked' => $row['blocked'], 'shortfall' => $row['shortfall']], $legs, array_map('intval', $b->fetchAll(\PDO::FETCH_KEY_PAIR)));
    }

    /**
     * @param array<string, mixed> $row @param array<string, string> $extra @param array<string, mixed> $auditAfter
     * @return array<string, mixed> the saved escrow
     */
    private function save(WorkTransaction $tx, SiloContext $actor, array $row, EscrowState $engine, string $action, array $extra = [], array $auditAfter = []): array
    {
        $a = $engine->amounts();
        $q = $tx->connection()->prepare('UPDATE ecommerce_escrows SET state = :s, funded = :f, held = :h, released = :rl, refunded = :rf, fee_allocated = :fa,
                reversed = :rv, blocked = :bl, shortfall = :sf, version = version + 1, payment_intent_id = COALESCE(:pin, payment_intent_id) WHERE escrow_id = :id AND version = :v');
        $q->execute(['s' => $engine->state, 'f' => $a['funded'], 'h' => $a['held'], 'rl' => $a['released'], 'rf' => $a['refunded'], 'fa' => $a['fee_allocated'],
            'rv' => $a['reversed'], 'bl' => $a['blocked'], 'sf' => $a['shortfall'],
            'pin' => $extra['payment_intent_id'] ?? null, 'id' => $row['escrow_id'], 'v' => $row['version']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The escrow changed concurrently; retry.');
        }
        $tx->audit()->record($actor, $action, 'escrow', $row['escrow_id'], AuditResult::Success, null,
            ['state' => $row['state']], ['state' => $engine->state, 'amounts' => $a] + $auditAfter);

        return $this->escrow($tx, Id::of(IdType::Escrow, $row['escrow_id']));
    }

    /** @return array<string, mixed> the journal */
    private function post(WorkTransaction $tx, SiloContext $actor, string $type, string $ref, string $description, string $debit, string $credit, Money $amount): array
    {
        return $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => $type, 'id' => $ref], 'description' => $description,
            'lines' => [['account_id' => $debit, 'direction' => 'debit', 'amount' => $amount->toContract()],
                ['account_id' => $credit, 'direction' => 'credit', 'amount' => $amount->toContract()]], 'reverses_journal_id' => null, 'fx' => null]));
    }

    /** @param array<string, mixed> $evidence */
    private function recordEvidence(WorkTransaction $tx, array $evidence, string $operation, string $escrowId, Money $amount): void
    {
        $q = $tx->connection()->prepare('SELECT 1 FROM ecommerce_evidence WHERE evidence_id = :id');
        $q->execute(['id' => $evidence['evidence_id']]);
        if ($q->fetchColumn() !== false) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'This evidence was already used.');
        }
        $tx->connection()->prepare('INSERT INTO ecommerce_evidence (evidence_id, operation, escrow_id, amount_minor, currency, record)
            VALUES (:id, :op, :e, :m, :c, :r::jsonb)')->execute(['id' => $evidence['evidence_id'], 'op' => $operation, 'e' => $escrowId,
            'm' => (string) $amount->minor, 'c' => $amount->currency->code, 'r' => json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    }

    private function setLeg(WorkTransaction $tx, string $legId, string $status, ?string $providerReference, ?string $result): void
    {
        $tx->connection()->prepare('UPDATE ecommerce_escrow_legs SET status = :s, provider_reference = COALESCE(:p, provider_reference), result = COALESCE(:r, result)
            WHERE escrow_leg_id = :id')->execute(['s' => $status, 'p' => $providerReference, 'r' => $result, 'id' => $legId]);
    }

    /** @return array<string, mixed>|null */
    private function legRow(WorkTransaction $tx, Id $legId): ?array
    {
        $q = $tx->connection()->prepare('SELECT *, gross_minor::text AS gross_minor, fee_minor::text AS fee_minor FROM ecommerce_escrow_legs WHERE escrow_leg_id = :id');
        $q->execute(['id' => $legId->value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    private function legByKey(WorkTransaction $tx, Id $escrowId, IdempotencyKey $key): ?array
    {
        $q = $tx->connection()->prepare('SELECT escrow_leg_id FROM ecommerce_escrow_legs WHERE escrow_id = :e AND idempotency_key_hash = :h');
        $q->execute(['e' => $escrowId->value, 'h' => $key->hash()]);
        $id = $q->fetchColumn();

        return $id === false ? null : $this->legRecord($tx, Id::of(IdType::EscrowLeg, (string) $id));
    }

    /** @return array<string, mixed> contracts escrow/leg */
    private function legRecord(WorkTransaction $tx, Id $legId): array
    {
        $l = $this->legRow($tx, $legId) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown leg.');

        return [
            'escrow_leg_id' => $l['escrow_leg_id'],
            'escrow_id' => $l['escrow_id'],
            'kind' => $l['kind'],
            'gross' => ['amount' => $l['gross_minor'], 'currency' => $l['currency']],
            'fee' => ['amount' => $l['fee_minor'], 'currency' => $l['currency']],
            'provider_fee' => ['amount' => '0', 'currency' => $l['currency']], // provider fees are not allocated here yet
            'beneficiary_ref' => $l['beneficiary_ref'],
            'authorization' => ['policy_decision_id' => $l['policy_decision_id'], 'evidence_id' => $l['evidence_id']],
            'status' => $l['status'],
            'channel' => $l['channel'],
            'provider_reference' => $l['provider_reference'],
            'result' => $l['result'],
            'audit_id' => $l['audit_id'],
            'idempotency_key_hash' => $l['idempotency_key_hash'],
        ];
    }

    /** @param array<string, mixed> $escrow @param array<string, mixed> $data */
    private function event(WorkTransaction $tx, SiloContext $actor, string $type, array $escrow, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, 1, Scope::silo($actor->siloId), 'escrow', $escrow['escrow_id'],
            $escrow['version'], $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId, $data));
    }

    /** @return array<string, bool> */
    private function parties(SiloContext $actor, Id $payer, Id $payee): array
    {
        $me = $actor->principal->personaId?->value;

        return ['is_payer' => $me === $payer->value, 'is_payee' => $me === $payee->value];
    }

    private static function ts(string $value): string
    {
        return \SiloKit\Contracts\Time\Timestamp::fromDateTime(new \DateTimeImmutable($value))->toString();
    }
}
