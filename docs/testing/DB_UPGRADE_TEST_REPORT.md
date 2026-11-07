# Automatic DB upgrade system: test report (v0.5.0-rc5, 2026-11-07)

Evidence is in `docs/testing/evidence-db-upgrade/` and `docs/deployments/`. **Production was not touched.** It still serves rc2, `app.js` `de1d99e2…`, health ok.

## Automated suites
| Suite | Result |
|---|---|
| Backend, MariaDB 10.11.14 (`php tests/run.php --driver=mysql`) | **95/95** |
| Backend, PostgreSQL 16 | **94/94** + 1 skip (MariaDB-only trigger migration) |
| `ReleaseRunnerTest` (on both databases) | **8/8** |
| Apache 2.4 e2e (fresh install incl. migrations 003 + 004; table count derived from migrations) | **55/55** |
| Browser: single-site login / Staff & Labour | **21/21** / **17/17** |
| Flutter analyze / test | clean / **22/22** |

## `ReleaseRunnerTest` coverage (requirement → test)
| Requirement | Test |
|---|---|
| Detect + apply pending migrations automatically; encrypted backup verified first; run + per-migration log; JSON log; Admin notified; rerun = NOOP without a new backup (2, 4, 5, 6, 14) | `testAppliesPendingWithVerifiedBackupLogsNotifiesAndRerunIsNoop` |
| Failure stops: later migrations skipped, failed one not recorded as applied, data intact, FAILED logged, Admin notified, marker closed, cron does **not** auto-retry the same failure, fixed migration reruns cleanly (6, 8, 10) | `testFailingMigrationStopsKeepsDataLogsAndCanBeFixedAndRerun` |
| Locking: DB advisory lock and file lock both block a second run (6) | `testLockPreventsConcurrentUpgrades` |
| Destructive SQL refused before any backup or change; no upgrade/backup while protection is unconfirmed (7, 9) | `testDestructiveSqlAndMissingProtectionAreRefusedBeforeAnyBackupOrChange` |
| Health checks detect lost business rows and cross-firm links (12, 15) | `testHealthChecksDetectLostRowsAndCrossFirmLinks` |
| New code never active on an older schema (503 `upgrade_pending`; health reports it) (10) | `testNewCodeIsNotActiveOnAnOlderSchemaAndHealthReportsIt` |
| Admin system panel (13); cron fallback with an approved marker (9) | `testAdminSystemPanelAndCronFallback` |
| PHP data migrations: review header required; one transaction; error → full rollback | `testPhpDataMigrationsNeedReviewHeaderRunInOneTransactionAndRollBackOnError` |

## Real Hostinger staging (LiteSpeed, PHP 8.3, MariaDB `u245900320_lhstg`)
| Rehearsal | Result | Evidence |
|---|---|---|
| Full pipeline v0.5.0-rc1: verify → toolchain → marker + one-shot runner → **003 → 004 applied**, pre-upgrade backup `20261107_145901_preupgrade_…` verified (1,165 rows) → activate 85 files → HTTPS health (`upgrade_pending:false`) + served files match + server health HEALTHY | **DEPLOYED** | `docs/deployments/staging_v0.5.0-rc1_deploy_report.json` |
| **Deliberate failure** (package with a failing migration + a FAILTEST marker in `index.html`): backup verified → migration FAILED → pipeline **STOPPED**, phase 3 never ran, FAILTEST **not** live, site healthy | **STOPPED as designed** | `staging_FAILURE_REHEARSAL_report.json` |
| Recovery: removed the bad file; real releases rc4 and rc5 deployed (NOOP upgrade) | **DEPLOYED** | `staging_v0.5.0-rc4…`, `staging_v0.5.0-rc5_deploy_report.json` |
| Live checks after deploy (`remote_web_checks.php --mutate`), incl. "Admin → System shows app + DB version, nothing pending" and "health upgrade_pending false" | **42/42** + 1 INFO | `staging_web_checks.json` |
| Admin panel and dashboard banner (screenshots, local site with a real run record) | rendered, no JS errors | `db01_dashboard_banner.png`, `db02_settings_system.png` |

## Not verified (honest)
- **GitHub Actions workflow not executed on GitHub.**
  - `workflow_dispatch` works only once the workflow file is on the default branch (`main`, PR not merged), and the `staging`/`production` environments plus the `HOSTINGER_API_TOKEN` secret must first be created by the owner.
  - Its steps were each run locally/in this session: lint, MariaDB tests, `build_release.sh`, `deploy_release.py`. The YAML parses.
- **Production first install:** not run; waiting for the owner's approval.
- **Restore of a pre-upgrade backup on the host** was drilled earlier (S8, staging) with the same backup format; not repeated for these runs.
