-- LIGHTHOUSE migration 003: employee profile details for Staff & Labour management. ADDITIVE ONLY.
-- Adds nullable/defaulted columns to workers; nothing is dropped, renamed or rewritten. Existing rows keep their data.
-- staff_type = job category / skill group (Electrician, Driver, ...). It is NOT a login role (roles stay ADMIN/MANAGER/LABOUR).
-- @statement-separator ;
ALTER TABLE workers ADD COLUMN staff_type VARCHAR(30) NULL, ADD COLUMN skills_json TEXT NULL, ADD COLUMN display_name VARCHAR(120) NULL, ADD COLUMN joined_on DATE NULL, ADD COLUMN notes VARCHAR(500) NULL, ADD COLUMN shift_preference VARCHAR(10) NULL, ADD COLUMN pickup_available SMALLINT NOT NULL DEFAULT 0, ADD COLUMN updated_at DATETIME NULL, ADD COLUMN deactivated_at DATETIME NULL;
CREATE INDEX ix_workers_tenant_type ON workers (tenant_id, staff_type);
