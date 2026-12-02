-- Products and orders (contracts order/product, order/order, order/line, order machine).
--   * Prices come from products; each line total = quantity x unit price; the order total = the sum
--     of its lines, checked at COMMIT; lines are written only with their order and never change.
--   * Orders follow the contract machine, the version goes up by one per change, buyer and seller
--     differ, and an order becomes paid only when its escrow holds the verified total.
-- Migrations only add.

CREATE TABLE ecommerce_products (
    silo_id     text        NOT NULL DEFAULT silokit_current_silo(),
    product_id  text        PRIMARY KEY CHECK (product_id ~ '^prd_[0-9A-HJKMNP-TV-Z]{26}$'),
    name        text        NOT NULL CHECK (btrim(name) <> '' AND char_length(name) <= 200),
    price_minor numeric(20) NOT NULL CHECK (price_minor > 0),
    currency    text        NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    status      text        NOT NULL DEFAULT 'active' CHECK (status IN ('draft', 'active', 'archived')),
    version     integer     NOT NULL DEFAULT 1 CHECK (version >= 1),
    created_at  timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, product_id)
);
SELECT silokit_protect_table('ecommerce_products');
CREATE TRIGGER ecommerce_products_no_delete BEFORE DELETE ON ecommerce_products
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();

CREATE TABLE ecommerce_orders (
    silo_id           text        NOT NULL DEFAULT silokit_current_silo(),
    order_id          text        PRIMARY KEY CHECK (order_id ~ '^ord_[0-9A-HJKMNP-TV-Z]{26}$'),
    buyer_persona_id  text        NOT NULL CHECK (buyer_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    seller_persona_id text        NOT NULL CHECK (seller_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    total_minor       numeric(20) NOT NULL CHECK (total_minor > 0),
    currency          text        NOT NULL,
    status            text        NOT NULL DEFAULT 'created' CHECK (status IN ('created', 'awaiting_payment', 'paid', 'shipped', 'delivered',
                          'confirmed', 'completed', 'cancelled')),
    version           integer     NOT NULL DEFAULT 1 CHECK (version >= 1),
    escrow_id         text        NULL,
    created_xact      xid8        NOT NULL DEFAULT pg_current_xact_id(),
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, order_id),
    UNIQUE (escrow_id),
    CHECK (buyer_persona_id <> seller_persona_id),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id)
);
SELECT silokit_protect_table('ecommerce_orders');

CREATE TABLE ecommerce_order_lines (
    silo_id          text        NOT NULL DEFAULT silokit_current_silo(),
    order_id         text        NOT NULL,
    line_no          integer     NOT NULL CHECK (line_no >= 1),
    product_id       text        NOT NULL,
    quantity         integer     NOT NULL CHECK (quantity BETWEEN 1 AND 100000),
    unit_price_minor numeric(20) NOT NULL CHECK (unit_price_minor > 0),
    line_total_minor numeric(20) NOT NULL CHECK (line_total_minor = unit_price_minor * quantity),
    currency         text        NOT NULL,
    PRIMARY KEY (order_id, line_no),
    FOREIGN KEY (silo_id, order_id) REFERENCES ecommerce_orders (silo_id, order_id),
    FOREIGN KEY (silo_id, product_id) REFERENCES ecommerce_products (silo_id, product_id)
);
SELECT silokit_protect_table('ecommerce_order_lines');
CREATE TRIGGER ecommerce_order_lines_append_only BEFORE UPDATE OR DELETE ON ecommerce_order_lines
    FOR EACH ROW EXECUTE FUNCTION ecommerce_ledger_append_only();
CREATE TRIGGER ecommerce_order_lines_no_truncate BEFORE TRUNCATE ON ecommerce_order_lines
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

CREATE FUNCTION ecommerce_order_line_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM ecommerce_orders WHERE order_id = NEW.order_id AND created_xact = pg_current_xact_id()
                   AND currency = NEW.currency AND status = 'created') THEN
        RAISE EXCEPTION 'order lines are written only with their order, in its currency' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_order_lines_guard BEFORE INSERT ON ecommerce_order_lines
    FOR EACH ROW EXECUTE FUNCTION ecommerce_order_line_guard();

CREATE FUNCTION ecommerce_order_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e ecommerce_escrows%ROWTYPE;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'orders are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'created' OR NEW.version <> 1 OR NEW.escrow_id IS NOT NULL THEN
            RAISE EXCEPTION 'an order starts created, at version 1, without an escrow' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.order_id, NEW.buyer_persona_id, NEW.seller_persona_id, NEW.total_minor, NEW.currency, NEW.created_xact, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.order_id, OLD.buyer_persona_id, OLD.seller_persona_id, OLD.total_minor, OLD.currency, OLD.created_xact, OLD.created_at)
        OR (OLD.escrow_id IS NOT NULL AND NEW.escrow_id IS DISTINCT FROM OLD.escrow_id) THEN
        RAISE EXCEPTION 'an order keeps its parties, total and escrow' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.version <> OLD.version + 1 THEN
        RAISE EXCEPTION 'order version must go up by one' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('created', 'awaiting_payment'), ('created', 'cancelled'), ('awaiting_payment', 'cancelled'), ('awaiting_payment', 'paid'),
        ('paid', 'delivered'), ('paid', 'shipped'), ('shipped', 'delivered'), ('shipped', 'cancelled'), ('delivered', 'confirmed'),
        ('confirmed', 'completed'), ('paid', 'cancelled'), ('delivered', 'cancelled'), ('confirmed', 'cancelled')) THEN
        RAISE EXCEPTION 'order % -> % is not a contract transition', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status = 'awaiting_payment' AND NEW.escrow_id IS NULL THEN
        RAISE EXCEPTION 'checkout needs the order''s escrow' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status = 'paid' AND OLD.status <> 'paid' THEN
        SELECT * INTO e FROM ecommerce_escrows WHERE escrow_id = NEW.escrow_id;
        IF e.escrow_id IS NULL OR e.order_id IS DISTINCT FROM NEW.order_id OR e.funded <> NEW.total_minor OR e.currency <> NEW.currency
           OR e.state <> 'HELD' THEN
            RAISE EXCEPTION 'an order is paid only when its escrow holds the verified total' USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_orders_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_orders
    FOR EACH ROW EXECUTE FUNCTION ecommerce_order_guard();
CREATE TRIGGER ecommerce_orders_no_truncate BEFORE TRUNCATE ON ecommerce_orders
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();

-- At COMMIT: the total is the sum of the lines, and there is at least one line.
CREATE FUNCTION ecommerce_order_total_matches() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE o ecommerce_orders%ROWTYPE; lines_total numeric; lines integer;
BEGIN
    SELECT * INTO o FROM ecommerce_orders WHERE order_id = NEW.order_id;
    SELECT COALESCE(sum(line_total_minor), 0), count(*) INTO lines_total, lines FROM ecommerce_order_lines WHERE order_id = NEW.order_id;
    IF lines < 1 OR lines_total <> o.total_minor THEN
        RAISE EXCEPTION 'order % total % does not equal its lines (%)', o.order_id, o.total_minor, lines_total USING ERRCODE = 'check_violation';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ecommerce_orders_total_matches AFTER INSERT ON ecommerce_orders
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION ecommerce_order_total_matches();
