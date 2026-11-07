# Admin Staff & Labour: test report (v0.4.0-rc1, 2026-11-07)

Logs and screenshots are in `docs/testing/evidence-admin-staff/`.

## Environment
- **Local:** Ubuntu 24.04, PHP 8.3.6, MariaDB 10.11.14, PostgreSQL 16.15, Apache 2.4 + mod_php (`lh.test`), Chromium (Playwright), Flutter.
- **Real host:** Hostinger staging (`staging.lightvala.com`, LiteSpeed, PHP 8.3, own MariaDB `u245900320_lhstg`). Production was not touched.

## Commands and results
| Suite | Command | Result |
|---|---|---|
| Backend, MariaDB | `php tests/run.php --driver=mysql` | **87/87 PASS** (`backend_mariadb.txt`) |
| Backend, PostgreSQL | `php tests/run.php --driver=pgsql` | **86 PASS, 1 SKIP** (MariaDB-only trigger migration) |
| Apache 2.4 e2e (fresh installer run incl. migration 003) | `php tests/http/e2e_apache.php --docroot=/var/www/lh/public_html --base=https://lh.test` | **55/55** |
| Browser: Staff & Labour walkthrough | `node tests/http/admin_staff_browser.js http://127.0.0.1:8099 <accounts.json> <dir>` (local env from `tests/http/local_ui_env.php`) | **17/17**, no JS errors (`browser_admin_staff.txt`, `screens/`) |
| Browser: single-site login (regression) | `node tests/http/unified_login_browser.js …` | **21/21** |
| Flutter | `flutter analyze`; `flutter test` | clean; **22/22** |
| Real staging host | `remote_web_checks.php --mutate`, run server-side | **40/40** + 1 INFO (`staging_web_checks.json`) |
| Staging DB upgrade | `migrate.php up UPGRADE` (one-shot) | `003_staff_profiles` applied; pre-upgrade backup `20261107_142902_preupgrade_e992e4dcc133ec5e` **verify ok** (54 tables) |

## Spec acceptance items (§8)
| # | Item | Result | Evidence |
|---|---|---|---|
| 1 | Admin sees "Staff & Labour" + "+ Add Labour / Staff" on desktop and phone | PASS | browser checks 1–4, screenshots `d01`, `m01`, `d02`, `m02` |
| 2 | Smartphone Labour + PIN can log in and sees only own data | PASS | `StaffAdminTest::testLabourWithSmartphone…`, browser "new Labour logs in …" (`m11`) |
| 3 | No-phone Labour without login: assisted attendance and pay ledger | PASS | `testNoPhoneLabour…` (driver-assisted attendance → approved → ₹700 earned) |
| 4 | Driver = Manager + transport; no wage/settings/payroll | PASS | `testDriverIsRestricted…` (9 calls → 403), browser restricted menu |
| 5 | Manager cannot create Admin or change rates: 403, not 500 | PASS | `testManagerCannotCreate…` |
| 6 | Cross-firm ids rejected on employee/assignment/wage/device endpoints | PASS | `testCrossFirmIds…` (9 endpoints) + existing `TenantIsolationTest` (cash, food, stock, media) |
| 7 | Same-day multi-venue: no duplicate shift pay; Day+Night = two | PASS (existing) | `WorkflowTest::testSiteSwitchMidShiftPaysOneShift`, `…DoubleShiftAndIndividualRates` |
| 8 | Rate change keeps earlier wages; advances/payouts reconcile | PASS | `testEditIsAudited…RateChangeIsProspective`, `WorkflowTest::testAdvancePaymentLedgerAndCashbookOnce` |
| 9 | Double submit/import never duplicates people or money | PASS | `testDoubleSubmit…`, `testBulkImport…` (same key → replay), `DatabaseEngineTest::testConcurrentIdempotentPaymentPostsOnce` |
| 10 | Duplicate mobile, cross-firm membership, ambiguous login without leakage | PASS | `testDoubleSubmit…` (409, other firm not matched), `UnifiedLoginTest` |
| 11 | Device change revokes the old session; unapproved second device blocked | PASS | `testRevokeDevice…`, `AuthDeviceTest` |
| 12 | On/Off Duty stops GPS; honest stale state | PASS (server + Flutter tests) / real device **NOT RUN** | `WorkflowTest::testOffDutyStopsGps…`, Flutter tests |
| 13 | Voice quantities merge, keep disagreement; approval only | PASS (existing) | `WorkflowTest::testVoiceReportsGroupIntoOneCardWithConflict` |
| 14 | Upload validation; no secrets in the web root/repo | PASS | `TenantIsolationTest`, Apache e2e private paths, `build_release.sh` refusal list |
| 15 | Real MariaDB; concurrency/retry/no duplication | PASS | MariaDB 87/87; concurrent idempotent payment test; host `[2002]` retry verified on staging |
| 16 | Encrypted backup + restore before a live change | PASS | `OpsTest`; staging pre-upgrade backup verified |
| 17 | Flutter build/analyze/tests; real Android | analyze/test PASS; real device **NOT RUN**; no new APK needed (app unchanged) | `flutter_*.txt` |
| 18 | Accessibility, mobile UX, Hindi/English, audit history, end-to-end creation | PASS (automated); manual screen-reader audit **NOT RUN** | browser + screenshots |

## Found and fixed during testing
- A duplicate mobile on any login create gave **500**; now 409.
- Employee code collision risk.
- Link-styled buttons and an oversized checkbox (visual).
- Real host: `[2002]` DB refusal **outlasted** the 2-retry window once. Retry was raised to 4 (≈ 3 s); staging then passed 40/40.

## Not verified
- Real phones.
- Production (deliberately untouched).
- Concurrency under real user load on the shared host.
- FCM push (not implemented).
