<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Erasure;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identity\ErasureRules;

/**
 * The money guards on a PERSON erasure (D68, rule identity.erasure, ErasureRules::FUNDS), asked by Core for each
 * Silo where the PERSON holds a PERSONA. Read in that Silo as the operator, outside any Policy check of its own:
 * Core has authorized ERASE.
 */
final class PersonFinances
{
    private const ESCROW_FINAL = ['RELEASED', 'REFUNDED', 'SETTLED_SPLIT', 'CANCELLED', 'EXPIRED', 'REVERSED'];
    private const PAYOUT_FINAL = ['succeeded', 'failed', 'cancelled'];
    private const SHARE_FINAL = ['settled', 'reversed', 'cancelled'];

    public function __construct(private readonly SiloWork $work)
    {
    }

    /**
     * ErasureRules::FUNDS for one PERSONA: wallet_minor (sum of the absolute ledger positions of its wallets'
     * available and reserved accounts) and counts of the rest.
     *
     * @return array<string, int>
     */
    public function position(WorkTransaction $tx, string $personaId): array
    {
        $one = static function (string $sql) use ($tx, $personaId): int {
            $q = $tx->connection()->prepare($sql);
            $q->execute(['p' => $personaId]);

            return (int) $q->fetchColumn();
        };
        $in = static fn (array $states): string => "('" . implode("', '", $states) . "')";

        return [
            'wallet_minor' => $one("SELECT COALESCE(sum(abs(n)), 0) FROM (SELECT sum(CASE l.direction WHEN 'debit' THEN l.amount_minor ELSE -l.amount_minor END) AS n
                FROM ecommerce_wallets w JOIN ecommerce_journal_lines l ON l.account_id IN (w.available_account_id, w.reserved_account_id)
                WHERE w.owner_persona_id = :p GROUP BY l.account_id) b"),
            'open_escrows' => $one('SELECT count(*) FROM ecommerce_escrows WHERE :p IN (payer_persona_id, payee_persona_id) AND state NOT IN ' . $in(self::ESCROW_FINAL)),
            'unsettled_shares' => $one('SELECT count(*) FROM ecommerce_split_shares WHERE payee_persona_id = :p AND status NOT IN ' . $in(self::SHARE_FINAL)),
            'payouts_in_flight' => $one('SELECT (SELECT count(*) FROM ecommerce_payouts o JOIN ecommerce_wallets w ON w.wallet_id = o.wallet_id
                    WHERE w.owner_persona_id = :p AND o.status NOT IN ' . $in(self::PAYOUT_FINAL) . ')
                + (SELECT count(*) FROM ecommerce_supplier_payouts WHERE payee_persona_id = :p AND status NOT IN ' . $in(self::PAYOUT_FINAL) . ')'),
            'open_receivables' => $one("SELECT count(*) FROM ecommerce_receivables WHERE payee_persona_id = :p AND status = 'open'"),
        ];
    }

    /** @param list<Id> $personaIds */
    public function hasUnsettledFundsFor(SiloContext $silo, array $personaIds): bool
    {
        return $this->work->run($silo, function (WorkTransaction $tx) use ($personaIds): bool {
            foreach ($personaIds as $p) {
                if (ErasureRules::personaHasUnsettledFunds($this->position($tx, $p->value))) {
                    return true;
                }
            }

            return false;
        });
    }

    /** @param list<Id> $personaIds a dispute on an escrow a PERSONA is party to, or raised by one, not resolved or withdrawn */
    public function hasOpenDisputesFor(SiloContext $silo, array $personaIds): bool
    {
        if ($personaIds === []) {
            return false;
        }

        return $this->work->run($silo, static function (WorkTransaction $tx) use ($personaIds): bool {
            $q = $tx->connection()->prepare("SELECT EXISTS (SELECT 1 FROM ecommerce_disputes d JOIN ecommerce_escrows e ON e.escrow_id = d.escrow_id
                WHERE d.status NOT IN ('resolved', 'withdrawn') AND (e.payer_persona_id = ANY(CAST(:p AS text[]))
                    OR e.payee_persona_id = ANY(CAST(:p2 AS text[])) OR d.raised_by_persona_id = ANY(CAST(:p3 AS text[]))))");
            $list = '{' . implode(',', array_map(static fn (Id $p): string => $p->value, $personaIds)) . '}';
            $q->execute(['p' => $list, 'p2' => $list, 'p3' => $list]);

            return (bool) $q->fetchColumn();
        });
    }
}
