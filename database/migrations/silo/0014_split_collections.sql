-- Collections split at the provider (D56, contracts payment 0.3.0, ledger 1.0.0-rc.3). A payee's share is the
-- payee's money at the provider: never custody, never a wallet. The database keeps:
--   * an intent pays exactly one of an escrow or the application's service_ref; a split only for a service;
--   * shares are positive, distinct payees per intent, never more in total than the intent, fixed once made;
--   * shares follow split-share.v1, payee accounts and receivables their own lifecycles;
--   * a receivable is never collected beyond its amount.

INSERT INTO ecommerce_account_purposes (purpose) VALUES ('agent_clearing'), ('payee_share'), ('payee_receivable');

-- An intent pays an escrow, or (D56) the application's own business object.
ALTER TABLE ecommerce_payment_intents ALTER COLUMN escrow_id DROP NOT NULL;
ALTER TABLE ecommerce_payment_intents ADD COLUMN service_ref_type text NULL CHECK (service_ref_type ~ '^[a-z][a-z0-9_]{1,63}$');
ALTER TABLE ecommerce_payment_intents ADD COLUMN service_ref_id text NULL CHECK (char_length(service_ref_id) BETWEEN 1 AND 200);
ALTER TABLE ecommerce_payment_intents ADD COLUMN split jsonb NULL;
ALTER TABLE ecommerce_payment_intents ADD COLUMN operator_principal text NULL;
ALTER TABLE ecommerce_payment_intents ADD COLUMN idempotency_key_hash text NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$');
ALTER TABLE ecommerce_payment_intents ADD CONSTRAINT ecommerce_payment_intents_pays_one CHECK (
    (escrow_id IS NULL) <> (service_ref_type IS NULL)
    AND (service_ref_type IS NULL) = (service_ref_id IS NULL)
    AND (service_ref_type IS NULL) = (operator_principal IS NULL)
    AND (split IS NULL OR service_ref_type IS NOT NULL));
ALTER TABLE ecommerce_payment_intents ADD CONSTRAINT ecommerce_payment_intents_silo_key UNIQUE (silo_id, payment_intent_id);
CREATE UNIQUE INDEX ecommerce_payment_intents_service_key ON ecommerce_payment_intents (silo_id, operator_principal, idempotency_key_hash)
    WHERE idempotency_key_hash IS NOT NULL;
CREATE INDEX ecommerce_payment_intents_service ON ecommerce_payment_intents (service_ref_type, service_ref_id) WHERE service_ref_type IS NOT NULL;

CREATE OR REPLACE FUNCTION ecommerce_payment_intent_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payment intents are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'created' OR NEW.settlement_status <> 'not_collected' THEN
            RAISE EXCEPTION 'a payment intent starts created and not collected' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.payment_intent_id, NEW.escrow_id, NEW.order_id, NEW.amount_minor, NEW.currency, NEW.provider,
        NEW.provider_account_id, NEW.mode, NEW.created_at, NEW.service_ref_type, NEW.service_ref_id, NEW.split, NEW.operator_principal,
        NEW.idempotency_key_hash)
        IS DISTINCT FROM (OLD.silo_id, OLD.payment_intent_id, OLD.escrow_id, OLD.order_id, OLD.amount_minor, OLD.currency, OLD.provider,
        OLD.provider_account_id, OLD.mode, OLD.created_at, OLD.service_ref_type, OLD.service_ref_id, OLD.split, OLD.operator_principal,
        OLD.idempotency_key_hash)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference) THEN
        RAISE EXCEPTION 'a payment intent keeps its amount, provider, account, split and reference' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('created', 'pending'), ('created', 'cancelled'), ('pending', 'cancelled'), ('created', 'expired'), ('pending', 'expired'),
        ('pending', 'verified'), ('pending', 'failed'), ('pending', 'unknown'), ('unknown', 'verified'), ('unknown', 'failed'), ('unknown', 'pending')) THEN
        RAISE EXCEPTION 'payment intent % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.settlement_status <> 'not_collected' AND NEW.status <> 'verified' THEN
        RAISE EXCEPTION 'only a verified intent has collected money' USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;

-- Payee accounts (rule payee-account.verified): the provider's code and a masked display, never an account number.
CREATE TABLE ecommerce_payee_accounts (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    payee_account_id     text        PRIMARY KEY CHECK (payee_account_id ~ '^pya_[0-9A-HJKMNP-TV-Z]{26}$'),
    persona_id           text        NOT NULL CHECK (persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    provider             text        NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_-]+$'),
    provider_account_id  text        NOT NULL CHECK (provider_account_id ~ '^pac_[0-9A-HJKMNP-TV-Z]{26}$'),
    provider_code        text        NULL CHECK (char_length(provider_code) BETWEEN 1 AND 100),
    display              text        NOT NULL CHECK (char_length(display) BETWEEN 1 AND 80),
    status               text        NOT NULL CHECK (status IN ('pending', 'verified', 'refused', 'closed')),
    operator_principal   text        NOT NULL,
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    verified_at          timestamptz NULL,
    UNIQUE (silo_id, payee_account_id),
    UNIQUE (silo_id, operator_principal, idempotency_key_hash),
    CHECK (status <> 'verified' OR (provider_code IS NOT NULL AND verified_at IS NOT NULL))
);
SELECT silokit_protect_table('ecommerce_payee_accounts');

CREATE FUNCTION ecommerce_payee_account_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payee accounts are never deleted; close them' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.payee_account_id, NEW.persona_id, NEW.provider, NEW.provider_account_id, NEW.operator_principal,
        NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payee_account_id, OLD.persona_id, OLD.provider, OLD.provider_account_id, OLD.operator_principal,
        OLD.idempotency_key_hash, OLD.created_at)
        OR (OLD.provider_code IS NOT NULL AND NEW.provider_code IS DISTINCT FROM OLD.provider_code)
        OR (NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (('pending', 'verified'), ('pending', 'refused'), ('verified', 'closed'), ('pending', 'closed'))) THEN
        RAISE EXCEPTION 'a payee account keeps its owner and provider, and moves only forward' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_payee_accounts_guard BEFORE UPDATE OR DELETE ON ecommerce_payee_accounts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payee_account_guard();
CREATE TRIGGER ecommerce_payee_accounts_no_truncate BEFORE TRUNCATE ON ecommerce_payee_accounts
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Shares (machine split-share.v1), made with their intent and fixed in amount, payee and hold.
CREATE TABLE ecommerce_split_shares (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    share_id             text        PRIMARY KEY CHECK (share_id ~ '^shr_[0-9A-HJKMNP-TV-Z]{26}$'),
    payment_intent_id    text        NOT NULL,
    payee_account_id     text        NOT NULL,
    payee_persona_id     text        NOT NULL CHECK (payee_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    amount_minor         numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency             text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    hold                 boolean     NOT NULL,
    status               text        NOT NULL DEFAULT 'pending'
                                     CHECK (status IN ('pending', 'held', 'releasing', 'settling', 'settled', 'reversing', 'reversed', 'cancelled')),
    reversed_minor       numeric(20) NOT NULL DEFAULT 0 CHECK (reversed_minor >= 0 AND reversed_minor <= amount_minor),
    account_id           text        NULL,
    release_condition    jsonb       NULL,
    release_key_hash     text        NULL CHECK (release_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    released_at          timestamptz NULL,
    settled_at           timestamptz NULL,
    UNIQUE (silo_id, share_id),
    UNIQUE (payment_intent_id, payee_account_id),
    UNIQUE (silo_id, release_key_hash),
    FOREIGN KEY (silo_id, payment_intent_id) REFERENCES ecommerce_payment_intents (silo_id, payment_intent_id),
    FOREIGN KEY (silo_id, payee_account_id) REFERENCES ecommerce_payee_accounts (silo_id, payee_account_id),
    FOREIGN KEY (silo_id, account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    CHECK (status IN ('pending', 'cancelled') OR account_id IS NOT NULL)
);
CREATE INDEX ecommerce_split_shares_intent ON ecommerce_split_shares (payment_intent_id);
SELECT silokit_protect_table('ecommerce_split_shares');

CREATE FUNCTION ecommerce_split_share_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    total numeric;
    intent record;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'split shares are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        SELECT amount_minor, currency, split IS NOT NULL AS has_split INTO intent FROM ecommerce_payment_intents WHERE payment_intent_id = NEW.payment_intent_id;
        IF NOT intent.has_split OR intent.currency <> NEW.currency OR NEW.status <> 'pending' THEN
            RAISE EXCEPTION 'a share starts pending, in its split intent''s currency' USING ERRCODE = 'check_violation';
        END IF;
        SELECT coalesce(sum(amount_minor), 0) INTO total FROM ecommerce_split_shares WHERE payment_intent_id = NEW.payment_intent_id;
        IF total + NEW.amount_minor > intent.amount_minor THEN
            RAISE EXCEPTION 'shares never exceed what the intent collects' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.share_id, NEW.payment_intent_id, NEW.payee_account_id, NEW.payee_persona_id, NEW.amount_minor, NEW.currency,
        NEW.hold, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.share_id, OLD.payment_intent_id, OLD.payee_account_id, OLD.payee_persona_id, OLD.amount_minor,
        OLD.currency, OLD.hold, OLD.created_at)
        OR (OLD.account_id IS NOT NULL AND NEW.account_id IS DISTINCT FROM OLD.account_id)
        OR (OLD.release_key_hash IS NOT NULL AND NEW.release_key_hash IS DISTINCT FROM OLD.release_key_hash AND OLD.status <> 'held')
        OR NEW.reversed_minor < OLD.reversed_minor THEN
        RAISE EXCEPTION 'a share keeps its intent, payee, amount and hold' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('pending', 'held'), ('pending', 'settling'), ('pending', 'cancelled'), ('held', 'releasing'), ('releasing', 'settling'),
        ('releasing', 'held'), ('settling', 'settled'), ('held', 'reversing'), ('reversing', 'reversed'), ('reversing', 'held')) THEN
        RAISE EXCEPTION 'split share % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_split_shares_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_split_shares
    FOR EACH ROW EXECUTE FUNCTION ecommerce_split_share_guard();
CREATE TRIGGER ecommerce_split_shares_no_truncate BEFORE TRUNCATE ON ecommerce_split_shares
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Receivables (rules receivable.*): what a payee owes the platform, collected from later shares.
CREATE TABLE ecommerce_receivables (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    receivable_id        text        PRIMARY KEY CHECK (receivable_id ~ '^rcb_[0-9A-HJKMNP-TV-Z]{26}$'),
    payee_persona_id     text        NOT NULL CHECK (payee_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    amount_minor         numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency             text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    collected_minor      numeric(20) NOT NULL DEFAULT 0 CHECK (collected_minor >= 0),
    written_off_minor    numeric(20) NOT NULL DEFAULT 0 CHECK (written_off_minor >= 0),
    reason               text        NOT NULL CHECK (reason IN ('refund_after_settlement', 'direct_payment_commission', 'loss_recovery', 'other')),
    reference_type       text        NOT NULL CHECK (reference_type ~ '^[a-z][a-z0-9_]{1,63}$'),
    reference_id         text        NOT NULL CHECK (char_length(reference_id) BETWEEN 1 AND 200),
    due_at               timestamptz NOT NULL,
    status               text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'collected', 'written_off')),
    account_id           text        NOT NULL,
    opened_by            text        NOT NULL,
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, receivable_id),
    UNIQUE (silo_id, opened_by, idempotency_key_hash),
    FOREIGN KEY (silo_id, account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    CHECK (collected_minor + written_off_minor <= amount_minor),
    CHECK ((status = 'open') = (collected_minor + written_off_minor < amount_minor)),
    CHECK (status <> 'written_off' OR written_off_minor > 0)
);
CREATE INDEX ecommerce_receivables_payee ON ecommerce_receivables (payee_persona_id, currency, due_at) WHERE status = 'open';
SELECT silokit_protect_table('ecommerce_receivables');

CREATE FUNCTION ecommerce_receivable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'receivables are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.receivable_id, NEW.payee_persona_id, NEW.amount_minor, NEW.currency, NEW.reason, NEW.reference_type,
        NEW.reference_id, NEW.due_at, NEW.account_id, NEW.opened_by, NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.receivable_id, OLD.payee_persona_id, OLD.amount_minor, OLD.currency, OLD.reason, OLD.reference_type,
        OLD.reference_id, OLD.due_at, OLD.account_id, OLD.opened_by, OLD.idempotency_key_hash, OLD.created_at)
        OR NEW.collected_minor < OLD.collected_minor OR NEW.written_off_minor < OLD.written_off_minor OR OLD.status <> 'open' THEN
        RAISE EXCEPTION 'a receivable is fixed; only its collection and write-off grow, while it is open' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_receivables_guard BEFORE UPDATE OR DELETE ON ecommerce_receivables
    FOR EACH ROW EXECUTE FUNCTION ecommerce_receivable_guard();
CREATE TRIGGER ecommerce_receivables_no_truncate BEFORE TRUNCATE ON ecommerce_receivables
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- What a split intent takes from receivables (rule receivable.netting), applied when the collection verifies.
CREATE TABLE ecommerce_receivable_nettings (
    silo_id            text        NOT NULL DEFAULT silokit_current_silo(),
    receivable_id      text        NOT NULL,
    payment_intent_id  text        NOT NULL,
    payee_account_id   text        NOT NULL,
    amount_minor       numeric(20) NOT NULL CHECK (amount_minor > 0),
    applied_journal_id text        NULL,
    PRIMARY KEY (receivable_id, payment_intent_id),
    FOREIGN KEY (silo_id, receivable_id) REFERENCES ecommerce_receivables (silo_id, receivable_id),
    FOREIGN KEY (silo_id, payment_intent_id) REFERENCES ecommerce_payment_intents (silo_id, payment_intent_id)
);
SELECT silokit_protect_table('ecommerce_receivable_nettings');
CREATE TRIGGER ecommerce_receivable_nettings_no_delete BEFORE DELETE ON ecommerce_receivable_nettings
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_receivable_nettings_no_truncate BEFORE TRUNCATE ON ecommerce_receivable_nettings
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Refunds of a split collection (rule split.refund): each with its allocation, never more than was paid.
CREATE TABLE ecommerce_split_refunds (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    refund_id            text        PRIMARY KEY CHECK (refund_id ~ '^rfd_[0-9A-HJKMNP-TV-Z]{26}$'),
    payment_intent_id    text        NOT NULL,
    amount_minor         numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency             text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    reason               text        NOT NULL CHECK (reason IN ('cancelled', 'rejected', 'not_delivered', 'dispute', 'other')),
    allocation           jsonb       NOT NULL,
    status               text        NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted', 'succeeded', 'failed', 'unknown')),
    provider_reference   text        NULL,
    operator_principal   text        NOT NULL,
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, operator_principal, idempotency_key_hash),
    FOREIGN KEY (silo_id, payment_intent_id) REFERENCES ecommerce_payment_intents (silo_id, payment_intent_id)
);
CREATE INDEX ecommerce_split_refunds_intent ON ecommerce_split_refunds (payment_intent_id);
SELECT silokit_protect_table('ecommerce_split_refunds');

CREATE FUNCTION ecommerce_split_refund_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    paid numeric;
    refunded numeric;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'refunds are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        SELECT amount_minor INTO paid FROM ecommerce_payment_intents WHERE payment_intent_id = NEW.payment_intent_id AND status = 'verified';
        SELECT coalesce(sum(amount_minor), 0) INTO refunded FROM ecommerce_split_refunds
            WHERE payment_intent_id = NEW.payment_intent_id AND status <> 'failed';
        IF paid IS NULL OR refunded + NEW.amount_minor > paid OR NEW.status <> 'submitted' THEN
            RAISE EXCEPTION 'a refund is of a verified collection and never more than was paid' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.refund_id, NEW.payment_intent_id, NEW.amount_minor, NEW.currency, NEW.reason, NEW.allocation, NEW.operator_principal,
        NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.refund_id, OLD.payment_intent_id, OLD.amount_minor, OLD.currency, OLD.reason, OLD.allocation,
        OLD.operator_principal, OLD.idempotency_key_hash, OLD.created_at)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference)
        OR (NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (('submitted', 'succeeded'), ('submitted', 'failed'), ('submitted', 'unknown'),
            ('unknown', 'succeeded'), ('unknown', 'failed'))) THEN
        RAISE EXCEPTION 'a refund keeps its amount and allocation and only reaches its outcome' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_split_refunds_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_split_refunds
    FOR EACH ROW EXECUTE FUNCTION ecommerce_split_refund_guard();
CREATE TRIGGER ecommerce_split_refunds_no_truncate BEFORE TRUNCATE ON ecommerce_split_refunds
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
