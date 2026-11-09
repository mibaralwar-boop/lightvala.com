-- LIGHTHOUSE migration 006: Labour 360. ADDITIVE ONLY — nothing is dropped, renamed, rewritten or back-filled.
-- * worker_shift_rates       separate effective-dated Day / Night rate per worker (e.g. Day ₹800, Night ₹600). Kept in its
--                            own table so worker_rates (the general rate) keeps exactly its old meaning for old code.
-- * earnings.rate_source     which rate rule priced an earning (NULL on historical rows = general worker rate).
-- * worker_meals             per-worker tiffin acknowledgement (सुबह / शाम). The site-level food_entries aggregate is untouched.
-- * labour_disputes (+events) worker correction requests (हाज़िरी गलत / पैसे में फर्क) with an immutable review trail.
-- * work_updates             worker work progress (काम शुरू / पूरा / सामान मिला / लौटाया / फोटो) — review only, never posts stock or money.
-- * labour_settings          Admin labour policy + notification rules, one row per firm with an optimistic version.
-- Rollback: old code ignores the new columns/tables (code-only rollback is safe). 006_labour_360.down.sql is manual only.
-- @statement-separator ;
CREATE TABLE worker_shift_rates (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  shift_kind VARCHAR(10) NOT NULL,
  rate_paise BIGINT NOT NULL,
  effective_from DATE NOT NULL,
  note VARCHAR(255) NULL,
  created_by CHAR(36) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_wsrate_one UNIQUE (tenant_id, worker_id, shift_kind, effective_from),
  CONSTRAINT fk_wsrate_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT ck_wsrate_kind CHECK (shift_kind IN ('DAY','NIGHT')),
  CONSTRAINT ck_wsrate_positive CHECK (rate_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_wsrate_lookup ON worker_shift_rates (tenant_id, worker_id, shift_kind, effective_from);
ALTER TABLE earnings ADD COLUMN rate_source VARCHAR(20) NULL;

CREATE TABLE worker_meals (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NULL,
  shift_instance_id CHAR(36) NULL,
  business_date DATE NOT NULL,
  meal VARCHAR(10) NOT NULL,
  qty INT NOT NULL DEFAULT 1,
  received SMALLINT NOT NULL DEFAULT 1,
  source VARCHAR(12) NOT NULL,
  submitted_by CHAR(36) NOT NULL,
  status VARCHAR(12) NOT NULL,
  conflict_json TEXT NULL,
  verified_by CHAR(36) NULL,
  verified_at DATETIME NULL,
  review_note VARCHAR(255) NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  CONSTRAINT uq_wmeal_one UNIQUE (tenant_id, worker_id, business_date, meal),
  CONSTRAINT uq_wmeal_client UNIQUE (tenant_id, client_submission_id),
  CONSTRAINT fk_wmeal_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
  CONSTRAINT ck_wmeal_meal CHECK (meal IN ('MORNING','EVENING')),
  CONSTRAINT ck_wmeal_qty CHECK (qty >= 0 AND qty <= 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_wmeal_site ON worker_meals (tenant_id, business_date, event_site_id);

CREATE TABLE labour_disputes (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  category VARCHAR(16) NOT NULL,
  attendance_id CHAR(36) NULL,
  journal_entry_id CHAR(36) NULL,
  business_date DATE NULL,
  shift_kind VARCHAR(10) NULL,
  message VARCHAR(1000) NOT NULL,
  requested_change VARCHAR(500) NULL,
  media_id CHAR(36) NULL,
  status VARCHAR(14) NOT NULL,
  submitted_by CHAR(36) NOT NULL,
  reviewer_id CHAR(36) NULL,
  decision_reason VARCHAR(500) NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  CONSTRAINT uq_ldisp_client UNIQUE (tenant_id, client_submission_id),
  CONSTRAINT fk_ldisp_worker FOREIGN KEY (worker_id) REFERENCES workers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_ldisp_status ON labour_disputes (tenant_id, status, created_at);
CREATE INDEX ix_ldisp_worker ON labour_disputes (tenant_id, worker_id);

CREATE TABLE labour_dispute_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  dispute_id CHAR(36) NOT NULL,
  actor_user_id CHAR(36) NOT NULL,
  action VARCHAR(20) NOT NULL,
  from_status VARCHAR(14) NULL,
  to_status VARCHAR(14) NOT NULL,
  note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_ldev_dispute FOREIGN KEY (dispute_id) REFERENCES labour_disputes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_ldev_dispute ON labour_dispute_events (tenant_id, dispute_id, created_at);

CREATE TABLE work_updates (
  id CHAR(36) NOT NULL PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  worker_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  event_site_id CHAR(36) NULL,
  work_task_id CHAR(36) NULL,
  kind VARCHAR(20) NOT NULL,
  note VARCHAR(500) NULL,
  media_id CHAR(36) NULL,
  status VARCHAR(18) NOT NULL,
  reviewer_id CHAR(36) NULL,
  review_note VARCHAR(255) NULL,
  reviewed_at DATETIME NULL,
  client_submission_id VARCHAR(64) NOT NULL,
  version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  CONSTRAINT uq_wupd_client UNIQUE (tenant_id, client_submission_id),
  CONSTRAINT fk_wupd_worker FOREIGN KEY (worker_id) REFERENCES workers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_wupd_status ON work_updates (tenant_id, status, created_at);
CREATE INDEX ix_wupd_worker ON work_updates (tenant_id, worker_id, created_at);

CREATE TABLE labour_settings (
  tenant_id CHAR(36) NOT NULL PRIMARY KEY,
  settings_json TEXT NOT NULL,
  version INT NOT NULL DEFAULT 1,
  updated_by CHAR(36) NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
