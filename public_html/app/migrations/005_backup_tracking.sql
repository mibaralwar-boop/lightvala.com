-- LIGHTHOUSE migration 005: backup history and restore-test results. ADDITIVE ONLY, re-runnable (IF NOT EXISTS).
-- backup_runs: every backup attempt (category scheduled | manual | preupgrade), result, size, offsite copy result.
-- backup_restore_tests: every automatic restore test into the isolated test database.
-- @statement-separator ;
CREATE TABLE IF NOT EXISTS backup_runs (
  id CHAR(36) NOT NULL PRIMARY KEY,
  category VARCHAR(12) NOT NULL,
  backup_name VARCHAR(120) NULL,
  status VARCHAR(10) NOT NULL,
  tables_count INT NULL,
  rows_count INT NULL,
  size_bytes BIGINT NULL,
  error_text TEXT NULL,
  offsite_status VARCHAR(12) NULL,
  offsite_error TEXT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS backup_restore_tests (
  id CHAR(36) NOT NULL PRIMARY KEY,
  backup_name VARCHAR(120) NOT NULL,
  status VARCHAR(10) NOT NULL,
  tables_count INT NULL,
  rows_count INT NULL,
  checks_json TEXT NULL,
  duration_ms INT NULL,
  error_text TEXT NULL,
  tested_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX IF NOT EXISTS ix_backup_runs_started ON backup_runs (category, started_at);
CREATE INDEX IF NOT EXISTS ix_restore_tests_at ON backup_restore_tests (tested_at);
