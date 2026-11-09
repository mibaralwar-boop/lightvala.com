# v0.7.5 database migration `006_labour_360` — preflight, backup, apply, verify

**Type:** additive only (6 new tables, 1 new NULL column). No DROP / RENAME / DELETE / back-fill. Checked by the Migrator's destructive-SQL guard.
**Required by code:** `App::SCHEMA_REQUIRED = '006_labour_360'`.

| Object | Purpose | Key constraints |
|---|---|---|
| `worker_shift_rates` | Day / Night rate per worker, effective-dated | UNIQUE(tenant, worker, shift_kind, effective_from); CHECK kind ∈ DAY/NIGHT; CHECK rate > 0 |
| `earnings.rate_source` | Which rule priced a wage (`SHIFT_DAY`, `SHIFT_NIGHT`, `WORKER`) | NULL on old rows = general rate (old meaning unchanged) |
| `worker_meals` | Per-worker सुबह/शाम tiffin | UNIQUE(tenant, worker, business_date, meal) → never two meals; UNIQUE(tenant, client_submission_id) → offline retries idempotent |
| `labour_disputes` + `labour_dispute_events` | Correction requests + immutable trail | UNIQUE client id; events append-only (auto-increment order) |
| `work_updates` | काम शुरू / पूरा / सामान / फोटो (review only) | UNIQUE client id |
| `labour_settings` | Admin labour policy + notification rules | one row per firm, `version` for optimistic locking; before/after in `audit_log` |

No cascade deletes on any wage, attendance, audit or journal table.

## How it is applied in production (never inside a login or any web request)
1. Files are uploaded (ZIP). Until the database is upgraded the API answers **503 `upgrade_pending`** ("सिस्टम अपडेट हो रहा है…") for business routes. **Login, `/me`, `/admin/system` and `/health` still work** so the Admin sees what is pending.
2. The protected runner applies it — either automatically by the existing Hostinger cron (`app/bin/cron.php` → `ReleaseRunner`) or, without cron, by the platform operator at `https://lightvala.com/install/?action=upgrade` (type `UPGRADE`).
3. Runner order: file + DB lock → preflight (checksums, destructive guard, private-file protection) → **encrypted backup written and verified** (decrypt + checksums + row counts) → migration → health checks (schema, data preserved, logins, ledger balance) → report + Admin notification → unlock. Second run = `NOOP`.

## Rehearsal evidence (local Apache 2.4 + mod_php 8.3 + MariaDB 10.11, synthetic data)
`tests/http/upgrade_rehearsal.php` v0.7.4 ZIP → v0.7.5 ZIP → rollback v0.7.4 ZIP: **59/59 PASS**
* after upload, before upgrade: database untouched; Admin login OK and told `pending`; business API 503 in Hindi
* runner: `SUCCEEDED`, encrypted pre-upgrade backup present; second run `NOOP`
* every pre-existing business table identical (row count + content hash; `earnings` compared on its old columns)
* only the 6 new tables were added, all empty; trial balance identical and balanced; worker balance unchanged
* Labour 360 active (settings + Night rate) and the old wage **not re-priced**
* rollback: v0.7.4 code runs on the 006 database; all tables identical; private paths 403/404

## Restore readiness
A restore is never done blindly. If ever needed: restore the pre-upgrade backup into a **new empty database** (`app/bin/restore.php --migrate <backup_dir>`), verify, then point config at it — see `LIGHTVALA_ROLLBACK_PLAN.md`. Prefer the code-only rollback (the schema is forward-compatible).

## Not verified here
The real Hostinger database, its cron schedule and its backup folder were **not accessed** from this environment. The owner must confirm in Admin → System after upload: pending `006_labour_360` → then `SUCCEEDED` with a pre-upgrade backup name.
