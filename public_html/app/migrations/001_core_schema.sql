-- LIGHTHOUSE SaaS — Migration 001: core schema
-- Target: MariaDB 10.6+ / 11.x (Hostinger shared hosting), InnoDB, utf8mb4.
-- Portable subset rules (so the same file can be mechanically translated for CI on other engines):
--   * IDs are CHAR(36) UUIDs generated in PHP; timestamps are UTC DATETIME written by PHP.
--   * Money is BIGINT paise (integer minor units). Never FLOAT/DOUBLE for rupees.
--   * Secondary indexes are separate CREATE INDEX statements; uniques are named CONSTRAINTs.
--   * "One active row per X" uses a nullable *_active flag column (1 or NULL) inside a UNIQUE key,
--     because MariaDB has no partial indexes. NULLs never collide.
--   * Every tenant-owned table has tenant_id; the PHP layer always filters by the session's tenant.
-- @statement-separator ;

CREATE TABLE schema_migrations (
  version VARCHAR(64) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- platform control plane
CREATE TABLE plans (
  id CHAR(36) NOT NULL PRIMARY KEY,
  code VARCHAR(40) NOT NULL,
  name VARCHAR(120) NOT NULL,
  entitlements_json TEXT NOT NULL,
  price_paise BIGINT NULL,
  trial_days INT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_plans_code UNIQUE (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tenants (
  id CHAR(36) NOT NULL PRIMARY KEY,
  slug VARCHAR(60) NOT NULL,
  name_hi VARCHAR(160) NOT NULL,
  name_en VARCHAR(160) NOT NULL,
  branding_json TEXT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
  status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  plan_id CHAR(36) NULL,
  trial_ends_at DATETIME NULL,
  service_expires_at DATETIME NULL,
  settings_json TEXT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_tenants_slug UNIQUE (slug),
  CONSTRAINT fk_tenants_plan FOREIGN KEY (plan_id) REFERENCES plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_admins (
  id CHAR(36) NOT NULL PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_platform_admins_email UNIQUE (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_sessions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  platform_admin_id CHAR(36) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_platform_sessions_token UNIQUE (token_hash),
  CONSTRAINT fk_psess_admin FOREIGN KEY (platform_admin_id) REFERENCES platform_admins(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- people, identity, devices
CREATE TABLE workers (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(30) NOT NULL,
  name_hi VARCHAR(120) NOT NULL,
  name_en VARCHAR(120) NULL,
  phone VARCHAR(20) NULL,
  phone_type VARCHAR(12) NOT NULL DEFAULT 'SMARTPHONE',
  category VARCHAR(12) NOT NULL DEFAULT 'PERMANENT',
  photo_media_id CHAR(36) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_workers_code UNIQUE (tenant_id, code),
  CONSTRAINT fk_workers_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_workers_tenant_status ON workers (tenant_id, status, category);
CREATE INDEX ix_workers_tenant_phone ON workers (tenant_id, phone);

CREATE TABLE worker_rates (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  rate_paise BIGINT NOT NULL,
  effective_from DATE NOT NULL,
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_wrates_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT ck_wrates_positive CHECK (rate_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_wrates_worker ON worker_rates (tenant_id, worker_id, effective_from);

CREATE TABLE users (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  name VARCHAR(120) NOT NULL,
  role VARCHAR(10) NOT NULL,
  capabilities_json TEXT NOT NULL,
  worker_id CHAR(36) NULL,
  lang VARCHAR(5) NOT NULL DEFAULT 'hi',
  status VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_users_phone UNIQUE (tenant_id, phone),
  CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_users_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT ck_users_role CHECK (role IN ('ADMIN','MANAGER','LABOUR'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE device_bindings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  install_id_hash CHAR(64) NOT NULL,
  credential_hash CHAR(64) NULL,
  device_label VARCHAR(120) NULL,
  platform VARCHAR(20) NULL,
  status VARCHAR(12) NOT NULL,
  active_flag SMALLINT NULL,
  push_token VARCHAR(255) NULL,
  reason VARCHAR(255) NULL,
  requested_at DATETIME NOT NULL,
  decided_by CHAR(36) NULL,
  decided_at DATETIME NULL,
  CONSTRAINT uq_device_one_active UNIQUE (user_id, active_flag),
  CONSTRAINT fk_device_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_device_tenant_status ON device_bindings (tenant_id, status);

CREATE TABLE sessions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  device_binding_id CHAR(36) NULL,
  kind VARCHAR(10) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  CONSTRAINT uq_sessions_token UNIQUE (token_hash),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_sessions_user ON sessions (tenant_id, user_id, revoked_at);

CREATE TABLE otp_challenges (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  code_hash CHAR(64) NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_otp_phone ON otp_challenges (tenant_id, phone, created_at);

-- dev/test only: OTP delivery sink when OTP_PROVIDER=dev. Never enabled in production.
CREATE TABLE dev_otp_outbox (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  code VARCHAR(10) NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
  bucket VARCHAR(190) NOT NULL PRIMARY KEY,
  hits INT NOT NULL,
  window_start DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- masters
CREATE TABLE parties (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  name VARCHAR(160) NOT NULL,
  phone VARCHAR(20) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT ck_parties_kind CHECK (kind IN ('CLIENT','VENDOR'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_parties_tenant ON parties (tenant_id, kind);

CREATE TABLE venues (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name_hi VARCHAR(160) NOT NULL,
  name_en VARCHAR(160) NOT NULL,
  aliases_json TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lng DECIMAL(9,6) NULL,
  radius_m INT NOT NULL DEFAULT 150,
  address VARCHAR(255) NULL,
  contact VARCHAR(120) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_venues_tenant ON venues (tenant_id);

CREATE TABLE items (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  sku VARCHAR(40) NOT NULL,
  name_hi VARCHAR(120) NOT NULL,
  name_en VARCHAR(120) NOT NULL,
  category VARCHAR(40) NOT NULL,
  unit VARCHAR(12) NOT NULL DEFAULT 'pcs',
  aliases_json TEXT NULL,
  ownership VARCHAR(10) NOT NULL DEFAULT 'OWNED',
  serial_tracked SMALLINT NOT NULL DEFAULT 0,
  replacement_cost_paise BIGINT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_items_sku UNIQUE (tenant_id, sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE voice_aliases (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  target_id CHAR(36) NOT NULL,
  alias VARCHAR(120) NOT NULL,
  approved SMALLINT NOT NULL DEFAULT 0,
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_valias_tenant ON voice_aliases (tenant_id, kind, approved);

-- ---------------------------------------------------------------- events, sites, shifts
CREATE TABLE events (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(30) NOT NULL,
  title VARCHAR(200) NOT NULL,
  client_party_id CHAR(36) NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'PLANNED',
  quoted_paise BIGINT NULL,
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_events_code UNIQUE (tenant_id, code),
  CONSTRAINT fk_events_client FOREIGN KEY (client_party_id) REFERENCES parties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_events_dates ON events (tenant_id, start_date, end_date);

-- An event_site is one job at one venue (the unit of work, cost centre and stock location).
CREATE TABLE event_sites (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  event_id CHAR(36) NOT NULL,
  venue_id CHAR(36) NOT NULL,
  code VARCHAR(30) NOT NULL,
  vendor_party_id CHAR(36) NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PLANNED',
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_esites_code UNIQUE (tenant_id, code),
  CONSTRAINT fk_esites_event FOREIGN KEY (event_id) REFERENCES events(id),
  CONSTRAINT fk_esites_venue FOREIGN KEY (venue_id) REFERENCES venues(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_esites_window ON event_sites (tenant_id, starts_at, ends_at);

CREATE TABLE work_tasks (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  item_id CHAR(36) NULL,
  title VARCHAR(160) NOT NULL,
  planned_qty INT NULL,
  verified_qty INT NULL,
  photo_required SMALLINT NOT NULL DEFAULT 1,
  status VARCHAR(24) NOT NULL DEFAULT 'PLANNED',
  verified_by CHAR(36) NULL,
  verified_at DATETIME NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_wtasks_site FOREIGN KEY (event_site_id) REFERENCES event_sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_wtasks_site ON work_tasks (tenant_id, event_site_id);

-- Firm-level shift instance: one Day and one Night per business date (custom allowed).
-- A Night shift that crosses midnight is ONE row (business_date = start date).
CREATE TABLE shift_instances (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  business_date DATE NOT NULL,
  kind VARCHAR(10) NOT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_shift_date_kind UNIQUE (tenant_id, business_date, kind),
  CONSTRAINT ck_shift_order CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_shift_window ON shift_instances (tenant_id, starts_at, ends_at);

CREATE TABLE assignments (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  shift_instance_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  note VARCHAR(255) NULL,
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_assign UNIQUE (worker_id, shift_instance_id, event_site_id),
  CONSTRAINT fk_assign_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT fk_assign_shift FOREIGN KEY (shift_instance_id) REFERENCES shift_instances(id),
  CONSTRAINT fk_assign_site FOREIGN KEY (event_site_id) REFERENCES event_sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_assign_shift ON assignments (tenant_id, shift_instance_id);
CREATE INDEX ix_assign_site ON assignments (tenant_id, event_site_id);

CREATE TABLE manager_sites (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_mgr_site UNIQUE (user_id, event_site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- duty + GPS (On Duty only)
CREATE TABLE duty_sessions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NULL,
  mode VARCHAR(10) NOT NULL,
  status VARCHAR(12) NOT NULL,
  active_flag SMALLINT NULL,
  consent_version VARCHAR(20) NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  end_reason VARCHAR(30) NULL,
  suggested_event_site_id CHAR(36) NULL,
  confirmed_event_site_id CHAR(36) NULL,
  vehicle_id CHAR(36) NULL,
  last_fix_at DATETIME NULL,
  last_lat DECIMAL(9,6) NULL,
  last_lng DECIMAL(9,6) NULL,
  last_accuracy_m INT NULL,
  last_is_mock SMALLINT NULL,
  last_reminder_at DATETIME NULL,
  CONSTRAINT uq_duty_one_active UNIQUE (user_id, active_flag),
  CONSTRAINT fk_duty_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_duty_tenant_status ON duty_sessions (tenant_id, status);

CREATE TABLE location_samples (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  duty_session_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  recorded_at DATETIME NOT NULL,
  received_at DATETIME NOT NULL,
  lat DECIMAL(9,6) NOT NULL,
  lng DECIMAL(9,6) NOT NULL,
  accuracy_m INT NULL,
  is_mock SMALLINT NOT NULL DEFAULT 0,
  battery_pct SMALLINT NULL,
  client_sample_id VARCHAR(64) NOT NULL,
  CONSTRAINT uq_loc_client UNIQUE (duty_session_id, client_sample_id),
  CONSTRAINT fk_loc_duty FOREIGN KEY (duty_session_id) REFERENCES duty_sessions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_loc_retention ON location_samples (tenant_id, received_at);

-- ---------------------------------------------------------------- attendance (distinct from duty/GPS)
CREATE TABLE attendance (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  shift_instance_id CHAR(36) NOT NULL,
  status VARCHAR(24) NOT NULL,
  source VARCHAR(24) NOT NULL,
  submitted_by CHAR(36) NOT NULL,
  submitted_device_binding_id CHAR(36) NULL,
  duty_session_id CHAR(36) NULL,
  evidence_json TEXT NULL,
  flags_json TEXT NULL,
  check_in_at DATETIME NULL,
  check_out_at DATETIME NULL,
  payable_fraction DECIMAL(4,3) NULL,
  decided_by CHAR(36) NULL,
  decided_at DATETIME NULL,
  decision_reason VARCHAR(255) NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_attendance_worker_shift UNIQUE (worker_id, shift_instance_id),
  CONSTRAINT fk_att_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT fk_att_shift FOREIGN KEY (shift_instance_id) REFERENCES shift_instances(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_att_tenant_status ON attendance (tenant_id, status);

CREATE TABLE attendance_segments (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  attendance_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  source VARCHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_aseg_att FOREIGN KEY (attendance_id) REFERENCES attendance(id),
  CONSTRAINT fk_aseg_site FOREIGN KEY (event_site_id) REFERENCES event_sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_aseg_att ON attendance_segments (tenant_id, attendance_id);

-- ---------------------------------------------------------------- accounting (single source of truth)
CREATE TABLE accounts (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(30) NOT NULL,
  name_hi VARCHAR(120) NOT NULL,
  name_en VARCHAR(120) NOT NULL,
  type VARCHAR(10) NOT NULL,
  is_money SMALLINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_accounts_code UNIQUE (tenant_id, code),
  CONSTRAINT ck_accounts_type CHECK (type IN ('ASSET','LIABILITY','INCOME','EXPENSE','EQUITY'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only. Corrections are new entries with reverses_entry_id. Application never UPDATEs/DELETEs.
CREATE TABLE journal_entries (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  kind VARCHAR(30) NOT NULL,
  occurred_on DATE NOT NULL,
  memo VARCHAR(255) NULL,
  source_type VARCHAR(30) NULL,
  source_id CHAR(36) NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  reverses_entry_id CHAR(36) NULL,
  created_by CHAR(36) NOT NULL,
  approved_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_journal_idem UNIQUE (tenant_id, idempotency_key),
  CONSTRAINT uq_journal_reverses UNIQUE (reverses_entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_journal_date ON journal_entries (tenant_id, occurred_on);
CREATE INDEX ix_journal_source ON journal_entries (tenant_id, source_type, source_id);

CREATE TABLE journal_lines (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  entry_id CHAR(36) NOT NULL,
  account_id CHAR(36) NOT NULL,
  debit_paise BIGINT NOT NULL DEFAULT 0,
  credit_paise BIGINT NOT NULL DEFAULT 0,
  party_type VARCHAR(10) NULL,
  party_id CHAR(36) NULL,
  event_site_id CHAR(36) NULL,
  memo VARCHAR(255) NULL,
  CONSTRAINT fk_jl_entry FOREIGN KEY (entry_id) REFERENCES journal_entries(id),
  CONSTRAINT fk_jl_account FOREIGN KEY (account_id) REFERENCES accounts(id),
  CONSTRAINT ck_jl_one_side CHECK ((debit_paise > 0 AND credit_paise = 0) OR (credit_paise > 0 AND debit_paise = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_jl_account ON journal_lines (tenant_id, account_id);
CREATE INDEX ix_jl_party ON journal_lines (tenant_id, party_type, party_id);
CREATE INDEX ix_jl_site ON journal_lines (tenant_id, event_site_id);
CREATE INDEX ix_jl_entry ON journal_lines (entry_id);

-- ---------------------------------------------------------------- wages, advances, settlements
CREATE TABLE earnings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  attendance_id CHAR(36) NOT NULL,
  business_date DATE NOT NULL,
  rate_paise BIGINT NOT NULL,
  fraction DECIMAL(4,3) NOT NULL,
  amount_paise BIGINT NOT NULL,
  journal_entry_id CHAR(36) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'POSTED',
  active_flag SMALLINT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_earnings_attendance UNIQUE (attendance_id, active_flag),
  CONSTRAINT fk_earn_worker FOREIGN KEY (worker_id) REFERENCES workers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_earn_worker ON earnings (tenant_id, worker_id, business_date);

CREATE TABLE earning_site_allocations (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  earning_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  amount_paise BIGINT NOT NULL,
  CONSTRAINT fk_esa_earning FOREIGN KEY (earning_id) REFERENCES earnings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_esa_site ON earning_site_allocations (tenant_id, event_site_id);

-- Date-wise settlement of earnings: by wage payment or by applying an earlier advance (non-cash).
CREATE TABLE earning_settlements (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  earning_id CHAR(36) NOT NULL,
  kind VARCHAR(16) NOT NULL,
  amount_paise BIGINT NOT NULL,
  journal_entry_id CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_es_earning FOREIGN KEY (earning_id) REFERENCES earnings(id),
  CONSTRAINT fk_es_entry FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_es_earning ON earning_settlements (tenant_id, earning_id);

CREATE TABLE advance_requests (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  amount_paise BIGINT NOT NULL,
  approved_paise BIGINT NULL,
  via VARCHAR(10) NOT NULL,
  note VARCHAR(255) NULL,
  status VARCHAR(12) NOT NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  requested_by CHAR(36) NOT NULL,
  decided_by CHAR(36) NULL,
  decided_at DATETIME NULL,
  decision_reason VARCHAR(255) NULL,
  payment_entry_id CHAR(36) NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_adv_client UNIQUE (tenant_id, client_submission_id),
  CONSTRAINT fk_adv_worker FOREIGN KEY (worker_id) REFERENCES workers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_adv_status ON advance_requests (tenant_id, status);

CREATE TABLE expenses (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  category VARCHAR(20) NOT NULL,
  amount_paise BIGINT NOT NULL,
  occurred_on DATE NOT NULL,
  event_site_id CHAR(36) NULL,
  trip_id CHAR(36) NULL,
  vendor_party_id CHAR(36) NULL,
  pay_account_code VARCHAR(30) NULL,
  note VARCHAR(255) NULL,
  status VARCHAR(12) NOT NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  submitted_by CHAR(36) NOT NULL,
  decided_by CHAR(36) NULL,
  decided_at DATETIME NULL,
  posted_entry_id CHAR(36) NULL,
  receipt_media_id CHAR(36) NULL,
  source_voice_report_id CHAR(36) NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_exp_client UNIQUE (tenant_id, client_submission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_exp_status ON expenses (tenant_id, status);

-- ---------------------------------------------------------------- voice + suggestions + approvals
CREATE TABLE voice_reports (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NULL,
  duty_session_id CHAR(36) NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  transcript TEXT NOT NULL,
  normalized TEXT NULL,
  asr_provider VARCHAR(30) NULL,
  extractor VARCHAR(30) NOT NULL,
  intent VARCHAR(40) NOT NULL,
  entities_json TEXT NULL,
  event_site_id CHAR(36) NULL,
  item_id CHAR(36) NULL,
  task_id CHAR(36) NULL,
  shift_instance_id CHAR(36) NULL,
  quantity INT NULL,
  confidence VARCHAR(10) NOT NULL,
  status VARCHAR(24) NOT NULL,
  clarification_json TEXT NULL,
  group_id CHAR(36) NULL,
  captured_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_voice_client UNIQUE (tenant_id, client_submission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_voice_user ON voice_reports (tenant_id, user_id, created_at);
CREATE INDEX ix_voice_group ON voice_reports (tenant_id, group_id);

CREATE TABLE suggestion_groups (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  group_key VARCHAR(255) NOT NULL,
  kind VARCHAR(24) NOT NULL,
  event_site_id CHAR(36) NULL,
  item_id CHAR(36) NULL,
  task_id CHAR(36) NULL,
  shift_instance_id CHAR(36) NULL,
  action VARCHAR(30) NOT NULL,
  meal VARCHAR(12) NULL,
  batch_no INT NULL,
  window_start DATETIME NOT NULL,
  report_count INT NOT NULL DEFAULT 0,
  has_conflict SMALLINT NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL,
  canonical_qty INT NULL,
  manager_reviewed_by CHAR(36) NULL,
  manager_reviewed_at DATETIME NULL,
  decided_by CHAR(36) NULL,
  decided_at DATETIME NULL,
  decision_reason VARCHAR(255) NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  CONSTRAINT uq_sg_key UNIQUE (tenant_id, group_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_sg_status ON suggestion_groups (tenant_id, status, updated_at);

CREATE TABLE approval_decisions (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  group_id CHAR(36) NOT NULL,
  decision VARCHAR(20) NOT NULL,
  decided_by CHAR(36) NOT NULL,
  role VARCHAR(10) NOT NULL,
  qty INT NULL,
  reason VARCHAR(255) NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_ad_idem UNIQUE (tenant_id, idempotency_key),
  CONSTRAINT fk_ad_group FOREIGN KEY (group_id) REFERENCES suggestion_groups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- media (private storage, signed URLs)
CREATE TABLE media (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  uploaded_by CHAR(36) NOT NULL,
  worker_id CHAR(36) NULL,
  kind VARCHAR(10) NOT NULL,
  purpose VARCHAR(20) NOT NULL,
  event_site_id CHAR(36) NULL,
  task_id CHAR(36) NULL,
  storage_path VARCHAR(255) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  mime VARCHAR(60) NOT NULL,
  bytes BIGINT NOT NULL,
  device_captured_at DATETIME NULL,
  gps_json TEXT NULL,
  provenance_json TEXT NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_media_client UNIQUE (tenant_id, client_submission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_media_site ON media (tenant_id, event_site_id, task_id);

-- ---------------------------------------------------------------- inventory (single warehouse now, extensible)
CREATE TABLE stock_locations (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  ref_id CHAR(36) NULL,
  name VARCHAR(120) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_sloc UNIQUE (tenant_id, kind, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  item_id CHAR(36) NOT NULL,
  from_location_id CHAR(36) NULL,
  to_location_id CHAR(36) NOT NULL,
  qty INT NOT NULL,
  kind VARCHAR(20) NOT NULL,
  event_site_id CHAR(36) NULL,
  trip_id CHAR(36) NULL,
  note VARCHAR(255) NULL,
  actor_user_id CHAR(36) NOT NULL,
  evidence_media_id CHAR(36) NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_sm_idem UNIQUE (tenant_id, idempotency_key),
  CONSTRAINT fk_sm_item FOREIGN KEY (item_id) REFERENCES items(id),
  CONSTRAINT ck_sm_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_sm_from ON stock_movements (tenant_id, item_id, from_location_id);
CREATE INDEX ix_sm_to ON stock_movements (tenant_id, item_id, to_location_id);
CREATE INDEX ix_sm_site ON stock_movements (tenant_id, event_site_id);

-- Materialised balance (maintained inside the same transaction as each movement; rebuildable).
CREATE TABLE stock_balances (
  tenant_id CHAR(36) NOT NULL,
  location_id CHAR(36) NOT NULL,
  item_id CHAR(36) NOT NULL,
  qty INT NOT NULL,
  PRIMARY KEY (location_id, item_id),
  CONSTRAINT ck_sb_nonneg CHECK (qty >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- transport
CREATE TABLE vehicles (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  reg_no VARCHAR(20) NOT NULL,
  label VARCHAR(80) NULL,
  ownership VARCHAR(10) NOT NULL DEFAULT 'OWNED',
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_vehicles_reg UNIQUE (tenant_id, reg_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE trips (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  vehicle_id CHAR(36) NOT NULL,
  driver_user_id CHAR(36) NOT NULL,
  duty_session_id CHAR(36) NULL,
  status VARCHAR(12) NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  odo_start INT NULL,
  odo_end INT NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_trip_client UNIQUE (tenant_id, client_submission_id),
  CONSTRAINT fk_trip_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE trip_passengers (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  trip_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  picked_at DATETIME NOT NULL,
  dropped_at DATETIME NULL,
  drop_event_site_id CHAR(36) NULL,
  recorded_by CHAR(36) NOT NULL,
  CONSTRAINT uq_tp UNIQUE (trip_id, worker_id),
  CONSTRAINT fk_tp_trip FOREIGN KEY (trip_id) REFERENCES trips(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- food / tiffin
CREATE TABLE food_entries (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NOT NULL,
  shift_instance_id CHAR(36) NULL,
  business_date DATE NOT NULL,
  meal VARCHAR(12) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  batch_no INT NOT NULL,
  count_n INT NOT NULL,
  charge_paise BIGINT NULL,
  vendor_party_id CHAR(36) NULL,
  status VARCHAR(12) NOT NULL,
  source_group_id CHAR(36) NULL,
  submitted_by CHAR(36) NOT NULL,
  confirmed_by CHAR(36) NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_food_idem UNIQUE (tenant_id, idempotency_key),
  CONSTRAINT uq_food_batch UNIQUE (event_site_id, business_date, meal, kind, batch_no),
  CONSTRAINT ck_food_kind CHECK (kind IN ('ORDERED','RECEIVED','CONSUMED')),
  CONSTRAINT ck_food_count CHECK (count_n >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_food_site ON food_entries (tenant_id, event_site_id, business_date);

-- ---------------------------------------------------------------- cross-cutting
CREATE TABLE audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id CHAR(36) NULL,
  actor_user_id CHAR(36) NULL,
  action VARCHAR(60) NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id VARCHAR(64) NULL,
  detail_json TEXT NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_audit_tenant ON audit_log (tenant_id, created_at);
CREATE INDEX ix_audit_entity ON audit_log (tenant_id, entity_type, entity_id);

CREATE TABLE idempotency_keys (
  tenant_id CHAR(36) NOT NULL,
  idem_key VARCHAR(100) NOT NULL,
  scope VARCHAR(60) NOT NULL,
  request_hash CHAR(64) NOT NULL,
  status_code INT NULL,
  response_json TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (tenant_id, idem_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  kind VARCHAR(40) NOT NULL,
  dedupe_key VARCHAR(190) NOT NULL,
  payload_json TEXT NULL,
  push_status VARCHAR(10) NOT NULL DEFAULT 'PENDING',
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_notif_dedupe UNIQUE (tenant_id, user_id, dedupe_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_notif_user ON notifications (tenant_id, user_id, read_at);

CREATE TABLE outbox_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  topic VARCHAR(60) NOT NULL,
  payload_json TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  attempts INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_outbox_pending ON outbox_events (processed_at, id);

CREATE TABLE cron_runs (
  job VARCHAR(60) NOT NULL,
  bucket VARCHAR(30) NOT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  result_json TEXT NULL,
  PRIMARY KEY (job, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_settings (
  tenant_id CHAR(36) NOT NULL PRIMARY KEY,
  provider VARCHAR(20) NOT NULL DEFAULT 'none',
  model VARCHAR(80) NULL,
  api_key_ciphertext TEXT NULL,
  monthly_budget_paise BIGINT NULL,
  updated_by CHAR(36) NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_usage (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  provider VARCHAR(20) NOT NULL,
  purpose VARCHAR(20) NOT NULL,
  ok SMALLINT NOT NULL,
  latency_ms INT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_ai_usage ON ai_usage (tenant_id, created_at);
