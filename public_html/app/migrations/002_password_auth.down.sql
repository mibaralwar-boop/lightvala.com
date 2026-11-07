-- Rollback for 002 (manual only; never run by installer or migrate). Removes password columns — take a backup first.
DROP TABLE IF EXISTS install_state;
ALTER TABLE users DROP COLUMN secret_hash, DROP COLUMN failed_logins, DROP COLUMN locked_until, DROP COLUMN must_change_secret, DROP COLUMN secret_changed_at;
ALTER TABLE schema_migrations DROP COLUMN checksum;
DELETE FROM schema_migrations WHERE version = '002_password_auth';
