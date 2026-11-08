# Lightvala v0.7.0 — Feature / role / gap matrix

Status words: **COMPLETE_TESTED** (code + automated test evidence), **PARTIAL**, **BUG→FIXED**, **NOT IMPLEMENTED**,
**BLOCKED** (needs a secret, provider or owner decision), **NOT RUN** (needs a real phone / live account).
Per-route detail for all 112 API routes: `ROUTE_SCREEN_PERMISSION_TRACE.csv` (112/112 have a runtime role row and at least
one functional backend test; 68 are called by the website, 41 by the Android app; the rest are API/headless by design).

## Roles (server-enforced; nobody picks a role)
| Role | Web (lightvala.com) | Android | Evidence |
|---|---|---|---|
| ADMIN | full dashboard, staff, payroll, finance, stock, devices, settings, system | Admin Home: overview, staff list, new staff, device approvals, cashbook + stock balances (read) | RolesTest, StaffAdminTest, admin_home_test, admin_reports_test |
| MANAGER (site_manager) | scoped dashboard; own sites only | Manager Home (approvals, assisted attendance, duty) | RolesTest::testManagerSiteScope, RouteCoverage pending-scope |
| Driver = MANAGER + driver template | restricted menu | Driver Home: vehicle, trip start/restore, assisted attendance gate | RolesTest::testDriverLimits, driver_restore_test |
| LABOUR | own data only (money, days, jobs, advance request) | Labour Home: duty/GPS, hajiri, kaam/photo, paise, voice | LabourWebTest, TenantIsolationTest, widget tests |
| Platform operator (e-mail) | firms list/create/suspend, plans | — | AuthDeviceTest, RouteCoverage platform test |

## The 33 backlog rows — outcome in v0.7.0
| ID | Feature | Outcome | Evidence / reason |
|---|---|---|---|
| LV-001 | Mobile PIN/password login | **BUG→FIXED** (8 defects) · real phone **NOT RUN** | Audit §2; Flutter 80+ tests, MobileLoginContractTest 5/5 |
| LV-002 | Single canonical website | **PARTIAL→ready**: www→apex 301, `/staging-lightvala/` 404 in package; staging subdomain retirement awaits approval | Apache checks, live probe |
| LV-003 | Unsafe original ZIP | **FIXED**: allowlist builder + independent validator; raw archive rejected | `validate_v070.txt` |
| LV-004 | Preserve MariaDB records | **COMPLETE_TESTED (rehearsal)**: 58 tables identical after upgrade and rollback; live backup = owner step A (**NOT RUN** by me) | `upgrade_rehearsal.json` 41/41 |
| LV-005 | Tenant/capability matrix | **COMPLETE_TESTED**: 112 routes × 4 roles at runtime + cross-firm tests | PermissionMatrixTest, TenantIsolationTest, RouteCoverageTest |
| LV-006 | Android native Admin home | **PARTIAL**: overview, staff list/create, devices, cashbook/stock read are native; payroll settle, finance postings, stock moves, staff edit/import are web-only | admin_home.dart, admin_reports_screen.dart |
| LV-007 | Device binding/approval | **COMPLETE_TESTED** (server + app); two-phone hardware test **NOT RUN** | MobileLoginContractTest::testNewPhoneApprovalTransfersTheSession |
| LV-008 | Staff edit/rate/import | **COMPLETE_TESTED on web/API**; native edit/import **NOT IMPLEMENTED** | StaffAdminTest (11 tests) |
| LV-009 | Attendance & shift rules | **COMPLETE_TESTED** for day/night, midnight, overlap, assisted, second approver; late/overtime money rules **BLOCKED (policy)** | WorkflowTest, RolesTest |
| LV-010 | Payroll & payouts | **COMPLETE_TESTED + FIN-01/02 fixed**; native settle **NOT IMPLEMENTED** | FinanceIntegrityTest, WorkflowTest |
| LV-011 | Cashbook/ledger/P&L | **COMPLETE_TESTED** (+FIN-03/04); CSV/PDF export, bank reconciliation **NOT IMPLEMENTED** | FinanceIntegrityTest |
| LV-012 | Stock custody | **COMPLETE_TESTED** (no negative, shortfall on vehicle, reconcile); QR/serial **NOT IMPLEMENTED** | WorkflowTest::testStockLifecycleReconciles |
| LV-013 | Driver trips | **COMPLETE_TESTED** (owner-only end, odometer, restore); signature/checklist **NOT IMPLEMENTED** | RouteCoverageTest, driver_restore_test |
| LV-014 | Hindi voice hardware | Server rules + confirm-before-act **COMPLETE_TESTED**; server ASR provider **BLOCKED** (no key); microphone **NOT RUN** | WorkflowTest voice tests, RouteCoverage voice fallback |
| LV-015 | Photos/video | **COMPLETE_TESTED** (v0.6.1 hardening suite); camera **NOT RUN** | HardeningTest (14) |
| LV-016 | Offline outbox isolation | **COMPLETE_TESTED** (A→B→A); reboot on device **NOT RUN** | outbox_ownership_test |
| LV-017 | Per-role menus | **COMPLETE_TESTED** web (320–1280 px, hi/en, no overflow); Android widget tests at 393 dp | login_hardening_browser, unified_login_browser, widget tests |
| LV-018 | v0.6.1 hardening on top of live | **DONE**: included via `main`; live still v0.6.0 until upload | CHANGED_FILES.csv |
| LV-019 | Release manifest/rollback | **COMPLETE_TESTED**: manifest, SHA-256, rollback ZIP byte-identical to live, rehearsal 41/41 | dist + evidence |
| LV-020 | Quotation/booking | **NOT IMPLEMENTED** — needs pricing/tax/invoice-series decisions | — |
| LV-021 | QR/serialized equipment | **NOT IMPLEMENTED** — needs custody/label decision | — |
| LV-022 | Vendor bills import / bank match | **NOT IMPLEMENTED** (vendor-bill posting exists) | — |
| LV-023 | CRM / due reminders | **NOT IMPLEMENTED** — consent/messaging provider needed | — |
| LV-024 | Subscription enforcement | Plans, trial, expiry read-only mode **COMPLETE_TESTED**; payment gateway **BLOCKED** (no provider chosen) | AuthDeviceTest::testSuspendedFirmAndExpiredPlan |
| LV-025 | Notifications | In-app **COMPLETE_TESTED**; push/WhatsApp/SMS **BLOCKED** (no Firebase/provider) | Notify via tests |
| LV-026 | Privacy retention | **BLOCKED** (retention policy decision); GPS only on duty is enforced | WorkflowTest::testOffDutyStopsGps… |
| LV-027 | Offline-first UX | **PARTIAL** (outbox, retry, Hindi errors); autosave drafts **NOT IMPLEMENTED** | — |
| LV-028 | Monitoring | Backup/restore-test/upgrade alerts **COMPLETE_TESTED**; latency/crash reporting **NOT IMPLEMENTED** | BackupPolicyTest |
| LV-029 | Packing list / job costing | Site P&L + close checklist **COMPLETE_TESTED**; packing list **NOT IMPLEMENTED** | WorkflowTest::testSiteClosureGate |
| LV-030 | Invoice/export templates | **NOT IMPLEMENTED** (legal/tax decision) | — |
| LV-031 | Native Flutter source | **DONE**: merged + source ZIP delivered | — |
| LV-032 | CI tests/source delivery | **DONE**: Android CI (analyze, tests, live APK, checks), live read-only probe | GitHub Actions |
| LV-033 | Staging cleanup | **PLANNED, NOT EXECUTED** — owner approval gate | LIGHTVALA_STAGING_RETIREMENT_PLAN.md |

## Blocked items and what unblocks them
| Item | Needs |
|---|---|
| Signed production APK/AAB | Owner's release keystore kept outside chat (GitHub secret or local `key.properties`) + approval |
| Offsite encrypted backup | Bucket + keys (S3-compatible), entered by the owner in `config.extra.php` |
| Push notifications | Firebase project + `google-services.json` + server key |
| Server Hindi speech-to-text | AI provider key (Admin → AI settings, stored encrypted server-side) |
| Late/overtime/partial-shift pay, food deductions, tax/GST, invoice series | Written business rules from the owner |
