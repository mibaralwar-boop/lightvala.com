# Lighthouse v0.2.1-rc1: changes from v0.2.0

**Base:** the uploaded `lightvala_lighthouse_deploy_v0.2.0.zip`. Nothing was restarted or removed: every v0.2.0 module, route, table and workflow is kept. There are **no new migrations** (the schema stays at `001` + `002`), so upgrading from v0.2.0 is a file replacement only.

## Security fixes
| # | Severity | Fix | Proof (automated) |
|---|---|---|---|
| 1 | **High** | **Cross-tenant reference IDs.** Firm A could store firm B's IDs in its own records. These references are now resolved through the tenant (`Repo::ref` / `Repo::must`), and a foreign ID returns 404:<br>- expense `receipt_media_id`<br>- food `shift_instance_id` and `vendor_party_id`<br>- stock movement/receipt `trip_id`, `evidence_media_id`, `vehicle_id` and `item_id`<br>- staff `worker_id`<br>- platform `plan_id`<br><br>Party kinds are also enforced: a vendor must be a VENDOR, a client must be a CLIENT. | `TenantIsolationTest::testCrossTenantReferenceIdsRefused`: 24 attack calls with positive controls, plus a scan that no firm-B ID appears in any firm-A row |
| 2 | **High** | **API authentication broke on real Apache/LiteSpeed.** The `Authorization` header was dropped by the `/api` rewrite, so every logged-in call returned 401. `api/.htaccess` now re-exports it, and `Request` reads `REDIRECT_HTTP_AUTHORIZATION` / `apache_request_headers()`. Found only by running real Apache: v0.2.0 was checked under `php -S`. | `tests/http/e2e_apache.php` "authenticated /me", plus the browser login test |
| 3 | **High** | **`/api/` accepted plain HTTP.** Rewrite rules in `api/.htaccess` replace the root rules, so the root HTTPS redirect never applied to the API. HTTPS is now enforced in `api/.htaccess` as well. | e2e "plain HTTP never serves /api/v1/auth/login" |
| 4 | Medium | **Site scope ignored the firm for Admins.** `Perm::canSite` returned true for any site ID when the caller was Admin or had `sites.all`; e.g. another firm's food summary answered 200. It now requires the site to belong to the caller's firm. | `TenantIsolationTest::testCrossTenantReadsBlocked` |
| 5 | Medium | **Manager stock receipt not limited to granted sites.** Drivers bypassed the site scope entirely. Now a manager can receive only at a granted site, and a driver only with their **own** trip. This also covers the discrepancy-only path (received 0). | `RolesTest::testStockReceiveSiteScope` |
| 6 | Medium | **Plain backups → encrypted backups.** libsodium secretstream XChaCha20-Poly1305 per table, with an encrypted manifest and a keyed key fingerprint. A wrong key, tampering or truncation is detected. `restore` runs in one transaction, refuses non-empty targets and refuses schema mismatches. | `OpsTest` (8 tests) on MariaDB + PostgreSQL |
| 7 | Medium | **Upgrade without a backup.** You must now type `UPGRADE`. It is refused while protection is unconfirmed. An encrypted pre-upgrade backup is written **and verified** before any migration runs, and start/applied/failed are audit-logged. On PostgreSQL each migration runs in a transaction; MariaDB's DDL auto-commit is documented and covered by the rollback path. | `OpsTest::testUpgradeNeedsConfirmation…`, e2e upgrade page |
| 8 | Medium | **No rollback.** New `restore.php --migrate`: it rebuilds a NEW empty database at exactly the backup's schema (`Migrator::applyPending($upTo)`), then restores. `--verify` checks a backup without a database. | `OpsTest::testFailedUpgradeThenRollbackWithRestoreMigrate`: real failed migration on MariaDB → rollback → working login |
| 9 | Medium | **Debug detail on staging.** Exception class, message and file:line now appear only for `APP_ENV` `local`/`test`, never on staging or production. The installer sets `APP_ENV=staging` for `staging.*` hosts, and the staging API sends `X-Robots-Tag: noindex`. | `ErrorDisclosureTest` (6 environments) |
| 10 | Low | **Unbounded video chunks.** Up to ~1 GB per upload was accepted on shared disk. Now only as many 1 MB chunks as the declared size needs. | `DatabaseEngineTest::testVideoChunksBoundedByDeclaredSize` |
| 11 | Low | **Dashboard CSP.** `frame-ancestors` was ignored in the meta tag; the CSP is now also sent as an HTTP header for `.html`. `.enc`, `.jks` and `.keystore` were added to the deny list. | e2e header check, browser test (0 console errors) |
| 12 | Info | **`Cron::recordProtection` with no `install_state` row.** It still fails safe (backups refuse) and now also logs why. | `InstallerTest::testProtectionWithoutInstallStateIsFailSafe` |

## New
- **`tests/`**: 63 backend tests that run against a real database (MariaDB or PostgreSQL) through the real router. `tests/http/`: Apache end-to-end test and headless-browser login.
- **`mobile/`**: the Flutter Android app, rebuilt because the original source was not supplied. See `mobile/README_BUILD.md`. Not yet compiled to an APK.
- **`bin/restore.php`**: `--verify`, `--migrate` and `--allow-plain` (for legacy v0.2.0 backups).
- **`STAGING_DEPLOY.md`**: isolated staging procedure.

## Upgrade from v0.2.0
1. Extract the rc1 ZIP over the existing files.
2. Run `/install/?action=upgrade`. It reports "nothing pending"; there are no new migrations.
3. **Old plain backups** in `app/storage/backups/` are unencrypted. Once the first encrypted backup has been verified, download any you still need to an offline place, then **delete them from the server**.
