# Lightvala v0.7.3 — v0.7.2 audit, fixes, Admin controls, Android force update, TEST_MATRIX

Branch `claude/admin-control-v0.7.3`, package commit `588adbb38f399ccb098de7fe3da04092077b3ffb`, ZIP sha256 `c0035c447b2b054c026c8898b407210d6b717f0c429e5c073302ce8f71108894` (104 files, schema `005_backup_tracking`).
**Deployed: NO** (live = v0.7.0, verified against the uploaded public_html_1.zip: identical code).

## 1. Source reconciliation
| Source | Finding |
|---|---|
| public_html_1.zip (server snapshot) | = v0.7.0 package (my deploy of 8 Nov), plus runtime/secrets/staging (not used, not repackaged) |
| v0.7.2-admin-controls ZIP | v0.7.0 + 8 changed files (App, AuthService, Request, AdminOverview, MobileUpdates new, Staff, app.js, .htaccess) + **.user.ini (host-managed; dropped)** |
| v0.7.3 | v0.7.2 merged forward + fixes below; nothing newer on the server was lost |

## 2. v0.7.2 audit — defects found and fixed
| ID | Finding | Fix | Test |
|---|---|---|---|
| A-01 | Full suite **not run** for v0.7.2: 2 FAIL (route-audit + permission matrix flagged the new Labour-readable route) | route is intentional (own firm policy, read-only) → allow-lists updated with reason | RouteAuditTest, PermissionMatrixTest |
| A-02 | Force update could be enabled with `minimum_build`=1, with any Play Store app id, or without a tested newer build | force needs enabled + trusted link + min ≥ 2 + write-only `confirm_tested_build`; Play link must be `com.lightvala.lighthouse`; update checks need a link | AdminControlsTest (2) |
| A-03 | Policy and Settings saves read-modify-write `settings_json` without a lock → one Admin's save could erase the other's | both in a transaction with `SELECT … FOR UPDATE` | AdminControlsTest |
| A-04 | Settings audit stored only new values (no rollback info) | audit `before`/`after` | AdminControlsTest |
| A-05 | No change history for the update policy | `GET /admin/mobile-updates` returns last 20 changes; shown in the card | AdminControlsTest, browser |
| A-06 | Admin forms English-only | Hindi-first labels, Hindi validation | browser |
| A-07 | `.user.ini` shipped in the deploy ZIP | excluded (allowlist builder) | validator |
| A-08 | Android half missing (V4 P0) | implemented (§3) | Flutter tests |
Kept from v0.7.2 (reviewed OK): strict operations-settings validation, read-only DB-upgrade check on Admin login (no DDL), Devanagari phone digits, staff import date/duplicate checks, API alias fix, `/staging-lightvala` 404 via mod_rewrite too.

## 3. Android force update (Flutter, build 0.7.3+73)
- `MainActivity.kt` channel `lightvala/app_info`: installed `versionCode`; opens only https lightvala.com / play.google.com (no download/exec inside the app).
- `core/update_policy.dart`: trusted-link rule (same as server), tolerant parsing; **blocks only if** enabled + forced + known build < minimum + trusted link. Unknown build / bad link / offline / timeout / 401 / 503 → never locked out.
- `UpdateController`: first decision from the login response (`mobile_update`), re-check on start and every resume; policy bound to the current session token (a different firm/login never inherits it).
- `screens/update_gate.dart`: non-dismissible Update Required screen (back blocked, no business screens; logout + re-check allowed); optional banner with Later.

## 3b. Admin Control Center web pages added (backend APIs already tested)
| Page | What | Guard |
|---|---|---|
| हिसाब-किताब / Finance | client invoice, client receipt, vendor bill, vendor payment, transfer, opening (Admin); two-step confirm with summary; idempotency key per form; party ledger; monthly P&L; trial balance | Admin or `finance.post` (server-enforced) |
| Cashbook | CSV export (formula-injection safe); **Admin reversal** with required reason → compensating entry, original kept | reversal Admin-only on server |
| मास्टर / Masters | venue (lat+lng both or neither), client/vendor, item (SKU, category, unit), vehicle | Admin |
| बदलाव का रिकॉर्ड / Audit | last 300 firm changes, filter, CSV | Admin |

## 4. TEST_MATRIX
| Area | Test | Result |
|---|---|---|
| PHP | `php -l` all files; ZIP 64 PHP | PASS |
| Backend | MariaDB 10.11 full suite | **PASS 138/138** |
| Backend | PostgreSQL 16 full suite | **PASS 137/138, 1 SKIP** (MariaDB-only trigger) |
| Backend | AdminControlsTest (per-firm policy, role denial, trusted links ×8, forced thresholds 72/73/74, unknown build, settings range/type/unknown keys ×8, audit before/after, no lost update, login check zero DDL ×4 logins, staff import) | **PASS 5/5** |
| Web | admin_controls_browser (card, client refusal, server refusal, save, persists + history, 390/320 px no overflow, Manager hidden, no JS errors) | **PASS 12/12** |
| Web | **admin_center_browser 18/18** (masters add ×4 + venue validation, invoice/receipt two-step, bad amount refused, ledger ₹30,000, trial balance, cashbook CSV, reversal reason + REVERSAL row + closing ₹0, audit list/filter, 320/430 px, Manager hidden + URL redirect, no JS errors) | PASS |
| Web | login_hardening 22/22 · unified_login 21/21 · admin_staff 22/22 | PASS |
| Hosting | Apache e2e (installer, private paths, headers, HTTPS, API, backups) | **PASS 55/55** |
| Hosting | Rehearsal v0.7.0 → extract v0.7.3 → rollback: 58/58 tables identical, config/backups/media untouched, private paths 403, new code active | **PASS 41/41** |
| Package | validator (no secrets/config/storage/staging/.user.ini, manifest, asset versions) | **PASS** |
| Android | flutter analyze / flutter test **108/108** incl. update_policy_test (trust rules, below/equal/above, optional+Later, forced+back, offline/503/401/timeout, login-response first check, session/firm switch, resume release, unknown build) | **PASS** (GitHub Actions run 42510569156) |
| Android | live-API debug APK build | see release status (GitHub release-CDN outages earlier) |
| Real phone | install, login, force/optional update UI, resume | **NOT RUN** (owner) |
| Live | deploy + post-deploy checks | **NOT RUN** (owner uploads; or ask me to run the guarded workflow) |
| Signed release APK/AAB, true in-place forced updates | needs owner release keystore | **BLOCKED** |

## 5. V4 scope not done in this increment (truthful)
Still **NOT IMPLEMENTED**: events/booking calendar editor, stock QR/serials/repair ledger, vehicle trip checklist UI, quotations/invoice PDF/CRM, notification rules, branding/logo, command palette, session-revoke button; existing web Admin screens and APIs remain (see v0.7.0 matrix). Staging retirement still awaits your step-by-step approval. Offsite backup, push notifications, payment/WhatsApp providers: BLOCKED (provider decisions/keys).

## 6. Android test APK (built)
GitHub Actions run 42513071166 (branch `claude/admin-control-v0.7.3`, commit 014d64a): analyze clean, **108/108 tests**, APK
`com.lightvala.lighthouse.v070test` **versionCode 73 / 0.7.3**, API `https://lightvala.com/api/v1` (staging host check passed),
no background location, sha256 `68108f8651a511e6b7e7dc6c689f2813b1e9f9d8bc25bf9f92b98158cbb030ff`. Debug-signed internal test build — NOT a production release.
Download: GitHub → Actions → run 42513071166 → artifact `lightvala-v070-LIVE-internal-debug-apk-49`.
