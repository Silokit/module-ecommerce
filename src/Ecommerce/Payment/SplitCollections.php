<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Escrow\ServiceRef;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Ledger\Direction;
use SiloKit\Contracts\Ledger\JournalLine;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Payment\SplitCollections as SplitCollectionsPort;
use SiloKit\Contracts\Payment\SplitRule;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;

/**
 * Collections split at the provider (D56; rules split.*, receivable.*, payee-account.verified). A payee's share is
 * the payee's money at the provider: never custody, never a wallet. The journal of a verified collection:
 *
 *     Dr custody         platform share (what the provider pays the platform)
 *     Dr agent_clearing  the shares (money passing through to the payees)
 *     Cr payee_share     each share (owed through to its payee until the provider pays it)
 *     Cr payee_receivable what netting took from the shares
 *     Cr split revenue   the rest of the platform share
 *
 * A share the provider settles or reverses clears `payee_share` against `agent_clearing`. A refund from a settled
 * share leaves custody and becomes a `payee_receivable` on its payee.
 *
 * Provider calls happen outside any transaction (spec 6.9). Each money movement is recorded before the provider is
 * called, and an unknown outcome is never sent again: it is read later (refreshShares(), refreshRefund()).
 */
final class SplitCollections implements SplitCollectionsPort
{
    public const DEFAULT_GRACE_DAYS = 7;

    /** @param array<string, ProviderAdapter&SplitAdapter> $adapters by provider name */
    public function __construct(
        private readonly array $adapters,
        private readonly SiloWork $work,
        private readonly Ledger $ledger,
        private readonly Authorization $authorization,
        private readonly FreezeCheck $freezes,
        private readonly Clock $clock,
        private readonly int $graceDays = self::DEFAULT_GRACE_DAYS,
        /** D75: linked payer accounts an intent may be collected from; null: none. */
        private readonly ?PayerAccounts $payers = null,
    ) {
    }

    // ---------------------------------------------------------------- payee accounts

    public function createPayeeAccount(SiloContext $operator, Id $personaId, string $provider, Id $providerAccountId, array $destination, IdempotencyKey $key): array
    {
        self::expect($personaId, IdType::Persona);
        self::expect($providerAccountId, IdType::ProviderAccount);
        $this->operator($operator);
        self::checkDestination($destination);
        $adapter = $this->adapter($provider);
        $existing = $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $personaId, $provider, $providerAccountId, $key): ?array {
            $this->authorization->authorize(new PolicyRequest($operator, 'CREATE', 'payee_account', null, ['persona_id' => $personaId->value, 'provider' => $provider]), sensitive: true);
            FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $personaId->value);
            $q = $tx->connection()->prepare('SELECT payee_account_id, persona_id, provider, provider_account_id FROM ecommerce_payee_accounts
                WHERE operator_principal = :o AND idempotency_key_hash = :h');
            $q->execute(['o' => $operator->principal->id()->value, 'h' => $key->hash()]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            if ([$row['persona_id'], $row['provider'], $row['provider_account_id']] !== [$personaId->value, $provider, $providerAccountId->value]) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for another payee account.');
            }

            return $this->payeeAccount($tx, Id::of(IdType::PayeeAccount, $row['payee_account_id']));
        });
        if ($existing !== null) {
            return $existing;
        }

        $result = $adapter->createPayeeAccount($providerAccountId->value, $destination);
        if ($result->status === 'not_supported') {
            throw new SiloKitException(ErrorCode::SplitNotSupported, "{$provider} cannot pay shares to this destination.");
        }
        if ($result->status === 'unknown') {
            throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'The provider did not answer; check the account at the provider before trying again.');
        }

        return $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $personaId, $provider, $providerAccountId, $key, $result): array {
            $id = Id::generate(IdType::PayeeAccount);
            $status = match ($result->status) { 'verified' => 'verified', 'pending' => 'pending', default => 'refused' };
            $tx->connection()->prepare('INSERT INTO ecommerce_payee_accounts (payee_account_id, persona_id, provider, provider_account_id, provider_code,
                    payout_code, display, status, operator_principal, idempotency_key_hash, verified_at) VALUES (:id, :p, :pr, :a, :c, :pc, :d, :s, :o, :h, :v)')
                ->execute(['id' => $id->value, 'p' => $personaId->value, 'pr' => $provider, 'a' => $providerAccountId->value, 'c' => $result->providerCode,
                    'pc' => $status === 'refused' ? null : $result->payoutCode,
                    'd' => $result->display, 's' => $status, 'o' => $operator->principal->id()->value, 'h' => $key->hash(),
                    'v' => $status === 'verified' ? $this->clock->now()->toString() : null]);
            $tx->audit()->record($operator, 'CREATE', 'payee_account', $id->value, $status === 'refused' ? AuditResult::Failed : AuditResult::Success,
                $status === 'refused' ? 'refused by the provider' : null, null, ['persona_id' => $personaId->value, 'provider' => $provider, 'status' => $status, 'display' => $result->display]);
            if ($status === 'verified') {
                $this->event($tx, $operator, 'PayeeAccountVerified', 'payee_account', $id->value, 1,
                    ['payee_account_id' => $id->value, 'persona_id' => $personaId->value, 'provider' => $provider]);
            }

            return $this->payeeAccount($tx, $id);
        });
    }

    public function payeeAccount(WorkTransaction $tx, Id $payeeAccountId): array
    {
        self::expect($payeeAccountId, IdType::PayeeAccount);
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_payee_accounts WHERE payee_account_id = :id');
        $q->execute(['id' => $payeeAccountId->value]);
        $r = $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown payee account.');

        return ['payee_account_id' => $r['payee_account_id'], 'silo_id' => $r['silo_id'], 'persona_id' => $r['persona_id'], 'provider' => $r['provider'],
            'provider_account_id' => $r['provider_account_id'], 'provider_code' => $r['provider_code'], 'payout_code' => $r['payout_code'], 'display' => $r['display'], 'status' => $r['status'],
            'created_at' => self::ts($r['created_at']), 'verified_at' => $r['verified_at'] === null ? null : self::ts($r['verified_at'])];
    }

    // ---------------------------------------------------------------- intents

    public function createIntent(WorkTransaction $tx, SiloContext $operator, ServiceRef $service, Money $amount, string $provider, Id $providerAccountId,
        array $shares, IdempotencyKey $key, ?Id $payerAccountId = null): array
    {
        $this->operator($operator);
        if ($payerAccountId !== null && $this->payers === null) {
            throw ContractViolation::validation('No payer accounts are configured.');
        }
        self::expect($providerAccountId, IdType::ProviderAccount);
        $adapter = $this->adapter($provider, $shares !== []);
        $declaration = $adapter->declaration();
        if ($declaration['mode'] !== 'test') {
            throw new SiloKitException(ErrorCode::RealMoneyBlocked, 'Live payments are technically blocked (spec 19).');
        }
        if (!\in_array($amount->currency->code, $declaration['currencies'], true)) {
            throw ContractViolation::validation("{$provider} does not collect {$amount->currency->code}.");
        }
        $requested = [];
        foreach ($shares as $s) {
            if (!\is_array($s) || !($s['payee_account_id'] ?? null) instanceof Id || !($s['amount'] ?? null) instanceof Money || !\is_bool($s['hold'] ?? null)) {
                throw ContractViolation::validation('A share is {payee_account_id: Id, amount: Money, hold: bool}.');
            }
            self::expect($s['payee_account_id'], IdType::PayeeAccount);
            if (!$s['amount']->currency->equals($amount->currency)) {
                throw ContractViolation::validation('Shares are in the intent\'s currency.');
            }
            $requested[] = ['payee_account_id' => $s['payee_account_id']->value, 'amount' => $s['amount']->minor, 'hold' => $s['hold']];
        }

        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.split-intent:' || :o || ':' || :k, 0))")
            ->execute(['o' => $operator->principal->id()->value, 'k' => $key->hash()]);
        $q = $tx->connection()->prepare('SELECT payment_intent_id FROM ecommerce_payment_intents WHERE operator_principal = :o AND idempotency_key_hash = :h');
        $q->execute(['o' => $operator->principal->id()->value, 'h' => $key->hash()]);
        $existing = $q->fetchColumn();
        if ($existing !== false) {
            $intent = $this->intent($tx, Id::of(IdType::PaymentIntent, (string) $existing));
            $same = $intent['service_ref'] === $service->toContract() && $intent['amount'] === $amount->toContract() && $intent['provider'] === $provider
                && $intent['provider_account_id'] === $providerAccountId->value && $intent['split']['requested'] === self::planShares($requested, $amount->currency)
                && $intent['payer_account_id'] === $payerAccountId?->value;
            if (!$same) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for another split intent.');
            }

            return $intent;
        }

        $this->authorization->authorize(new PolicyRequest($operator, 'CREATE', 'payment_intent', null,
            ['service_ref' => $service->toContract(), 'split' => true, 'amount' => $amount->toContract()]
            + ($payerAccountId === null ? [] : ['payer_account_id' => $payerAccountId->value])), sensitive: true);
        if ($payerAccountId !== null) {
            // P4: the account is linked, at this provider and provider account; its PERSONA must not be frozen.
            $payer = $this->payers->forCollection($tx, $payerAccountId, $provider, $providerAccountId);
            FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $payer['persona_id']);
        }
        $accounts = $this->accounts($tx, array_column($requested, 'payee_account_id'));
        SplitRule::plan($amount->minor, $requested, $accounts, ($declaration['split_collection'] ?? null) === null ? null
            : $declaration['split_collection'] + ['provider_account_id' => $providerAccountId->value]);
        $payees = [];
        foreach ($accounts as $id => $a) {
            if ($a['provider'] !== $provider) {
                throw new SiloKitException(ErrorCode::PayeeAccountRequired, 'A share goes only to a payee account of this provider.');
            }
            FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $a['persona_id']);
            $payees[$id] = $a['persona_id'];
        }
        $net = SplitRule::netReceivables($requested, $this->nettable($tx, array_values(array_unique($payees)), $amount->currency), $payees);
        $collected = array_sum(array_column($net['shares'], 'amount'));
        $split = ['shares' => self::planShares($net['shares'], $amount->currency), 'requested' => self::planShares($requested, $amount->currency),
            'platform_share' => Money::of($amount->minor - $collected, $amount->currency)->toContract(),
            'netted' => array_map(static fn (array $n): array => ['receivable_id' => $n['receivable_id'], 'payee_account_id' => $n['payee_account_id'],
                'amount' => Money::of($n['amount'], $amount->currency)->toContract()], $net['netted'])];

        $id = Id::generate(IdType::PaymentIntent);
        $tx->connection()->prepare('INSERT INTO ecommerce_payment_intents (payment_intent_id, escrow_id, order_id, amount_minor, currency, provider,
                provider_account_id, mode, service_ref_type, service_ref_id, split, operator_principal, idempotency_key_hash, payer_account_id)
            VALUES (:id, NULL, NULL, :m, :c, :p, :a, \'test\', :st, :si, :sp::jsonb, :o, :h, :py)')
            ->execute(['id' => $id->value, 'm' => (string) $amount->minor, 'c' => $amount->currency->code, 'p' => $provider, 'a' => $providerAccountId->value,
                'st' => $service->refType, 'si' => $service->refId, 'sp' => json_encode($split, JSON_THROW_ON_ERROR), 'o' => $operator->principal->id()->value,
                'h' => $key->hash(), 'py' => $payerAccountId?->value]);
        $insert = $tx->connection()->prepare('INSERT INTO ecommerce_split_shares (share_id, payment_intent_id, payee_account_id, payee_persona_id, amount_minor, currency, hold)
            VALUES (:s, :i, :a, :p, :m, :c, :h)');
        foreach ($net['shares'] as $s) {
            $insert->execute(['s' => Id::generate(IdType::SplitShare)->value, 'i' => $id->value, 'a' => $s['payee_account_id'], 'p' => $payees[$s['payee_account_id']],
                'm' => (string) $s['amount'], 'c' => $amount->currency->code, 'h' => $s['hold'] ? 'true' : 'false']);
        }
        $netting = $tx->connection()->prepare('INSERT INTO ecommerce_receivable_nettings (receivable_id, payment_intent_id, payee_account_id, amount_minor) VALUES (:r, :i, :a, :m)');
        foreach ($net['netted'] as $n) {
            $netting->execute(['r' => $n['receivable_id'], 'i' => $id->value, 'a' => $n['payee_account_id'], 'm' => (string) $n['amount']]);
        }
        $tx->audit()->record($operator, 'CREATE', 'payment_intent', $id->value, AuditResult::Success, null, null,
            ['service_ref' => $service->toContract(), 'amount' => $amount->toContract(), 'provider' => $provider, 'split' => $split]
            + ($payerAccountId === null ? [] : ['payer_account_id' => $payerAccountId->value]));

        return $this->intent($tx, $id);
    }

    public function startCollection(SiloContext $operator, Id $paymentIntentId, array $payer): array
    {
        $this->operator($operator);
        [$intent, $shares, $payerRef] = $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $paymentIntentId): array {
            $row = $this->row($tx, $paymentIntentId, false);
            if ($row['operator_principal'] !== $operator->principal->id()->value) {
                throw new SiloKitException(ErrorCode::PolicyDenied, 'Only the operator that created a split intent starts its collection.');
            }
            if ($row['status'] !== 'created') {
                throw new SiloKitException(ErrorCode::InvalidTransition, "The collection is already {$row['status']}.");
            }
            $q = $tx->connection()->prepare('SELECT a.provider_code, s.amount_minor::text AS amount, s.currency, s.hold FROM ecommerce_split_shares s
                JOIN ecommerce_payee_accounts a ON a.payee_account_id = s.payee_account_id WHERE s.payment_intent_id = :i ORDER BY s.share_id');
            $q->execute(['i' => $paymentIntentId->value]);

            $payerRef = null;
            if ($row['payer_account_id'] !== null) {
                $payerRef = $this->payers?->referenceFor($tx, Id::of(IdType::PayerAccount, $row['payer_account_id']))
                    ?? throw ContractViolation::validation('The payer account is no longer linked; make a new intent.');
            }

            return [$this->intent($tx, $paymentIntentId), array_map(static fn (array $s): array => ['provider_code' => (string) $s['provider_code'],
                'amount' => Money::of((int) $s['amount'], $s['currency']), 'hold' => (bool) $s['hold']], $q->fetchAll(\PDO::FETCH_ASSOC)), $payerRef];
        });
        $adapter = $this->adapter($intent['provider'], $shares !== []);
        if ($payerRef !== null && $adapter instanceof PayerAccountAdapter) {
            // P4: the provider asks the payer to approve on their own channel; there is no page to send them to.
            [$reference, $redirect] = [$adapter->collectFrom($intent, $payerRef, $shares), null];
        } elseif ($payerRef !== null) {
            throw ContractViolation::validation("{$intent['provider']} does not collect from payer accounts.");
        } elseif ($adapter instanceof SplitAdapter && $shares !== []) {
            $session = $adapter->splitCheckout($intent, $shares, $payer);
            [$reference, $redirect] = [$session->providerReference, $session->redirectUrl];
        } elseif ($adapter instanceof RedirectCheckout) {
            $session = $adapter->checkout($intent); // no shares (D59), or netting took every share: the platform collects it all
            [$reference, $redirect] = [$session->providerReference, $session->redirectUrl];
        } else {
            [$reference, $redirect] = [$adapter->startCollection($intent), null];
        }

        return $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $paymentIntentId, $reference, $redirect): array {
            $this->transition($tx, $operator, $this->row($tx, $paymentIntentId, true), 'pending', ['provider_reference' => $reference]);

            return ['payment_intent_id' => $paymentIntentId->value, 'provider_reference' => $reference, 'redirect_url' => $redirect];
        });
    }

    public function verify(SiloContext $actor, Id $paymentIntentId): array
    {
        $row = $this->work->run($actor, fn (WorkTransaction $tx): array => $this->row($tx, $paymentIntentId, false));
        if ($row['split'] === null) {
            throw ContractViolation::validation('Not a split intent: verify it through PaymentIntents.');
        }
        if ($row['provider_reference'] === null) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'The collection has not been submitted to the provider.');
        }
        $status = $this->adapter($row['provider'], false)->collectionStatus($row['provider_account_id'], $row['provider_reference']);

        return $this->work->run($actor, fn (WorkTransaction $tx): array => $this->apply($tx, $actor, $paymentIntentId, $status));
    }

    /** Applies what the provider's API said about the collection (verify(), or reconciliation). @return array<string, mixed> the intent */
    public function apply(WorkTransaction $tx, SiloContext $actor, Id $paymentIntentId, ProviderStatus $status): array
    {
        $row = $this->row($tx, $paymentIntentId, true);
        if ($row['split'] === null) {
            throw ContractViolation::validation('Not a split intent.');
        }
        if ($status->providerAccountId !== $row['provider_account_id'] || $status->providerReference !== $row['provider_reference']) {
            throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The provider answered for another account or collection.');
        }
        $open = \in_array($row['status'], ['pending', 'unknown'], true);
        switch ($status->status) {
            case 'collected':
                if (!$open) {
                    break; // verified once; a closed intent's late money is reconciliation's to find
                }
                $amount = Money::of((int) $row['amount_minor'], $row['currency']);
                if ($status->amount === null || !$status->amount->equals($amount) || $status->collectedAt === null) {
                    throw new SiloKitException(ErrorCode::EvidenceInsufficient, 'The provider reports a different amount or currency.');
                }
                $this->authorization->authorize(new PolicyRequest($actor, 'RECEIVE_WEBHOOK', 'payment_intent', $row['payment_intent_id'],
                    ['provider' => $row['provider']]), sensitive: true);
                $tx->audit()->record($actor, 'VERIFY_COLLECTION', 'payment_intent', $row['payment_intent_id'], AuditResult::Success, null, null,
                    ['provider_reference' => $row['provider_reference'], 'amount' => $amount->toContract(), 'source' => 'provider_api', 'split' => true]);
                $this->transition($tx, $actor, $row, 'verified', ['settlement_status' => 'collected']);
                $this->collected($tx, $actor, $row, $amount);
                break;
            case 'failed':
                if ($open) {
                    $this->transition($tx, $actor, $row, 'failed');
                    foreach ($this->shareRows($tx, $paymentIntentId, true) as $s) {
                        $this->moveShare($tx, $actor, $s, 'cancelled');
                    }
                }
                break;
            case 'unknown':
                if ($row['status'] === 'pending') {
                    $this->transition($tx, $actor, $row, 'unknown');
                }
                break;
            case 'pending':
                if ($row['status'] === 'unknown') {
                    $this->transition($tx, $actor, $row, 'pending');
                }
                break;
        }

        return $this->intent($tx, $paymentIntentId);
    }

    public function intent(WorkTransaction $tx, Id $paymentIntentId): array
    {
        $r = $this->row($tx, $paymentIntentId, false);

        return ['payment_intent_id' => $r['payment_intent_id'], 'silo_id' => $r['silo_id'], 'order_id' => $r['order_id'], 'escrow_id' => $r['escrow_id'],
            'amount' => ['amount' => $r['amount_minor'], 'currency' => $r['currency']], 'provider' => $r['provider'], 'provider_account_id' => $r['provider_account_id'],
            'mode' => $r['mode'], 'status' => $r['status'], 'settlement_status' => $r['settlement_status'], 'created_at' => self::ts($r['created_at']),
            'expires_at' => $r['expires_at'] === null ? null : self::ts($r['expires_at']), 'provider_fee' => null,
            'service_ref' => $r['service_ref_type'] === null ? null : ['ref_type' => $r['service_ref_type'], 'ref_id' => $r['service_ref_id']],
            'split' => $r['split'] === null ? null : self::plan(json_decode((string) $r['split'], true, 16, JSON_THROW_ON_ERROR)),
            'payer_account_id' => $r['payer_account_id'] ?? null];
    }

    /** A split plan in contract key order (jsonb keeps its own). @param array<string, mixed> $p @return array<string, mixed> */
    private static function plan(array $p): array
    {
        $money = static fn (array $m): array => ['amount' => $m['amount'], 'currency' => $m['currency']];
        $shares = static fn (array $list): array => array_map(static fn (array $s): array => ['payee_account_id' => $s['payee_account_id'],
            'amount' => $money($s['amount']), 'hold' => $s['hold']], $list);

        return ['shares' => $shares($p['shares']), 'requested' => $shares($p['requested']), 'platform_share' => $money($p['platform_share']),
            'netted' => array_map(static fn (array $n): array => ['receivable_id' => $n['receivable_id'], 'payee_account_id' => $n['payee_account_id'],
                'amount' => $money($n['amount'])], $p['netted'])];
    }

    /** The intents an application made for one of its business objects, newest first. @return list<array<string, mixed>> */
    public function intentsFor(WorkTransaction $tx, ServiceRef $service): array
    {
        $q = $tx->connection()->prepare('SELECT payment_intent_id FROM ecommerce_payment_intents WHERE service_ref_type = :t AND service_ref_id = :i ORDER BY created_at DESC, payment_intent_id DESC');
        $q->execute(['t' => $service->refType, 'i' => $service->refId]);

        return array_map(fn (string $id): array => $this->intent($tx, Id::of(IdType::PaymentIntent, $id)), $q->fetchAll(\PDO::FETCH_COLUMN));
    }

    // ---------------------------------------------------------------- shares

    public function shares(WorkTransaction $tx, Id $paymentIntentId): array
    {
        return array_map(self::shareDoc(...), $this->shareRows($tx, $paymentIntentId, false));
    }

    public function release(SiloContext $operator, Id $shareId, ServiceRef $condition, IdempotencyKey $key): array
    {
        self::expect($shareId, IdType::SplitShare);
        $this->operator($operator);
        $send = $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $shareId, $condition, $key): ?array {
            $s = $this->shareRow($tx, $shareId, true);
            $this->authorization->authorize(new PolicyRequest($operator, 'RELEASE', 'split_share', $s['share_id'],
                ['payment_intent_id' => $s['payment_intent_id'], 'condition' => $condition->toContract()]), sensitive: true);
            if ($s['release_key_hash'] === $key->hash() || \in_array($s['status'], ['settling', 'settled'], true)) {
                if ($s['release_key_hash'] !== $key->hash()) {
                    $tx->audit()->record($operator, 'RELEASE', 'split_share', $s['share_id'], AuditResult::Success, 'already with the payee', null,
                        ['status' => $s['status'], 'condition' => $condition->toContract()]);
                }

                return null; // a retry, or nothing to move (rule split.share-state)
            }
            if ($s['status'] !== 'held') {
                throw new SiloKitException($s['status'] === 'releasing' || $s['status'] === 'reversing' ? ErrorCode::ProviderOutcomeUnknown : ErrorCode::InvalidTransition,
                    "The share is {$s['status']}.");
            }
            FreezeGuard::assertNotFrozen($this->freezes, $operator, FreezeScope::Account, $s['payee_persona_id']);
            $tx->connection()->prepare('UPDATE ecommerce_split_shares SET release_key_hash = :h, release_condition = :c::jsonb WHERE share_id = :s')
                ->execute(['h' => $key->hash(), 'c' => json_encode($condition->toContract(), JSON_THROW_ON_ERROR), 's' => $s['share_id']]);
            $this->moveShare($tx, $operator, $s, 'releasing');
            $intent = $this->row($tx, Id::of(IdType::PaymentIntent, $s['payment_intent_id']), false);

            return ['provider' => $intent['provider'], 'account' => $intent['provider_account_id'], 'reference' => (string) $intent['provider_reference'],
                'code' => $this->payeeAccount($tx, Id::of(IdType::PayeeAccount, $s['payee_account_id']))['provider_code'],
                'amount' => Money::of((int) $s['amount_minor'], $s['currency'])];
        });
        if ($send !== null) {
            $outcome = $this->adapter($send['provider'])->releaseShare($send['account'], $send['reference'], (string) $send['code'], $send['amount'], $shareId->value);
            $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $shareId, $outcome): void {
                $s = $this->shareRow($tx, $shareId, true);
                if ($s['status'] !== 'releasing') {
                    return;
                }
                match ($outcome->outcome) {
                    'accepted' => $this->moveShare($tx, $operator, $s, 'settling', ['released_at' => $this->clock->now()->toString()]),
                    'refused' => $this->moveShare($tx, $operator, $s, 'held'),
                    default => $tx->audit()->record($operator, 'RELEASE', 'split_share', $s['share_id'], AuditResult::Failed, 'outcome unknown; it is read, never sent again', null, null),
                };
            });
        }

        return $this->work->run($operator, fn (WorkTransaction $tx): array => self::shareDoc($this->shareRow($tx, $shareId, false)));
    }

    /**
     * Reads each unfinished share of a verified intent from the provider and applies it: a release whose outcome was
     * unknown, a share the provider has paid out (settled), or reversed. Reconciliation runs it.
     *
     * @return list<array<string, mixed>> the shares afterwards
     */
    public function refreshShares(SiloContext $actor, Id $paymentIntentId): array
    {
        [$intent, $rows] = $this->work->run($actor, fn (WorkTransaction $tx): array => [$this->row($tx, $paymentIntentId, false), $this->shareRows($tx, $paymentIntentId, false)]);
        if ($rows === []) {
            return [];
        }
        $adapter = $this->adapter($intent['provider']);
        foreach ($rows as $s) {
            if (!\in_array($s['status'], ['releasing', 'settling'], true)) {
                continue;
            }
            $code = (string) $this->work->run($actor, fn (WorkTransaction $tx): ?string => $this->payeeAccount($tx, Id::of(IdType::PayeeAccount, $s['payee_account_id']))['provider_code']);
            $seen = $adapter->shareStatus($intent['provider_account_id'], (string) $intent['provider_reference'], $code);
            $this->work->run($actor, function (WorkTransaction $tx) use ($actor, $s, $seen): void {
                $now = $this->shareRow($tx, Id::of(IdType::SplitShare, $s['share_id']), true);
                if ($now['status'] === 'releasing' && \in_array($seen, ['held', 'settling', 'settled'], true)) {
                    $now = $this->moveShare($tx, $actor, $now, $seen === 'held' ? 'held' : 'settling', $seen === 'held' ? [] : ['released_at' => $this->clock->now()->toString()]);
                }
                if ($now['status'] === 'settling' && $seen === 'settled') {
                    $this->clearShare($tx, $actor, $now, (int) $now['amount_minor'] - (int) $now['reversed_minor'], 'split_share_settled');
                    $this->moveShare($tx, $actor, $now, 'settled', ['settled_at' => $this->clock->now()->toString()]);
                }
            });
        }

        return $this->work->run($actor, fn (WorkTransaction $tx): array => $this->shares($tx, $paymentIntentId));
    }

    // ---------------------------------------------------------------- refunds

    public function refund(SiloContext $operator, Id $paymentIntentId, Money $amount, string $reason, Money $platformPart, array $shareParts, IdempotencyKey $key): array
    {
        $this->operator($operator);
        if (!\in_array($reason, ['cancelled', 'rejected', 'not_delivered', 'dispute', 'other'], true)) {
            throw ContractViolation::validation('A refund reason is cancelled, rejected, not_delivered, dispute or other.');
        }
        $send = $this->work->run($operator, function (WorkTransaction $tx) use ($operator, $paymentIntentId, $amount, $reason, $platformPart, $shareParts, $key): array {
            $intent = $this->row($tx, $paymentIntentId, true);
            if ($intent['split'] === null) {
                throw ContractViolation::validation('Not a split intent.');
            }
            $this->refunder($intent['provider']);
            $q = $tx->connection()->prepare('SELECT refund_id FROM ecommerce_split_refunds WHERE operator_principal = :o AND idempotency_key_hash = :h');
            $q->execute(['o' => $operator->principal->id()->value, 'h' => $key->hash()]);
            $existing = $q->fetchColumn();
            $allocation = ['platform' => $platformPart->toContract(), 'shares' => array_map(static fn (string $sid, Money $m): array => ['share_id' => $sid, 'amount' => $m->toContract()],
                array_keys($shareParts), array_values($shareParts))];
            if ($existing !== false) {
                $r = $this->refundRow($tx, Id::of(IdType::Refund, (string) $existing), false);
                if ($r['payment_intent_id'] !== $paymentIntentId->value || (int) $r['amount_minor'] !== $amount->minor || json_decode((string) $r['allocation'], true)['allocation'] != $allocation) {
                    throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for another refund.');
                }

                return ['refund_id' => $r['refund_id'], 'send' => false];
            }
            $this->authorization->authorize(new PolicyRequest($operator, 'REFUND', 'payment_intent', $paymentIntentId->value,
                ['reason' => $reason, 'amount' => $amount->toContract(), 'service_ref' => ['ref_type' => $intent['service_ref_type'], 'ref_id' => $intent['service_ref_id']]]), sensitive: true);
            if ($intent['status'] !== 'verified') {
                throw new SiloKitException(ErrorCode::InvalidTransition, 'Only a verified collection is refunded.');
            }
            foreach ([$amount, $platformPart, ...array_values($shareParts)] as $m) {
                if (!$m instanceof Money || $m->currency->code !== $intent['currency']) {
                    throw ContractViolation::validation('A refund and its allocation are in the collection\'s currency.');
                }
            }
            $split = json_decode((string) $intent['split'], true, 16, JSON_THROW_ON_ERROR);
            [$refundedBefore, $platformBefore, $partsBefore] = $this->refunded($tx, $paymentIntentId);
            $shares = [];
            foreach ($this->shareRows($tx, $paymentIntentId, true) as $s) {
                $shares[$s['share_id']] = ['status' => $s['status'], 'left' => (int) $s['amount_minor'] - ($partsBefore[$s['share_id']] ?? 0)];
            }
            $declaration = $this->adapter($intent['provider'], false)->declaration()['split_collection'] ?? ['refund_from_settled_share' => 'not_supported'];
            $kinds = SplitRule::refund($amount->minor, $refundedBefore, (int) $intent['amount_minor'], (int) $split['platform_share']['amount'] - $platformBefore, $shares,
                ['platform' => $platformPart->minor, 'shares' => array_map(static fn (Money $m): int => $m->minor, $shareParts)], (string) $declaration['refund_from_settled_share']);
            $refundId = Id::generate(IdType::Refund);
            $tx->connection()->prepare('INSERT INTO ecommerce_split_refunds (refund_id, payment_intent_id, amount_minor, currency, reason, allocation, operator_principal, idempotency_key_hash)
                VALUES (:r, :i, :m, :c, :re, :a::jsonb, :o, :h)')->execute(['r' => $refundId->value, 'i' => $paymentIntentId->value, 'm' => (string) $amount->minor,
                'c' => $amount->currency->code, 're' => $reason, 'a' => json_encode(['allocation' => $allocation, 'kinds' => $kinds], JSON_THROW_ON_ERROR),
                'o' => $operator->principal->id()->value, 'h' => $key->hash()]);
            foreach ($kinds as $sid => $kind) {
                if ($kind === 'reverse') {
                    $this->moveShare($tx, $operator, $this->shareRow($tx, Id::of(IdType::SplitShare, (string) $sid), true), 'reversing');
                }
            }
            $tx->audit()->record($operator, 'REFUND', 'payment_intent', $paymentIntentId->value, AuditResult::Success, $reason, null,
                ['refund_id' => $refundId->value, 'amount' => $amount->toContract(), 'allocation' => $allocation, 'kinds' => $kinds]);

            return ['refund_id' => $refundId->value, 'send' => true, 'provider' => $intent['provider'], 'account' => $intent['provider_account_id'],
                'reference' => (string) $intent['provider_reference']];
        });
        $refundId = Id::of(IdType::Refund, $send['refund_id']);
        if ($send['send']) {
            $adapter = $this->refunder($send['provider']);
            $outcome = $adapter->startRefund($send['account'], $send['reference'], $amount, $refundId->value);
            $status = $outcome->outcome === 'accepted' ? $adapter->refundStatus($send['account'], $refundId->value)->status : null;
            $this->work->run($operator, fn (WorkTransaction $tx) => $this->applyRefund($tx, $operator, $refundId, match (true) {
                $outcome->outcome === 'refused' => 'failed',
                $outcome->outcome === 'unknown' => 'unknown',
                default => $status ?? 'pending',
            }, $outcome->providerReference));
        }

        return $this->work->run($operator, fn (WorkTransaction $tx): array => $this->refundDoc($this->refundRow($tx, $refundId, false)));
    }

    /** An intent's split refunds, oldest first. @return list<array<string, mixed>> contracts payment/refund */
    public function refunds(WorkTransaction $tx, Id $paymentIntentId): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_split_refunds WHERE payment_intent_id = :i ORDER BY created_at, refund_id');
        $q->execute(['i' => $paymentIntentId->value]);

        return array_map(fn (array $r): array => $this->refundDoc($r), $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Reads a refund that has no outcome yet from the provider and applies it. @return array<string, mixed> contracts payment/refund */
    public function refreshRefund(SiloContext $actor, Id $refundId): array
    {
        [$r, $intent] = $this->work->run($actor, function (WorkTransaction $tx) use ($refundId): array {
            $r = $this->refundRow($tx, $refundId, false);

            return [$r, $this->row($tx, Id::of(IdType::PaymentIntent, $r['payment_intent_id']), false)];
        });
        if (\in_array($r['status'], ['submitted', 'unknown'], true)) {
            $status = $this->refunder($intent['provider'])->refundStatus($intent['provider_account_id'], $refundId->value)->status;
            $this->work->run($actor, fn (WorkTransaction $tx) => $this->applyRefund($tx, $actor, $refundId, $status, null));
        }

        return $this->work->run($actor, fn (WorkTransaction $tx): array => $this->refundDoc($this->refundRow($tx, $refundId, false)));
    }

    // ---------------------------------------------------------------- receivables

    public function openReceivable(WorkTransaction $tx, SiloContext $operator, Id $payeePersonaId, Money $amount, string $reason, ServiceRef $reference,
        \DateTimeImmutable $dueAt, IdempotencyKey $key): array
    {
        $this->operator($operator);
        self::expect($payeePersonaId, IdType::Persona);
        if (!\in_array($reason, ['direct_payment_commission', 'loss_recovery', 'other'], true) || $amount->minor <= 0) {
            throw ContractViolation::validation('A receivable is a positive amount for direct_payment_commission, loss_recovery or other.');
        }
        $q = $tx->connection()->prepare('SELECT receivable_id FROM ecommerce_receivables WHERE opened_by = :o AND idempotency_key_hash = :h');
        $q->execute(['o' => $operator->principal->id()->value, 'h' => $key->hash()]);
        $existing = $q->fetchColumn();
        if ($existing !== false) {
            $r = $this->receivable($tx, Id::of(IdType::Receivable, (string) $existing));
            if ([$r['payee_persona_id'], $r['amount'], $r['reason'], $r['reference']] !== [$payeePersonaId->value, $amount->toContract(), $reason, $reference->toContract()]) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for another receivable.');
            }

            return $r;
        }
        $this->authorization->authorize(new PolicyRequest($operator, 'CREATE', 'receivable', null,
            ['payee_persona_id' => $payeePersonaId->value, 'reason' => $reason, 'amount' => $amount->toContract()]), sensitive: true);
        $credit = $reason === 'loss_recovery' ? $this->lossAccount($tx, $operator, $amount->currency) : $this->revenueAccount($tx, $operator, $amount->currency);
        $id = $this->insertReceivable($tx, $operator, $payeePersonaId->value, $amount, $reason, $reference, $dueAt, $key->hash());
        $this->ledger->post($tx, $operator, JournalCommand::fromContract(['transaction_ref' => ['type' => 'receivable', 'id' => $id->value],
            'description' => "Receivable: {$reason}", 'reverses_journal_id' => null, 'fx' => null, 'lines' => [
                self::line($this->receivableAccount($tx, $operator, $payeePersonaId->value, $amount->currency), 'debit', $amount),
                self::line($credit, 'credit', $amount)]]));

        return $this->receivable($tx, $id);
    }

    public function receivables(WorkTransaction $tx, Id $payeePersonaId): array
    {
        self::expect($payeePersonaId, IdType::Persona);
        $q = $tx->connection()->prepare('SELECT receivable_id FROM ecommerce_receivables WHERE payee_persona_id = :p ORDER BY due_at, created_at, receivable_id');
        $q->execute(['p' => $payeePersonaId->value]);

        return array_map(fn (string $id): array => $this->receivable($tx, Id::of(IdType::Receivable, $id)), $q->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function receivable(WorkTransaction $tx, Id $receivableId): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor, collected_minor::text AS collected_minor FROM ecommerce_receivables WHERE receivable_id = :id');
        $q->execute(['id' => $receivableId->value]);
        $r = $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown receivable.');

        return ['receivable_id' => $r['receivable_id'], 'silo_id' => $r['silo_id'], 'payee_persona_id' => $r['payee_persona_id'],
            'amount' => ['amount' => $r['amount_minor'], 'currency' => $r['currency']], 'collected' => ['amount' => $r['collected_minor'], 'currency' => $r['currency']],
            'reason' => $r['reason'], 'reference' => ['ref_type' => $r['reference_type'], 'ref_id' => $r['reference_id']], 'due_at' => self::ts($r['due_at']),
            'status' => $r['status'], 'created_at' => self::ts($r['created_at'])];
    }

    /**
     * @internal for the Reconciler: shares the provider still has (held, releasing, settling), with what is needed to
     * ask the provider about them.
     *
     * @return list<array{share_id: string, payment_intent_id: string, status: string, provider: string, provider_account_id: string,
     *     provider_reference: string, provider_code: ?string, amount: array{amount: string, currency: string}}>
     */
    public function openShares(WorkTransaction $tx): array
    {
        $rows = $tx->connection()->query("SELECT s.share_id, s.payment_intent_id, s.status, i.provider, i.provider_account_id, i.provider_reference,
                a.provider_code, (s.amount_minor - s.reversed_minor)::text AS open_minor, s.currency
            FROM ecommerce_split_shares s JOIN ecommerce_payment_intents i ON i.payment_intent_id = s.payment_intent_id
            JOIN ecommerce_payee_accounts a ON a.payee_account_id = s.payee_account_id
            WHERE s.status IN ('held', 'releasing', 'settling') ORDER BY s.share_id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => ['share_id' => $r['share_id'], 'payment_intent_id' => $r['payment_intent_id'], 'status' => $r['status'],
            'provider' => $r['provider'], 'provider_account_id' => $r['provider_account_id'], 'provider_reference' => (string) $r['provider_reference'],
            'provider_code' => $r['provider_code'], 'amount' => Money::of((int) $r['open_minor'], $r['currency'])->toContract()], $rows);
    }

    /** @internal for the Reconciler: the provider's word on a share (held, settling, settled, reversed or unknown). */
    public function shareAtProvider(string $provider, string $providerAccountId, string $collectionReference, string $providerCode): string
    {
        $a = $this->adapter($provider);
        \assert($a instanceof SplitAdapter);

        return $a->shareStatus($providerAccountId, $collectionReference, $providerCode);
    }

    public function payoutsBlocked(WorkTransaction $tx, Id $payeePersonaId): bool
    {
        $q = $tx->connection()->prepare("SELECT due_at FROM ecommerce_receivables WHERE payee_persona_id = :p AND status = 'open'");
        $q->execute(['p' => $payeePersonaId->value]);
        $now = $this->clock->now()->value;
        foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $due) {
            if (SplitRule::overdue(new \DateTimeImmutable((string) $due), $this->graceDays, $now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes off what is left of a receivable to `loss` (Policy WRITE_OFF on receivable, audited with its reason). Refused while a
     * collection that nets it is still open: that money may yet arrive.
     *
     * @return array<string, mixed> contracts payment/receivable
     */
    public function writeOff(WorkTransaction $tx, SiloContext $actor, Id $receivableId, string $reason): array
    {
        if (trim($reason) === '' || mb_strlen($reason) > 500) {
            throw ContractViolation::validation('A write-off records a reason of 1–500 characters.');
        }
        $q = $tx->connection()->prepare('SELECT *, (amount_minor - collected_minor - written_off_minor)::text AS left_minor FROM ecommerce_receivables WHERE receivable_id = :id FOR UPDATE');
        $q->execute(['id' => $receivableId->value]);
        $r = $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown receivable.');
        $this->authorization->authorize(new PolicyRequest($actor, 'WRITE_OFF', 'receivable', $r['receivable_id'], ['payee_persona_id' => $r['payee_persona_id']]), sensitive: true);
        if ($r['status'] !== 'open') {
            throw new SiloKitException(ErrorCode::InvalidTransition, "The receivable is {$r['status']}.");
        }
        $pending = $tx->connection()->prepare("SELECT 1 FROM ecommerce_receivable_nettings n JOIN ecommerce_payment_intents i ON i.payment_intent_id = n.payment_intent_id
            WHERE n.receivable_id = :r AND n.applied_journal_id IS NULL AND i.status IN ('created', 'pending', 'unknown')");
        $pending->execute(['r' => $r['receivable_id']]);
        $payout = $tx->connection()->prepare("SELECT 1 FROM ecommerce_payout_nettings n JOIN ecommerce_supplier_payouts p ON p.payout_id = n.payout_id
            WHERE n.receivable_id = :r AND n.applied_journal_id IS NULL AND p.status IN ('requested', 'reserved', 'submitted', 'unknown')");
        $payout->execute(['r' => $r['receivable_id']]);
        if ($pending->fetchColumn() !== false || $payout->fetchColumn() !== false) {
            throw new SiloKitException(ErrorCode::InvalidTransition, 'A collection or payout that nets this receivable is still open.');
        }
        $left = Money::of((int) $r['left_minor'], $r['currency']);
        $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'receivable_write_off', 'id' => $r['receivable_id']],
            'description' => mb_substr("Write-off: {$reason}", 0, 500), 'reverses_journal_id' => null, 'fx' => null, 'lines' => [
                self::line($this->lossAccount($tx, $actor, $left->currency), 'debit', $left), self::line($r['account_id'], 'credit', $left)]]));
        $tx->connection()->prepare("UPDATE ecommerce_receivables SET written_off_minor = written_off_minor + :m, status = 'written_off' WHERE receivable_id = :id")
            ->execute(['m' => (string) $left->minor, 'id' => $r['receivable_id']]);
        $tx->audit()->record($actor, 'WRITE_OFF', 'receivable', $r['receivable_id'], AuditResult::Success, $reason, ['status' => 'open'],
            ['status' => 'written_off', 'amount' => $left->toContract()]);
        $doc = $this->receivable($tx, $receivableId);
        $this->event($tx, $actor, 'ReceivableCollected', 'receivable', $r['receivable_id'], 2,
            ['receivable_id' => $r['receivable_id'], 'amount' => $doc['amount'], 'collected' => $doc['collected'], 'status' => 'written_off']);

        return $doc;
    }

    // ---------------------------------------------------------------- internals

    /** The verified collection: shares start held or settling, the journal posts, netted receivables are collected. @param array<string, mixed> $row */
    private function collected(WorkTransaction $tx, SiloContext $actor, array $row, Money $amount): void
    {
        $currency = $amount->currency;
        $holdAndRelease = (string) ($this->adapter($row['provider'], false)->declaration()['split_collection']['hold_and_release'] ?? 'none');
        $debits = [];
        $credits = [];
        $sharesTotal = 0;
        foreach ($this->shareRows($tx, Id::of(IdType::PaymentIntent, $row['payment_intent_id']), true) as $s) {
            $share = Money::of((int) $s['amount_minor'], $currency);
            $account = $this->ledger->ensureAccount($tx, $actor, 'payee_share:' . strtolower($s['payee_account_id']) . ':' . strtolower($currency->code),
                'liability', 'payee_share', $currency)['account_id'];
            $tx->connection()->prepare('UPDATE ecommerce_split_shares SET account_id = :a WHERE share_id = :s')->execute(['a' => $account, 's' => $s['share_id']]);
            $this->moveShare($tx, $actor, $s + ['account_id' => $account], SplitRule::shareInitial((bool) $s['hold'], $holdAndRelease));
            $credits[] = self::line($account, 'credit', $share);
            $sharesTotal += $share->minor;
        }
        $q = $tx->connection()->prepare('SELECT n.receivable_id, n.amount_minor::text AS amount, r.account_id FROM ecommerce_receivable_nettings n
            JOIN ecommerce_receivables r ON r.receivable_id = n.receivable_id WHERE n.payment_intent_id = :i AND n.applied_journal_id IS NULL ORDER BY n.receivable_id FOR UPDATE OF r');
        $q->execute(['i' => $row['payment_intent_id']]);
        $nettings = $q->fetchAll(\PDO::FETCH_ASSOC);
        $netted = 0;
        foreach ($nettings as $n) {
            $credits[] = self::line($n['account_id'], 'credit', Money::of((int) $n['amount'], $currency));
            $netted += (int) $n['amount'];
        }
        $platform = $amount->minor - $sharesTotal;
        if ($platform > 0) {
            $debits[] = self::line($this->custodyAccount($tx, $actor, $currency), 'debit', Money::of($platform, $currency));
        }
        if ($sharesTotal > 0) {
            $debits[] = self::line($this->ledger->ensureAccount($tx, $actor, 'agent_clearing:' . strtolower($currency->code), 'asset', 'agent_clearing', $currency)['account_id'],
                'debit', Money::of($sharesTotal, $currency));
        }
        if ($platform - $netted > 0) {
            $credits[] = self::line($this->revenueAccount($tx, $actor, $currency), 'credit', Money::of($platform - $netted, $currency));
        }
        $journal = $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'split_collection', 'id' => $row['payment_intent_id']],
            'description' => 'Split collection', 'reverses_journal_id' => null, 'fx' => null, 'lines' => [...$debits, ...$credits]]));
        foreach ($nettings as $n) {
            $tx->connection()->prepare('UPDATE ecommerce_receivable_nettings SET applied_journal_id = :j WHERE receivable_id = :r AND payment_intent_id = :i')
                ->execute(['j' => $journal['journal_id'], 'r' => $n['receivable_id'], 'i' => $row['payment_intent_id']]);
            $this->collectReceivable($tx, $actor, $n['receivable_id'], (int) $n['amount']);
        }
    }

    /** @internal for SupplierPayouts: records a collection of a receivable netted elsewhere. */
    public function collectReceivable(WorkTransaction $tx, SiloContext $actor, string $receivableId, int $minor, string $how = 'netted from a split share'): void
    {
        $tx->connection()->prepare("UPDATE ecommerce_receivables SET collected_minor = collected_minor + :m,
                status = CASE WHEN collected_minor + :m2 + written_off_minor >= amount_minor THEN 'collected' ELSE 'open' END WHERE receivable_id = :r")
            ->execute(['m' => (string) $minor, 'm2' => (string) $minor, 'r' => $receivableId]);
        $doc = $this->receivable($tx, Id::of(IdType::Receivable, $receivableId));
        $tx->audit()->record($actor, 'COLLECT', 'receivable', $receivableId, AuditResult::Success, $how, null,
            ['collected' => $doc['collected'], 'status' => $doc['status']]);
        $this->event($tx, $actor, 'ReceivableCollected', 'receivable', $receivableId, 2,
            ['receivable_id' => $receivableId, 'amount' => $doc['amount'], 'collected' => $doc['collected'], 'status' => $doc['status']]);
    }

    /** Records a refund's outcome: on success the journal posts, held parts are reversed and settled parts become receivables. */
    private function applyRefund(WorkTransaction $tx, SiloContext $actor, Id $refundId, string $status, ?string $providerReference): void
    {
        $r = $this->refundRow($tx, $refundId, true);
        if (!\in_array($r['status'], ['submitted', 'unknown'], true)) {
            return; // the outcome is already recorded
        }
        // pending: the provider has it and no outcome yet; anything unreadable is unknown, never a failure.
        $target = match ($status) { 'succeeded', 'failed' => $status, 'pending' => $r['status'], default => 'unknown' };
        $tx->connection()->prepare('UPDATE ecommerce_split_refunds SET status = :s, provider_reference = COALESCE(provider_reference, :p) WHERE refund_id = :r')
            ->execute(['s' => $target, 'p' => $providerReference, 'r' => $r['refund_id']]);
        if ($target === $r['status']) {
            return;
        }
        $tx->audit()->record($actor, 'REFUND_STATUS', 'refund', $r['refund_id'], $target === 'failed' ? AuditResult::Failed : AuditResult::Success, null,
            ['status' => $r['status']], ['status' => $target]);
        $stored = json_decode((string) $r['allocation'], true, 16, JSON_THROW_ON_ERROR);
        $parts = [];
        foreach ($stored['allocation']['shares'] as $p) {
            $parts[$p['share_id']] = Money::fromContract($p['amount']);
        }
        if ($target === 'failed') {
            foreach ($stored['kinds'] as $sid => $kind) {
                $s = $this->shareRow($tx, Id::of(IdType::SplitShare, (string) $sid), true);
                if ($kind === 'reverse' && $s['status'] === 'reversing') {
                    $this->moveShare($tx, $actor, $s, 'held');
                }
            }

            return;
        }
        if ($target !== 'succeeded') {
            return;
        }
        $intent = $this->row($tx, Id::of(IdType::PaymentIntent, $r['payment_intent_id']), false);
        $currency = Currency::of($r['currency']);
        $custody = $this->custodyAccount($tx, $actor, $currency);
        $lines = [];
        $platform = Money::fromContract($stored['allocation']['platform']);
        if ($platform->minor > 0) {
            $lines[] = self::line($this->revenueAccount($tx, $actor, $currency), 'debit', $platform);
            $lines[] = self::line($custody, 'credit', $platform);
        }
        $clearing = $this->ledger->ensureAccount($tx, $actor, 'agent_clearing:' . strtolower($currency->code), 'asset', 'agent_clearing', $currency)['account_id'];
        $after = [];
        foreach ($stored['kinds'] as $sid => $kind) {
            $s = $this->shareRow($tx, Id::of(IdType::SplitShare, (string) $sid), true);
            $part = $parts[$sid];
            if ($kind === 'reverse') {
                $lines[] = self::line((string) $s['account_id'], 'debit', $part);
                $lines[] = self::line($clearing, 'credit', $part);
                $reversed = (int) $s['reversed_minor'] + $part->minor;
                $tx->connection()->prepare('UPDATE ecommerce_split_shares SET reversed_minor = :m WHERE share_id = :s')->execute(['m' => (string) $reversed, 's' => $sid]);
                $after[] = [$s, $reversed === (int) $s['amount_minor'] ? 'reversed' : 'held'];
            } else {
                $this->insertReceivable($tx, $actor, $s['payee_persona_id'], $part, 'refund_after_settlement',
                    ServiceRef::of((string) $intent['service_ref_type'], (string) $intent['service_ref_id']), $this->clock->now()->value,
                    'sha256:' . hash('sha256', "split-refund:{$r['refund_id']}:{$sid}"));
                $lines[] = self::line($this->receivableAccount($tx, $actor, $s['payee_persona_id'], $currency), 'debit', $part);
                $lines[] = self::line($custody, 'credit', $part);
            }
        }
        $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => 'split_refund', 'id' => $r['refund_id']],
            'description' => "Split refund: {$r['reason']}", 'reverses_journal_id' => null, 'fx' => null, 'lines' => $lines]));
        foreach ($after as [$s, $to]) {
            $this->moveShare($tx, $actor, $s, $to);
        }
    }

    private function insertReceivable(WorkTransaction $tx, SiloContext $actor, string $personaId, Money $amount, string $reason, ServiceRef $reference,
        \DateTimeImmutable $dueAt, string $keyHash): Id
    {
        $id = Id::generate(IdType::Receivable);
        $tx->connection()->prepare('INSERT INTO ecommerce_receivables (receivable_id, payee_persona_id, amount_minor, currency, reason, reference_type, reference_id,
                due_at, account_id, opened_by, idempotency_key_hash) VALUES (:id, :p, :m, :c, :r, :rt, :ri, :d, :a, :o, :h)')
            ->execute(['id' => $id->value, 'p' => $personaId, 'm' => (string) $amount->minor, 'c' => $amount->currency->code, 'r' => $reason,
                'rt' => $reference->refType, 'ri' => $reference->refId, 'd' => Timestamp::fromDateTime($dueAt)->toString(),
                'a' => $this->receivableAccount($tx, $actor, $personaId, $amount->currency), 'o' => $actor->principal->id()->value, 'h' => $keyHash]);
        $tx->audit()->record($actor, 'CREATE', 'receivable', $id->value, AuditResult::Success, $reason, null,
            ['payee_persona_id' => $personaId, 'amount' => $amount->toContract(), 'reference' => $reference->toContract()]);
        $this->event($tx, $actor, 'ReceivableOpened', 'receivable', $id->value, 1,
            ['receivable_id' => $id->value, 'payee_persona_id' => $personaId, 'amount' => $amount->toContract(), 'reason' => $reason]);

        return $id;
    }

    /** What this intent's earlier refunds took. @return array{0: int, 1: int, 2: array<string, int>} total, platform part, share id => part */
    private function refunded(WorkTransaction $tx, Id $paymentIntentId): array
    {
        $q = $tx->connection()->prepare("SELECT amount_minor::text AS amount, allocation FROM ecommerce_split_refunds WHERE payment_intent_id = :i AND status <> 'failed'");
        $q->execute(['i' => $paymentIntentId->value]);
        [$total, $platform, $parts] = [0, 0, []];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $a = json_decode((string) $r['allocation'], true, 16, JSON_THROW_ON_ERROR)['allocation'];
            $total += (int) $r['amount'];
            $platform += (int) $a['platform']['amount'];
            foreach ($a['shares'] as $p) {
                $parts[$p['share_id']] = ($parts[$p['share_id']] ?? 0) + (int) $p['amount']['amount'];
            }
        }

        return [$total, $platform, $parts];
    }

    /** Clears a share's part against agent_clearing: the provider paid it out. @param array<string, mixed> $s */
    private function clearShare(WorkTransaction $tx, SiloContext $actor, array $s, int $minor, string $type): void
    {
        if ($minor <= 0) {
            return;
        }
        $money = Money::of($minor, $s['currency']);
        $clearing = $this->ledger->ensureAccount($tx, $actor, 'agent_clearing:' . strtolower($s['currency']), 'asset', 'agent_clearing', $money->currency)['account_id'];
        $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => $type, 'id' => $s['share_id']],
            'description' => 'The provider paid the share to its payee', 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [self::line((string) $s['account_id'], 'debit', $money), self::line($clearing, 'credit', $money)]]));
    }

    /** @param array<string, mixed> $s @param array<string, string> $set @return array<string, mixed> the share row afterwards */
    private function moveShare(WorkTransaction $tx, SiloContext $actor, array $s, string $to, array $set = []): array
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_split_shares SET status = :to, released_at = COALESCE(:r::timestamptz, released_at),
            settled_at = COALESCE(:st::timestamptz, settled_at) WHERE share_id = :s AND status = :from');
        $q->execute(['to' => $to, 'r' => $set['released_at'] ?? null, 'st' => $set['settled_at'] ?? null, 's' => $s['share_id'], 'from' => $s['status']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The share changed concurrently; retry.');
        }
        $tx->audit()->record($actor, 'SHARE_STATUS', 'split_share', $s['share_id'], AuditResult::Success, null, ['status' => $s['status']], ['status' => $to]);
        $this->event($tx, $actor, 'SplitShareChanged', 'split_share', $s['share_id'], self::sequence($to),
            ['share_id' => $s['share_id'], 'payment_intent_id' => $s['payment_intent_id'], 'from' => $s['status'], 'to' => $to,
                'amount' => Money::of((int) $s['amount_minor'], $s['currency'])->toContract()]);

        return $this->shareRow($tx, Id::of(IdType::SplitShare, $s['share_id']), false);
    }

    /** A share's events are ordered by how far along its machine it is (a share can come back to held, so the sequence is informative only). */
    private static function sequence(string $to): int
    {
        return ['held' => 1, 'settling' => 1, 'cancelled' => 1, 'releasing' => 2, 'reversing' => 2, 'reversed' => 3, 'settled' => 3][$to] ?? 1;
    }

    /** @param array<string, mixed> $row @param array<string, string> $set */
    private function transition(WorkTransaction $tx, SiloContext $actor, array $row, string $to, array $set = []): void
    {
        $q = $tx->connection()->prepare('UPDATE ecommerce_payment_intents SET status = :s, provider_reference = COALESCE(:ref, provider_reference),
            settlement_status = COALESCE(:st, settlement_status) WHERE payment_intent_id = :id AND status = :from');
        $q->execute(['s' => $to, 'ref' => $set['provider_reference'] ?? null, 'st' => $set['settlement_status'] ?? null, 'id' => $row['payment_intent_id'], 'from' => $row['status']]);
        if ($q->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The payment intent changed concurrently; retry.');
        }
        $tx->audit()->record($actor, 'PAYMENT_STATUS', 'payment_intent', $row['payment_intent_id'], AuditResult::Success, null, ['status' => $row['status']], ['status' => $to] + $set);
    }

    /**
     * Open receivables of these payees that netting may still take, oldest due first, locked: less what open
     * collections and payouts not yet ended already net. @internal for SupplierPayouts too.
     *
     * @param list<string> $personas
     * @return list<array{receivable_id: string, payee_persona_id: string, outstanding: int}>
     */
    public function nettable(WorkTransaction $tx, array $personas, Currency $currency): array
    {
        if ($personas === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, \count($personas), '?'));
        $q = $tx->connection()->prepare("SELECT r.receivable_id, r.payee_persona_id, (r.amount_minor - r.collected_minor - r.written_off_minor
                - COALESCE((SELECT sum(n.amount_minor) FROM ecommerce_receivable_nettings n JOIN ecommerce_payment_intents i ON i.payment_intent_id = n.payment_intent_id
                    WHERE n.receivable_id = r.receivable_id AND n.applied_journal_id IS NULL AND i.status IN ('created', 'pending', 'unknown')), 0)
                - COALESCE((SELECT sum(n.amount_minor) FROM ecommerce_payout_nettings n JOIN ecommerce_supplier_payouts p ON p.payout_id = n.payout_id
                    WHERE n.receivable_id = r.receivable_id AND n.applied_journal_id IS NULL AND p.status IN ('requested', 'reserved', 'submitted', 'unknown')), 0))::text AS outstanding
            FROM ecommerce_receivables r WHERE r.status = 'open' AND r.currency = ? AND r.payee_persona_id IN ({$in})
            ORDER BY r.due_at, r.created_at, r.receivable_id FOR UPDATE");
        $q->execute([$currency->code, ...$personas]);
        $out = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ((int) $r['outstanding'] > 0) {
                $out[] = ['receivable_id' => $r['receivable_id'], 'payee_persona_id' => $r['payee_persona_id'], 'outstanding' => (int) $r['outstanding']];
            }
        }

        return $out;
    }

    /** @param list<string> $ids @return array<string, array{status: string, provider_account_id: string, provider: string, persona_id: string}> */
    private function accounts(WorkTransaction $tx, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $q = $tx->connection()->prepare('SELECT status, provider_account_id, provider, persona_id FROM ecommerce_payee_accounts WHERE payee_account_id = :id');
            $q->execute(['id' => $id]);
            $r = $q->fetch(\PDO::FETCH_ASSOC);
            if ($r !== false) {
                $out[$id] = $r;
            }
        }

        return $out;
    }

    /** @param list<array{payee_account_id: string, amount: int, hold: bool}> $shares @return list<array<string, mixed>> */
    private static function planShares(array $shares, Currency $currency): array
    {
        return array_map(static fn (array $s): array => ['payee_account_id' => $s['payee_account_id'], 'amount' => Money::of($s['amount'], $currency)->toContract(),
            'hold' => $s['hold']], $shares);
    }

    /** @internal the platform's balance at the provider */
    public function custodyAccount(WorkTransaction $tx, SiloContext $actor, Currency $currency): string
    {
        return $this->ledger->ensureAccount($tx, $actor, 'custody:' . strtolower($currency->code), 'asset', 'custody', $currency)['account_id'];
    }

    private function revenueAccount(WorkTransaction $tx, SiloContext $actor, Currency $currency): string
    {
        return $this->ledger->ensureAccount($tx, $actor, 'split_revenue:' . strtolower($currency->code), 'revenue', 'other', $currency)['account_id'];
    }

    private function lossAccount(WorkTransaction $tx, SiloContext $actor, Currency $currency): string
    {
        return $this->ledger->ensureAccount($tx, $actor, 'loss:receivables:' . strtolower($currency->code), 'expense', 'loss', $currency)['account_id'];
    }

    private function receivableAccount(WorkTransaction $tx, SiloContext $actor, string $personaId, Currency $currency): string
    {
        $code = 'payee_receivable:' . strtolower($personaId) . ':' . strtolower($currency->code);
        $existing = $this->ledger->accountByCode($tx, $code);

        return $existing === null ? $this->ledger->openAccount($tx, $actor, $code, 'asset', 'payee_receivable', $currency, Id::of(IdType::Persona, $personaId))['account_id']
            : $existing['account_id'];
    }

    /** @return array{account_id: string, direction: string, amount: array{amount: string, currency: string}} */
    private static function line(string $accountId, string $direction, Money $amount): array
    {
        return ['account_id' => $accountId, 'direction' => $direction, 'amount' => $amount->toContract()];
    }

    /** @return array<string, mixed> */
    private function row(WorkTransaction $tx, Id $paymentIntentId, bool $lock): array
    {
        self::expect($paymentIntentId, IdType::PaymentIntent);
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_payment_intents WHERE payment_intent_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $paymentIntentId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown payment intent.');
    }

    /** @return list<array<string, mixed>> */
    private function shareRows(WorkTransaction $tx, Id $paymentIntentId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor, reversed_minor::text AS reversed_minor FROM ecommerce_split_shares
            WHERE payment_intent_id = :i ORDER BY share_id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['i' => $paymentIntentId->value]);

        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    private function shareRow(WorkTransaction $tx, Id $shareId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor, reversed_minor::text AS reversed_minor FROM ecommerce_split_shares
            WHERE share_id = :s' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['s' => $shareId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown split share.');
    }

    /** @param array<string, mixed> $s @return array<string, mixed> contracts payment/split-share */
    private static function shareDoc(array $s): array
    {
        return ['share_id' => $s['share_id'], 'silo_id' => $s['silo_id'], 'payment_intent_id' => $s['payment_intent_id'], 'payee_account_id' => $s['payee_account_id'],
            'payee_persona_id' => $s['payee_persona_id'], 'amount' => ['amount' => $s['amount_minor'], 'currency' => $s['currency']], 'hold' => (bool) $s['hold'],
            'status' => $s['status'], 'reversed_amount' => ['amount' => $s['reversed_minor'], 'currency' => $s['currency']],
            'released_at' => $s['released_at'] === null ? null : self::ts($s['released_at']), 'settled_at' => $s['settled_at'] === null ? null : self::ts($s['settled_at']),
            'created_at' => self::ts($s['created_at'])];
    }

    /** @return array<string, mixed> */
    private function refundRow(WorkTransaction $tx, Id $refundId, bool $lock): array
    {
        $q = $tx->connection()->prepare('SELECT *, amount_minor::text AS amount_minor FROM ecommerce_split_refunds WHERE refund_id = :r' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['r' => $refundId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown refund.');
    }

    /** @param array<string, mixed> $r @return array<string, mixed> contracts payment/refund */
    private function refundDoc(array $r): array
    {
        return ['refund_id' => $r['refund_id'], 'silo_id' => $r['silo_id'], 'payment_intent_id' => $r['payment_intent_id'], 'escrow_leg_id' => null,
            'source' => 'split_collection', 'amount' => ['amount' => $r['amount_minor'], 'currency' => $r['currency']], 'status' => $r['status'],
            'provider_reference' => $r['provider_reference']];
    }

    /** @param array<string, mixed> $data */
    private function event(WorkTransaction $tx, SiloContext $actor, string $type, string $aggregate, string $aggregateId, int $sequence, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, 1, Scope::silo($actor->siloId), $aggregate, $aggregateId, $sequence,
            $this->clock->now(), 'module-ecommerce', $actor->correlationId, null, $actor->requestId, $data));
    }

    /** @return ProviderAdapter&SplitAdapter */
    /** The provider's adapter; one that splits when `$split` (D59: a platform-only collection needs none). */
    private function adapter(string $provider, bool $split = true): ProviderAdapter
    {
        $a = $this->adapters[$provider] ?? throw ContractViolation::validation("No adapter for provider '{$provider}'.");

        return !$split || $a instanceof SplitAdapter ? $a : throw new SiloKitException(ErrorCode::SplitNotSupported, "{$provider} cannot split collections.");
    }

    /** The provider's adapter, which must refund. */
    private function refunder(string $provider): SplitAdapter|MoneyOutAdapter
    {
        $a = $this->adapter($provider, false);

        return $a instanceof SplitAdapter || $a instanceof MoneyOutAdapter ? $a : throw ContractViolation::validation("{$provider} cannot refund through SiloKit.");
    }

    /** Rule split.plan: only the application's operator service principal drives split collections. */
    private function operator(SiloContext $operator): void
    {
        if (!$operator->principal->isService()) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Split collections are driven by the application\'s operator service principal.');
        }
    }

    /** @param array<string, mixed> $d contracts payment/create-payee-account-request `destination` */
    private static function checkDestination(array $d): void
    {
        $allowed = ['kind', 'country', 'holder_name', 'bank_code', 'account_number', 'merchant_code', 'business_name'];
        $kind = $d['kind'] ?? null;
        $ok = array_diff(array_keys($d), $allowed) === [] && array_filter($d, static fn ($v): bool => !\is_string($v) || $v === '' || mb_strlen($v) > 200) === []
            && preg_match('/^[A-Z]{2}$/D', (string) ($d['country'] ?? '')) === 1 && isset($d['holder_name'])
            && match ($kind) {
                'bank_account' => isset($d['bank_code']) && preg_match('/^[0-9]{4,34}$/D', (string) ($d['account_number'] ?? '')) === 1 && !isset($d['merchant_code']),
                'merchant_code' => isset($d['merchant_code']) && !isset($d['bank_code']) && !isset($d['account_number']),
                default => false,
            };
        if (!$ok) {
            throw ContractViolation::validation('A destination is a bank_account {country, holder_name, bank_code, account_number} or a merchant_code {country, holder_name, merchant_code}.');
        }
    }

    private static function expect(Id $id, IdType $type): void
    {
        if ($id->type !== $type) {
            throw ContractViolation::validation("Expected a {$type->value} id.");
        }
    }

    private static function ts(string $value): string
    {
        return Timestamp::fromDateTime(new \DateTimeImmutable($value))->toString();
    }
}
