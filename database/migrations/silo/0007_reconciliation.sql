-- Reconciliation runs (spec 6.4, 12.2.2; contracts payment/reconciliation-run). Recorded when a run
-- completes, with every discrepancy it found; never edited or deleted. Migrations only add.
CREATE TABLE ecommerce_reconciliation_runs (
    silo_id           text        NOT NULL DEFAULT silokit_current_silo(),
    reconciliation_id text        PRIMARY KEY CHECK (reconciliation_id ~ '^rcn_[0-9A-HJKMNP-TV-Z]{26}$'),
    type              text        NOT NULL CHECK (type IN ('ledger_integrity', 'wallet_projection', 'provider', 'escrow', 'idempotency', 'outbox')),
    status            text        NOT NULL CHECK (status IN ('passed', 'failed')),
    started_at        timestamptz NOT NULL,
    completed_at      timestamptz NOT NULL CHECK (completed_at >= started_at),
    discrepancies     jsonb       NOT NULL CHECK (jsonb_typeof(discrepancies) = 'array'),
    CHECK ((status = 'passed') = (jsonb_array_length(discrepancies) = 0))
);
CREATE INDEX ecommerce_reconciliation_runs_type ON ecommerce_reconciliation_runs (type, completed_at);
SELECT silokit_protect_table('ecommerce_reconciliation_runs');
CREATE TRIGGER ecommerce_reconciliation_runs_append_only BEFORE UPDATE OR DELETE ON ecommerce_reconciliation_runs
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_reconciliation_runs_no_truncate BEFORE TRUNCATE ON ecommerce_reconciliation_runs
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
