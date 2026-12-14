-- Supplier payouts (D58, contracts payment 0.4.0): the platform pays a payee's verified payee account from its own
-- money, for a basis. Machine payout.v1, the same as withdrawals; stored apart from ecommerce_payouts because that
-- table's wallet and evidence constraints are a withdrawal's, and migrations only add. Payout ids are shared:
-- a pot_ id is in one of the two tables, never both. The database keeps:
--   * one live payout per Silo, basis and payee account (rule payout.basis-once; failed and cancelled ones free it);
--   * amount, payee, basis, netting and evidence fixed once made; status follows the contract machine;
--   * a reserved, submitted or unknown payout has its reserving journal, a succeeded one its paying journal too;
--   * netting never more than the amount; each evidence id used once across all money movements.

-- A provider that pays out to its own recipient (Paystack's transfer recipient) gets it with the payee account.
ALTER TABLE ecommerce_payee_accounts ADD COLUMN payout_code text NULL CHECK (char_length(payout_code) BETWEEN 1 AND 100);

CREATE OR REPLACE FUNCTION ecommerce_payee_account_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payee accounts are never deleted; close them' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.payee_account_id, NEW.persona_id, NEW.provider, NEW.provider_account_id, NEW.operator_principal,
        NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payee_account_id, OLD.persona_id, OLD.provider, OLD.provider_account_id, OLD.operator_principal,
        OLD.idempotency_key_hash, OLD.created_at)
        OR (OLD.provider_code IS NOT NULL AND NEW.provider_code IS DISTINCT FROM OLD.provider_code)
        OR (OLD.payout_code IS NOT NULL AND NEW.payout_code IS DISTINCT FROM OLD.payout_code)
        OR (NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (('pending', 'verified'), ('pending', 'refused'), ('verified', 'closed'), ('pending', 'closed'))) THEN
        RAISE EXCEPTION 'a payee account keeps its owner, provider and codes, and moves only forward' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;

CREATE TABLE ecommerce_supplier_payouts (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    payout_id            text        PRIMARY KEY CHECK (payout_id ~ '^pot_[0-9A-HJKMNP-TV-Z]{26}$'),
    payee_account_id     text        NOT NULL,
    payee_persona_id     text        NOT NULL CHECK (payee_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    basis_ref_type       text        NOT NULL CHECK (basis_ref_type ~ '^[a-z][a-z0-9_]{1,63}$'),
    basis_ref_id         text        NOT NULL CHECK (char_length(basis_ref_id) BETWEEN 1 AND 200),
    basis_purpose        text        NOT NULL CHECK (basis_purpose ~ '^[a-z][a-z0-9_]{0,63}$'),
    amount_minor         numeric(20) NOT NULL CHECK (amount_minor > 0),
    netted_minor         numeric(20) NOT NULL CHECK (netted_minor >= 0 AND netted_minor <= amount_minor),
    currency             text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    destination_ref      text        NOT NULL CHECK (btrim(destination_ref) <> ''),
    provider             text        NOT NULL,
    provider_account_id  text        NOT NULL CHECK (provider_account_id ~ '^pac_[0-9A-HJKMNP-TV-Z]{26}$'),
    status               text        NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'reserved', 'submitted', 'unknown', 'succeeded', 'failed', 'cancelled')),
    mode                 text        NOT NULL DEFAULT 'test' CHECK (mode = 'test'),
    reserve_journal_id   text        NULL REFERENCES ecommerce_journals (journal_id),
    settle_journal_id    text        NULL REFERENCES ecommerce_journals (journal_id),
    provider_reference   text        NULL,
    evidence_id          text        NOT NULL UNIQUE CHECK (evidence_id ~ '^evd_[0-9A-HJKMNP-TV-Z]{26}$'),
    evidence             jsonb       NOT NULL CHECK (evidence ->> 'evidence_id' = evidence_id AND evidence ->> 'operation' = 'supplier_payout'),
    operator_principal   text        NOT NULL,
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, payout_id),
    UNIQUE (silo_id, operator_principal, idempotency_key_hash),
    FOREIGN KEY (silo_id, payee_account_id) REFERENCES ecommerce_payee_accounts (silo_id, payee_account_id),
    CHECK ((status IN ('requested', 'cancelled')) OR reserve_journal_id IS NOT NULL),
    CHECK ((status = 'succeeded') = (settle_journal_id IS NOT NULL))
);
-- Rule payout.basis-once, as the database's own guarantee: two concurrent requests can't both hold a basis.
CREATE UNIQUE INDEX ecommerce_supplier_payouts_live_basis ON ecommerce_supplier_payouts (silo_id, basis_ref_type, basis_ref_id, basis_purpose, payee_account_id)
    WHERE status IN ('requested', 'reserved', 'submitted', 'unknown', 'succeeded');
CREATE INDEX ecommerce_supplier_payouts_in_flight ON ecommerce_supplier_payouts (currency) WHERE status IN ('requested', 'reserved', 'submitted', 'unknown');
SELECT silokit_protect_table('ecommerce_supplier_payouts');

CREATE FUNCTION ecommerce_supplier_payout_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payouts are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'requested' OR NEW.reserve_journal_id IS NOT NULL OR NEW.settle_journal_id IS NOT NULL THEN
            RAISE EXCEPTION 'a payout starts requested, without journals' USING ERRCODE = 'check_violation';
        END IF;
        IF EXISTS (SELECT 1 FROM ecommerce_payouts WHERE payout_id = NEW.payout_id OR evidence_id = NEW.evidence_id)
           OR EXISTS (SELECT 1 FROM ecommerce_evidence WHERE evidence_id = NEW.evidence_id) THEN
            RAISE EXCEPTION 'this payout id or evidence was already used' USING ERRCODE = 'unique_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.payout_id, NEW.payee_account_id, NEW.payee_persona_id, NEW.basis_ref_type, NEW.basis_ref_id, NEW.basis_purpose,
        NEW.amount_minor, NEW.netted_minor, NEW.currency, NEW.destination_ref, NEW.provider, NEW.provider_account_id, NEW.mode, NEW.evidence_id,
        NEW.evidence, NEW.operator_principal, NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payout_id, OLD.payee_account_id, OLD.payee_persona_id, OLD.basis_ref_type, OLD.basis_ref_id, OLD.basis_purpose,
        OLD.amount_minor, OLD.netted_minor, OLD.currency, OLD.destination_ref, OLD.provider, OLD.provider_account_id, OLD.mode, OLD.evidence_id,
        OLD.evidence, OLD.operator_principal, OLD.idempotency_key_hash, OLD.created_at)
        OR (OLD.reserve_journal_id IS NOT NULL AND NEW.reserve_journal_id IS DISTINCT FROM OLD.reserve_journal_id)
        OR (OLD.settle_journal_id IS NOT NULL AND NEW.settle_journal_id IS DISTINCT FROM OLD.settle_journal_id)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference) THEN
        RAISE EXCEPTION 'a payout keeps its payee, basis, amount, netting, evidence and journals' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('requested', 'reserved'), ('requested', 'cancelled'), ('reserved', 'cancelled'), ('reserved', 'submitted'), ('submitted', 'succeeded'),
        ('submitted', 'failed'), ('submitted', 'unknown'), ('unknown', 'succeeded'), ('unknown', 'failed')) THEN
        RAISE EXCEPTION 'payout % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_supplier_payouts_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_supplier_payouts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_supplier_payout_guard();
CREATE TRIGGER ecommerce_supplier_payouts_no_truncate BEFORE TRUNCATE ON ecommerce_supplier_payouts
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Withdrawals and escrow evidence can't reuse a supplier payout's id or evidence either.
CREATE FUNCTION ecommerce_payout_not_supplier() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM ecommerce_supplier_payouts WHERE payout_id = NEW.payout_id OR evidence_id = NEW.evidence_id) THEN
        RAISE EXCEPTION 'this payout id or evidence was already used' USING ERRCODE = 'unique_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_payouts_not_supplier BEFORE INSERT ON ecommerce_payouts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payout_not_supplier();
CREATE FUNCTION ecommerce_evidence_not_supplier() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM ecommerce_supplier_payouts WHERE evidence_id = NEW.evidence_id) THEN
        RAISE EXCEPTION 'this evidence was already used' USING ERRCODE = 'unique_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_evidence_not_supplier BEFORE INSERT ON ecommerce_evidence
    FOR EACH ROW EXECUTE FUNCTION ecommerce_evidence_not_supplier();

-- What a supplier payout takes from receivables (rule payout.netting), applied when the payout succeeds.
CREATE TABLE ecommerce_payout_nettings (
    silo_id            text        NOT NULL DEFAULT silokit_current_silo(),
    receivable_id      text        NOT NULL,
    payout_id          text        NOT NULL,
    amount_minor       numeric(20) NOT NULL CHECK (amount_minor > 0),
    applied_journal_id text        NULL REFERENCES ecommerce_journals (journal_id),
    PRIMARY KEY (receivable_id, payout_id),
    FOREIGN KEY (silo_id, receivable_id) REFERENCES ecommerce_receivables (silo_id, receivable_id),
    FOREIGN KEY (silo_id, payout_id) REFERENCES ecommerce_supplier_payouts (silo_id, payout_id)
);
CREATE INDEX ecommerce_payout_nettings_payout ON ecommerce_payout_nettings (payout_id);
SELECT silokit_protect_table('ecommerce_payout_nettings');
CREATE FUNCTION ecommerce_payout_netting_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE total numeric; payout ecommerce_supplier_payouts%ROWTYPE;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'nettings are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'UPDATE' AND ((NEW.silo_id, NEW.receivable_id, NEW.payout_id, NEW.amount_minor) IS DISTINCT FROM (OLD.silo_id, OLD.receivable_id, OLD.payout_id, OLD.amount_minor)
        OR OLD.applied_journal_id IS NOT NULL) THEN
        RAISE EXCEPTION 'a netting is fixed; it is applied once' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        SELECT * INTO payout FROM ecommerce_supplier_payouts WHERE payout_id = NEW.payout_id;
        SELECT coalesce(sum(amount_minor), 0) INTO total FROM ecommerce_payout_nettings WHERE payout_id = NEW.payout_id;
        IF payout.status <> 'requested' OR total + NEW.amount_minor > payout.netted_minor THEN
            RAISE EXCEPTION 'a payout nets no more than it recorded, while it is requested' USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_payout_nettings_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_payout_nettings
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payout_netting_guard();
CREATE TRIGGER ecommerce_payout_nettings_no_truncate BEFORE TRUNCATE ON ecommerce_payout_nettings
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
