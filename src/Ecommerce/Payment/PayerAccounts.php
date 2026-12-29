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
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Payment\PayerAccounts as PayerAccountsPort;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Security\FreezeCheck;
use SiloKit\Contracts\Security\FreezeGuard;
use SiloKit\Contracts\Security\FreezeScope;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;

/**
 * Linked payer accounts (D75, amendment v12.1.40). A PERSONA's link to an account they hold at a provider: the money
 * and the balance stay there. SiloKit keeps the link, a masked display and the provider's reference for the account,
 * which only the platform's provider credentials can use (as a payee account's code); the reference is never
 * returned and is cleared on unlinking. Nothing here stores or books a balance, tops up or cashes out (P3, P6).
 *
 * Only the PERSON acts on their own PERSONA's accounts, never an agent or a service (P2, D73 AG5); Policy decides
 * CREATE, READ and UPDATE on `payer_account`, all sensitive. A service may only count them, by provider and status
 * (COUNT, §5). Provider calls happen outside any transaction.
 */
final class PayerAccounts implements PayerAccountsPort
{
    /** @param array<string, ProviderAdapter> $adapters by provider name; those that link payer accounts implement PayerAccountAdapter */
    public function __construct(
        private readonly array $adapters,
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly FreezeCheck $freezes,
        private readonly Clock $clock,
    ) {
    }

    public function startLink(SiloContext $person, Id $personaId, string $provider, Id $providerAccountId, string $returnUrl, IdempotencyKey $key): array
    {
        self::expect($personaId, IdType::Persona);
        self::expect($providerAccountId, IdType::ProviderAccount);
        $this->person($person, $personaId);
        if (preg_match('#^https?://#', $returnUrl) !== 1 || \strlen($returnUrl) > 2000) {
            throw ContractViolation::validation('The return URL is an http(s) URL of at most 2000 characters.');
        }
        $adapter = $this->adapter($provider);
        $existing = $this->work->run($person, function (WorkTransaction $tx) use ($person, $personaId, $provider, $providerAccountId, $key): ?array {
            $this->authorization->authorize(new PolicyRequest($person, 'CREATE', 'payer_account', null, ['persona_id' => $personaId->value, 'provider' => $provider]), sensitive: true);
            FreezeGuard::assertNotFrozen($this->freezes, $person, FreezeScope::Account, $personaId->value);
            $q = $tx->connection()->prepare('SELECT payer_account_id, persona_id, provider, provider_account_id FROM ecommerce_payer_accounts
                WHERE person_principal = :p AND idempotency_key_hash = :h');
            $q->execute(['p' => $person->principal->id()->value, 'h' => $key->hash()]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            if ([$row['persona_id'], $row['provider'], $row['provider_account_id']] !== [$personaId->value, $provider, $providerAccountId->value]) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for another payer account.');
            }

            return ['payer_account_id' => $row['payer_account_id'], 'redirect_url' => null];
        });
        if ($existing !== null) {
            return $existing;
        }

        $id = Id::generate(IdType::PayerAccount);
        $session = $adapter->startLink($providerAccountId->value, $id->value, $returnUrl);

        return $this->work->run($person, function (WorkTransaction $tx) use ($person, $personaId, $provider, $providerAccountId, $key, $id, $session): array {
            $tx->connection()->prepare('INSERT INTO ecommerce_payer_accounts (payer_account_id, persona_id, provider, provider_account_id, link_reference,
                    display, status, person_principal, idempotency_key_hash) VALUES (:id, :p, :pr, :a, :l, :d, \'linking\', :o, :h)')
                ->execute(['id' => $id->value, 'p' => $personaId->value, 'pr' => $provider, 'a' => $providerAccountId->value, 'l' => $session->providerReference,
                    'd' => mb_substr($provider, 0, 60) . ' (linking)', 'o' => $person->principal->id()->value, 'h' => $key->hash()]);
            $tx->audit()->record($person, 'CREATE', 'payer_account', $id->value, AuditResult::Success, null, null,
                ['persona_id' => $personaId->value, 'provider' => $provider, 'status' => 'linking']);

            return ['payer_account_id' => $id->value, 'redirect_url' => $session->redirectUrl];
        });
    }

    public function completeLink(SiloContext $person, Id $payerAccountId): array
    {
        $row = $this->work->run($person, fn (WorkTransaction $tx): array => $this->owned($tx, $person, $payerAccountId, 'UPDATE'));
        if ($row['status'] !== 'linking') {
            return $this->work->run($person, fn (WorkTransaction $tx): array => $this->payerAccount($tx, $payerAccountId));
        }
        $result = $this->adapter($row['provider'])->linkStatus($row['provider_account_id'], (string) $row['link_reference']);

        return $this->work->run($person, function (WorkTransaction $tx) use ($person, $payerAccountId, $result): array {
            $row = $this->row($tx, $payerAccountId, true);
            if ($row['status'] !== 'linking' || !\in_array($result->status, ['linked', 'refused'], true)) {
                return $this->payerAccount($tx, $payerAccountId);
            }
            $now = $this->clock->now()->toString();
            if ($result->status === 'linked') {
                // P1: one linked account per PERSONA and provider; a new link ends the old one.
                $old = $tx->connection()->prepare("UPDATE ecommerce_payer_accounts SET status = 'unlinked', provider_ref = NULL, unlinked_at = :t
                    WHERE persona_id = :p AND provider = :pr AND status = 'linked' RETURNING payer_account_id");
                $old->execute(['t' => $now, 'p' => $row['persona_id'], 'pr' => $row['provider']]);
                foreach ($old->fetchAll(\PDO::FETCH_COLUMN) as $ended) {
                    $tx->audit()->record($person, 'UPDATE', 'payer_account', (string) $ended, AuditResult::Success, 'replaced by a new link', ['status' => 'linked'], ['status' => 'unlinked']);
                }
                $tx->connection()->prepare("UPDATE ecommerce_payer_accounts SET status = 'linked', provider_ref = :r, display = :d, linked_at = :t WHERE payer_account_id = :id")
                    ->execute(['r' => $result->providerRef, 'd' => $result->display, 't' => $now, 'id' => $payerAccountId->value]);
            } else {
                $tx->connection()->prepare("UPDATE ecommerce_payer_accounts SET status = 'refused' WHERE payer_account_id = :id")->execute(['id' => $payerAccountId->value]);
            }
            $tx->audit()->record($person, 'UPDATE', 'payer_account', $payerAccountId->value, $result->status === 'linked' ? AuditResult::Success : AuditResult::Failed,
                $result->status === 'refused' ? 'refused at the provider' : null, ['status' => 'linking'], ['status' => $result->status]);

            return $this->payerAccount($tx, $payerAccountId);
        });
    }

    public function payerAccount(WorkTransaction $tx, Id $payerAccountId): array
    {
        return self::doc($this->row($tx, $payerAccountId, false));
    }

    public function linked(WorkTransaction $tx, Id $personaId): array
    {
        self::expect($personaId, IdType::Persona);
        $q = $tx->connection()->prepare("SELECT * FROM ecommerce_payer_accounts WHERE persona_id = :p AND status = 'linked' ORDER BY linked_at DESC, payer_account_id DESC");
        $q->execute(['p' => $personaId->value]);

        return array_map(self::doc(...), $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function balance(SiloContext $person, Id $payerAccountId): Money
    {
        $row = $this->work->run($person, fn (WorkTransaction $tx): array => $this->owned($tx, $person, $payerAccountId, 'READ'));
        if ($row['status'] !== 'linked') {
            throw ContractViolation::validation('Only a linked payer account has a balance to read.');
        }
        if (($this->options($row['provider'])['balance_read'] ?? false) !== true) {
            throw ContractViolation::validation("{$row['provider']} does not report a payer account's balance.");
        }
        $balance = $this->adapter($row['provider'])->balance($row['provider_account_id'], (string) $row['provider_ref']);
        $this->work->run($person, fn (WorkTransaction $tx) => $tx->audit()->record($person, 'READ', 'payer_account', $payerAccountId->value,
            $balance === null ? AuditResult::Failed : AuditResult::Success, $balance === null ? 'the provider did not answer' : 'balance read', null, null));

        return $balance ?? throw new SiloKitException(ErrorCode::ProviderOutcomeUnknown, 'The provider did not answer; try again.');
    }

    public function unlink(SiloContext $person, Id $payerAccountId): array
    {
        [$doc, $ref] = $this->work->run($person, function (WorkTransaction $tx) use ($person, $payerAccountId): array {
            $row = $this->owned($tx, $person, $payerAccountId, 'UPDATE', true);
            if ($row['status'] !== 'linked') {
                return [self::doc($row), null];
            }
            $tx->connection()->prepare("UPDATE ecommerce_payer_accounts SET status = 'unlinked', provider_ref = NULL, unlinked_at = :t WHERE payer_account_id = :id")
                ->execute(['t' => $this->clock->now()->toString(), 'id' => $payerAccountId->value]);
            $tx->audit()->record($person, 'UPDATE', 'payer_account', $payerAccountId->value, AuditResult::Success, 'unlinked by the person', ['status' => 'linked'], ['status' => 'unlinked']);

            return [$this->payerAccount($tx, $payerAccountId), [$row['provider'], $row['provider_account_id'], (string) $row['provider_ref']]];
        });
        if ($ref !== null) {
            try {
                $this->adapter($ref[0])->unlink($ref[1], $ref[2]);
            } catch (\Throwable) {
                // P7: best effort; the link has ended in SiloKit, and its reference is gone.
            }
        }

        return $doc;
    }

    public function counts(SiloContext $operator): array
    {
        if (!$operator->principal->isService() || $operator->delegation !== null) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Only a service counts payer accounts.');
        }

        return $this->work->run($operator, function (WorkTransaction $tx) use ($operator): array {
            $this->authorization->authorize(new PolicyRequest($operator, 'COUNT', 'payer_account', null, []));
            $rows = $tx->connection()->query('SELECT provider, status, count(*) AS n FROM ecommerce_payer_accounts GROUP BY provider, status ORDER BY provider, status')
                ->fetchAll(\PDO::FETCH_ASSOC);

            return array_map(static fn (array $r): array => ['provider' => (string) $r['provider'], 'status' => (string) $r['status'], 'count' => (int) $r['n']], $rows);
        });
    }

    public function options(string $provider): ?array
    {
        $a = $this->adapters[$provider] ?? null;
        $d = $a instanceof PayerAccountAdapter ? ($a->declaration()['payer_accounts'] ?? null) : null;
        if (!\is_array($d) || ($d['supported'] ?? false) !== true) {
            return null;
        }

        return ['balance_read' => (bool) $d['balance_read'], 'collect' => (string) $d['collect'], 'top_up' => $d['top_up'] ?? null, 'cash_out' => $d['cash_out'] ?? null];
    }

    /**
     * For SplitCollections (P4): the linked account's provider and reference, checked to belong to $provider and
     * $providerAccountId. The reference never leaves the module.
     *
     * @return array{persona_id: string, provider_ref: string}
     */
    public function forCollection(WorkTransaction $tx, Id $payerAccountId, string $provider, Id $providerAccountId): array
    {
        self::expect($payerAccountId, IdType::PayerAccount);
        $row = $this->row($tx, $payerAccountId, true);
        if ($row['status'] !== 'linked') {
            throw ContractViolation::validation('The payer account is not linked.');
        }
        if ($row['provider'] !== $provider || $row['provider_account_id'] !== $providerAccountId->value) {
            throw ContractViolation::validation('The payer account is linked at another provider or provider account.');
        }
        if (($this->options($provider)['collect'] ?? null) === null) {
            throw ContractViolation::validation("{$provider} does not collect from payer accounts.");
        }

        return ['persona_id' => $row['persona_id'], 'provider_ref' => (string) $row['provider_ref']];
    }

    /** The provider's reference for a linked account, for starting a collection from it; null once unlinked. */
    public function referenceFor(WorkTransaction $tx, Id $payerAccountId): ?string
    {
        $row = $this->row($tx, $payerAccountId, false);

        return $row['status'] === 'linked' ? (string) $row['provider_ref'] : null;
    }

    /** @return array<string, mixed> the row, once Policy allowed $action by its own PERSON */
    private function owned(WorkTransaction $tx, SiloContext $person, Id $payerAccountId, string $action, bool $lock = false): array
    {
        self::expect($payerAccountId, IdType::PayerAccount);
        $row = $this->row($tx, $payerAccountId, $lock);
        $this->person($person, Id::of(IdType::Persona, $row['persona_id']));
        $this->authorization->authorize(new PolicyRequest($person, $action, 'payer_account', $payerAccountId->value,
            ['persona_id' => $row['persona_id'], 'provider' => $row['provider']]), sensitive: true);

        return $row;
    }

    /** P2: only the PERSONA's own PERSON, never a service principal or an agent (D73 AG5). */
    private function person(SiloContext $person, Id $personaId): void
    {
        if ($person->principal->isService() || $person->delegation !== null) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Only the person acts on their own payer accounts.');
        }
        if ($person->principal->personaId?->value !== $personaId->value) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'A payer account is acted on by its own PERSONA only.');
        }
    }

    /** @return array<string, mixed> */
    private function row(WorkTransaction $tx, Id $payerAccountId, bool $lock): array
    {
        self::expect($payerAccountId, IdType::PayerAccount);
        $q = $tx->connection()->prepare('SELECT * FROM ecommerce_payer_accounts WHERE payer_account_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute(['id' => $payerAccountId->value]);

        return $q->fetch(\PDO::FETCH_ASSOC) ?: throw new SiloKitException(ErrorCode::ResourceNotFound, 'Unknown payer account.');
    }

    /** @param array<string, mixed> $r @return array<string, mixed> contracts payment/payer-account */
    private static function doc(array $r): array
    {
        return ['payer_account_id' => $r['payer_account_id'], 'silo_id' => $r['silo_id'], 'persona_id' => $r['persona_id'], 'provider' => $r['provider'],
            'provider_account_id' => $r['provider_account_id'], 'display' => $r['display'], 'status' => $r['status'], 'created_at' => self::ts($r['created_at']),
            'linked_at' => $r['linked_at'] === null ? null : self::ts($r['linked_at']), 'unlinked_at' => $r['unlinked_at'] === null ? null : self::ts($r['unlinked_at'])];
    }

    private function adapter(string $provider): PayerAccountAdapter&ProviderAdapter
    {
        $a = $this->adapters[$provider] ?? throw ContractViolation::validation("No adapter for provider '{$provider}'.");
        if (!$a instanceof PayerAccountAdapter || $this->options($provider) === null) {
            throw ContractViolation::validation("{$provider} links no payer accounts.");
        }
        if ($a->declaration()['mode'] !== 'test') {
            throw new SiloKitException(ErrorCode::RealMoneyBlocked, 'Live payments are technically blocked (spec 19).');
        }

        return $a;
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
