<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Fee;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\FeeRule;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Platform fees (F2, approved 3 Dec 2026; contracts fee/*, rules fee.cumulative and fee.collection).
 *
 * A Silo defines versioned fee rules (never edited). Each escrow is pinned to the rule in force when it
 * is created; release legs then carry the cumulative fee (FeeRule), and settlement posts it to
 * `fee_payable` with an entitlement. collect() moves outstanding entitlements into the platform's
 * wallet in the same Silo, by one journal; from there money leaves only through the ordinary payout
 * flow. Only seller-paid fees are supported: the fee comes out of the release.
 */
final class Fees
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Wallets $wallets,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Records a fee rule version (a payment configuration change: sensitive, audited).
     *
     * @param array<string, mixed> $rule contracts fee/rule
     * @return array<string, mixed> the rule as recorded
     */
    public function define(WorkTransaction $tx, SiloContext $actor, array $rule): array
    {
        $parsed = FeeRule::fromContract($rule);
        $keys = ['fee_rule_id', 'version', 'type', 'rounding', 'payer', 'effective_from'];
        if (array_diff($keys, array_keys($rule)) !== [] || array_diff(array_keys($rule), [...$keys, 'basis_points', 'fixed', 'minimum', 'maximum']) !== []) {
            throw ContractViolation::validation('A fee rule is a contracts fee/rule document.');
        }
        Id::of(IdType::FeeRule, (string) $rule['fee_rule_id']);
        if (preg_match('/^\d+\.\d+\.\d+$/D', (string) $rule['version']) !== 1) {
            throw ContractViolation::validation('A fee rule version is semver.');
        }
        if ($rule['payer'] !== 'seller') {
            throw ContractViolation::validation('Only seller-paid fees are supported: the fee comes out of the release.');
        }
        $from = Timestamp::parse((string) $rule['effective_from']);
        $this->authorization->authorize(new PolicyRequest($actor, 'CREATE', 'fee_rule', (string) $rule['fee_rule_id'], ['version' => $rule['version']]), sensitive: true);
        $tx->connection()->prepare('INSERT INTO ecommerce_fee_rules (fee_rule_id, version, basis_points, fixed_minor, minimum_minor, maximum_minor, currency,
                effective_from, rule) VALUES (:id, :v, :bp, :fx, :mn, :mx, :c, :from, :rule::jsonb)')
            ->execute(['id' => $rule['fee_rule_id'], 'v' => $rule['version'], 'bp' => $parsed->basisPoints, 'fx' => (string) $parsed->fixed,
                'mn' => $parsed->minimum === null ? null : (string) $parsed->minimum, 'mx' => $parsed->maximum === null ? null : (string) $parsed->maximum,
                'c' => $parsed->currency?->code, 'from' => $from->toString(), 'rule' => json_encode($rule, JSON_THROW_ON_ERROR)]);
        $tx->audit()->record($actor, 'CREATE', 'fee_rule', (string) $rule['fee_rule_id'], AuditResult::Success, null, null, $rule);

        return $rule;
    }

    /** @return array{0: string, 1: string}|null the fee rule id and version in force now for a currency, or none */
    public function inForce(WorkTransaction $tx, Currency $currency): ?array
    {
        $q = $tx->connection()->prepare('SELECT fee_rule_id, version FROM ecommerce_fee_rules
            WHERE effective_from <= :now AND (currency IS NULL OR currency = :c) ORDER BY effective_from DESC, recorded_at DESC LIMIT 1');
        $q->execute(['now' => $this->clock->now()->toString(), 'c' => $currency->code]);
        $row = $q->fetch(\PDO::FETCH_NUM);

        return $row === false ? null : [(string) $row[0], (string) $row[1]];
    }

    public function rule(WorkTransaction $tx, string $feeRuleId, string $version): FeeRule
    {
        $q = $tx->connection()->prepare('SELECT rule::text FROM ecommerce_fee_rules WHERE fee_rule_id = :id AND version = :v');
        $q->execute(['id' => $feeRuleId, 'v' => $version]);
        $json = $q->fetchColumn();
        if ($json === false) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown fee rule.');
        }

        return FeeRule::fromContract(json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR));
    }

    /** Who this Silo's fees are collected for. Set once (sensitive, audited). */
    public function setPlatformPersona(WorkTransaction $tx, SiloContext $actor, Id $personaId): void
    {
        if ($personaId->type !== IdType::Persona) {
            throw ContractViolation::validation('Fees are collected for a persona.');
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'CONFIGURE', 'fee_collection', null, ['persona_id' => $personaId->value]), sensitive: true);
        $tx->connection()->prepare('INSERT INTO ecommerce_platform_persona (persona_id) VALUES (:p)')->execute(['p' => $personaId->value]);
        $tx->audit()->record($actor, 'CONFIGURE', 'fee_collection', null, AuditResult::Success, null, null, ['platform_persona_id' => $personaId->value]);
    }

    /**
     * Collects every outstanding entitlement in a currency into the platform's wallet, in one journal
     * (rule fee.collection). Returns the entitlements collected; none is not an error.
     *
     * @return list<array<string, mixed>> contracts fee/entitlement
     */
    public function collect(WorkTransaction $tx, SiloContext $actor, Currency $currency): array
    {
        $persona = $tx->connection()->query('SELECT persona_id FROM ecommerce_platform_persona')->fetchColumn();
        if ($persona === false) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'No platform persona is set for this Silo; fees stay payable.');
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'COLLECT', 'fee_entitlement', null, ['currency' => $currency->code]), sensitive: true);
        $q = $tx->connection()->prepare("SELECT fee_entitlement_id, amount_minor::text AS amount FROM ecommerce_fee_entitlements
            WHERE currency = :c AND collection_status = 'outstanding' ORDER BY created_at, fee_entitlement_id FOR UPDATE");
        $q->execute(['c' => $currency->code]);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $total = Money::zero($currency);
        foreach ($rows as $r) {
            $total = $total->plus(Money::of((int) $r['amount'], $currency));
        }
        $wallet = $this->wallets->open($tx, $actor, Id::of(IdType::Persona, (string) $persona), $currency);
        $payable = $this->payableAccount($tx, $actor, $currency);
        $ref = Id::generate(IdType::Operation)->value;
        $journal = $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'fee_collection', 'id' => $ref],
            'description' => 'Platform fees collected into the platform wallet', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $payable, 'direction' => 'debit', 'amount' => $total->toContract()],
                ['account_id' => $wallet['available_account_id'], 'direction' => 'credit', 'amount' => $total->toContract()]]]));
        $ids = array_column($rows, 'fee_entitlement_id');
        $tx->connection()->prepare("UPDATE ecommerce_fee_entitlements SET collection_status = 'collected', collection_journal_id = :j, platform_wallet_id = :w
            WHERE fee_entitlement_id = ANY(string_to_array(:ids, ','))")->execute(['j' => $journal['journal_id'], 'w' => $wallet['wallet_id'], 'ids' => implode(',', $ids)]);
        $tx->audit()->record($actor, 'COLLECT', 'fee_entitlement', null, AuditResult::Success, null, null,
            ['amount' => $total->toContract(), 'journal_id' => $journal['journal_id'], 'platform_wallet_id' => $wallet['wallet_id'], 'entitlements' => $ids]);

        return array_map(fn (string $id): array => $this->entitlement($tx, Id::of(IdType::FeeEntitlement, $id)), $ids);
    }

    /** The Silo's fee payable account for a currency. */
    public function payableAccount(WorkTransaction $tx, SiloContext $actor, Currency $currency): string
    {
        return $this->ledger->ensureAccount($tx, $actor, 'fee_payable:' . strtolower($currency->code), 'liability', 'fee_payable', $currency)['account_id'];
    }

    /** @return array<string, mixed> contracts fee/entitlement */
    public function entitlement(WorkTransaction $tx, Id $entitlementId): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_fee_entitlements WHERE fee_entitlement_id = :id');
        $q->execute(['id' => $entitlementId->value]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);
        if ($r === false) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown fee entitlement.');
        }

        return ['fee_entitlement_id' => $r['fee_entitlement_id'], 'silo_id' => $r['silo_id'], 'escrow_id' => $r['escrow_id'], 'escrow_leg_id' => $r['escrow_leg_id'],
            'amount' => ['amount' => $r['amount_minor'], 'currency' => $r['currency']], 'journal_id' => $r['journal_id'],
            'collection_status' => $r['collection_status'], 'collection_journal_id' => $r['collection_journal_id'], 'platform_wallet_id' => $r['platform_wallet_id']];
    }
}
