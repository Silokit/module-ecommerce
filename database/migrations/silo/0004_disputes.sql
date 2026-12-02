-- Disputes (spec 6.5.1, 6.5.6; contracts escrow/dispute, F9 withdrawal). An in-escrow dispute moves
-- its escrow (DISPUTED, RESOLUTION_PENDING, back to HELD or on to settlement); a post-release case is
-- linked to a released escrow and never changes it. At most one in-escrow dispute is open per escrow.
-- Status moves only forward; the parties, reason and outcome are fixed once set; never deleted.
-- Migrations only add.

CREATE TABLE ecommerce_disputes (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    dispute_id           text        PRIMARY KEY CHECK (dispute_id ~ '^dsp_[0-9A-HJKMNP-TV-Z]{26}$'),
    escrow_id            text        NOT NULL,
    case_type            text        NOT NULL CHECK (case_type IN ('in_escrow', 'post_release')),
    raised_by_persona_id text        NOT NULL CHECK (raised_by_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    reason               text        NOT NULL CHECK (btrim(reason) <> '' AND char_length(reason) <= 2000),
    status               text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'under_resolution', 'resolved', 'withdrawn')),
    resolution           jsonb       NULL,
    withdrawal           jsonb       NULL,
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (silo_id, escrow_id) REFERENCES ecommerce_escrows (silo_id, escrow_id),
    CHECK ((status = 'resolved') = (resolution IS NOT NULL)),
    CHECK ((status = 'withdrawn') = (withdrawal IS NOT NULL))
);
CREATE UNIQUE INDEX ecommerce_disputes_one_open_per_escrow ON ecommerce_disputes (escrow_id)
    WHERE case_type = 'in_escrow' AND status IN ('open', 'under_resolution');
SELECT silokit_protect_table('ecommerce_disputes');

CREATE FUNCTION ecommerce_dispute_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'disputes are never deleted' USING ERRCODE = 'check_violation';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN
            RAISE EXCEPTION 'a dispute starts open' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF (NEW.silo_id, NEW.dispute_id, NEW.escrow_id, NEW.case_type, NEW.raised_by_persona_id, NEW.reason, NEW.created_at)
        IS DISTINCT FROM (OLD.silo_id, OLD.dispute_id, OLD.escrow_id, OLD.case_type, OLD.raised_by_persona_id, OLD.reason, OLD.created_at) THEN
        RAISE EXCEPTION 'a dispute keeps its escrow, parties and reason' USING ERRCODE = 'check_violation';
    END IF;
    IF (OLD.status, NEW.status) NOT IN (('open', 'under_resolution'), ('under_resolution', 'resolved'), ('open', 'withdrawn'), ('under_resolution', 'withdrawn')) THEN
        RAISE EXCEPTION 'dispute % -> % is not allowed', OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER ecommerce_disputes_guard BEFORE INSERT OR UPDATE OR DELETE ON ecommerce_disputes
    FOR EACH ROW EXECUTE FUNCTION ecommerce_dispute_guard();
CREATE TRIGGER ecommerce_disputes_no_truncate BEFORE TRUNCATE ON ecommerce_disputes
    FOR EACH STATEMENT EXECUTE FUNCTION ecommerce_ledger_append_only();
