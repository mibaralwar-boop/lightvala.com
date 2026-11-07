-- LIGHTHOUSE migration 004: release/upgrade history. ADDITIVE ONLY, safe to re-run (IF NOT EXISTS).
-- schema_release_runs: one row per automatic upgrade run (who/what/backup/health/result).
-- schema_migration_log: one row per migration attempt (STARTED → APPLIED | FAILED, duration, error).
-- @statement-separator ;
CREATE TABLE IF NOT EXISTS schema_release_runs (
  id CHAR(36) NOT NULL PRIMARY KEY,
  release_version VARCHAR(60) NULL,
  release_commit VARCHAR(64) NULL,
  trigger_source VARCHAR(20) NOT NULL,
  status VARCHAR(12) NOT NULL,
  from_version VARCHAR(80) NULL,
  to_version VARCHAR(80) NULL,
  applied_json TEXT NULL,
  backup_name VARCHAR(120) NULL,
  backup_verified SMALLINT NOT NULL DEFAULT 0,
  backup_rows INT NULL,
  health_json TEXT NULL,
  error_text TEXT NULL,
  log_file VARCHAR(160) NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS schema_migration_log (
  id CHAR(36) NOT NULL PRIMARY KEY,
  run_id CHAR(36) NULL,
  version VARCHAR(80) NOT NULL,
  checksum CHAR(64) NOT NULL,
  status VARCHAR(10) NOT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  duration_ms INT NULL,
  error_text TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX IF NOT EXISTS ix_release_runs_started ON schema_release_runs (started_at);
CREATE INDEX IF NOT EXISTS ix_migration_log_version ON schema_migration_log (version, started_at);
