# Lightvala v0.7.0 — Fix log

Branch `claude/single-domain-v0.7.0` = `main` (v0.6.1 hardening + usability, already containing live v0.6.0)
+ merge of `codex/android-first-build-20261108` + the changes below. Deploy ZIP built from commit `4a7335f`.
Every behaviour change has a test that **fails before and passes after** (verified for the PHP finance tests and the web
login burst test by running them against the old code).

## Backend (PHP 8.3) — shipped in the deploy ZIP
| File / function | Before | After | Tests |
|---|---|---|---|
| `Auth/AuthService.php` `canonicalSecret()` (new), `validateSecret`, `hashSecret`, `login`, `changeOwnSecret` | Devanagari-digit PIN always "wrong" | All-digit secrets mapped to ASCII digits wherever a secret is set or checked; passwords with letters untouched | MobileLoginContractTest (5) |
| `Modules/Payroll.php` `reverseSettlementEntry()` | Reversal left `advance_requests` PAID / `expenses` POSTED; allowed negative advance balance | Guard `advance_already_applied` (worker row lock); re-open advance request; mark expense `REVERSED`; audit `finance.reverse` | FinanceIntegrityTest (4) |
| `Modules/Finance.php` `monthPnl()` | `2026-13` accepted (1970 report) | `YYYY-(01..12)` only | FinanceIntegrityTest |
| `Modules/Ledger.php` `reverse()` | business date in Asia/Kolkata | firm timezone | FinanceIntegrityTest |
| `Modules/Duty.php` `state()` (from Android branch) | — | adds `trip` (own active trip) for driver restore; additive | RolesTest |
| `.htaccess` | www served duplicate; `/staging-lightvala/` served on main host | www → 301 `https://lightvala.com`; `RedirectMatch 404 ^/staging-lightvala(/.*)?$` | Apache checks + e2e 55/55 + rehearsal 41/41 |
| `app.js` `api()`, `loginView()` | no in-flight guard; raw "Failed to fetch"; HTML 5xx unexplained | busy guard + disabled button, Hindi offline/5xx text, Hindi-digit PIN, empty-field check | login_hardening_browser.js 22/22; unified_login 21/21; admin_staff 22/22 |
| `i18n/hi.json`, `en.json` | — | `loginMissing`, `checking` | JSON parse |

No schema change, no migration, no route added/removed.

## Android (Flutter, `mobile/`) — in the source ZIP and APK
| File | Change |
|---|---|
| `lib/core/phone.dart` (new) | `normalizeIndianMobile()` = server rule; `canonicalSecret()` = server rule |
| `lib/screens/login_screen.dart` | one request at a time; normalised phone + Hindi-digit PIN; **no hard-coded firm** (asks firm code only if an old server demands it); specific Hindi text for device approval (where + reference), lock, rate limit, suspended firm, 5xx, bad response, storage failure, TLS, timeout; result under the button with `liveRegion`; 56 dp targets, autofill hints. `ChangeSecretScreen`: busy, confirm field, PIN rule, logout |
| `lib/core/session.dart` | secure-storage failures never crash start-up (`storageWasReset`); `SessionStoreError` on save; tolerant `caps` |
| `lib/config.dart` | removed `legacyLiveFirm` |
| `android/app/build.gradle.kts`, `pubspec.yaml` | internal test package `com.lightvala.lighthouse.v070test`, label "लाइटहाउस (लाइव टेस्ट 0.7)", version `0.7.0+70` |
| merged from Codex branch | RoleRouter listens to auth changes; 401-race guard; session write order; native Admin Home, staff create, device approvals, cashbook/stock read; outbox owner binding; GPS upload serialisation; driver trip restore |
| `test/login_v070_test.dart` (new), `test/login_transition_test.dart`, `test/widget_test.dart` | 30+ new/updated cases (phone, PIN digits, double tap with held response, device pending, 423/429/402/500, broken storage, forced change) |

## Tooling / CI (repository only, never in the deploy ZIP)
| File | Purpose |
|---|---|
| `tools/build_safe_hostinger_zip.py` | allowlist + denylist + secret scan, deterministic ZIP from a clean commit, `release.json`, versioned assets, manifest, SHA-256, `CHANGED_FILES.csv` vs live snapshot |
| `tools/validate_release_zip.py` | independent check (names, links, root, ratio, paths, secrets, storage, `php -l`, JSON, `node --check`, asset versions, `.htaccess`, manifest) |
| `tools/route_trace.py` | generates `ROUTE_SCREEN_PERMISSION_TRACE.csv` from code + runtime permission matrix |
| `tests/MobileLoginContractTest.php`, `FinanceIntegrityTest.php`, `RouteCoverageTest.php` | 17 new backend tests |
| `tests/http/login_hardening_browser.js`, `upgrade_rehearsal.php` | web login + File-Manager upgrade/rollback rehearsal on Apache |
| `.github/workflows/android-build.yml` | live-API internal APK only; analyze/test with `pipefail`; package/API/permission/signature checks; evidence artifact; bounded retry for transient downloads |
| `.github/workflows/live-readonly-probe.yml` | anonymous GET-only live probe |
| `.github/workflows/release.yml` | `staging` target removed |
