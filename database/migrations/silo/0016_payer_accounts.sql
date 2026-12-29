-- Linked payer accounts (D75, amendment v12.1.40, contracts payment 0.6.0). A PERSONA's link to an account they hold
-- at a provider, which they pay from. The money and the balance stay at the provider: no balance is ever stored here.
-- The database keeps:
--   * payer accounts follow payer-account.v1 (linking -> linked | refused; linked -> unlinked), and keep their owner;
--   * at most one linked account per PERSONA and provider;
--   * the provider's reference for the link only while it is linked;
--   * an intent's payer account fixed once made.

CREATE TABLE ecommerce_payer_accounts (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    payer_account_id     text        PRIMARY KEY CHECK (payer_account_id ~ '^pyr_[0-9A-HJKMNP-TV-Z]{26}$'),
    persona_id           text        NOT NULL CHECK (persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    provider             text        NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_-]+$'),
    provider_account_id  text        NOT NULL CHECK (provider_account_id ~ '^pac_[0-9A-HJKMNP-TV-Z]{26}$'),
    -- The provider's own reference for the consent it is asked for, then for the linked account. Usable only with the
    -- platform's provider credentials (as a payee account's provider_code); never returned; cleared once unlinked.
    link_reference       text        NULL CHECK (char_length(link_reference) BETWEEN 1 AND 200),
    provider_ref         text        NULL CHECK (char_length(provider_ref) BETWEEN 1 AND 200),
    display              text        NOT NULL CHECK (char_length(display) BETWEEN 1 AND 80),
    status               text        NOT NULL CHECK (status IN ('linking', 'linked', 'refused', 'unlinked')),
    person_principal     text        NOT NULL,
    idempotency_key_hash text        NOT NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$'),
    created_at           timestamptz NOT NULL DEFAULT now(),
    linked_at            timestamptz NULL,
    unlinked_at          timestamptz NULL,
    UNIQUE (silo_id, payer_account_id),
    UNIQUE (silo_id, person_principal, idempotency_key_hash),
    CHECK (status <> 'linked' OR (provider_ref IS NOT NULL AND linked_at IS NOT NULL AND unlinked_at IS NULL)),
    CHECK (status <> 'unlinked' OR (provider_ref IS NULL AND unlinked_at IS NOT NULL)),
    CHECK (status NOT IN ('linking', 'refused') OR (linked_at IS NULL AND unlinked_at IS NULL))
);
CREATE UNIQUE INDEX ecommerce_payer_accounts_one_linked ON ecommerce_payer_accounts (silo_id, persona_id, provider) WHERE status = 'linked';
CREATE INDEX ecommerce_payer_accounts_persona ON ecommerce_payer_accounts (persona_id, created_at DESC);
SELECT silokit_protect_table('ecommerce_payer_accounts');

CREATE FUNCTION ecommerce_payer_account_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'payer accounts are never deleted; unlink them' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.payer_account_id, NEW.persona_id, NEW.provider, NEW.provider_account_id, NEW.person_principal,
        NEW.idempotency_key_hash, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payer_account_id, OLD.persona_id, OLD.provider, OLD.provider_account_id, OLD.person_principal,
        OLD.idempotency_key_hash, OLD.created_at)
        OR (NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (('linking', 'linked'), ('linking', 'refused'), ('linked', 'unlinked')))
        OR (OLD.status IN ('refused', 'unlinked') AND (NEW.status, NEW.provider_ref, NEW.linked_at, NEW.unlinked_at)
            IS DISTINCT FROM (OLD.status, OLD.provider_ref, OLD.linked_at, OLD.unlinked_at))
        OR (NEW.link_reference IS NOT NULL AND NEW.link_reference IS DISTINCT FROM OLD.link_reference)
        OR (OLD.provider_ref IS NOT NULL AND NEW.provider_ref IS DISTINCT FROM OLD.provider_ref AND NOT (NEW.status = 'unlinked' AND NEW.provider_ref IS NULL)) THEN
        RAISE EXCEPTION 'a payer account keeps its owner and provider, and moves only forward' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_payer_accounts_guard BEFORE UPDATE OR DELETE ON ecommerce_payer_accounts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payer_account_guard();
CREATE TRIGGER ecommerce_payer_accounts_no_truncate BEFORE TRUNCATE ON ecommerce_payer_accounts
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- An intent collected from a payer account (P4) names it, and keeps it.
ALTER TABLE ecommerce_payment_intents ADD COLUMN payer_account_id text NULL;
ALTER TABLE ecommerce_payment_intents ADD CONSTRAINT ecommerce_payment_intents_payer_account
    FOREIGN KEY (silo_id, payer_account_id) REFERENCES ecommerce_payer_accounts (silo_id, payer_account_id);
ALTER TABLE ecommerce_payment_intents ADD CONSTRAINT ecommerce_payment_intents_payer_for_service
    CHECK (payer_account_id IS NULL OR service_ref_type IS NOT NULL);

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
        NEW.idempotency_key_hash, NEW.payer_account_id)
        IS DISTINCT FROM (OLD.silo_id, OLD.payment_intent_id, OLD.escrow_id, OLD.order_id, OLD.amount_minor, OLD.currency, OLD.provider,
        OLD.provider_account_id, OLD.mode, OLD.created_at, OLD.service_ref_type, OLD.service_ref_id, OLD.split, OLD.operator_principal,
        OLD.idempotency_key_hash, OLD.payer_account_id)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference) THEN
        RAISE EXCEPTION 'a payment intent keeps its amount, provider, account, split, payer account and reference' USING ERRCODE = 'check_violation';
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
