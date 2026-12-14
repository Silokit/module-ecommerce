<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Time\Timestamp;

/**
 * Money-movement evidence (spec 6.7; contracts payment/evidence-funding|release|refund|withdrawal|supplier-payout). Exact shape,
 * every must-be-true check true, from an accepted source (a webhook signature or an uploaded proof is
 * never one), in this Silo. Manual evidence needs an independent approver who isn't the submitter, and
 * never overrides an unresolved provider outcome. Matching the evidence to the Escrow (amount, intent,
 * held funds) is the caller's job; each evidence id is recorded once and can't be reused.
 */
final class Evidence
{
    private const COMMON = ['operation', 'evidence_id', 'silo_id', 'amount', 'collected_at', 'source', 'submitted_by', 'independent_approver',
        'policy_decision_id', 'audit_id', 'idempotency_key_hash'];

    /** operation => [extra required keys, keys that must be exactly true, keys that must be exactly false] */
    public const RULES = [
        'fund' => [['payment_intent_id', 'provider_account_id', 'provider_reference', 'confirmed_into_approved_custody', 'intent_matches',
            'account_matches', 'amount_currency_match', 'unresolved_provider_outcome'],
            ['confirmed_into_approved_custody', 'intent_matches', 'account_matches', 'amount_currency_match'], ['unresolved_provider_outcome']],
        'release' => [['escrow_id', 'funding_verified', 'sufficient_held_amount', 'delivery_or_dispute_condition', 'condition_ref', 'active_freeze',
            'unresolved_provider_outcome'], ['funding_verified', 'sufficient_held_amount'], ['active_freeze', 'unresolved_provider_outcome']],
        'refund' => [['payment_intent_id', 'source_funds', 'original_collection_verified', 'sufficient_refundable_amount', 'destination_is_original_payer',
            'alternative_destination_approval', 'blocked_by_reversal', 'active_freeze', 'unresolved_provider_outcome'],
            ['original_collection_verified', 'sufficient_refundable_amount'], ['blocked_by_reversal', 'active_freeze', 'unresolved_provider_outcome']],
        'withdraw' => [['wallet_id', 'funds_settled', 'funds_reconciled', 'sufficient_withdrawable_balance', 'destination_verified', 'destination_ref',
            'hold_or_freeze', 'kyc_aml', 'kyc_aml_basis', 'unresolved_provider_outcome'],
            ['funds_settled', 'funds_reconciled', 'sufficient_withdrawable_balance', 'destination_verified'], ['hold_or_freeze', 'unresolved_provider_outcome']],
        // D58: a supplier payout, from the platform's own money to a verified payee account, for a basis.
        'supplier_payout' => [['payee_account_id', 'basis', 'funds_settled', 'funds_reconciled', 'sufficient_platform_balance', 'destination_verified',
            'destination_ref', 'hold_or_freeze', 'kyc_aml', 'kyc_aml_basis', 'unresolved_provider_outcome'],
            ['funds_settled', 'funds_reconciled', 'sufficient_platform_balance', 'destination_verified'], ['hold_or_freeze', 'unresolved_provider_outcome']],
    ];

    private const SOURCES = ['provider_api', 'provider_settlement_record', 'internal_ledger', 'manual_with_independent_approval'];
    private const IDS = ['evidence_id' => 'evd', 'policy_decision_id' => 'dec', 'audit_id' => 'aud', 'payment_intent_id' => 'pin',
        'provider_account_id' => 'pac', 'escrow_id' => 'esc', 'wallet_id' => 'wal', 'payee_account_id' => 'pya'];

    /**
     * @param array<string, mixed> $record
     * @return Money the evidenced amount
     */
    public static function validate(array $record, string $operation, SiloContext $context): Money
    {
        [$extra, $true, $false] = self::RULES[$operation] ?? throw new \InvalidArgumentException("Unknown evidence operation {$operation}.");
        $keys = [...self::COMMON, ...$extra];
        if (array_diff($keys, array_keys($record)) !== [] || array_diff(array_keys($record), $keys) !== [] || $record['operation'] !== $operation) {
            throw ContractViolation::validation("Evidence for {$operation} has exactly: " . implode(', ', $keys) . '.');
        }
        foreach (self::IDS as $key => $prefix) {
            if (\array_key_exists($key, $record) && (!\is_string($record[$key]) || preg_match("/^{$prefix}_[0-9A-HJKMNP-TV-Z]{26}$/D", $record[$key]) !== 1)) {
                throw ContractViolation::validation("Evidence {$key} is not a valid id.");
            }
        }
        if ($record['silo_id'] !== $context->siloId->value) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Evidence from another Silo.');
        }
        if (!\is_string($record['idempotency_key_hash']) || preg_match('/^sha256:[0-9a-f]{64}$/D', $record['idempotency_key_hash']) !== 1
            || !\is_string($record['submitted_by']) || trim($record['submitted_by']) === '' || !\is_string($record['collected_at'])) {
            throw ContractViolation::validation('Evidence needs a submitter, a collection time and an idempotency key hash.');
        }
        Timestamp::parse($record['collected_at']);
        $amount = Money::fromContract(\is_array($record['amount']) ? $record['amount'] : []);
        if ($amount->isZero()) {
            throw ContractViolation::validation('Evidenced amounts are positive.');
        }
        if (!\in_array($record['source'], self::SOURCES, true)) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Not an accepted evidence source (a webhook signature or uploaded proof never is).');
        }
        if ($record['source'] === 'manual_with_independent_approval'
            && (!\is_string($record['independent_approver']) || trim($record['independent_approver']) === '' || $record['independent_approver'] === $record['submitted_by'])) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Manual evidence needs an independent approver who is not the submitter.');
        }
        if ($record['independent_approver'] !== null && !\is_string($record['independent_approver'])) {
            throw ContractViolation::validation('independent_approver is a string or null.');
        }
        foreach ($true as $k) {
            if ($record[$k] !== true) {
                throw new SiloKitException(ErrorCode::EvidenceInsufficient, "Evidence does not establish {$k}.");
            }
        }
        foreach ($false as $k) {
            if ($record[$k] !== false) {
                throw new SiloKitException($k === 'unresolved_provider_outcome' ? ErrorCode::ProviderOutcomeUnknown
                    : (\in_array($k, ['active_freeze', 'hold_or_freeze'], true) ? ErrorCode::Frozen : ErrorCode::EvidenceInsufficient), "Evidence shows {$k}.");
            }
        }
        self::operationSpecific($record, $operation);

        return $amount;
    }

    /** @param array<string, mixed> $r */
    private static function operationSpecific(array $r, string $operation): void
    {
        if ($operation === 'fund' && (!\is_string($r['provider_reference']) || $r['provider_reference'] === '')) {
            throw ContractViolation::validation('Funding evidence names the provider reference.');
        }
        if ($operation === 'release' && (!\in_array($r['delivery_or_dispute_condition'], ['delivery_confirmed', 'delivery_condition_met', 'dispute_resolution'], true)
            || !\is_string($r['condition_ref']) || trim($r['condition_ref']) === '')) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'Release needs a met delivery or dispute condition and its reference.');
        }
        if (\in_array($operation, ['withdraw', 'supplier_payout'], true) && (!\is_string($r['destination_ref']) || trim($r['destination_ref']) === ''
            || !\in_array($r['kyc_aml'], ['passed', 'not_applicable'], true) || !\is_string($r['kyc_aml_basis']) || trim($r['kyc_aml_basis']) === '')) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'A withdrawal needs a verified destination and a KYC/AML outcome with its basis.');
        }
        if ($operation === 'supplier_payout') {
            $b = $r['basis'];
            if (!\is_array($b) || array_keys($b) !== ['service_ref', 'purpose'] && array_keys($b) !== ['purpose', 'service_ref']) {
                throw ContractViolation::validation('Supplier payout evidence names its basis {service_ref, purpose}.');
            }
        }
        if ($operation === 'refund') {
            if (!\in_array($r['source_funds'], ['escrow_held', 'unallocated_funds', 'direct_payment'], true) || !\is_bool($r['destination_is_original_payer'])) {
                throw ContractViolation::validation('Refund evidence names its source of funds and destination.');
            }
            if ($r['destination_is_original_payer'] === false && (!\is_string($r['alternative_destination_approval']) || trim($r['alternative_destination_approval']) === '')) {
                throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'A refund to anyone but the original payer needs a recorded separate approval.');
            }
        }
    }
}
