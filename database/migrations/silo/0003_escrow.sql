-- Escrow storage (spec 6.5, 6.7; contracts escrow/escrow, escrow/leg, payment/evidence-*).
-- The database holds the Escrow to the Ledger and the contract:
--   * every state change is an approved transition of the contracts escrow machine; terminal
--     states never change; the version goes up by exactly one per change;
--   * funded = held + released + refunded + fee_allocated + reversed (F2 fees: 0012; F3 reversals:
--     0013, and the reversal-only transitions below need reversed or shortfall to change);
--   * at COMMIT, the Escrow's amounts must equal its Ledger accounts: held = funding + held +
--     in-flight accounts, funded = what was credited to its funding account, and money in flight =
--     the gross of its submitted or unknown legs;
--   * legs follow the contracts leg machine; one leg per idempotency key; fee rules in 0012 (F2);
--   * each piece of evidence is recorded once and can never be reused.
-- Migrations only add.

CREATE TABLE ecommerce_escrows (
    silo_id               text        NOT NULL DEFAULT silokit_current_silo(),
    escrow_id             text        PRIMARY KEY CHECK (escrow_id ~ '^esc_[0-9A-HJKMNP-TV-Z]{26}$'),
    order_id              text        NULL CHECK (order_id ~ '^ord_[0-9A-HJKMNP-TV-Z]{26}$'),
    payer_persona_id      text        NOT NULL CHECK (payer_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    payee_persona_id      text        NOT NULL CHECK (payee_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    currency              text        NOT NULL,
    expected_minor        numeric(20) NOT NULL CHECK (expected_minor > 0),
    payment_intent_id     text        NULL CHECK (payment_intent_id ~ '^pin_[0-9A-HJKMNP-TV-Z]{26}$'),
    state                 text        NOT NULL DEFAULT 'CREATED' CHECK (state IN ('CREATED', 'FUNDING_PENDING', 'CANCELLED', 'FUNDING_FAILED',
                              'EXPIRED', 'FUNDED', 'HELD', 'RELEASE_PENDING', 'REFUND_PENDING', 'DISPUTED', 'RESOLUTION_PENDING', 'RELEASED',
                              'REFUNDED', 'SETTLED_SPLIT', 'REVERSED')),
    funded                numeric(20) NOT NULL DEFAULT 0 CHECK (funded >= 0),
    held                  numeric(20) NOT NULL DEFAULT 0 CHECK (held >= 0),
    released              numeric(20) NOT NULL DEFAULT 0 CHECK (released >= 0),
    refunded              numeric(20) NOT NULL DEFAULT 0 CHECK (refunded >= 0),
    fee_allocated         numeric(20) NOT NULL DEFAULT 0 CHECK (fee_allocated >= 0),
    reversed              numeric(20) NOT NULL DEFAULT 0 CHECK (reversed >= 0),
    blocked               numeric(20) NOT NULL DEFAULT 0 CHECK (blocked >= 0),
    shortfall             numeric(20) NOT NULL DEFAULT 0 CHECK (shortfall >= 0),
    version               integer     NOT NULL DEFAULT 1 CHECK (version >= 1),
    funding_account_id    text        NOT NULL UNIQUE,
    held_account_id       text        NOT NULL UNIQUE,
    in_flight_account_id  text        NOT NULL UNIQUE,
    created_at            timestamptz NOT NULL DEFAULT now(),
    updated_at            timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, escrow_id),
    UNIQUE (payment_intent_id),
    CHECK (payer_persona_id <> payee_persona_id),
    CHECK (funded = held + released + refunded + fee_allocated + reversed),
    FOREIGN KEY (silo_id, funding_account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    FOREIGN KEY (silo_id, held_account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    FOREIGN KEY (silo_id, in_flight_account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency)
);
SELECT silokit_protect_table('ecommerce_escrows');

CREATE TABLE ecommerce_escrow_legs (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    escrow_leg_id        text        PRIMARY KEY CHECK (escrow_leg_id ~ '^leg_[0-9A-HJKMNP-TV-Z]{26}$'),
    escrow_id            text        NOT NULL,
    kind                 text        NOT NULL CHECK (kind IN ('release', 'refund')),
    gross_minor          numeric(20) NOT NULL CHECK (gross_minor > 0),
    fee_minor            numeric(20) NOT NULL DEFAULT 0 CHECK (fee_minor >= 0),
    currency             text        NOT NULL,
    beneficiary_ref      text        NOT NULL CHECK (beneficiary_ref <> ''),
    policy_decision_id   text        NOT NULL CHECK (policy_decision_id ~ '^dec_[0-9A-HJKMNP-TV-Z]{26}$'),
    evidence_id          text        NOT NULL UNIQUE,
    status               text        NOT NULL DEFAULT 'approved' CHECK (status IN ('approved', 'suspended', 'submitted', 'unknown', 'succeeded', 'failed', 'cancelled')),
    channel              text        NOT NULL CHECK (channel IN ('internal', 'provider')),
    provider_reference   text        NULL,
    result               text        NULL,
    audit_id             text        NOT NULL CHECK (audit_id ~ '^aud_[0-9A-HJKMNP-TV-Z]{26}$'),
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (escrow_id, idempotency_key_hash),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id)
);
CREATE INDEX ecommerce_escrow_legs_escrow ON ecommerce_escrow_legs (escrow_id);
SELECT silokit_protect_table('ecommerce_escrow_legs');

CREATE TABLE ecommerce_evidence (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    evidence_id  text        PRIMARY KEY CHECK (evidence_id ~ '^evd_[0-9A-HJKMNP-TV-Z]{26}$'),
    operation    text        NOT NULL CHECK (operation IN ('fund', 'release', 'refund')),
    escrow_id    text        NOT NULL,
    amount_minor numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency     text        NOT NULL,
    record       jsonb       NOT NULL CHECK (record ->> 'evidence_id' = evidence_id AND record ->> 'operation' = operation),
    recorded_at  timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id)
);
SELECT silokit_protect_table('ecommerce_evidence');
CREATE TRIGGER ecommerce_evidence_append_only BEFORE UPDATE OR DELETE ON ecommerce_evidence
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_evidence_no_truncate BEFORE TRUNCATE ON ecommerce_evidence
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Escrow changes: contract transitions only, identity fixed, version + 1, never deleted.
CREATE FUNCTION ecommerce_escrow_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'escrows are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'CREATED' OR NEW.version <> 1 OR NEW.funded <> 0 THEN
            RAISE EXCEPTION 'an escrow starts CREATED, empty, at version 1' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.escrow_id, NEW.order_id, NEW.payer_persona_id, NEW.payee_persona_id, NEW.currency, NEW.expected_minor,
        NEW.funding_account_id, NEW.held_account_id, NEW.in_flight_account_id, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.escrow_id, OLD.order_id, OLD.payer_persona_id, OLD.payee_persona_id, OLD.currency, OLD.expected_minor,
        OLD.funding_account_id, OLD.held_account_id, OLD.in_flight_account_id, OLD.created_at)
        OR (OLD.payment_intent_id IS NOT NULL AND NEW.payment_intent_id IS DISTINCT FROM OLD.payment_intent_id) THEN
        RAISE EXCEPTION 'an escrow keeps its identity, parties, accounts and payment intent' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.version <> OLD.version + 1 THEN
        RAISE EXCEPTION 'escrow version must go up by one' USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.state IN ('RELEASED', 'REFUNDED', 'SETTLED_SPLIT', 'CANCELLED', 'EXPIRED', 'REVERSED') THEN
        RAISE EXCEPTION 'a terminal escrow never changes' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.state <> OLD.state AND (OLD.state, NEW.state) NOT IN (
        ('CREATED', 'FUNDING_PENDING'), ('CREATED', 'CANCELLED'), ('FUNDING_PENDING', 'CANCELLED'), ('FUNDING_FAILED', 'CANCELLED'),
        ('CREATED', 'EXPIRED'), ('FUNDING_PENDING', 'EXPIRED'), ('FUNDING_FAILED', 'EXPIRED'), ('FUNDING_PENDING', 'FUNDING_FAILED'),
        ('FUNDING_FAILED', 'FUNDING_PENDING'), ('FUNDING_PENDING', 'FUNDED'), ('FUNDED', 'HELD'), ('HELD', 'RELEASE_PENDING'),
        ('HELD', 'REFUND_PENDING'), ('HELD', 'DISPUTED'), ('RELEASE_PENDING', 'DISPUTED'), ('REFUND_PENDING', 'DISPUTED'),
        ('DISPUTED', 'RESOLUTION_PENDING'), ('RESOLUTION_PENDING', 'RELEASE_PENDING'), ('RESOLUTION_PENDING', 'REFUND_PENDING'),
        ('RELEASE_PENDING', 'HELD'), ('REFUND_PENDING', 'HELD'), ('RELEASE_PENDING', 'RELEASED'), ('REFUND_PENDING', 'REFUNDED'),
        ('RELEASE_PENDING', 'SETTLED_SPLIT'), ('REFUND_PENDING', 'SETTLED_SPLIT'), ('DISPUTED', 'HELD'), ('RESOLUTION_PENDING', 'HELD'))
       AND NOT ((NEW.reversed > OLD.reversed OR NEW.shortfall <> OLD.shortfall) AND (OLD.state, NEW.state) IN (
        -- F3 (approved 3 Dec 2026): only when a reversal is applied or a failed leg covers shortfall.
        ('FUNDED', 'REVERSED'), ('HELD', 'REVERSED'), ('DISPUTED', 'REVERSED'), ('RESOLUTION_PENDING', 'REVERSED'),
        ('HELD', 'RELEASED'), ('DISPUTED', 'RELEASED'), ('RESOLUTION_PENDING', 'RELEASED'), ('HELD', 'REFUNDED'), ('DISPUTED', 'REFUNDED'),
        ('RESOLUTION_PENDING', 'REFUNDED'), ('HELD', 'SETTLED_SPLIT'), ('DISPUTED', 'SETTLED_SPLIT'), ('RESOLUTION_PENDING', 'SETTLED_SPLIT'),
        ('RELEASE_PENDING', 'REVERSED'), ('REFUND_PENDING', 'REVERSED'), ('RELEASE_PENDING', 'REFUNDED'), ('REFUND_PENDING', 'RELEASED'))) THEN
        RAISE EXCEPTION 'escrow % -> % is not an approved contract transition', OLD.state, NEW.state USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_escrows_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_escrows
    FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_guard();
CREATE TRIGGER ecommerce_escrows_no_truncate BEFORE TRUNCATE ON ecommerce_escrows
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Legs: the contracts leg machine; amounts, parties and authorization fixed; never deleted.
CREATE FUNCTION ecommerce_escrow_leg_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'escrow legs are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'approved' THEN
            RAISE EXCEPTION 'a leg starts approved' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.escrow_leg_id, NEW.escrow_id, NEW.kind, NEW.gross_minor, NEW.fee_minor, NEW.currency, NEW.beneficiary_ref,
        NEW.policy_decision_id, NEW.evidence_id, NEW.channel, NEW.audit_id, NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.escrow_leg_id, OLD.escrow_id, OLD.kind, OLD.gross_minor, OLD.fee_minor, OLD.currency, OLD.beneficiary_ref,
        OLD.policy_decision_id, OLD.evidence_id, OLD.channel, OLD.audit_id, OLD.idempotency_key_hash, OLD.created_at) THEN
        RAISE EXCEPTION 'a leg keeps its amount, beneficiary and authorization' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('approved', 'suspended'), ('suspended', 'approved'), ('approved', 'cancelled'), ('suspended', 'cancelled'), ('approved', 'submitted'),
        ('submitted', 'succeeded'), ('submitted', 'failed'), ('submitted', 'unknown'), ('unknown', 'succeeded'), ('unknown', 'failed'),
        ('failed', 'cancelled')) THEN
        RAISE EXCEPTION 'leg % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_escrow_legs_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_escrow_legs
    FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_leg_guard();
CREATE TRIGGER ecommerce_escrow_legs_no_truncate BEFORE TRUNCATE ON ecommerce_escrow_legs
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- At COMMIT: the Escrow's amounts are exactly what its Ledger accounts and legs say. Checked when the
-- escrow or a leg changes, and when any journal line touches one of its accounts.
CREATE FUNCTION ecommerce_escrow_check(id text) RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    e ecommerce_escrows%ROWTYPE;
    held_in_ledger numeric;
    funded_in_ledger numeric;
    in_flight_in_ledger numeric;
    in_flight_legs numeric;
BEGIN
    SELECT * INTO e FROM ecommerce_escrows WHERE escrow_id = id;
    SELECT COALESCE(sum(CASE direction WHEN 'credit' THEN amount_minor ELSE -amount_minor END), 0) INTO held_in_ledger
      FROM ecommerce_journal_lines WHERE account_id IN (e.funding_account_id, e.held_account_id, e.in_flight_account_id);
    SELECT COALESCE(sum(amount_minor), 0) INTO funded_in_ledger
      FROM ecommerce_journal_lines WHERE account_id = e.funding_account_id AND direction = 'credit';
    SELECT COALESCE(sum(CASE direction WHEN 'credit' THEN amount_minor ELSE -amount_minor END), 0) INTO in_flight_in_ledger
      FROM ecommerce_journal_lines WHERE account_id = e.in_flight_account_id;
    SELECT COALESCE(sum(gross_minor), 0) INTO in_flight_legs
      FROM ecommerce_escrow_legs WHERE escrow_id = e.escrow_id AND status IN ('submitted', 'unknown');
    IF held_in_ledger <> e.held OR funded_in_ledger <> e.funded OR in_flight_in_ledger <> in_flight_legs THEN
        RAISE EXCEPTION 'escrow % does not match its Ledger (held %/%, funded %/%, in flight %/%)', e.escrow_id,
            e.held, held_in_ledger, e.funded, funded_in_ledger, in_flight_legs, in_flight_in_ledger USING ERRCODE = 'check_violation';
    END IF;
END $$;

CREATE FUNCTION ecommerce_escrow_row_matches_ledger() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    PERFORM ecommerce_escrow_check(NEW.escrow_id);
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_escrows_match_ledger AFTER INSERT OR UPDATE ON ecommerce_escrows
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_row_matches_ledger();
CREATE CONSTRAINT TRIGGER ecommerce_escrow_legs_match_ledger AFTER INSERT OR UPDATE ON ecommerce_escrow_legs
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_row_matches_ledger();

CREATE FUNCTION ecommerce_escrow_line_matches_ledger() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE id text;
BEGIN
    SELECT escrow_id INTO id FROM ecommerce_escrows
     WHERE funding_account_id = NEW.account_id OR held_account_id = NEW.account_id OR in_flight_account_id = NEW.account_id;
    IF id IS NOT NULL THEN
        PERFORM ecommerce_escrow_check(id);
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_journal_lines_match_escrow AFTER INSERT ON ecommerce_journal_lines
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_line_matches_ledger();
