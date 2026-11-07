# 13: Security audit, Lighthouse v0.2.1-rc1 (pre-staging)

**Code audited:** the uploaded v0.2.0 deploy build, as changed on branch `claude/new-session-qhuv3c` (tag `v0.2.1-rc1`).

**Method:**
- Line review of every place a client-supplied ID is stored or used (`V::uuid(`, `$b['…_id']`), plus auth, installer, backup and upgrade.
- 63 automated backend tests on **MariaDB 10.11.14** (and PostgreSQL 16) through the real router.
- 55-check end-to-end run on **Apache 2.4.58 + mod_php 8.3 + MariaDB**, with the exact ZIP layout and real `.htaccess` processing.
- Headless Chromium against that server.

Evidence files are in `evidence/`.

**Not available:** Hostinger itself (LiteSpeed), Android phones and an Android SDK.

Verdict key:
- **FIXED**: defect found and fixed, with a regression test.
- **OK**: verified by a test or a recorded run.
- **PENDING (host / device)**: can only be proven on the real server or a phone.
- **ACCEPTED RISK**: known limitation, documented.

## 1. Findings in this round
| # | Sev. | Finding | Status | Evidence |
|---|---|---|---|---|
| F1 | **High** | Cross-tenant reference IDs stored without a tenant check:<br>- expense `receipt_media_id`<br>- food `shift_instance_id` and `vendor_party_id`<br>- stock `trip_id` and `evidence_media_id` (move + receive)<br>- staff `worker_id`<br>- platform `plan_id` | **FIXED** (`Repo::ref`) | `TenantIsolationTest::testCrossTenantReferenceIdsRefused`: 24 hostile calls → 404 with positive controls, and a scan of firm-A rows finds no firm-B ID |
| F2 | **High** | `Authorization` header lost on Apache's `/api` rewrite, so every authenticated API call got 401 on a real server | **FIXED** (`api/.htaccess` + `Request` fallback) | `apache_e2e.json` "authenticated /me"; browser login test |
| F3 | **High** | `/api/*` reachable over plain HTTP: the sub-folder `.htaccess` replaced the root HTTPS redirect, so bearer tokens could travel in clear text | **FIXED** | `apache_e2e.json` 3× "plain HTTP never serves" |
| F4 | Medium | `Perm::canSite` true for any site ID for Admin / `sites.all` (no firm check), e.g. another firm's food summary returned 200 | **FIXED** | `TenantIsolationTest::testCrossTenantReadsBlocked` |
| F5 | Medium | Stock receipt not scoped: managers outside granted sites, drivers without a trip | **FIXED** (`Perm::requireSiteOrOwnTrip`) | `RolesTest::testStockReceiveSiteScope` |
| F6 | Medium | Plain-text backups (password hashes, wages, phones) | **FIXED** (encrypted) | `OpsTest::testBackupIsEncryptedAndVerifiable`, `…WrongKeyTamperAndTruncationDetected`; e2e `grep` of the live backup finds no phone or hash |
| F7 | Medium | One-click upgrade without a backup; no rollback | **FIXED** | `OpsTest::testUpgradeNeeds…`, `…FailedUpgradeThenRollbackWithRestoreMigrate` (real MariaDB half-applied DDL → restored) |
| F8 | Medium | Exception text and file:line shown on staging | **FIXED** | `ErrorDisclosureTest` (production, staging, empty and unknown env hide; only local/test show) |
| F9 | Low | Video upload accepted ~1 GB of chunks regardless of declared size | **FIXED** | `DatabaseEngineTest::testVideoChunksBoundedByDeclaredSize` |
| F10 | Low | CSP `frame-ancestors` only in a meta tag (ignored by browsers) | **FIXED** (header) | e2e header check; browser: 0 console errors |
| F11 | App bug | Flutter `Loader` retry/refresh never re-rendered (`setState` returning a Future) | **FIXED** | `widget_test.dart` grouped-approval test |

## 2. Checks carried over from the v0.2.1 audit, now executed
| Area | Result | Evidence |
|---|---|---|
| Every non-public route refuses anonymous callers (101 routes, 4 public) | OK | `RouteAuditTest::testEveryProtectedRouteRequiresAuth` |
| Labour token never gets 200 on any staff route (all routes enumerated) | OK | `RouteAuditTest::testLabourCannotReachStaffRoutes` |
| Manager limits: settings, rates, resets, security check, money, users list, self-grant, AI config, other workers' pay | OK | `RolesTest::testManagerLimits` (12 calls → 403) |
| Driver = manager template; no wages or phones in the manifest | OK | `RolesTest::testOnlyThreeRoles…`, `…testDriverLimits` |
| Password/PIN: bcrypt; weak PINs refused; same error for unknown user or wrong secret; lock after 8 failures; per-IP limit | OK | `AuthDeviceTest` (5 tests) |
| Secrets never in the audit log; only sha256 of session tokens stored | OK | `AuthDeviceTest::testSecretsAreHashedAndNeverLogged` |
| One active phone per account; second phone → pending request; Admin approval revokes the old sessions and ends its duty | OK (API) / **PENDING (device)** | `AuthDeviceTest::testSecondDeviceBlockedUntilAdminApproval` |
| Labour cannot use the web dashboard | OK | `AuthDeviceTest::testLabourCannotUseWebDashboard` |
| Installer: token 0600 and executes silently; rotates after 10 failures; HTTPS; protection PASS required; config 0600; password never echoed; foreign DB refused; permanent lock even without the lock file | OK on Apache / **PENDING (Hostinger)** | `InstallerTest` (6), `apache_e2e.json` "Web installer" + "After install" |
| Private files: 29 paths incl. case/encoding tricks blocked; backups and `.enc` blocked | OK on Apache / **PENDING (LiteSpeed)** | `apache_e2e.json` |
| Protection check detects a broken host (all `.htaccess` removed) → FAIL → backups refused; restored → PASS | OK on Apache | `apache_e2e.json` "Broken-host simulation" |
| `config.php` prints nothing even with `.htaccess` gone (PHP still executes) | OK | same |
| Security headers: HSTS, XFO DENY, nosniff, no-referrer, CSP (header + meta), no X-Powered-By | OK on Apache / **PENDING (LiteSpeed)** | `apache_e2e.json` |
| Dashboard makes no external requests (no CDN) | OK | `browser.txt` |
| Journal append-only (code scan) + optional MariaDB triggers apply cleanly | OK | `DatabaseEngineTest` |
| MariaDB-only paths: duplicate 1062, real deadlock 1213 retried, 4 concurrent same-key payments → 1 posting | OK | `DatabaseEngineTest` |
| Mobile app: no secrets in the APK; HTTPS only; token + install ID in Keystore storage; outbox AES-GCM encrypted; no background location; `allowBackup=false` | OK (code + unit tests) / **PENDING (device)** | `mobile/test/unit_test.dart`, `AndroidManifest.xml` |

## 3. Accepted / open risks
1. **Everything inside `public_html`** (the hosting requirement).
   - If the host ever ignores `.htaccess`:
     - `config.php` still prints nothing
     - backups are encrypted
     - the hourly check alerts Admins and stops backups
   - If PHP execution were also disabled, `config.php` would be readable. The installer refuses to run without PHP, and the API would be down.
2. **6-digit labour PIN**: about 768 guesses per day per account under the current limits. Accepted for self-only labour data.
3. **No general per-token API throttling** (login and upgrade are rate-limited). PENDING.
4. **Server ASR (`/voice/audio`) and live OpenAI/Gemini calls** have never been executed; they need your API key.
5. **Old v0.2.0 plain backups** on the server stay readable to anyone with file access until you delete them (see CHANGES).
6. **`APP_KEY` loss = backups unrecoverable.** Keep the offline copy (DEPLOY §3a).

## 4. Must be proven on Hostinger / phones before production
Staging checks S1–S9 (`app/docs/STAGING_DEPLOY.md`) and device checks D3–D14 (`mobile/README_BUILD.md`).
