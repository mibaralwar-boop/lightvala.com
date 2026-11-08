# Requirements traceability: LightVala / Lighthouse

## 8 November 2026 hardening update (unreleased)

Current source/tests supersede historical status for the changed media, operator login and path workflows. LV-03–07, LV-17 and LV-18 map to `Media.php`, `Platform.php`, `RateLimit.php`, `Request.php`, `App.php` and `HardeningTest`. No migration. See current audit/feature matrix/test results; older V-NOW rows below describe 7 November, not live verification today. SaaS billing, privacy policy, serialized assets and full native/physical acceptance are still gaps or blocked decisions.


Snapshot 2026-11-07 (updated after the production go-live) for branch `claude/new-session-qhuv3c` (rc1 = `f149fe9`, plus the hardening commits made the same day).

**Sources:**
- `LIGHTVALA_CLAUDE_CODE_MASTER_PROMPT_2026-11-07.md` §1–§19, and its Appendices 1–7, which are identical to the repo files `docs/planning/*`, `design/LIGHTHOUSE_MASTER_BUILD_PROMPT.md`, `docs/v0.2.1-rc1/18_*`, `FEATURE_GAP_REPORT.md`, `STAGING_DEPLOY.md` and `mobile/README_BUILD.md`.
- Details of the older feature rows are in `public_html/app/docs/01_FEATURE_STATUS_MATRIX.md`; this file does not replace it.

**Status classes:**
- **V-NOW**: implemented and verified by a test run in this session (2026-11-07). Evidence is in `docs/web-release/evidence/`.
- **V-HIST**: implemented; evidence only from an earlier run.
- **IMPL**: implemented, not verified (needs a device, the real host or a key).
- **PARTIAL**: some of it exists.
- **MISSING**: not built.
- **BLOCKED**: needs an owner account, input or decision.

Test names refer to `tests/*.php` (backend, run on MariaDB 10.11 and PostgreSQL 16), `tests/http/*` (Apache replica + Chromium) and `mobile/test/*`.

## A. Platform, tenancy, roles
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| A1 | Multi-firm SaaS; every business table tenant-keyed; tenant only from the server session | `Core/Ctx`, `Core/Repo`, migration 001 | `TenantIsolationTest` ×3 | V-NOW |
| A2 | Cross-firm IDs refused on write, even for firm Admins | `Repo::ref`, `Perm::canSite` | `testCrossTenantReferenceIdsRefused` | V-NOW |
| A3 | Exactly 3 firm roles; Driver = Manager capability template | `Auth/Perm`, `users.role` CHECK | `RolesTest::testOnlyThreeRolesAndDriverIsNotARole`, `PermissionMatrixTest` | V-NOW |
| A4 | Role + tenant + site + ownership on every API operation | `Auth/Perm`, every module | `RouteAuditTest` (101 routes), `PermissionMatrixTest` (4 roles × all routes) | V-NOW |
| A5 | Platform operator as a separate control plane | `Modules/Platform`, `platform_admins` | `AuthDeviceTest::testPlatformOperatorSeparateFromFirmRoles` | V-NOW (API + web console `#platform`/`/platform` on lightvala.com, v0.3.0: browser checks; production pending approval) |
| A6 | Plans/entitlements enforced per endpoint | stored only | — | MISSING |
| A7 | Subscription payments | — | — | BLOCKED (owner approval and provider) |
| A8 | Branding name/colours; logo upload UI | `tenants.branding_json` | — | PARTIAL (logo UI MISSING) |

## B. Authentication and devices (no OTP)
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| B1 | Password (staff) / PIN (labour); no OTP routes | `Auth/AuthService::login` | `AuthDeviceTest::testHealthIsPublicAndNoOtpRoutes`, `…WeakSecretsRefused` | V-NOW |
| B2 | Lockout, rate limit, no user enumeration | `AuthService`, `RateLimit` | `…LockoutNoEnumeration`, `…RateLimitPerIpAndAccount` | V-NOW |
| B3 | Admin-created accounts, reset, forced change | `setSecret`, `must_change_secret` | `…SecretPolicyResetAndMustChange`; Flutter `widget_test` role router | V-NOW |
| B4 | One active phone; second phone waits for Admin; approval revokes the old one | `device_bindings`, `decideDevice` | `…SecondDeviceBlockedUntilAdminApproval`, `…DeviceRejectKeepsOldPhone`; Flutter login test | V-NOW (API/widget); device D5 NOT RUN |
| B5 | Keystore-backed secrets; random install credential | `mobile/lib/core/session.dart`, `kv.dart` | `mobile/test/unit_test.dart` session | V-NOW (unit); device NOT RUN |
| B6 | Labour on the website: own data only; device-bound actions app-only | `AuthService::LABOUR_WEB_ROUTES`, `guard()` | `LabourWebTest` ×5, `AuthDeviceTest::testLabourWebSessionIsOwnDataOnly`, browser, staging 39/39 | V-NOW (v0.3.0, staging; production pending approval) |
| B7 | One login for all: firm and role from the account (no firm code, no role choice); choose-firm only for multi-firm people | `AuthService::login/verifyCandidates` | `UnifiedLoginTest` ×6, browser 21/21, staging 39/39 | V-NOW (v0.3.0, staging; production pending approval) |

## C. Events, sites, calendar
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| C1 | Client / vendor / venue / event / site / task / shift / assignment modelled separately | migration 001, `Modules/Masters` | `WorkflowTest::testConcurrentSitesAndPrefillPrefersAssignment` | V-NOW |
| C2 | Multiple concurrent sites, multi-day events, cross-midnight Night shift | `Payroll::ensureShift/currentShift` | `…DoubleShiftAndIndividualRates` (night 14:30Z → 02:30Z) | V-NOW |
| C3 | Site lifecycle and closure gate (photo, stock, pending items) | `Masters::SITE_FLOW`, `closeChecklist` | `…SiteClosureGate` | V-NOW |
| C4 | Calendar: empty dates stay empty | `Me::calendar` (omits dates); Flutter `hajiri_screen` | — | IMPL (no dedicated test) |
| C5 | Site-readiness % score | checklist only | — | MISSING |

## D. Duty, GPS, privacy
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| D1 | Consent before duty; GPS only On Duty | `Duty::start` (consent version), Flutter `duty_flow.dart` | `…OffDutyStopsGpsAndHidesFromMap`; Flutter "consent first" | V-NOW |
| D2 | Off Duty stops collection locally FIRST (even offline); server rejects later samples | `DutyTracker.stop`, `stopDutyFlow`; `Duty::ingest` | Flutter "Off Duty stops GPS before server", "while offline"; backend late-sample test | V-NOW |
| D3 | Off-duty users never shown with coordinates; stale is labelled | `Duty::map`, `locationState` | `…OffDutyStopsGpsAndHidesFromMap` (STALE) | V-NOW |
| D4 | Auto-off after shift + grace; end-of-duty reminder | `Cron::autoOffDuty`, `dutyEndReminders` | `…CronAutoOffDuty`; Hostinger cron runs every 5 min (staging + production observed) | V-NOW |
| D5 | Foreground service with notification, no background-location permission | `AndroidManifest.xml`, geolocator `ForegroundNotificationConfig` | merged-manifest check of the built debug APK (2026-11-07) | V-NOW (build); device D6–D9 NOT RUN |
| D6 | Queued stale duty actions must not resurrect tracking after logout/revoke | server rejects (`ingest` on non-active duty); `onUnauthorized` stops the tracker | backend reject test; Flutter server-STOP test | PARTIAL (no explicit "logout then replay" test) |
| D7 | Geofence / venue prefill, one clarification question | `Modules/Prefill` | `…PrefillPrefersAssignment` | V-NOW (assignment-vs-GPS case) |

## E. Workers, attendance, wages, ledger
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| E1 | Stable worker ID; no-phone and one-day workers | `workers`, `Workers::quickOneDay`, `matches` | `…AssistedAttendanceProvenance` | V-NOW (assisted); quick-one-day IMPL |
| E2 | Assisted attendance labelled, assistant device location, second approver | `Attendance::assisted/decide` | `…AssistedAttendanceProvenance`, `RolesTest::…OwnAssistedAttendance` | V-NOW |
| E3 | Per-worker shift rate; Day + Night = 2×; two sites in one shift = one wage, allocation sums | `Payroll::accrue/siteAllocation` | `…SiteSwitchMidShiftPaysOneShift`, `…DoubleShiftAndIndividualRates` | V-NOW |
| E4 | Advance ≠ wage expense; request ≠ approval ≠ payment; cash posts once | `Payroll::requestAdvance/decideAdvance/payAdvance/settle` | `…AdvancePaymentLedgerAndCashbookOnce` (₹4,000 − ₹1,500 − ₹2,000 = ₹500) | V-NOW |
| E5 | Example: ₹1,000 earned, ₹300 advance applied, ₹500 paid → ₹200 pending | same engine | — | IMPL (engine covers it; no dedicated test) |
| E6 | Six days × ₹800, date-wise allocation, unpaid-day count | `earningStatuses`, `plan` | — | IMPL (no dedicated test) |
| E7 | Integer paise, immutable journal, reversals | `Modules/Ledger`, optional triggers | `DatabaseEngineTest::testJournalIsAppendOnlyInCode`, `…OptionalJournalTriggersOnMariaDb` | V-NOW |
| E8 | Concurrent / duplicate payouts post once | `Core/Idempotency` | `DatabaseEngineTest::testConcurrentIdempotentPaymentPostsOnce` (4 processes) | V-NOW |
| E9 | Partial / late / hourly / overtime policy | `partial_shift_policy=ADMIN_DECIDES`, fraction | — | BLOCKED (policy decision) |
| E10 | Labour correction/dispute requests | — | — | MISSING |

## F. Voice, suggestions, approvals
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| F1 | Transcript → intent → server validation → suggestion (never a posting) | `Voice/RuleParser`, `VoiceService` | `…VoiceReportsGroupIntoOneCardWithConflict` | V-NOW |
| F2 | 20+20+18 → one card, conflict, explicit quantity, no stock movement | `Suggestions` | same test; Flutter grouped-approval test | V-NOW |
| F3 | Injection text and other people's payments never act; advance needs a yes | `RuleParser::INJECTION`, `confirm` | `…VoiceInjectionAndPaymentToOtherNeverActs`; Flutter voice test | V-NOW |
| F4 | OpenAI/Gemini gateway, keys server-side encrypted | `Voice/AiGateway` | V-HIST (fake transport) | BLOCKED (live key) |
| F5 | On-device Hindi STT/TTS | `mobile/lib/services/voice.dart` | — | IMPL (device NOT RUN) |
| F6 | Admin alias-approval UI; offline ASR | — | — | MISSING |

## G. Stock, transport, food, media
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| G1 | Custody chain, partial receipt, transfer, damage, returns reconcile | `Modules/Stock` | `…StockLifecycleReconciles` | V-NOW |
| G2 | Receipt scoped to granted site / own trip | `Perm::requireSiteOrOwnTrip` | `RolesTest::testStockReceiveSiteScope` | V-NOW |
| G3 | Driver trips, pickup/drop ≠ attendance, manifest without wages/phones | `Modules/Transport` | `…AssistedAttendanceProvenance`, `RolesTest::testDriverLimits` | V-NOW |
| G4 | Food ordered/received/consumed separate; warnings; retries | `Modules/Food` | `…FoodCountsSeparateAndIdempotent` | V-NOW |
| G5 | Completion photo required; video optional; EXIF stripped; signed tenant-bound URLs | `Modules/Media` | `…CompletionNeedsPhotoAndUploadIdempotent`, `TenantIsolationTest` | V-NOW |
| G6 | Bounded video chunks | `Media::videoChunk` | `DatabaseEngineTest::testVideoChunksBoundedByDeclaredSize` | V-NOW |
| G7 | Serial/QR assets, maintenance; thumbnails; Flutter video UI | — | — | MISSING |

## H. Finance and reporting
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| H1 | Cashbook per account; trial balance; monthly P&L | `Modules/Finance` | `…AdvancePaymentLedgerAndCashbookOnce` | V-NOW |
| H2 | Voice "₹1,500 diesel" → expense draft, Admin posts | `RuleParser FUEL_EXPENSE_DRAFT`, `Expenses` | V-HIST | IMPL (no rc1 test) |
| H3 | Quotations, refunds UI, due reminders, bank reconciliation, PDF/Excel/CSV | — | — | MISSING |

## I. Mobile app (Flutter)
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| I1 | Hindi default; exactly 5 labour actions | `labour_home.dart`, `strings.dart` | Flutter widget test | V-NOW |
| I2 | Encrypted offline outbox with stable IDs | `core/outbox.dart`, `crypto_box.dart` | Flutter unit test (SQLite FFI) | V-NOW |
| I3 | Loader retry/refresh re-renders | `widgets/common.dart` | Flutter grouped-approval test | V-NOW |
| I4 | Debug APK for staging | `mobile/` | built 2026-11-07, manifest inspected | V-NOW (build only) |
| I5 | Signed release APK/AAB | `build.gradle.kts` (fails without key.properties) | signing pipeline proven with a throwaway key; real signing BLOCKED | BLOCKED (owner keystore) |
| I6 | Real-phone checks D3–D14 | — | — | NOT RUN |

## J. Hosting, security, operations
| # | Requirement | Where | Evidence | Status |
|---|---|---|---|---|
| J1 | Private files blocked (layered `.htaccess`), protection self-check | root/app `.htaccess`, `Core/Protection` | Apache e2e 55/55; **real Hostinger LiteSpeed**: staging 38/38 and production 23/23 (29 paths, Security check PASS) | V-NOW (Apache + Hostinger) |
| J2 | HTTPS for root AND `/api`; `Authorization` reaches PHP | `api/.htaccess`, `Core/Request` | Apache e2e | V-NOW (Apache) |
| J3 | Headers incl. CSP `frame-ancestors` header | root `.htaccess` | Apache e2e + browser 7/7 | V-NOW (Apache) |
| J4 | Generic errors on staging/production | `Config::showDebug` | `ErrorDisclosureTest` | V-NOW |
| J5 | Encrypted backups, verify, restore, rollback into a NEW DB | `Core/Crypto`, `Backup`, `bin/restore.php` | `OpsTest` ×8; **on Hostinger**: staging backup + verify + restore --migrate into a new DB; production first backup verified | V-NOW |
| J6 | Typed UPGRADE + verified pre-upgrade backup | `Core/Upgrade`, install upgrade page | `OpsTest`, Apache e2e | V-NOW |
| J7 | Installer token, protection gate, permanent lock | `Install/Installer`, `install/index.php` | `InstallerTest` ×6, Apache e2e | V-NOW |
| J8 | Authorize before validating input (no validation oracle) | `App.php`, `Finance::reverse`, `Stock::move`, `Masters::setSiteStatus` | `PermissionMatrixTest` | V-NOW (fixed 2026-11-07) |
| J9 | Staging on Hostinger, S1–S11 | staging.lightvala.com | `docs/web-release/03_*`, `evidence-staging/` | V-NOW (S1–S9, S11 PASS; S10 not runnable on shared DB) |
| J10 | Production on lightvala.com | rc2 SHA-256 239cad86… | `docs/web-release/04_*`, `evidence-production/` | V-NOW: **LIVE** 2026-11-07 (23/23 apex + www, browser 7/7, cron scheduled run, encrypted backup) |
| J11 | General per-token throttling; privacy export/deletion | — | — | MISSING |
| J12 | Firebase push; SMS/IVR; map tiles; biometric | — | — | BLOCKED (accounts/decisions) / MISSING |

