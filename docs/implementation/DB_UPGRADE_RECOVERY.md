# Upgrade failure recovery and rollback (honest limits)

**Not every database change can be rolled back automatically, and this system does not claim it.** MariaDB commits DDL immediately. What the system guarantees:
1. A **verified encrypted backup** exists before any change.
2. The **old application code keeps running** until the upgrade succeeded.
3. Failures are **logged in detail** (run record + per-migration log + JSON file).
4. Business data is **protected by guards**: no destructive SQL without approval; PHP data migrations are all-or-nothing; row counts are checked afterwards.

## Where to look
- Admin → Settings → "सिस्टम और अपडेट": status, release, from → to, backup name.
- Server: `app/storage/logs/release_<time>_<id>.json` (full steps, migration errors, health results); `app/storage/releases/last_result.json`; tables `schema_release_runs` and `schema_migration_log`.
- `php app/bin/release.php status` and `… health` (one-shot cron).

## Case A: a migration failed (deploy report `STOPPED`)
- **State:**
  - the new code was not activated; users keep working on the previous version
  - later migrations did not run
  - the failed migration may be partly applied (MariaDB)
- **Fix:**
  1. Correct the migration in a new release; because migrations use `IF NOT EXISTS`, the rerun completes the partial work.
  2. Approve the new release and deploy it.
  3. The cron fallback does **not** retry the same failed set on its own.
- **If the partial change itself is a problem:** see Case C.

## Case B: health check failed after the migrations (`FAILED`, migrations applied)
- The new code was not activated. The old code works on the additive schema.
- Investigate the failing check named in the log, for example a lost-row check.
- If business data is wrong: Case C.

## Case C: data must be restored (restore into a NEW database, never over the live one)
1. Take the pre-upgrade backup named in the run, `…_preupgrade_<id>`, from `app/storage/backups/`.
2. Create a new empty database and user in hPanel.
3. Run:
   ```
   php app/bin/restore.php --migrate <backup dir>
   ```
   with `DB_NAME` set to the new DB (one-shot cron). It rebuilds the schema at the backup's exact version and loads every row; it is verified by row counts. This was drilled on staging (S8).
4. Point `app/config/config.php` at the new database (File Manager), and keep the old one untouched for comparison.
5. If code had been activated, re-upload the previous release's files (`tools/hostinger_upload.py`, previous tag).

## Case D: activated, then a problem is found
- Files: re-deploy the previous tag's files (≈ 2 min).
- Schema: additive changes stay; old code ignores them. Data: Case C if needed.

## Case E: lock stuck
Locks free themselves when the process ends (`flock` and DB advisory locks). If `LOCKED` persists:
1. Check for a running job: `release.php status`.
2. Wait 15 min, then re-run.

Never delete the lock file while a run may be active.

## Tested recovery evidence
- Local:
  - failing migration → FAILED, data intact, fix → rerun SUCCEEDED (`ReleaseRunnerTest`)
  - PHP data migration error → full rollback
  - restore of a pre-upgrade backup into a new DB (`OpsTest`)
- Hostinger staging:
  - deliberate failing migration → `STOPPED`, new code not activated, site healthy (`docs/deployments/staging_FAILURE_REHEARSAL_report.json`)
  - restore drill S8 (`docs/web-release/03`)
