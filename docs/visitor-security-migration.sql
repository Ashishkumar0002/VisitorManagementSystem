-- Operator-reviewed migration design ONLY. Never run automatically.
-- Verify both tables use InnoDB and existing identifier types/lengths first;
-- adjust pre_registration_id to match pre_registrations.id exactly.
-- Back up privately and test on a fresh copy using dummy data before deployment.
ALTER TABLE pre_registrations
    ADD COLUMN approved_at DATETIME NULL DEFAULT NULL;
ALTER TABLE visitors
    ADD COLUMN pre_registration_id INT NULL DEFAULT NULL,
    ADD UNIQUE KEY uq_visitors_pre_registration (pre_registration_id);

-- Existing APPROVED records deliberately retain approved_at=NULL:
-- the previous workflow may already have inserted a visit. Do not mass-update
-- approved_at, create visits, or link historical visits by guessing.
-- New approval sets approved_at, and arrival creates the linked visitor once.
