-- LIGHTHOUSE migration 002: replace OTP login with password (staff) / PIN (labour) login. ADDITIVE ONLY.
-- No existing column or table is dropped. The OTP tables from 001 stay in place, unused, so no data is removed.
-- @statement-separator ;
ALTER TABLE schema_migrations ADD COLUMN checksum CHAR(64) NULL;
ALTER TABLE users ADD COLUMN secret_hash VARCHAR(255) NULL, ADD COLUMN failed_logins INT NOT NULL DEFAULT 0, ADD COLUMN locked_until DATETIME NULL, ADD COLUMN must_change_secret SMALLINT NOT NULL DEFAULT 1, ADD COLUMN secret_changed_at DATETIME NULL;
CREATE TABLE install_state (
  id SMALLINT NOT NULL PRIMARY KEY,
  installed_at DATETIME NOT NULL,
  installed_by VARCHAR(190) NOT NULL,
  protection_check_json TEXT NULL,
  last_protection_ok_at DATETIME NULL,
  last_protection_fail_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
