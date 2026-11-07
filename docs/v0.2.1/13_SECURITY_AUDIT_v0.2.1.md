# 13: Security audit, Lighthouse v0.2.1 (pre-deployment)

**Scope:** backend PHP, web installer, `.htaccess` set, dashboard, Flutter client (source only).
**Method:** code review and greps across all modules, then automated tests (73/73 on PostgreSQL 16), then local HTTP runs of the built ZIP under `php -S`. Those runs use a router that **emulates** the shipped `.htaccess` rules, plus headless Chromium.
**Not available:** LiteSpeed/Apache, Hostinger, MariaDB, Android devices. Every item that depends on them is marked **PENDING (host)** and appears again in `STAGING_DEPLOY.md`.

Verdict key: **OK** = verified by an automated test or a recorded local run. **FIXED** = defect found in this audit and fixed, with a regression test. **PENDING (host)** = can only be proven on the real server or phone. **ACCEPTED RISK** = known limitation, documented.

## 1. Private files and the HTTP surface
| # | Check | Result | Evidence |
|---|---|---|---|
| 1.1 | `app/` (config, src, bin, migrations, storage/*, docs, tests) is not downloadable | OK (emulated) / **PENDING (host)** | Four layers: (a) root `RewriteRule ^app(/|$) - [F]`, (b) `.htaccess` deny in each private folder (Apache 2.2 + 2.4 syntax), (c) `FilesMatch` on sensitive extensions, including `.enc` from v0.2.1, (d) blank `index.html`. Local run: 14/14 private paths → 403, and the backup folder, `manifest.json` and `*.enc` → 403. |
| 1.2 | The protection is **proven on the live host**, not assumed | OK (logic) / **PENDING (host)** | `Core/Protection` plants random sentinel files in every private folder and fetches them, and real private files, through `APP_URL`. A target passes only on 401/403/404 with the token absent from the body. The installer cannot reach the DB step until the check is PASS. Cron re-checks hourly; a FAIL alerts Admins and blocks backups. Tests: `InstallerTest::testProtectionCheckFailsSafe`, `RouteSmokeTest::testAdminSecurityCheckRecordsResult`. Phase-1 local run without rules: FAIL (15 exposed), and setup refused. |
| 1.3 | Implications of config/backups living inside `public_html` | ACCEPTED RISK (no alternative under "everything inside public_html") | If the host ever stops honouring `.htaccess`, the first layer to fail is the deny rules. Mitigations:<br>- the config is a `.php` file that prints nothing when executed<br>- the setup token sits inside a PHP comment<br>- backups are encrypted (v0.2.1)<br>- the hourly live re-check alerts Admins and stops new backups<br>- files at mode 0600<br><br>**Residual risk:** if PHP *execution* were also disabled, `config.php` would be served as text. The installer refuses to run without PHP, and that state would also make the API unavailable. |
| 1.4 | Secrets are not exposed before protection is verified | OK | Installer order: 1 token, 2 environment, **3 protection PASS**, then 4 DB credentials. Nothing secret exists on disk before step 4 except the setup token, which is short-lived (48 h), rotated after 10 failures, and deleted on completion. The DB password is never echoed back (local run: `password echoed back: False`). |
| 1.5 | Debug detail in error responses | **FIXED** | Before: any non-production env (including the new **staging**) returned the exception message and file:line. Now only `local`/`test` do. Production and staging return a generic Hindi/English error and log details server-side. |
| 1.6 | Security headers | OK (emulated) / **PENDING (host)** | CSP `'self'` with no CDN (browser run: 0 external requests), X-Frame-Options DENY, nosniff, no-referrer, HSTS, `no-store` on the API, `expose_php` off, `display_errors` off. Staging adds `X-Robots-Tag: noindex`. |

## 2. Authentication, sessions, devices
| # | Check | Result | Evidence |
|---|---|---|---|
| 2.1 | No OTP anywhere | OK | Routes removed (local HTTP: `/auth/otp/request` → 404). `Otp.php` deleted. No Flutter references. |
| 2.2 | Password / PIN storage | OK | bcrypt via `password_hash`. Staff passwords ≥10 characters with letters and digits. Labour PIN 6–8 digits; trivial PINs refused (e.g. `111111`, tested in `CoverageGapTest`). Secrets are never logged: `RouteSmokeTest` asserts the audit log contains no password, PIN or `$2y$` hash. Backups are encrypted, so hashes are not readable (`OpsTest`). |
| 2.3 | Brute force and enumeration | OK | Same error for an unknown user and a wrong secret; a dummy hash equalises timing. Account lock after 8 failures for 15 min. Rate limits: 40 attempts per IP and 20 per account per 15 min (`AuthDeviceTest::testPasswordLoginLockoutNoEnumeration`, `testLabourCannotUseWebAndRateLimit`). **Accepted risk:** a 6-digit PIN with these limits allows roughly 768 guesses/day/account. Acceptable for labour accounts that can only see their own data; Admin/Manager use passwords. |
| 2.4 | Session handling | OK | Random bearer tokens, stored only as sha256 in `sessions`. Web sessions last 12 h, mobile 30 days. Server-side revoke on logout (`RouteSmokeTest`), on password reset, and on self-change (other sessions). `must_change_secret` blocks every route except `/me`, change and logout (`testSecretPolicyResetAndMustChange`). The dashboard keeps its token in `sessionStorage`; CSP `script-src 'self'` limits the XSS exposure. |
| 2.5 | Device binding | OK (API) / **PENDING (device)** | `X-Device-Id` is hashed per tenant. One ACTIVE binding per user (a unique `active_flag`). A second phone gets a PENDING request with no session; Admin approval revokes the old binding and its sessions. A labour token without its device id → 401. Tests: `testSecondDeviceBlockedUntilAdminApproval`; local HTTP: `labour token without device id 401`. Real-phone flow: device checklist D5. |
| 2.6 | Labour cannot use the web dashboard | OK | `labour web login → 403` (local HTTP + test). |

## 3. Authorisation and tenant isolation (direct API, not just hidden menus)
| # | Check | Result | Evidence |
|---|---|---|---|
| 3.1 | Every non-public route refuses anonymous callers | OK | `RouteAuditTest::testEveryProtectedRouteRequiresAuth` enumerates **all 101 routes** from the router: 97 must give 401, and 4 are declared public (`/health`, `/auth/login`, signed media file, `/platform/login`). |
| 3.2 | Labour token never gets 200 on staff/admin routes | OK | `RouteAuditTest::testLabourCannotReachStaffRoutes` enumerates every route. Local HTTP spot checks: `/admin/overview`, `/workers`, `/approvals` → 403. |
| 3.3 | Manager limits (settings, wage rates, password resets, security check, money without `finance.post`, users list) | OK | `testDriverAndManagerLimits`; local HTTP: seven manager calls → 403 with the specific reason. |
| 3.4 | Manager site scope | OK | `testManagerSiteScope`. **FIXED:** `Stock::receive` did not apply the site scope; it now does. |
| 3.5 | Cross-tenant **reads** | OK | `testCrossTenantBlocked`: 10 attack calls → 403/404, plus the map, notifications and a tampered signed media URL. |
| 3.6 | Cross-tenant **references on write** | **FIXED (High)** | Seven IDs were stored without a tenant check: `trip_id`, `evidence_media_id`, `vehicle_id`/`item_id` on receive, `receipt_media_id`, `shift_instance_id`, `vendor_party_id` (food), and `worker_id` (staff login). An Admin of firm A could link firm B's photo, trip or worker UUID to their own records. Firm B's data could not be read through this, but the result was cross-firm references and corrupted integrity. All seven now go through `Repo::must` (→ 404). `testCrossTenantReferenceIdsRefused` covers them with positive controls. A full grep of `V::uuid(` across modules found no others; the remaining hits are already resolved through `Repo::must`, `resolveLoc`, `checkTarget` or a tenant-scoped SELECT inside the transaction. |
| 3.7 | Platform operator separated from firm roles | OK | Separate `platform_admins` table and `/platform/login`; the upgrade page accepts only a platform operator (`testPlatformControlPlane`). |
| 3.8 | Prompt injection via voice | OK | Voice text never executes actions directly; suggestions need human approval. Injection phrases are tested (`VoiceSuggestionTest`). |

## 4. Installer, upgrade, rollback
| # | Check | Result | Evidence |
|---|---|---|---|
| 4.1 | Installer locks permanently | OK | Lock file **or** DB row `install_state` 1. After setup: GET and POST → 403, and still 403 after deleting the lock file. The lock check runs before CSRF (`InstallerTest::testInstallerFlowAndPermanentLock`, local HTTP). |
| 4.2 | Installer refuses FOREIGN or non-empty databases and destructive migrations | OK | `testMigratorSafety`. |
| 4.3 | Upgrade safety | **FIXED** | Before: one click, no backup. Now:<br>- you must type `UPGRADE`<br>- an encrypted pre-upgrade backup is written before any migration runs<br>- it refuses if protection is unconfirmed<br>- it is audit-logged<br>- it is forward-only, and destructive migrations are refused<br><br>Local HTTP run: wrong confirmation refused; correct one created `…_preupgrade_…` with 54 encrypted files, then applied a probe migration. |
| 4.4 | Rollback | **FIXED** (new path) | `restore.php --migrate` rebuilds a new empty DB at exactly the backup's schema (`Migrator::applyPending($upTo)`), then restores it. A schema mismatch is refused. `OpsTest::testPreUpgradeBackupRollback`. Procedure: `DEPLOY_LIGHTVALA.md` §6a. **PENDING (host)**. |
| 4.5 | Setup flow CSRF / cookie / CSP | OK | CSRF on every POST. Strict, httponly, `/install/`-scoped session cookie. Nonce CSP. Rate-limited upgrade login. |

## 5. Data protection
| # | Check | Result | Evidence |
|---|---|---|---|
| 5.1 | Backups encrypted at rest | **FIXED** | libsodium secretstream (XChaCha20-Poly1305), key derived from `APP_KEY`, per-file sha256. A wrong key fails, a tampered file is detected, and a failed restore leaves the target empty (`OpsTest`). **Operator duty:** keep an offline copy of `APP_KEY`. |
| 5.2 | AI provider keys | OK | Encrypted with `APP_KEY` (secretbox) and never sent to Flutter. The APK has no secrets (`config.dart` holds only the API URL and firm code). |
| 5.3 | Media | OK | Re-encoded with EXIF/GPS stripped. HMAC-signed, expiring URLs bound to the tenant. |
| 5.4 | Phone-side storage | ACCEPTED RISK / PENDING | Token in Android Keystore-backed secure storage. The offline outbox uses plain sqflite inside the app sandbox; switching to SQLCipher is pending. |

## 6. Findings summary
| Severity | Count | Items |
|---|---|---|
| High | 1 | 3.6 cross-tenant references (**fixed**) |
| Medium | 4 | 5.1 plain backups, 4.3 upgrade without backup, 4.4 no rollback, 1.5 debug detail on staging (**all fixed**) |
| Low | 2 | 3.4 receive site scope (**fixed**). Tests could touch a real config when run on a server (**fixed**: sandboxed app root). |
| Open / accepted | 4 | 1.3 inside-`public_html` residual risk; 2.3 PIN entropy; 5.4 plain outbox; `Cron::recordProtection` silently records nothing if the `install_state` row is missing (only possible on a DB not created by the installer; then backups refuse, which fails safe) |

## 7. Must be proven on the host or phone before production
1. Run the protection check on the real LiteSpeed host (installer step 3, then Admin → Security check), and confirm the 13 manual URL checks.
2. Check that the HTTPS redirect, HSTS and security headers are actually sent (`curl -I`).
3. Run the full test suite on MariaDB (`STAGING_DEPLOY.md` §6).
4. Do the backup → restore → rollback drill on staging.
5. Run device checks D3–D9 (PIN login, forced change, device approval, duty/GPS).
