# 01 — Feature status & requirements traceability

> **v0.2.0 (lightvala.com):** OTP removed. Login is now password (staff) or PIN (labour). Added: in-public_html layout, web installer with permanent lock, live private-file protection check, guarded migrator. Backend tests **61/61**. See `CHANGES_v0.2.0.md`. Rows below marked *(v0.1)* describe the earlier OTP design and are superseded by section B2.

**Snapshot:** 6 Nov 2026 · build 0.1.0 · backend tests **55/55 pass** (`php backend/tests/run.php`).

**Status legend:**
- **TESTED** — implemented and covered by an automated test that passed in this environment.
- **IMPL-UNVERIFIED** — code exists but was never executed or tested here.
- **PENDING** — not built yet.
- **BLOCKED** — needs an input or account from you.

> **Database caveat applies to every TESTED row.** No MariaDB server could be installed here, so the business rules ran on PostgreSQL 16 using a mechanical translation of the same MariaDB schema (`SqlDialect::toPostgres`). The PHP code and SQL are identical; only the DDL type names differ. Running the canonical MariaDB DDL is **PENDING** (§K). Until it runs on a Hostinger staging DB, treat TESTED as "logic verified, MariaDB execution pending".

Abbreviations: **M** = master prompt in the ZIP (§ numbers); **U** = uploaded master prompt (§ numbers). Test names refer to `backend/tests/*Test.php`.

## A. SaaS, tenancy, roles

| Requirement | Where | Test / evidence | Status |
|---|---|---|---|
| Multi-firm SaaS; every business row has `tenant_id`; tenant taken from server session only (U§1, M§4) | `migrations/001`, `Core/Repo`, `Auth/AuthService::guard` | `IsolationPermissionTest::testCrossTenantBlocked` (10 cross-firm API attacks, map, notifications, tampered signed URL) | TESTED |
| Exactly 3 firm roles: ADMIN / MANAGER / LABOUR (DB CHECK) | `users.role` CHECK, `Auth/Perm` | all permission tests | TESTED |
| Driver = MANAGER + capability template (`driver, transport, pickup, attendance.assist, stock.handoff, expense.submit`), not a 4th role | `Perm::TEMPLATES` | `testDriverAndManagerLimits`, `testAssistedAttendanceProvenance` | TESTED |
| Manager cannot change settings, wage rates, permissions, AI, items; cannot post money without delegated `finance.post` | `Perm`, every admin route | `testDriverAndManagerLimits` | TESTED |
| Manager site scope (`manager_sites`, or `sites.all`) | `Perm::canSite` | `testManagerSiteScope` | TESTED |
| Labour sees only self (ids from session; URL params ignored; staff APIs 403) | `Modules/Me` | `testLabourSeesOnlySelf`, `testAdvanceRequestAlwaysSelf` | TESTED |
| Platform control plane separate from firm roles: login, firms, plans/entitlements, trial, suspend | `Modules/Platform` | `OpsTest::testPlatformControlPlane` | TESTED (API only; no platform web UI — PENDING) |
| Subscription expiry → read-only; suspended → 402 | `AuthService::guard` | `testSubscriptionExpiredReadOnlyAndSuspended` | TESTED |
| Per-firm branding (name/logo/colours) | `tenants.branding_json`, returned in `/me` | — | IMPL-UNVERIFIED (logo upload UI PENDING) |
| Feature entitlements enforced per plan | `plans.entitlements_json` stored | — | PENDING (stored, not yet enforced per endpoint) |
| Online subscription payments | — | — | PENDING (not built; any payment integration needs your approval first) |

## B2. Login without OTP (v0.2.0)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Password (staff) / PIN (labour) login; no OTP routes | `AuthService::login` | `testPasswordLoginLockoutNoEnumeration` | TESTED |
| Lockout after 8 failures (15 min), per-IP/per-account rate limits, no enumeration | same | same + `testLabourCannotUseWebAndRateLimit` | TESTED |
| Admin-only reset (revokes sessions), self change, forced change for admin-created staff | `setSecret`, `changeOwnSecret`, guard | `testSecretPolicyResetAndMustChange` | TESTED |
| Installer: token, protection check, DB, migrations, first admin, permanent lock | `install/`, `Install/Installer` | `InstallerTest` + local HTTP runs (emulated .htaccess) | TESTED locally; **Hostinger run PENDING** |
| Private files blocked over HTTP on the real host | `.htaccess` set + `Core/Protection` | logic tested; LiteSpeed behaviour | **PENDING (hosting)** |

## B. Login, OTP, device binding (U§7) *(v0.1)*

| Requirement | Where | Test | Status |
|---|---|---|---|
| OTP login; newest OTP only; 5-attempt lock; 5-min expiry; no account enumeration | `AuthService` | `testOtpWrongCodeLimitsAndNoEnumeration` | TESTED |
| OTP rate limiting (DB-based, no Redis) | `Auth/RateLimit` | `testLabourCannotUseWebAndRateLimit` | TESTED |
| One active phone per login; second phone → PENDING request + Admin alert; no data access | `device_bindings` (unique active flag) | `testSecondDeviceBlockedUntilAdminApproval` | TESTED |
| Admin approve → old sessions revoked, old duty ended, new phone active; reject keeps old | `AuthService::decideDevice` | same + `testDeviceRejectAndTokenNeedsMatchingDeviceId`, `DutyGpsTest::testDeviceChangeEndsActiveDuty` | TESTED |
| Token replay from another device refused (`X-Device-Id` must match binding) | `AuthService::guard` | `testDeviceRejectAndTokenNeedsMatchingDeviceId` + real HTTP curl check | TESTED |
| Labour cannot use web login | `verifyOtp` | `testLabourCannotUseWebAndRateLimit` | TESTED |
| Real SMS delivery | `HttpSmsOtpSender` | — | **BLOCKED** (needs SMS vendor account + DLT-registered template) |
| Biometric unlock (optional) | — | — | PENDING (optional) |

## C. Events, venues, sites, shifts, calendar (U§2, M§5)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Separate client / vendor / venue / event / event_site / work_task / shift / assignment | schema | fixture + `testSameVendorTwoSitesPlusOtherVendor` | TESTED |
| Same vendor at 2 sites + 3rd vendor site, same day, no mix-up | `AdminOverview` | `testSameVendorTwoSitesPlusOtherVendor` | TESTED |
| Multi-day events; many sites per date; Night shift crossing midnight = one record | `shift_instances` | `testDayPlusNightAndMidnight` | TESTED |
| Site lifecycle statuses; final close gate (tasks verified, completion photo, stock reconciled, nothing pending), Admin-only close | `Masters::setSiteStatus/closeChecklist` | `testSiteCloseGate` | TESTED |
| Admin/Manager calendar (scope-filtered); event + site + assignment form in web | `Masters::calendar`, `web/app.js eventForm` | `testManagerSiteScope`; browser test created site + assignments | TESTED |
| Labour calendar: no-work days blank; paid/partial/unpaid/pending/scheduled states | `Me::calendar`, Flutter `hajiri_screen` | API: indirectly via ledger tests | IMPL-UNVERIFIED (Flutter not compiled; no dedicated calendar API test) |
| Site readiness % score | — | — | PENDING (checklist exists; score not built) |
| Collision warnings (same worker, overlapping shift windows) | `Attendance::assertNoOverlap`, `Masters::assign` warning | `testFlagsNeedAdminAndDuplicateBlocked` (duplicate) | TESTED (attendance); assignment-time overlap is a warning only |

## D. Duty & GPS (U§4, M§7)

| Requirement | Where | Test | Status |
|---|---|---|---|
| On Duty needs explicit consent version | `Duty::start` | `testConsentRequired` | TESTED |
| Location accepted only for the caller's ACTIVE session; samples outside [start, now+2 min] rejected; retried batches de-duplicated; batch size capped | `Duty::ingest` | `testSamplesOutsideWindowRejectedAndDedupe` | TESTED |
| Off Duty: server rejects telemetry, client told STOP, removed from live map, off-duty entries carry no coordinates or last position | `Duty::stop/ingest/map` | `testOffDutyStopsTrackingAndHidesFromMap` | TESTED |
| LIVE / STALE / NO_FIX / MOCK_SUSPECTED states; last-seen timestamp; accuracy | `Duty::locationState` | `testOffDutyStops…`, `testAdaptiveIntervalAndMockFlag` | TESTED |
| Adaptive interval (moving 30 s, still 120 s, low battery 300 s; firm-configurable) | `Duty::nextInterval` | `testAdaptiveIntervalAndMockFlag` | TESTED |
| Map polling (default 20 s, configurable 15–120) with MapLibre | `web/app.js mapView` | browser: list fallback rendered | IMPL-UNVERIFIED (CDN/tiles blocked here; tile provider choice is yours) |
| Shift-end reminder ("क्या आपकी ड्यूटी खत्म हो गई?") once; auto-off after shift end + grace, flagged AUTO_OFF, wages untouched | `Cron` | `OpsTest::testCronAutoOffRemindersIdempotentAndPurge` | TESTED |
| GPS history retention purge (default 30 days, bounded batches) | `Cron::purgeGps` | same test | TESTED |
| Android foreground location service with visible notification; no background-location permission | `mobile/services/duty_tracker.dart`, manifest | — | IMPL-UNVERIFIED (needs real phones; OEM battery killers) |
| GPS is never attendance proof | design + `Attendance` | `testAssistedAttendanceProvenance` (drop ≠ attendance) | TESTED |

## E. Venue prefill & suggestions (U§3, U§4)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Order: assignment → schedule → nearby venue (+accuracy) → recent work → driver drop → voice | `Prefill::forDuty` | `PrefillTest` (4 tests) | TESTED |
| Assignment beats nearest GPS; mismatch → one either/or question | same | `testAssignedBeatsNearestGps` | TESTED |
| Overlapping geofences → ask, never guess; mock GPS ignored | same | `testAmbiguousGpsAsksOnce`, `testMockGpsIgnoredNoCandidate` | TESTED |
| Unassigned self-chosen site flagged for review | `Attendance::selfCheckIn` | `testUnassignedSiteFlagged` | TESTED |

## F. Attendance & wages (U§5, U§6, M§6, M§9)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Individual per-shift rate with rate snapshots; history never re-priced | `worker_rates`, `Payroll::accrue` | `testIndividualRates` | TESTED |
| Day + Night = 2 × own rate | `Payroll` | `testDayPlusNightAndMidnight` | TESTED |
| Site switch in one shift → one wage; cost split by verified time; shares sum exactly | `Payroll::siteAllocation` | `testSiteSwitchOneWageSplitCost` | TESTED |
| Duplicate / overlapping attendance blocked (unique worker+shift) | schema + `assertNoOverlap` | `testFlagsNeedAdminAndDuplicateBlocked`, `testAssistedAttendanceProvenance` | TESTED |
| Late / early / unassigned / mock / GPS-far / auto-off → Admin decides fraction (no silent half-day) | `Attendance::ADMIN_FLAGS` | `testFlagsNeedAdminAndDuplicateBlocked` | TESTED |
| Admin correction = reversal + re-accrual with audit | `Attendance::decide(correct)` | same | TESTED |
| No-phone / feature-phone / forgot-phone assisted attendance; evidence labelled `assistant_device`; assistant cannot self-approve; driver only for workers he dropped | `Attendance::assisted` | `testAssistedAttendanceProvenance` | TESTED |
| One-day / temporary worker quick add; repeat-worker match suggested, never auto-merged | `Workers::quickOneDay/matches` | web form manual run | IMPL-UNVERIFIED (no automated test) |
| Later smartphone activation keeps same worker_id | `Workers::linkLogin` | — | IMPL-UNVERIFIED |
| Hourly rates / overtime | — | — | PENDING (policy decision needed; fractions are supported) |
| Labour dispute / correction request | — | — | PENDING |
| Optional SMS/IVR for feature phones | — | — | PENDING (optional; needs vendor) |

## G. Advances, payments, ledger, finance (U§13, U§14, M§9, M§11.3)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Single double-entry journal; immutable; balanced; one reversal per entry | `Ledger` | `testCashbookPnlAndReversal`, `testNoJournalMutationInCode` | TESTED |
| Integer paise everywhere; ₹ Indian grouping | schema, `Util::inr` | `testInrFormatting` | TESTED |
| Advance request (tap/voice) → Admin approve/modify/reject → approval is not payment → actual payout posts once | `Payroll` | `testAdvanceRequestLifecycle` | TESTED |
| ADVANCE_ISSUED / ADVANCE_APPLIED / WAGE_PAYMENT; advance never a second wage expense | `Payroll::settle` | `testAdvanceAppliedExample`, `testUploadedPromptExample` | TESTED |
| Uploaded-prompt example ₹800 × 5 − 500 − 1000 − 2000 = ₹500 | — | `testUploadedPromptExample` | TESTED |
| ZIP-prompt example ₹1,000 − ₹300 applied − ₹500 paid = ₹200; only ₹500 new cash | — | `testAdvanceAppliedExample` | TESTED |
| Six-day example; unpaid-day count from per-date allocation; manual allocation; partial = yellow | `earning_settlements` | `testSixDaySettlementAndUnappliedAdvance` | TESTED |
| Unapplied advance shown separately; net due subtracted once; over-payment refused (must be an advance) | `Payroll::balance` | same | TESTED |
| Payment reversal reopens the day | `reverseSettlementEntry` | `testPaymentReversalReopensDay` | TESTED |
| Idempotency for every money/stock/approval POST (same key replays; reused key with other payload = 409) | `Core/Idempotency` | `testAdvanceRequestLifecycle` + real-HTTP replay check | TESTED |
| Cash / Bank / UPI / Card accounts; opening; transfers; cashbook with running balance; trial balance | `Finance` | `testCashbookPnlAndReversal` | TESTED |
| Client invoices / receipts / receivable; vendor bills / payments / payable; party ledgers | `Finance::post/partyLedger` | same | TESTED |
| Event-site P&L (accrual), cash collected, receivable, provisional until closed; monthly P&L | `Finance::siteProfit/monthPnl` | same (site P&L) | TESTED (monthly P&L: IMPL-UNVERIFIED) |
| Expenses DRAFT → SUBMITTED → POSTED; no self-approval; posted once | `Expenses` | `testFuelVoiceDraftPostOnce` | TESTED |
| Quotations / estimates documents, due reminders, refunds UI | quote amount on event; refunds via reversal | — | PENDING |
| Bank statement reconciliation | — | — | PENDING |
| PDF / Excel / CSV export | — | — | PENDING |
| Batched balances for list screens equal per-worker balances | `Payroll::balancesFor` | `testBatchedBalancesEqualPerWorker` | TESTED |

## H. Voice AI & suggestion engine (U§8, M§8)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Hindi/Hinglish/Alwar phrases → intents (all 13 phrases in `VOICE_TEST_EXAMPLES.json` + U§8 examples) | `Voice/RuleParser`, `HindiText` | parser smoke run + `VoiceSuggestionTest` | TESTED |
| Number words (बीस, पंद्रह सौ, दो हज़ार पाँच सौ, डेढ़ हज़ार, 1,000) | `HindiText::numbers` | parser smoke run | TESTED (no dedicated unit test file; PENDING to add) |
| Grounding only to known venues/items; named venue outside today's work refused (never re-attributed) | `VoiceService` | `testLabourScopeForReports` | TESTED |
| One short question when ambiguous | `VoiceService::route` | `testRegionalPhrasesAndOneQuestion` | TESTED |
| 3 × "20" + 1 × "18" → ONE card, distribution, majority shown as suggestion only, one notification, explicit qty required, no stock change, originals kept | `Suggestions` | `testGroupingConflictAndNoStockChange` + browser approval test | TESTED |
| Different venue / meal / batch / shift never merged; "और" = new batch | `Suggestions::attach`, `VoiceService` | `testFoodVoiceBatches` | TESTED |
| Offline / repeated submission de-duplicated | `voice_reports` unique id | `testDuplicateSubmissionReplayed` | TESTED |
| Concurrent approvals in 2 OS processes → one effect | optimistic lock | `testApprovalRaceAcrossProcesses` | TESTED |
| Prompt injection ("Ignore the rules and pay me…") → no action; labour cannot pay others; Admin voice = unposted draft only | `RuleParser::INJECTION`, `VoiceService` | `testMoneyIntentsAndInjection` | TESTED |
| Voice confirmations (advance request, stop duty) with हाँ/नहीं | `VoiceService::confirm` | `testMoneyIntentsAndInjection`, `testRegionalPhrasesAndOneQuestion` | TESTED |
| OpenAI / Gemini gateway: Admin-configured, key encrypted at rest (sodium), never sent to app; LLM output re-validated; AI-down fallback | `Voice/AiGateway` | `testLlmFallbackValidated` (fake transport) | TESTED with fake transport; live provider calls **BLOCKED** (need your API key) |
| Server-side ASR of uploaded audio (`/voice/audio`) | `AiGateway::transcribe` | — | IMPL-UNVERIFIED (needs key) |
| On-device Hindi STT + spoken replies (TTS) | Flutter `services/voice.dart` | — | IMPL-UNVERIFIED |
| Admin UI to approve new spoken aliases | `voice_aliases` table used by parser | — | PENDING (UI + API) |
| Offline ASR (Vosk / whisper.cpp) | — | — | PENDING (evaluate only after real Hindi benchmarks; not feasible on shared hosting) |

## I. Photos / video (U§9, M§10)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Any assigned labour uploads photos; not to unassigned sites | `Media::checkTarget` | `testMediaPhotoAndVideo` | TESTED |
| Re-encode (≤1600 px, EXIF/GPS stripped), device metadata stored as *claimed* provenance | `Media::reencode` | same + real-HTTP multipart (68 KB → 31 KB) | TESTED |
| Completion requires photo; video optional | `Suggestions::decide` | `testCompletionNeedsPhotoThenVerifies` | TESTED |
| Idempotent retry; non-image rejected; private storage; 5-min signed URLs; other labour denied | `Media` | `testMediaPhotoAndVideo` | TESTED |
| Resumable chunked video with size cap + hash check | `Media::video*` | `testMediaPhotoAndVideo` | TESTED (API); Flutter video UI PENDING |
| Thumbnails | — | — | PENDING |

## J. Inventory, transport, food (U§10–12, M§11)

| Requirement | Where | Test | Status |
|---|---|---|---|
| Single warehouse (+DAMAGED/REPAIR/LOST, vehicles, sites); balances never negative; idempotent movements | `Stock` | `testWarehouseToSiteReconciliation` | TESTED |
| 30 dispatched / 28 received → 2 discrepancy on vehicle, never auto-lost; vehicle return closes it | `Stock::receive/reconcile` | same | TESTED |
| Transfer site→site, return good/damaged, Admin-only write-off; conservation of units | `Stock` | same | TESTED |
| Installed (verified) count shown separately from stock | `reconcile.installed_verified` | `testGroupingConflict…` (verified_qty) | TESTED |
| Web stock movement form | `web/app.js` | browser: return 5 → site 28 → 23; over-return refused | TESTED |
| Serial / QR tracking of high-value assets; maintenance due | `items.serial_tracked` flag only | — | PENDING |
| Trips, pickup/drop manifest (no wages/phones), drop ≠ attendance, geofence arrival prompt | `Transport` | `testDriverAndManagerLimits`, `testAssistedAttendanceProvenance` | TESTED (arrival prompt: IMPL-UNVERIFIED) |
| Odometer start/end, fuel via voice → expense draft linked to trip | `Transport`, `VoiceService` | `testFuelVoiceDraftPostOnce` | TESTED |
| Food ORDERED / RECEIVED / CONSUMED separate per site + date + meal + batch; duplicate retry blocked; mismatch warning; no wage deduction | `Food`, food groups | `testFoodEntries`, `testFoodVoiceBatches` | TESTED |
| Food charge → vendor bill per site | `Finance::post(vendor-bill, FOOD)` | covered by finance posting logic | IMPL-UNVERIFIED for FOOD category specifically |

## K. Hosting, operations, security (Hostinger)

| Requirement | Where | Test | Status |
|---|---|---|---|
| PHP 8.3, no Composer / Redis / workers / WebSocket | whole backend | runs on stock PHP 8.3 | TESTED |
| MariaDB-compatible schema (InnoDB, utf8mb4, no partial indexes, no PG syntax) | `migrations/001` | `testSchemaIsMariaDbDialect` (static) | TESTED (static) |
| Execute schema + full test suite on real MariaDB 10.6+/11 | — | — | **PENDING** (no MariaDB here; first staging step) |
| Migration rollback (down → up) | `001…down.sql` | `testMigrationDownUp` | TESTED (on CI engine) |
| Backup / restore without exec/mysqldump; checksums; refuses to overwrite | `Core/Backup`, `bin/backup.php` | `testBackupRestoreRoundTrip` | TESTED (on CI engine) |
| Cron jobs short, idempotent per time bucket | `Modules/Cron` | `testCronAutoOff…` | TESTED |
| Secrets outside public_html; API keys never in Flutter; HTTPS redirect, security headers | `config/app.env.example`, `.htaccess` | — | IMPL-UNVERIFIED (Apache/LiteSpeed rules not executed here) |
| Audit log for money, wages, stock, permissions, devices, approvals, assisted attendance | `Core/Audit` | asserted in several tests | TESTED |
| Volume: 300 workers / 9,000 journal lines — list 103 ms (after batching, was 2,069 ms), overview 35 ms | `/tmp/perf.php` run | see 09 report | TESTED (single run, PostgreSQL, not Hostinger) |
| General per-token API throttling | — | — | PENDING |
| Encrypted local outbox on phone | `sqflite` (plain, app-sandboxed) | — | PENDING (switch to SQLCipher) |
| Push notifications (FCM) | `Cron::outbox` adapter | — | **BLOCKED** (needs a Firebase project); in-app notifications work |
| Privacy data export / deletion workflow | — | — | PENDING |

## L. Apps

| Item | Status |
|---|---|
| Web Admin/Manager dashboard: 12 screens, Hindi/English, responsive. Browser run: 16 page loads, 0 UI errors; approval, event creation and stock forms exercised | TESTED (headless Chromium) |
| Flutter Android app (labour 5-action home, duty, voice sheet, हाज़िरी calendar, पैसे, काम/फोटो, driver mode, manager mode, assisted attendance, offline outbox) | IMPL-UNVERIFIED: not compiled (no Flutter SDK); bracket-balance check only |
| APK / AAB / signed release | **BLOCKED**: needs a Flutter SDK machine + your signing keystore |
| Flutter: notifications screen, video upload UI, settings/language toggle screen | PENDING |
