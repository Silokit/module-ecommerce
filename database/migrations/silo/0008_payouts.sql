-- Payouts: withdrawals from a wallet (spec 6.4, 6.7, 6.9; contracts payment/payout, payout machine,
-- evidence-withdrawal). Test mode only (spec 19).
--   * Status follows the contract machine; amount, wallet, destination and evidence are fixed.
--   * At COMMIT a payout and its wallet reservation agree: reserved, submitted or unknown <-> the
--     reservation is active; succeeded <-> consumed; failed, or cancelled after reserving <-> released.
--   * Each payout's withdrawal evidence is recorded with it, once; an evidence id is never shared with
--     escrow evidence. One payout per wallet and idempotency key.
-- Migrations only add.

CREATE TABLE ecommerce_payouts (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    payout_id            text        PRIMARY KEY CHECK (payout_id ~ '^pot_[0-9A-HJKMNP-TV-Z]{26}$'),
    wallet_id            text        NOT NULL,
    amount_minor         numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency             text        NOT NULL,
    destination_ref      text        NOT NULL CHECK (btrim(destination_ref) <> ''),
    status               text        NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'reserved', 'submitted', 'unknown', 'succeeded', 'failed', 'cancelled')),
    mode                 text        NOT NULL DEFAULT 'test' CHECK (mode = 'test'),
    operation_id         text        NULL UNIQUE,
    provider_reference   text        NULL,
    evidence_id          text        NOT NULL UNIQUE CHECK (evidence_id ~ '^evd_[0-9A-HJKMNP-TV-Z]{26}$'),
    evidence             jsonb       NOT NULL CHECK (evidence ->> 'evidence_id' = evidence_id AND evidence ->> 'operation' = 'withdraw'),
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (wallet_id, idempotency_key_hash),
    FOREIGN KEY (silo_id, wallet_id) REFERENCES ecommerce_wallets (silo_id, wallet_id),
    FOREIGN KEY (operation_id) REFERENCES ecommerce_reservations (operation_id)
);
SELECT silokit_protect_table('ecommerce_payouts');

CREATE FUNCTION ecommerce_payout_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payouts are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'requested' OR NEW.operation_id IS NOT NULL THEN
            RAISE EXCEPTION 'a payout starts requested, without a reservation' USING ERRCODE = 'check_violation';
        END IF;
        IF EXISTS (SELECT 1 FROM ecommerce_evidence WHERE evidence_id = NEW.evidence_id) THEN
            RAISE EXCEPTION 'this evidence was already used' USING ERRCODE = 'unique_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.payout_id, NEW.wallet_id, NEW.amount_minor, NEW.currency, NEW.destination_ref, NEW.mode, NEW.evidence_id, NEW.evidence,
        NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payout_id, OLD.wallet_id, OLD.amount_minor, OLD.currency, OLD.destination_ref, OLD.mode, OLD.evidence_id,
        OLD.evidence, OLD.idempotency_key_hash, OLD.created_at)
        OR (OLD.operation_id IS NOT NULL AND NEW.operation_id IS DISTINCT FROM OLD.operation_id)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference) THEN
        RAISE EXCEPTION 'a payout keeps its wallet, amount, destination, evidence and reservation' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('requested', 'reserved'), ('requested', 'cancelled'), ('reserved', 'cancelled'), ('reserved', 'submitted'), ('submitted', 'succeeded'),
        ('submitted', 'failed'), ('submitted', 'unknown'), ('unknown', 'succeeded'), ('unknown', 'failed')) THEN
        RAISE EXCEPTION 'payout % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_payouts_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_payouts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payout_guard();
CREATE TRIGGER ecommerce_payouts_no_truncate BEFORE TRUNCATE ON ecommerce_payouts
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Escrow evidence can't reuse a payout's evidence id either.
CREATE FUNCTION ecommerce_evidence_not_used_by_payout() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM ecommerce_payouts WHERE evidence_id = NEW.evidence_id) THEN
        RAISE EXCEPTION 'this evidence was already used' USING ERRCODE = 'unique_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_evidence_not_used_by_payout BEFORE INSERT ON ecommerce_evidence
    FOR EACH ROW EXECUTE FUNCTION ecommerce_evidence_not_used_by_payout();

-- At COMMIT: the payout and its reservation agree.
CREATE FUNCTION ecommerce_payout_matches_reservation() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p ecommerce_payouts%ROWTYPE; r ecommerce_reservations%ROWTYPE;
BEGIN
    SELECT * INTO p FROM ecommerce_payouts WHERE payout_id = NEW.payout_id;
    IF p.operation_id IS NULL THEN
        IF p.status NOT IN ('requested', 'cancelled') THEN
            RAISE EXCEPTION 'payout % is % without a reservation', p.payout_id, p.status USING ERRCODE = 'check_violation';
        END IF;
        RETURN NULL;
    END IF;
    SELECT * INTO r FROM ecommerce_reservations WHERE operation_id = p.operation_id;
    IF r.wallet_id IS DISTINCT FROM p.wallet_id OR r.amount_minor <> p.amount_minor OR r.currency <> p.currency
       OR r.status <> (CASE WHEN p.status IN ('reserved', 'submitted', 'unknown') THEN 'active' WHEN p.status = 'succeeded' THEN 'consumed' ELSE 'released' END) THEN
        RAISE EXCEPTION 'payout % (%) does not match its reservation (%)', p.payout_id, p.status, r.status USING ERRCODE = 'check_violation';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_payouts_match_reservation AFTER INSERT OR UPDATE ON ecommerce_payouts
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_payout_matches_reservation();

-- And when a reservation changes behind its payout's back (e.g. released directly).
CREATE FUNCTION ecommerce_reservation_matches_payout() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE pid text;
BEGIN
    SELECT payout_id INTO pid FROM ecommerce_payouts WHERE operation_id = NEW.operation_id;
    IF pid IS NOT NULL THEN
        PERFORM 1 FROM ecommerce_payouts p JOIN ecommerce_reservations r ON r.operation_id = p.operation_id
         WHERE p.payout_id = pid AND r.status = CASE WHEN p.status IN ('reserved', 'submitted', 'unknown') THEN 'active'
                                                     WHEN p.status = 'succeeded' THEN 'consumed' ELSE 'released' END;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'reservation % no longer matches payout %', NEW.operation_id, pid USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_reservations_match_payout AFTER UPDATE ON ecommerce_reservations
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_reservation_matches_payout();
