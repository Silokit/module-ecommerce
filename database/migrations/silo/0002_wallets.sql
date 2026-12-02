-- Wallets (spec 6.4, 6.9; contracts wallet/projection, wallet/reservation,
-- wallet/authorization-balance). A wallet is two Ledger accounts owned by a persona: available and
-- reserved. The Ledger stays authoritative:
--   * the authorization balance (the row locked when spending) changes ONLY through Ledger postings,
--     by trigger, in the same transaction; a direct UPDATE is refused;
--   * spendable can never go below zero, so concurrent spending can't overdraw (proof test PT15),
--     even from code that forgot to lock;
--   * reservations move only active -> consumed | released, each with its own journal.
-- blocked and shortfall stay zero until F3 (chargebacks) is decided. Migrations only add.

CREATE TABLE ecommerce_wallets (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    wallet_id            text        PRIMARY KEY CHECK (wallet_id ~ '^wal_[0-9A-HJKMNP-TV-Z]{26}$'),
    owner_persona_id     text        NOT NULL CHECK (owner_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    currency             text        NOT NULL,
    available_account_id text        NOT NULL UNIQUE,
    reserved_account_id  text        NOT NULL UNIQUE,
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, owner_persona_id, currency),
    UNIQUE (silo_id, wallet_id),
    FOREIGN KEY (silo_id, available_account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    FOREIGN KEY (silo_id, reserved_account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency),
    CHECK (available_account_id <> reserved_account_id)
);
SELECT silokit_protect_table('ecommerce_wallets');

CREATE TABLE ecommerce_authorization_balances (
    silo_id         text        NOT NULL DEFAULT silokit_current_silo(),
    account_id      text        PRIMARY KEY,
    currency        text        NOT NULL,
    spendable       numeric(20) NOT NULL DEFAULT 0 CHECK (spendable >= 0),
    blocked         numeric(20) NOT NULL DEFAULT 0 CHECK (blocked = 0),
    shortfall       numeric(20) NOT NULL DEFAULT 0 CHECK (shortfall = 0),
    ledger_position bigint      NOT NULL DEFAULT 0 CHECK (ledger_position >= 0),
    FOREIGN KEY (silo_id, account_id, currency) REFERENCES ecommerce_accounts (silo_id, account_id, currency)
);
SELECT silokit_protect_table('ecommerce_authorization_balances');

CREATE TABLE ecommerce_reservations (
    silo_id            text        NOT NULL DEFAULT silokit_current_silo(),
    operation_id       text        PRIMARY KEY CHECK (operation_id ~ '^opr_[0-9A-HJKMNP-TV-Z]{26}$'),
    wallet_id          text        NOT NULL,
    amount_minor       numeric(20) NOT NULL CHECK (amount_minor > 0),
    currency           text        NOT NULL,
    status             text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'consumed', 'released')),
    journal_id         text        NOT NULL UNIQUE,
    settled_journal_id text        NULL UNIQUE,
    created_at         timestamptz NOT NULL DEFAULT now(),
    settled_at         timestamptz NULL,
    FOREIGN KEY (silo_id, wallet_id) REFERENCES ecommerce_wallets (silo_id, wallet_id),
    FOREIGN KEY (silo_id, journal_id) REFERENCES ecommerce_journals (silo_id, journal_id),
    FOREIGN KEY (silo_id, settled_journal_id) REFERENCES ecommerce_journals (silo_id, journal_id),
    CHECK ((status = 'active') = (settled_journal_id IS NULL AND settled_at IS NULL))
);
CREATE INDEX ecommerce_reservations_wallet ON ecommerce_reservations (wallet_id) WHERE status = 'active';
SELECT silokit_protect_table('ecommerce_reservations');

-- Wallets never change or disappear.
CREATE TRIGGER ecommerce_wallets_append_only BEFORE UPDATE OR DELETE ON ecommerce_wallets
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_wallets_no_truncate BEFORE TRUNCATE ON ecommerce_wallets
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Authorization balances: created empty for an account with no postings, then changed only by the
-- Ledger trigger below (trigger depth > 1), never deleted.
CREATE FUNCTION ecommerce_authorization_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'authorization balances are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.spendable <> 0 OR NEW.ledger_position <> 0
           OR EXISTS (SELECT 1 FROM ecommerce_journal_lines WHERE account_id = NEW.account_id) THEN
            RAISE EXCEPTION 'an authorization balance starts empty, before any posting' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'authorization balances change only through Ledger postings' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.silo_id, NEW.account_id, NEW.currency) IS DISTINCT FROM (OLD.silo_id, OLD.account_id, OLD.currency) THEN
        RAISE EXCEPTION 'an authorization balance keeps its account' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_authorization_balances_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_authorization_balances
    FOR EACH ROW EXECUTE FUNCTION ecommerce_authorization_guard();
CREATE TRIGGER ecommerce_authorization_balances_no_truncate BEFORE TRUNCATE ON ecommerce_authorization_balances
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- Every posted line moves its account's authorization balance in the same transaction. Wallet
-- accounts are liabilities: a credit adds to spendable, a debit takes from it (and may not overdraw).
CREATE FUNCTION ecommerce_authorization_follow_ledger() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE ecommerce_authorization_balances
       SET spendable = spendable + CASE NEW.direction WHEN 'credit' THEN NEW.amount_minor ELSE -NEW.amount_minor END,
           ledger_position = ledger_position + 1
     WHERE account_id = NEW.account_id;
    RETURN NULL;
END $$;
CREATE TRIGGER ecommerce_journal_lines_authorization AFTER INSERT ON ecommerce_journal_lines
    FOR EACH ROW EXECUTE FUNCTION ecommerce_authorization_follow_ledger();

-- Reservations: active -> consumed | released, once; nothing else changes; never deleted.
CREATE FUNCTION ecommerce_reservation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'reservations are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'active' THEN
            RAISE EXCEPTION 'a reservation starts active' USING ERRCODE = 'check_violation';
        END IF;
        -- Its journal is this operation's reservation, posted now, moving this amount out of this
        -- wallet's available account.
        IF NOT EXISTS (
            SELECT 1 FROM ecommerce_journals j
              JOIN ecommerce_journal_lines l ON l.journal_id = j.journal_id AND l.direction = 'debit'
              JOIN ecommerce_wallets w ON w.wallet_id = NEW.wallet_id AND w.available_account_id = l.account_id
             WHERE j.journal_id = NEW.journal_id AND j.transaction_type = 'reservation' AND j.transaction_id = NEW.operation_id
               AND j.created_xact = pg_current_xact_id() AND l.amount_minor = NEW.amount_minor AND l.currency = NEW.currency) THEN
            RAISE EXCEPTION 'a reservation needs its own reserving journal' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.operation_id, NEW.wallet_id, NEW.amount_minor, NEW.currency, NEW.journal_id, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.operation_id, OLD.wallet_id, OLD.amount_minor, OLD.currency, OLD.journal_id, OLD.created_at)
        OR OLD.status <> 'active' OR NEW.status NOT IN ('consumed', 'released') THEN
        RAISE EXCEPTION 'a reservation only settles once, from active' USING ERRCODE = 'check_violation';
    END IF;
    -- Settling needs the matching journal, posted now, taking this amount out of the reserved account.
    IF NOT EXISTS (
        SELECT 1 FROM ecommerce_journals j
          JOIN ecommerce_journal_lines l ON l.journal_id = j.journal_id AND l.direction = 'debit'
          JOIN ecommerce_wallets w ON w.wallet_id = NEW.wallet_id AND w.reserved_account_id = l.account_id
         WHERE j.journal_id = NEW.settled_journal_id AND j.transaction_id = NEW.operation_id
           AND j.transaction_type = CASE NEW.status WHEN 'released' THEN 'reservation_release' ELSE 'reservation_consume' END
           AND j.created_xact = pg_current_xact_id() AND l.amount_minor = NEW.amount_minor) THEN
        RAISE EXCEPTION 'a settled reservation needs its own settling journal' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_reservations_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_reservations
    FOR EACH ROW EXECUTE FUNCTION ecommerce_reservation_guard();
CREATE TRIGGER ecommerce_reservations_no_truncate BEFORE TRUNCATE ON ecommerce_reservations
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
