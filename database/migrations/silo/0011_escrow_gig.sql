-- contracts 0.3.0 escrow.gig_id: an escrow pays for one order or one gig, never both (rule
-- gig.release-binding). Migrations only add.
ALTER TABLE ecommerce_escrows ADD COLUMN gig_id text NULL CHECK (gig_id ~ '^gig_[0-9A-HJKMNP-TV-Z]{26}$');
ALTER TABLE ecommerce_escrows ADD CONSTRAINT ecommerce_escrows_one_purpose CHECK (order_id IS NULL OR gig_id IS NULL);

-- An escrow's gig is part of its identity, like its order and parties: it never changes once set.
CREATE FUNCTION ecommerce_escrow_gig_fixed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.gig_id IS DISTINCT FROM OLD.gig_id THEN
        RAISE EXCEPTION 'an escrow keeps the gig it pays for' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_escrows_gig_fixed BEFORE UPDATE ON ecommerce_escrows
    FOR EACH ROW EXECUTE FUNCTION ecommerce_escrow_gig_fixed();
