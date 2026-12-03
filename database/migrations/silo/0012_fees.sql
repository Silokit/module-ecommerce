-- Fees (F2, approved 3 Dec 2026; contracts fee/*, rules fee.cumulative and fee.collection).
--   * fee rules are versioned and never edited: a new version is a new row;
--   * an escrow is pinned to the rule version in force when it was created;
--   * a leg's fee is below its gross, and refunds carry none;
--   * at COMMIT: an escrow's fee_allocated is the sum of its succeeded release legs' fees, and each
--     such fee has exactly one entitlement of the same amount;
--   * an entitlement goes outstanding -> collected once, recording the collection journal and the
--     platform wallet; nothing else about it changes, and it is never deleted;
--   * the Silo's platform persona (who fees are collected for) is set once.
-- Migrations only add.
CREATE TABLE ecommerce_fee_rules (
    silo_id        text        NOT NULL DEFAULT silokit_current_silo(),
    fee_rule_id    text        NOT NULL CHECK (fee_rule_id ~ '^fer_[0-9A-HJKMNP-TV-Z]{26}$'),
    version        text        NOT NULL CHECK (version ~ '^\d+\.\d+\.\d+$'),
    basis_points   integer     NOT NULL CHECK (basis_points BETWEEN 0 AND 10000),
    fixed_minor    numeric(20) NOT NULL DEFAULT 0 CHECK (fixed_minor >= 0),
    minimum_minor  numeric(20) NULL CHECK (minimum_minor >= 0),
    maximum_minor  numeric(20) NULL CHECK (maximum_minor >= 0),
    currency       text        NULL,
    effective_from timestamptz NOT NULL,
    rule           jsonb       NOT NULL,
    recorded_at    timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, fee_rule_id, version),
    CHECK (minimum_minor IS NULL OR maximum_minor IS NULL OR minimum_minor <= maximum_minor),
    CHECK ((fixed_minor = 0 AND minimum_minor IS NULL AND maximum_minor IS NULL) OR currency IS NOT NULL),
    CHECK (rule ->> 'fee_rule_id' = fee_rule_id AND rule ->> 'version' = version AND rule ->> 'payer' = 'seller')
);
SELECT silokit_protect_table('ecommerce_fee_rules');
CREATE TRIGGER ecommerce_fee_rules_append_only BEFORE UPDATE OR DELETE ON ecommerce_fee_rules
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_fee_rules_no_truncate BEFORE TRUNCATE ON ecommerce_fee_rules
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

ALTER TABLE ecommerce_escrows ADD COLUMN fee_rule_id text NULL;
ALTER TABLE ecommerce_escrows ADD COLUMN fee_rule_version text NULL;
ALTER TABLE ecommerce_escrows ADD CONSTRAINT ecommerce_escrows_fee_rule
    FOREIGN KEY (silo_id, fee_rule_id, fee_rule_version) REFERENCES ecommerce_fee_rules (silo_id, fee_rule_id, version);
ALTER TABLE ecommerce_escrows ADD CONSTRAINT ecommerce_escrows_fee_rule_both CHECK ((fee_rule_id IS NULL) = (fee_rule_version IS NULL));

CREATE FUNCTION ecommerce_escrow_fee_rule_fixed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.fee_rule_id, NEW.fee_rule_version) IS DISTINCT FROM (OLD.fee_rule_id, OLD.fee_rule_version) THEN
        RAISE EXCEPTION 'an escrow keeps the fee rule it was created under' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_escrows_fee_rule_fixed BEFORE UPDATE ON ecommerce_escrows
    FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_fee_rule_fixed();

ALTER TABLE ecommerce_escrow_legs ADD CONSTRAINT ecommerce_escrow_legs_fee
    CHECK (fee_minor < gross_minor AND (kind = 'release' OR fee_minor = 0));
ALTER TABLE ecommerce_escrow_legs ADD CONSTRAINT ecommerce_escrow_legs_silo_leg UNIQUE (silo_id, escrow_leg_id);

CREATE TABLE ecommerce_fee_entitlements (
    silo_id               text        NOT NULL DEFAULT silokit_current_silo(),
    fee_entitlement_id    text        PRIMARY KEY CHECK (fee_entitlement_id ~ '^fee_[0-9A-HJKMNP-TV-Z]{26}$'),
    escrow_id             text        NOT NULL,
    escrow_leg_id         text        NOT NULL UNIQUE,
    amount_minor          numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency              text        NOT NULL,
    journal_id            text        NOT NULL REFERENCES ecommerce_journals (journal_id),
    collection_status     text        NOT NULL DEFAULT 'outstanding' CHECK (collection_status IN ('outstanding', 'collected')),
    collection_journal_id text        NULL REFERENCES ecommerce_journals (journal_id),
    platform_wallet_id    text        NULL,
    created_at            timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id),
    FOREIGN KEY (silo_id, escrow_leg_id) REFERENCES ecommerce_escrow_legs (silo_id, escrow_leg_id),
    FOREIGN KEY (silo_id, platform_wallet_id) REFERENCES ecommerce_wallets (silo_id, wallet_id),
    CHECK ((collection_status = 'collected') = (collection_journal_id IS NOT NULL AND platform_wallet_id IS NOT NULL))
);
CREATE INDEX ecommerce_fee_entitlements_outstanding ON ecommerce_fee_entitlements (currency) WHERE collection_status = 'outstanding';
SELECT silokit_protect_table('ecommerce_fee_entitlements');

CREATE FUNCTION ecommerce_fee_entitlement_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'fee entitlements are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.collection_status <> 'outstanding' THEN
            RAISE EXCEPTION 'a fee entitlement starts outstanding' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.fee_entitlement_id, NEW.escrow_id, NEW.escrow_leg_id, NEW.amount_minor, NEW.currency, NEW.journal_id, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.fee_entitlement_id, OLD.escrow_id, OLD.escrow_leg_id, OLD.amount_minor, OLD.currency, OLD.journal_id, OLD.created_at)
        OR NOT (OLD.collection_status = 'outstanding' AND NEW.collection_status = 'collected') THEN
        RAISE EXCEPTION 'a fee entitlement only goes from outstanding to collected, once' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_fee_entitlements_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_fee_entitlements
    FOR EACH ROW EXECUTE FUNCTION ecommerce_fee_entitlement_guard();
CREATE TRIGGER ecommerce_fee_entitlements_no_truncate BEFORE TRUNCATE ON ecommerce_fee_entitlements
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- At COMMIT: fee_allocated = the fees of succeeded release legs, each with one matching entitlement.
CREATE FUNCTION ecommerce_escrow_fee_check(id text) RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    allocated numeric;
    charged numeric;
    unmatched integer;
BEGIN
    SELECT fee_allocated INTO allocated FROM ecommerce_escrows WHERE escrow_id = id;
    SELECT COALESCE(sum(fee_minor), 0) INTO charged FROM ecommerce_escrow_legs
     WHERE escrow_id = id AND kind = 'release' AND status = 'succeeded';
    -- A leg needs an entitlement exactly when it succeeded with a fee, and only for that fee.
    SELECT count(*) INTO unmatched FROM ecommerce_escrow_legs l
     WHERE l.escrow_id = id AND (
         ((l.status = 'succeeded' AND l.fee_minor > 0) <> EXISTS (SELECT 1 FROM ecommerce_fee_entitlements f WHERE f.escrow_leg_id = l.escrow_leg_id))
         OR EXISTS (SELECT 1 FROM ecommerce_fee_entitlements f WHERE f.escrow_leg_id = l.escrow_leg_id AND f.amount_minor <> l.fee_minor));
    IF allocated <> charged OR unmatched > 0 THEN
        RAISE EXCEPTION 'escrow % fees do not match its legs and entitlements (allocated %, charged %, unmatched legs %)', id, allocated, charged, unmatched
            USING ERRCODE = 'check_violation';
    END IF;
END $$;
CREATE FUNCTION ecommerce_escrow_fees_match() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    PERFORM ecommerce_escrow_fee_check(NEW.escrow_id);
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_escrows_fees_match AFTER INSERT OR UPDATE ON ecommerce_escrows
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_fees_match();
CREATE CONSTRAINT TRIGGER ecommerce_escrow_legs_fees_match AFTER INSERT OR UPDATE ON ecommerce_escrow_legs
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_fees_match();
CREATE CONSTRAINT TRIGGER ecommerce_fee_entitlements_fees_match AFTER INSERT OR UPDATE ON ecommerce_fee_entitlements
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_fees_match();

-- Who the Silo's fees are collected for: set once.
CREATE TABLE ecommerce_platform_persona (
    silo_id    text        PRIMARY KEY DEFAULT silokit_current_silo(),
    persona_id text        NOT NULL CHECK (persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    set_at     timestamptz NOT NULL DEFAULT now()
);
SELECT silokit_protect_table('ecommerce_platform_persona');
CREATE TRIGGER ecommerce_platform_persona_fixed BEFORE UPDATE OR DELETE ON ecommerce_platform_persona
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_platform_persona_no_truncate BEFORE TRUNCATE ON ecommerce_platform_persona
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
