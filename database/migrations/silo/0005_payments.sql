-- Payment intents and webhook events (spec 3.4.1, 6.1, 6.7; contracts payment/intent,
-- payment-intent and webhook-event machines, payment/webhook-processing-result).
--   * Intents follow the contract machine; a timeout is never a failure; amount, parties and provider
--     are fixed. Only mode 'test' exists here: live payments stay technically blocked (spec 19).
--   * Webhook events are deduplicated by provider, provider account, provider event id and event type
--     (6.10.3): only one non-duplicate record per key. Events are append-only apart from their status,
--     which follows the webhook-event machine. No raw payload is stored, only its digest.
-- Migrations only add.

CREATE TABLE ecommerce_payment_intents (
    silo_id             text        NOT NULL DEFAULT silokit_current_silo(),
    payment_intent_id   text        PRIMARY KEY CHECK (payment_intent_id ~ '^pin_[0-9A-HJKMNP-TV-Z]{26}$'),
    escrow_id           text        NOT NULL,
    order_id            text        NULL CHECK (order_id ~ '^ord_[0-9A-HJKMNP-TV-Z]{26}$'),
    amount_minor        numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency            text        NOT NULL,
    provider            text        NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_-]+$'),
    provider_account_id text        NOT NULL CHECK (provider_account_id ~ '^pac_[0-9A-HJKMNP-TV-Z]{26}$'),
    mode                text        NOT NULL CHECK (mode = 'test'),
    status              text        NOT NULL DEFAULT 'created' CHECK (status IN ('created', 'pending', 'verified', 'failed', 'cancelled', 'expired', 'unknown')),
    settlement_status   text        NOT NULL DEFAULT 'not_collected' CHECK (settlement_status IN ('not_collected', 'collected', 'settled', 'discrepancy')),
    provider_reference  text        NULL,
    verification_requested_at timestamptz NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    expires_at          timestamptz NULL,
    updated_at          timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id),
    UNIQUE (provider, provider_account_id, provider_reference)
);
SELECT silokit_protect_table('ecommerce_payment_intents');

CREATE FUNCTION ecommerce_payment_intent_guard() RETURNS trigger LANGUAGE plpgsql AS $$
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
        NEW.provider_account_id, NEW.mode, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.payment_intent_id, OLD.escrow_id, OLD.order_id, OLD.amount_minor, OLD.currency, OLD.provider,
        OLD.provider_account_id, OLD.mode, OLD.created_at)
        OR (OLD.provider_reference IS NOT NULL AND NEW.provider_reference IS DISTINCT FROM OLD.provider_reference) THEN
        RAISE EXCEPTION 'a payment intent keeps its amount, provider, account and reference' USING ERRCODE = 'check_violation';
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
CREATE TRIGGER ecommerce_payment_intents_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_payment_intents
    FOR EACH ROW EXECUTE FUNCTION ecommerce_payment_intent_guard();
CREATE TRIGGER ecommerce_payment_intents_no_truncate BEFORE TRUNCATE ON ecommerce_payment_intents
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

CREATE TABLE ecommerce_webhook_events (
    silo_id             text        NOT NULL DEFAULT silokit_current_silo(),
    webhook_event_id    bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    endpoint_ref        text        NOT NULL CHECK (endpoint_ref ~ '^whk_[0-9A-HJKMNP-TV-Z]{26}$'),
    provider            text        NOT NULL,
    provider_account_id text        NOT NULL,
    provider_event_id   text        NULL,
    event_type          text        NULL,
    payment_intent_id   text        NULL,
    payload_digest      text        NOT NULL CHECK (payload_digest ~ '^sha256:[0-9a-f]{64}$'),
    received_at         timestamptz NOT NULL,
    status              text        NOT NULL CHECK (status IN ('received', 'verified', 'quarantined', 'applied', 'duplicate_ignored', 'recorded_no_effect')),
    checks              jsonb       NOT NULL,
    quarantine_reason   text        NULL,
    financial_effect_ref text       NULL,
    CHECK ((status = 'quarantined') = (quarantine_reason IS NOT NULL)),
    CHECK (status <> 'quarantined' OR financial_effect_ref IS NULL)
);
CREATE UNIQUE INDEX ecommerce_webhook_events_dedup ON ecommerce_webhook_events (provider, provider_account_id, provider_event_id, event_type)
    WHERE status IN ('verified', 'applied', 'recorded_no_effect');
SELECT silokit_protect_table('ecommerce_webhook_events');

CREATE FUNCTION ecommerce_webhook_event_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'webhook events are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.webhook_event_id, NEW.endpoint_ref, NEW.provider, NEW.provider_account_id, NEW.provider_event_id, NEW.event_type,
        NEW.payment_intent_id, NEW.payload_digest, NEW.received_at, NEW.checks)
        IS DISTINCT FROM (OLD.silo_id, OLD.webhook_event_id, OLD.endpoint_ref, OLD.provider, OLD.provider_account_id, OLD.provider_event_id,
        OLD.event_type, OLD.payment_intent_id, OLD.payload_digest, OLD.received_at, OLD.checks)
        OR (OLD.status, NEW.status) NOT IN (('verified', 'applied'), ('verified', 'duplicate_ignored'), ('verified', 'recorded_no_effect')) THEN
        RAISE EXCEPTION 'a webhook event only moves from verified to its outcome' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_webhook_events_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_webhook_events
    FOR EACH ROW EXECUTE FUNCTION ecommerce_webhook_event_guard();
CREATE TRIGGER ecommerce_webhook_events_no_truncate BEFORE TRUNCATE ON ecommerce_webhook_events
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
