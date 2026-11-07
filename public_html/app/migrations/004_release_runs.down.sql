-- Rollback for 004 (manual only). Removes only the upgrade history tables; no business data.
DROP TABLE IF EXISTS schema_migration_log;
DROP TABLE IF EXISTS schema_release_runs;
DELETE FROM schema_migrations WHERE version = '004_release_runs';
