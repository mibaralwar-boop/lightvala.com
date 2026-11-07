-- Rollback for 003 (manual only; never run by installer or migrate). Take an encrypted backup first.
DROP INDEX ix_workers_tenant_type ON workers;
ALTER TABLE workers DROP COLUMN staff_type, DROP COLUMN skills_json, DROP COLUMN display_name, DROP COLUMN joined_on, DROP COLUMN notes, DROP COLUMN shift_preference, DROP COLUMN pickup_available, DROP COLUMN updated_at, DROP COLUMN deactivated_at;
DELETE FROM schema_migrations WHERE version = '003_staff_profiles';
