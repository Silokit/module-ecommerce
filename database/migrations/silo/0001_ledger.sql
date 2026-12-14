-- The Ledger (spec 6.2, 6.3, 6.8; contracts ledger/account, ledger/journal). The database enforces
-- the invariants itself, so no code path can break them:
--   * journals and lines are append-only; corrections are reversing journals, at most one each;
--   * every journal balances per currency with at least two lines, checked at COMMIT, so a partial
--     debit or credit can never be committed;
--   * lines can only be added in the transaction that created their journal;
--   * a line's currency is its account's, the account is open, and everything is in one Silo
--     (composite foreign keys, which ignore row-level security, still can't cross Silos);
--   * one journal per business transaction (spec 6.10.1).
-- Isolation comes from Core: silokit_protect_table(). Migrations only add.

-- Account purposes are a lookup table, not a CHECK (D57, as D49 did for Core's change types): a purpose
-- the contracts add is one INSERT in a later migration; none is changed or removed. Global, the same in
-- every Silo, and readable only.
CREATE TABLE ecommerce_account_purposes (
    purpose text PRIMARY KEY CHECK (purpose ~ '^[a-z][a-z_]{1,63}$')
);
INSERT INTO ecommerce_account_purposes (purpose) VALUES ('custody'), ('clearing'), ('escrow_liability'), ('payable'), ('fee_payable'),
    ('unallocated_funds'), ('reversal_receivable'), ('loss'), ('fx_clearing'), ('provider_fee_clearing'), ('other');

CREATE TABLE ecommerce_accounts (
    silo_id          text        NOT NULL DEFAULT silokit_current_silo(),
    account_id       text        PRIMARY KEY CHECK (account_id ~ '^acc_[0-9A-HJKMNP-TV-Z]{26}$'),
    code             text        NOT NULL CHECK (code ~ '^[a-z][a-z0-9_.:-]+$'),
    type             text        NOT NULL CHECK (type IN ('asset', 'liability', 'equity', 'revenue', 'expense')),
    purpose          text        NOT NULL REFERENCES ecommerce_account_purposes (purpose),
    currency         text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    owner_persona_id text        NULL CHECK (owner_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    status           text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'closed')),
    created_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, code),
    UNIQUE (silo_id, account_id, currency)
);
SELECT silokit_protect_table('ecommerce_accounts');

CREATE TABLE ecommerce_journals (
    silo_id             text        NOT NULL DEFAULT silokit_current_silo(),
    journal_id          text        PRIMARY KEY CHECK (journal_id ~ '^jnl_[0-9A-HJKMNP-TV-Z]{26}$'),
    transaction_type    text        NOT NULL CHECK (btrim(transaction_type) <> ''),
    transaction_id      text        NOT NULL CHECK (btrim(transaction_id) <> ''),
    description         text        NOT NULL,
    reverses_journal_id text        NULL UNIQUE,
    fx                  jsonb       NULL CHECK (fx IS NULL OR jsonb_typeof(fx) = 'object'),
    posted_at           timestamptz NOT NULL,
    correlation_id      text        NOT NULL CHECK (correlation_id ~ '^cor_[0-9A-HJKMNP-TV-Z]{26}$'),
    audit_id            text        NOT NULL CHECK (audit_id ~ '^aud_[0-9A-HJKMNP-TV-Z]{26}$'),
    created_xact        xid8        NOT NULL DEFAULT pg_current_xact_id(),
    UNIQUE (silo_id, journal_id),
    FOREIGN KEY (silo_id, reverses_journal_id) REFERENCES ecommerce_journals (silo_id, journal_id),
    CHECK (reverses_journal_id IS NULL OR (transaction_type = 'reversal' AND transaction_id = reverses_journal_id))
);
CREATE UNIQUE INDEX ecommerce_journals_one_per_transaction ON ecommerce_journals (silo_id, transaction_type, transaction_id)
    WHERE reverses_journal_id IS NULL;
SELECT silokit_protect_table('ecommerce_journals');

CREATE TABLE ecommerce_journal_lines (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    journal_id   text        NOT NULL,
    line_no      integer     NOT NULL CHECK (line_no >= 1),
    account_id   text        NOT NULL,
    direction    text        NOT NULL CHECK (direction IN ('debit', 'credit')),
    amount_minor numeric(20) NOT NULL CHECK (amount_minor > 0 AND amount_minor <= 999999999999999999),
    currency     text        NOT NULL,
    PRIMARY KEY (journal_id, line_no),
    FOREIGN KEY (silo_id, journal_id) REFERENCES ecommerce_journals (silo_id, journal_id),
    FOREIGN KEY (silo_id, account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency)
);
CREATE INDEX ecommerce_journal_lines_account ON ecommerce_journal_lines (account_id);
SELECT silokit_protect_table('ecommerce_journal_lines');

-- Append-only.
CREATE FUNCTION ecommerce_ledger_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'posted ledger records are never edited or deleted; post a reversing journal' USING ERRCODE = 'check_violation';
END $$;
CREATE TRIGGER ecommerce_journals_append_only BEFORE UPDATE OR DELETE ON ecommerce_journals
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_journals_no_truncate BEFORE TRUNCATE ON ecommerce_journals
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_account_purposes_append_only BEFORE UPDATE OR DELETE ON ecommerce_account_purposes
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_account_purposes_no_truncate BEFORE TRUNCATE ON ecommerce_account_purposes
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_journal_lines_append_only BEFORE UPDATE OR DELETE ON ecommerce_journal_lines
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_journal_lines_no_truncate BEFORE TRUNCATE ON ecommerce_journal_lines
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Accounts: only open -> closed; nothing else changes; never deleted.
CREATE FUNCTION ecommerce_account_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'ledger accounts are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.account_id, NEW.code, NEW.type, NEW.purpose, NEW.currency, NEW.owner_persona_id, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.account_id, OLD.code, OLD.type, OLD.purpose, OLD.currency, OLD.owner_persona_id, OLD.created_at)
        OR NOT (OLD.status = 'open' AND NEW.status = 'closed') THEN
        RAISE EXCEPTION 'a ledger account only changes from open to closed' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_accounts_guard BEFORE UPDATE OR DELETE ON ecommerce_accounts
    FOR EACH ROW EXECUTE FUNCTION ecommerce_account_guard();
CREATE TRIGGER ecommerce_accounts_no_truncate BEFORE TRUNCATE ON ecommerce_accounts
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Lines: only into a journal created in this transaction, only on an open account.
CREATE FUNCTION ecommerce_line_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM ecommerce_journals WHERE journal_id = NEW.journal_id AND created_xact = pg_current_xact_id()) THEN
        RAISE EXCEPTION 'lines can only be added while their journal is being posted' USING ERRCODE = 'check_violation';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM ecommerce_accounts WHERE account_id = NEW.account_id AND status = 'open') THEN
        RAISE EXCEPTION 'account % is not open', NEW.account_id USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_journal_lines_guard BEFORE INSERT ON ecommerce_journal_lines
    FOR EACH ROW EXECUTE FUNCTION ecommerce_line_guard();

-- Balance, checked at COMMIT for every journal: at least two lines, debits = credits per currency.
-- A reversal must not itself be reversed.
CREATE FUNCTION ecommerce_journal_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (SELECT count(*) FROM ecommerce_journal_lines WHERE journal_id = NEW.journal_id) < 2 THEN
        RAISE EXCEPTION 'journal % needs at least two lines', NEW.journal_id USING ERRCODE = 'check_violation';
    END IF;
    IF EXISTS (SELECT 1 FROM ecommerce_journal_lines WHERE journal_id = NEW.journal_id GROUP BY currency
               HAVING sum(CASE direction WHEN 'debit' THEN amount_minor ELSE -amount_minor END) <> 0) THEN
        RAISE EXCEPTION 'journal % does not balance per currency', NEW.journal_id USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.reverses_journal_id IS NOT NULL AND EXISTS (
        SELECT 1 FROM ecommerce_journals WHERE journal_id = NEW.reverses_journal_id AND reverses_journal_id IS NOT NULL) THEN
        RAISE EXCEPTION 'a reversal is not reversed; post a new journal' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_journals_balanced AFTER INSERT ON ecommerce_journals
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_journal_balanced();
