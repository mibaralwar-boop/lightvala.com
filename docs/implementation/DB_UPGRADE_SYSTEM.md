# Automatic database upgrade system (v0.5.0)

**Status:** implemented and tested; rehearsed on the real Hostinger staging host (success **and** deliberate failure).
**Production:** not touched. The first installation of this system on `lightvala.com` needs the owner's explicit approval (§7).

## 1. What happens in an approved release
```
GitHub: workflow "release" (manual, per tag)
  verify-and-test ── PHP lint · backend tests on a real MariaDB 10.11 (incl. upgrade/data-preservation tests) · build ZIP + SHA256SUMS + app/release.json
        │
  deploy (environment "staging"/"production" → Required reviewers = RELEASE APPROVAL)
        │  tools/deploy_release.py  (Hostinger API only; no SSH, no public endpoint)
        ├─ 0 verify    package SHA-256 = approved build · no secrets/runtime files · live /health ok
        ├─ 1 toolchain upload ONLY migrations + release runner + release.json (not used by web requests)
        ├─ 2 upgrade   upload approved-release marker → one-shot cron: php app/bin/release.php run
        │              (server) lock → preflight → ENCRYPTED BACKUP + VERIFY → migrations (logged) → HEALTH → report → notify
        │              FAILED/LOCKED ⇒ STOP: new application code is NOT activated, old version keeps serving
        ├─ 3 activate  upload the remaining application files (only after SUCCEEDED/NOOP)
        ├─ 4 verify    HTTPS /health (db, upgrade_pending=false) · served files = package · server health checks
        └─ 5 report    deploy_report.json (artifact) — no secrets
```
- **No manual SQL, no phpMyAdmin, no upgrade page** is needed for a normal release.
- The old typed-`UPGRADE` page and `migrate.php` stay available for emergencies only.

## 2. Components
| Component | File | Role |
|---|---|---|
| Release runner | `app/src/Core/ReleaseRunner.php` | lock, preflight, backup + verify, per-migration apply/log, health checks, run record, JSON log, Admin notification, marker handling |
| CLI | `app/bin/release.php run\|status\|health` | CLI only (`PHP_SAPI` check; `app/` is HTTP-denied). Exit codes: 0 OK/NOOP, 2 FAILED, 3 LOCKED |
| Cron fallback | `app/src/Modules/Cron.php` (`cron.php` every 5 min) | Runs the runner first when an approved marker exists or the shipped migrations are pending. **Never** retries the same failed migration set (fingerprint), so there is no backup or notification spam |
| Migration engine | `app/src/Core/Migrator.php` | versioned `NNN_name.sql` / `NNN_name.php`; SHA-256 checksums; a changed applied file blocks further runs; destructive-SQL guard |
| Version tracking | `schema_migrations` (version, applied_at, checksum) + **`schema_release_runs`** (run: release, commit, trigger, status, from → to, applied, backup name/verified/rows, health JSON, error, log file, times) + **`schema_migration_log`** (per attempt: STARTED → APPLIED/FAILED, duration, error). Migration `004_release_runs` |
| Code guard | `App::SCHEMA_REQUIRED` + `Core/SchemaState.php` | New code on an older DB answers **503 `upgrade_pending`** (health stays up and shows `upgrade_pending`), so incompatible code never touches data. Cached in `app/storage/schema_state.json` |
| Release identity | `app/release.json` (written by `tools/build_release.sh`) | version, commit, built_at, schema_required |
| Admin view | `GET /admin/system` → Settings card "सिस्टम और अपडेट" + dashboard banner | app/DB version, last upgrade, last daily backup, history, migration list |
| Deployer | `tools/deploy_release.py` (+ `tools/hostinger_upload.py`) | phased deploy described above |
| CI | `.github/workflows/release.yml` | manual dispatch, MariaDB tests, build, environment approval, deploy |

## 3. Safety rules enforced in code
- **Lock:** file lock (`app/storage/upgrade.lock`, `flock`) **and** a database advisory lock (`GET_LOCK` / `pg_try_advisory_lock`). Both are released automatically if the process dies. A second run returns `LOCKED`.
- **Backup before change:** encrypted (libsodium, APP_KEY-derived) and **verified** (decrypt + checksums + row counts) before the first migration. If verification fails, nothing is migrated.
- **Protection gate:** no backup or upgrade while the private-folder protection check is not confirmed, because the backup must never be downloadable.
- **Destructive guard:**
  - SQL with `DROP TABLE/COLUMN/INDEX/DATABASE`, `TRUNCATE`, `DELETE FROM` or `RENAME TABLE` is refused unless the file starts with `-- @destructive-approved: <reason>`.
  - **PHP data migrations** always need `// @data-migration-reviewed: <plan/reviewer>`.
  - So users, labour, attendance, wages, cashbook, stock, vendors and financial transactions cannot be deleted without an explicitly reviewed plan.
- **Data preservation check after migrating:** row counts of every business table (all tables except volatile ones such as sessions, rate limits, notifications and GPS samples) must not decrease.
- **Health checks:**
  - DB reachable
  - schema = release (nothing pending, no checksum problems)
  - DB ≥ what the release code needs
  - no business rows lost
  - every row belongs to an existing firm
  - no cross-firm links (login ↔ staff, attendance ↔ staff, ledger lines ↔ entries)
  - every active firm keeps an active Admin with a password (login)
  - every journal entry balances (payments/cashbook)
  - exactly three roles
- **No HTTP endpoint:** the runner is started only by a cron job (Hostinger API, owner token) or the CLI. It never runs on page requests; `cron.php` does a cheap check every 5 min.

## 4. Writing migrations (developer rules)
1. File `public_html/app/migrations/NNN_short_name.sql`, next number. Never edit a migration after it ran anywhere (checksum).
2. **Additive and re-runnable:**
   - `CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS`
   - new columns `NULL` or with a `DEFAULT`
   - MariaDB commits DDL immediately, so a half-applied migration must be safe to run again after a fix.
3. **Backward compatible** (expand → migrate → contract): the old code must keep working on the new schema, because the old code stays live until the upgrade succeeded.
   - Remove or rename things only in a later release, after no code uses them, and only with `-- @destructive-approved:` and a reviewed plan.
4. Data changes go in `NNN_name.php`:
   - `// @data-migration-reviewed: …` + `return static function (\Lighthouse\Core\Db $db): void { … };`
   - runs in **one transaction** together with its version record (all-or-nothing)
5. Raise `App::SCHEMA_REQUIRED` only when the new code really needs the new schema.
6. Add a `NNN_name.down.sql` only as documentation for a manual recovery. It is never executed automatically.

## 5. GitHub setup (owner, once)
- **Settings → Environments:**
  - create `staging` and `production`, each with **Required reviewers** (the release approval)
  - add the environment secret `HOSTINGER_API_TOKEN` (an API token from hPanel)
- **Run:** Actions → release → *Run workflow* → tag + target. The deploy job waits for an approver. Report: artifact `deploy-report-…`.
- Not yet executed on GitHub's runners; see the test report.

## 6. Cron fallback
`cron.php` already runs every 5 min on both sites. If the deploy tool's one-shot job is lost, the next cron tick performs the same runner steps for the approved marker. The deploy tool can then be re-run: it is idempotent (NOOP upgrade, re-upload).

## 7. First installation on production (needs the owner's explicit approval)
Production is at rc2 (schema `002`). The first run of this system will:
1. Back up and verify.
2. Apply `003_staff_profiles` and `004_release_runs`.
3. Run health checks.
4. Activate v0.5.0 (single domain + Staff & Labour + upgrade system).
5. Notify Admins.

Command (this session or GitHub Actions, production environment):
```
python3 -I tools/deploy_release.py --zip lightvala_lighthouse_deploy_<tag>.zip --sha256 <sum> --username u245900320 \
  --domain lightvala.com --prefix "" --base https://lightvala.com --approve --report deploy_report.json
```
After that, each approved release upgrades automatically (no separate approval per routine migration).
