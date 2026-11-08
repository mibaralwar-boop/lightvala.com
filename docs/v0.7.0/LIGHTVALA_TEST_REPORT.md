# Lightvala v0.7.0 — Test report (PASS / FAIL / NOT RUN / BLOCKED)

Date 8 Nov 2026. Source: branch `claude/single-domain-v0.7.0`; deploy ZIP from commit `4a7335f`. All tests used throw-away
databases and synthetic accounts. **No test logged in to, wrote to, or changed lightvala.com.** Raw outputs: `evidence/`.

Three separate facts, kept separate:
**(a) built + tested from source — YES** · **(b) deployed on lightvala.com — NO (owner uploads)** · **(c) passed on a real Android phone — NOT RUN**

## A. Backend (PHP 8.3.6)
| Suite | Result | Evidence |
|---|---|---|
| `php -l` every PHP file (public_html + tests + tools) | **PASS** (0 errors); deploy ZIP 63/63 | validator output |
| Backend suite on **MariaDB 10.11.14** (engine used by Hostinger) | **PASS 125/125** | `evidence/backend_mariadb.{txt,json}` |
| Backend suite on PostgreSQL 16.15 (portability) | **PASS 124/125, 1 SKIP** (MariaDB-only trigger test) | `evidence/backend_postgres.*` |
| ↳ new `MobileLoginContractTest` (5): firm-less login shape, X-Device-Id binding, phone formats, Hindi-digit PIN, error envelope (`choose_firm`, `device_change_pending`, `install_id`, 401/423), new-phone approval | **PASS 5/5** (both DBs) | |
| ↳ new `FinanceIntegrityTest` (4): FIN-01…04 — **each FAILS on old code, PASSES on fix** | **PASS 4/4** (both DBs) | |
| ↳ new `RouteCoverageTest` (8): lang, pending-attendance scope, repeat-worker match/quick one-day, worker category, trip end, audit log, platform plans/firm status, voice audio fallback | **PASS 8/8** (both DBs) | |
| Runtime permission matrix: 112 routes × Admin/Manager/Driver/Labour + anonymous | **PASS** (invariants asserted) | `evidence/route_role_runtime.json` |
| Route trace: 112/112 routes have handler + runtime role row + functional test | **PASS** | `ROUTE_SCREEN_PERMISSION_TRACE.csv` |
| Financial invariants (balanced journal, integer paise, idempotent replay, no duplicate payout, reversal keeps original, no negative stock/advance, cross-firm denial) | **PASS** | WorkflowTest, DatabaseEngineTest, FinanceIntegrityTest |

## B. Web (real browser: Chrome 153, Playwright 1.58.2)
| Suite | Result | Evidence |
|---|---|---|
| `node --check app.js`, JSON parse of i18n | **PASS** | |
| Unified single-site login (Admin/Manager/Driver/Labour, choose firm, operator, suspended firm, deep links, no JS errors) | **PASS 21/21** | `evidence/unified_login_browser.txt` |
| New login hardening: click burst → 1 request, disabled button, Hindi-digit PIN, offline Hindi text, empty form, **320/360/390/430/768/1280 px in Hindi + English without horizontal overflow**, no JS errors | **PASS 22/22** (old `app.js`: FAIL) | `evidence/web_login_hardening.txt` |
| Admin Staff & Labour walkthrough | **PASS 22/22** | `evidence/admin_staff_browser.txt` |
| Usability unit checks | **PASS 12/12** | `evidence/usability_unit.txt` |
| `tests/http/dashboard_browser.js` | **FAIL — obsolete test** (expects the firm-code field removed in v0.3; fails identically on unmodified `main`) | audit TEST-01 |

## C. Hosting behaviour (real Apache 2.4.58 + mod_php 8.3 + MariaDB; LiteSpeed itself NOT available here)
| Check | Result | Evidence |
|---|---|---|
| End-to-end: installer + token + lock, protection check, private paths 403 (config, storage, backups, logs, src, migrations, bin, dotfiles), headers, HTTP→HTTPS, API with/without rewrite, Authorization header, encrypted backup, broken-host scenario | **PASS 55/55** | `evidence/apache_e2e.*` |
| **Upgrade rehearsal**: v0.6.0 install with seeded data → extract v0.7.0 ZIP like File Manager → health, login, version, trial balance, worker balance, **58/58 tables identical**, config + backups + media untouched, 11 private paths 403, new code active → **rollback** with v0.6.0 ZIP → same checks | **PASS 41/41** | `evidence/upgrade_rehearsal.*` |
| New `.htaccess`: www → 301 `https://lightvala.com` (path+query kept, http and https); `/staging-lightvala/*` → 404 on main host; private paths still 403 | **PASS** (manual curl on Apache) | audit DOM-02/03 |
| Deploy ZIP validator (names, links, root, ratio, secrets, storage, `php -l`, JSON, `node --check`, asset versions, `.htaccess`, manifest + SHA-256) | **PASS** | `evidence/validate_deploy_zip_v0.7.0.txt` |
| Same validator on the raw uploaded hosting archive | **FAIL ×3 (correctly rejected)** | — |
| Rollback ZIP equals live v0.6.0 code | **PASS** — 93/93 existing files byte-identical (`release.json`, versioned `index.html` included) | `CHANGED_FILES.csv` of rollback |

## D. Live lightvala.com (anonymous GET only, GitHub Actions run 42465237165)
| Check | Result |
|---|---|
| `/api/v1/health` ok, db true, `upgrade_pending:false`; live code = v0.6.0 by asset fingerprint | **PASS** (baseline) |
| 19 private paths (`.env`, `.git/*`, config, storage, backups, logs, releases, src, migrations, bin, docs, `.htaccess`, README) | **PASS** — all 403 |
| HTTP → HTTPS 301; HSTS, CSP, nosniff, X-Frame-Options DENY, `Cache-Control: no-store` on API | **PASS** |
| Only one public Lightvala site | **FAIL (current state)** — `staging.lightvala.com` serves a second app; `lightvala.com/staging-lightvala/` serves pages; `www` not redirected → fixed in package (2 of 3) + retirement plan (subdomain) |
| Post-deployment checks on live | **NOT RUN** — package not uploaded yet |
| Authenticated live checks (login, Security check, balances) | **NOT RUN** — needs the owner; never with credentials in chat |

## E. Android (native Flutter)
| Check | Result | Evidence |
|---|---|---|
| `flutter pub get`, `flutter analyze` (Flutter 3.47.9, Dart 3.13.7, JDK 17) | **PASS — No issues found** | CI run 42465546249, `flutter-analyze.txt` in APK evidence |
| `flutter test` | **PASS 77/77** (incl. 30+ new login cases: phone formats, Hindi-digit PIN, double tap with held response, device pending, 423/429/402/500, broken secure storage, forced PIN change, role routing, outbox owner isolation, GPS races, driver restore) | CI log; `flutter-test.txt` |
| `flutter build apk --debug --dart-define=API_BASE=https://lightvala.com/api/v1`, package/permission/API-host/no-staging/signature checks, SHA-256 | see `LIGHTVALA_RELEASE_STATUS.md` (filled from the CI artifact) | CI run |
| Real phone: install, login (Admin/Manager/Labour/Driver), device approval, restart/session, GPS consent + Off-Duty stop, camera, Hindi voice, offline→online | **NOT RUN** (needs the owner's phone) — checklist in deploy guide |
| Signed production APK/AAB | **BLOCKED** — owner keystore not provided (correctly) |

## F. Real-phone checklist for the owner (mark PASS/FAIL)
1. Install `LIGHTVALA_ANDROID_LIVE_INTERNAL_v0.7.0.apk`; app name "लाइटहाउस (लाइव टेस्ट 0.7)"; सर्वर कनेक्शन जाँचें → ✓
2. Admin login → if "नया फोन…" → approve on lightvala.com → login again → Admin Home opens
3. Labour login with PIN typed on the Hindi keyboard → Labour Home
4. Close app fully, reopen → still logged in; Log out → login screen
5. Labour: start duty → GPS notification visible → end duty → notification gone immediately
6. Work photo with camera uploads; airplane mode → entry queued → back online → sent once
7. Hindi voice: "आज की हाज़िरी" → confirmation asked, nothing posted without "हाँ"
