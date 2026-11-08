-- Rollback for 005 (manual only). Removes backup history tables only; backup files are untouched.
DROP TABLE IF EXISTS backup_restore_tests;
DROP TABLE IF EXISTS backup_runs;
DELETE FROM schema_migrations WHERE version = '005_backup_tracking';
