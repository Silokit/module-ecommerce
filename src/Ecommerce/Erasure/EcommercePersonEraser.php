<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Erasure;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identity\ErasureReport;
use SiloKit\Contracts\Identity\ErasureSubject;
use SiloKit\Contracts\Identity\PersonEraser;

/**
 * D68, Silo scope. The ledger, escrows, intents, shares, payouts and receivables keep their ids and amounts and are
 * never deleted (the erasure's retention plan covers them; they are reported as retained). A payee account's masked
 * display becomes `erased` and an open one is closed; its provider codes are kept so that past payouts can be
 * reconciled. No account number is ever stored (rule payee-account.verified). A payer account (D75 P7) is unlinked,
 * its provider reference cleared and its display `erased`; intents keep its id. Wallets are already empty: the order
 * refused otherwise (guard no_unsettled_funds). Safe to repeat.
 */
final class EcommercePersonEraser implements PersonEraser
{
    public function name(): string
    {
        return 'module:ecommerce';
    }

    public function scope(): string
    {
        return self::SILO;
    }

    public function erase(WorkTransaction $tx, ErasureSubject $subject): ErasureReport
    {
        $report = new ErasureReport($this->name());
        if ($subject->personaIds === []) {
            return $report;
        }
        $p = '{' . implode(',', $subject->personaValues()) . '}';
        $u = $tx->connection()->prepare("UPDATE ecommerce_payee_accounts SET display = 'erased',
                status = CASE WHEN status IN ('pending', 'verified') THEN 'closed' ELSE status END
            WHERE persona_id = ANY(CAST(:p AS text[])) AND (display <> 'erased' OR status IN ('pending', 'verified'))");
        $u->execute(['p' => $p]);
        $report->deIdentified('payee_account', $u->rowCount());
        $u = $tx->connection()->prepare("UPDATE ecommerce_payer_accounts SET display = 'erased', provider_ref = NULL, link_reference = NULL,
                status = CASE WHEN status = 'linked' THEN 'unlinked' WHEN status = 'linking' THEN 'refused' ELSE status END,
                unlinked_at = CASE WHEN status = 'linked' THEN now() ELSE unlinked_at END
            WHERE persona_id = ANY(CAST(:p AS text[])) AND (display <> 'erased' OR status IN ('linking', 'linked'))");
        $u->execute(['p' => $p]);
        $report->deIdentified('payer_account', $u->rowCount());
        $q = $tx->connection()->prepare("SELECT
                (SELECT count(*) FROM ecommerce_escrows WHERE payer_persona_id = ANY(CAST(:p1 AS text[])) OR payee_persona_id = ANY(CAST(:p2 AS text[])))
              + (SELECT count(*) FROM ecommerce_orders WHERE buyer_persona_id = ANY(CAST(:p3 AS text[])) OR seller_persona_id = ANY(CAST(:p4 AS text[])))
              + (SELECT count(*) FROM ecommerce_split_shares WHERE payee_persona_id = ANY(CAST(:p5 AS text[])))
              + (SELECT count(*) FROM ecommerce_receivables WHERE payee_persona_id = ANY(CAST(:p6 AS text[])))
              + (SELECT count(*) FROM ecommerce_supplier_payouts WHERE payee_persona_id = ANY(CAST(:p7 AS text[])))");
        $q->execute(['p1' => $p, 'p2' => $p, 'p3' => $p, 'p4' => $p, 'p5' => $p, 'p6' => $p, 'p7' => $p]);

        return $report->retained('financial_record', (int) $q->fetchColumn());
    }
}
