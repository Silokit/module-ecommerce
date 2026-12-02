-- Idempotent order placement (proof test PT04). An order may carry the hash of its idempotency key and
-- of its canonical request: one order per buyer and key, and both are fixed once set.
-- Migrations only add.
ALTER TABLE ecommerce_orders ADD COLUMN idempotency_key_hash text NULL CHECK (idempotency_key_hash ~ '^sha256:[0-9a-f]{64}$');
ALTER TABLE ecommerce_orders ADD COLUMN request_hash text NULL CHECK (request_hash ~ '^sha256:[0-9a-f]{64}$');
CREATE UNIQUE INDEX ecommerce_orders_one_per_key ON ecommerce_orders (buyer_persona_id, idempotency_key_hash) WHERE idempotency_key_hash IS NOT NULL;

CREATE FUNCTION ecommerce_order_keys_fixed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.idempotency_key_hash, NEW.request_hash) IS DISTINCT FROM (OLD.idempotency_key_hash, OLD.request_hash) THEN
        RAISE EXCEPTION 'an order keeps its idempotency key and request' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_orders_keys_fixed BEFORE UPDATE ON ecommerce_orders
    FOR EACH ROW EXECUTE FUNCTION ecommerce_order_keys_fixed();
