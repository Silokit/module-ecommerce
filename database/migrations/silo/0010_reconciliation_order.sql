-- The order reconciliation runs were recorded in. Two runs can complete at the same instant; "the
-- latest run" must still be unambiguous. Migrations only add.
ALTER TABLE ecommerce_reconciliation_runs ADD COLUMN recorded_seq bigint GENERATED ALWAYS AS IDENTITY;
CREATE INDEX ecommerce_reconciliation_runs_latest ON ecommerce_reconciliation_runs (type, recorded_seq DESC);
