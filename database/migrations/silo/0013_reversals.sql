-- Chargebacks and provider reversals (F3, approved 3 Dec 2026; contracts escrow/provider-reversal,
-- rules chargeback.*).
--   * a case goes notified -> confirmed or rejected, once; amount, escrow and provider reference never
--     change; a provider reference is recorded once per escrow;
--   * a notified case blocks part of the escrow's held money; at COMMIT the escrow's blocked amount
--     equals the blocks of its notified cases;
--   * a confirmed case splits its amount into what was applied to held and the shortfall, which the
--     escrow's payee owes as a reversal_receivable.
-- Migrations only add.
CREATE TABLE ecommerce_provider_reversals (
    silo_id            text        NOT NULL DEFAULT silokit_current_silo(),
    case_id            text        PRIMARY KEY CHECK (case_id ~ '^cas_[0-9A-HJKMNP-TV-Z]{26}$'),
    escrow_id          text        NOT NULL,
    type               text        NOT NULL CHECK (type IN ('chargeback', 'provider_reversal')),
    status             text        NOT NULL DEFAULT 'notified' CHECK (status IN ('notified', 'confirmed', 'rejected')),
    amount_minor       numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency           text        NOT NULL,
    blocked_minor      numeric(20) NOT NULL DEFAULT 0 CHECK (blocked_minor >= 0 AND blocked_minor <= amount_minor),
    applied_minor      numeric(20) NOT NULL DEFAULT 0 CHECK (applied_minor >= 0),
    shortfall_minor    numeric(20) NOT NULL DEFAULT 0 CHECK (shortfall_minor >= 0),
    provider_reference text        NOT NULL CHECK (btrim(provider_reference) <> ''),
    original_event_ref text        NOT NULL CHECK (btrim(original_event_ref) <> ''),
    journal_ids        jsonb       NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(journal_ids) = 'array'),
    recorded_at        timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (escrow_id, provider_reference),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id),
    CHECK (status = 'notified' OR blocked_minor = 0),
    CHECK (CASE status WHEN 'confirmed' THEN applied_minor + shortfall_minor = amount_minor ELSE applied_minor = 0 AND shortfall_minor = 0 END)
);
CREATE INDEX ecommerce_provider_reversals_escrow ON ecommerce_provider_reversals (escrow_id) WHERE status = 'notified';
SELECT silokit_protect_table('ecommerce_provider_reversals');

CREATE FUNCTION ecommerce_reversal_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'reversal cases are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'notified' THEN
            RAISE EXCEPTION 'a reversal case starts notified' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.case_id, NEW.escrow_id, NEW.type, NEW.amount_minor, NEW.currency, NEW.provider_reference, NEW.original_event_ref, NEW.recorded_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.case_id, OLD.escrow_id, OLD.type, OLD.amount_minor, OLD.currency, OLD.provider_reference, OLD.original_event_ref, OLD.recorded_at)
        OR OLD.status <> 'notified' OR NEW.status NOT IN ('confirmed', 'rejected') THEN
        RAISE EXCEPTION 'a reversal case goes from notified to confirmed or rejected, once' USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_provider_reversals_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_provider_reversals
    FOR EACH ROW EXECUTE FUNCTION ecommerce_reversal_guard();
CREATE TRIGGER ecommerce_provider_reversals_no_truncate BEFORE TRUNCATE ON ecommerce_provider_reversals
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- At COMMIT: an escrow's blocked amount is what its notified cases block.
CREATE FUNCTION ecommerce_escrow_blocks_check(id text) RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    blocked numeric;
    by_cases numeric;
BEGIN
    SELECT e.blocked INTO blocked FROM ecommerce_escrows e WHERE e.escrow_id = id;
    SELECT COALESCE(sum(blocked_minor), 0) INTO by_cases FROM ecommerce_provider_reversals WHERE escrow_id = id AND status = 'notified';
    IF blocked <> by_cases THEN
        RAISE EXCEPTION 'escrow % blocks % but its open reversal cases block %', id, blocked, by_cases USING ERRCODE = 'check_violation';
    END IF;
END $$;
CREATE FUNCTION ecommerce_escrow_blocks_match() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    PERFORM ecommerce_escrow_blocks_check(NEW.escrow_id);
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_escrows_blocks_match AFTER INSERT OR UPDATE ON ecommerce_escrows
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_blocks_match();
CREATE CONSTRAINT TRIGGER ecommerce_provider_reversals_blocks_match AFTER INSERT OR UPDATE ON ecommerce_provider_reversals
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_blocks_match();
