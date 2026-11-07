# 09: Test report, Lighthouse v0.2.1-rc1

Every result below was produced by running the commands shown, in the development environment, on 2026-11-07. Raw outputs are in `evidence/`. Nothing here was run on Hostinger or on a phone.

## Summary
| Suite | Command | Environment | Result |
|---|---|---|---|
| Backend (MariaDB) | `php tests/run.php --driver=mysql` | 10.11.14-MariaDB-0ubuntu0.24.04.1, PHP 8.3.6 | **63/63 pass**, 0 fail (also 3 consecutive clean runs during development) |
| Backend (PostgreSQL) | `php tests/run.php --driver=pgsql` | PostgreSQL 16.15 | **62 pass**, 0 fail, 1 skip (MariaDB-only trigger test) |
| HTTP end-to-end | `php tests/http/e2e_apache.php` | Apache/2.4.58 (Ubuntu), mod_php 8.3, MariaDB 10.11.14 | **55/55 pass** |
| Browser | `node tests/http/dashboard_browser.js` | Chromium (Playwright), 390×844 viewport | **7/7 pass**; screenshot `evidence/dashboard_after_login.png` |
| Flutter static | `flutter analyze` | Flutter 3.47.9 / Dart 3.13.7 | **No issues** |
| Flutter tests | `flutter test` | same (unit + widget tests, SQLite via FFI) | **20/20 pass** |
| Android build | `flutter build apk` | — | **NOT RUN: BLOCKED.** The Android SDK host `dl.google.com` is refused by this environment's network policy |
| Hostinger staging | `app/docs/STAGING_DEPLOY.md` S1–S12 | — | **NOT RUN** (owner's hosting account) |
| Real phones | `mobile/README_BUILD.md` D3–D14 | — | **NOT RUN** |

## Master-prompt §18 scenarios → test
| §18 | Scenario | Test | MariaDB | PostgreSQL |
|---|---|---|---|---|
| 1 | Concurrent sites, two for one vendor; no mix-up | `WorkflowTest::testConcurrentSitesAndPrefillPrefersAssignment` | PASS | PASS |
| 2 | Site switch mid-shift → one Day wage, split cost | `WorkflowTest::testSiteSwitchMidShiftPaysOneShift` | PASS | PASS |
| 3 | Day + Night = 2× own rate; midnight Night = one record | `WorkflowTest::testDoubleShiftAndIndividualRates` | PASS | PASS |
| 4 | ₹600 vs ₹800 workers | `WorkflowTest::testDoubleShiftAndIndividualRates` | PASS | PASS |
| 5 | No-phone worker assisted by driver; no fake worker GPS | `WorkflowTest::testAssistedAttendanceProvenance` | PASS | PASS |
| 6 | 20/20/18 → one card, conflict, no stock adjustment | `WorkflowTest::testVoiceReportsGroupIntoOneCardWithConflict` | PASS | PASS |
| 7 | Repeated voice / offline retry not duplicated | `WorkflowTest::testVoiceReportsGroupIntoOneCardWithConflict` | PASS | PASS |
| 8 | Assigned venue preferred over nearest GPS | `WorkflowTest::testConcurrentSitesAndPrefillPrefersAssignment` | PASS | PASS |
| 9 | Off Duty stops server acceptance + hides from map; stale labelled | `WorkflowTest::testOffDutyStopsGpsAndHidesFromMap` | PASS | PASS |
| 10 | Second phone blocked until Admin approval; old session revoked | `AuthDeviceTest::testSecondDeviceBlockedUntilAdminApproval` | PASS | PASS |
| 11 | Labour A cannot see Labour B (API, URL, file link) | `TenantIsolationTest::testLabourCannotSeeCoworkers` | PASS | PASS |
| 12 | Driver cannot see salaries; manager cannot change Admin settings | `RolesTest::testDriverLimits` | PASS | PASS |
| 13 | Advance request → approval → payment → ledger + cashbook once | `WorkflowTest::testAdvancePaymentLedgerAndCashbookOnce` | PASS | PASS |
| 14 | Advance not double-counted as expense in P&L | `WorkflowTest::testAdvancePaymentLedgerAndCashbookOnce` | PASS | PASS |
| 15 | Dispatch, partial receipt, transfer, damage, return reconcile | `WorkflowTest::testStockLifecycleReconciles` | PASS | PASS |
| 16 | Food ordered/received/consumed; batches; retries blocked | `WorkflowTest::testFoodCountsSeparateAndIdempotent` | PASS | PASS |
| 17 | Completion photo mandatory; video optional; upload retry idempotent | `WorkflowTest::testCompletionNeedsPhotoAndUploadIdempotent` | PASS | PASS |
| 18 | Flaky network / GPS denied / mic denied / battery killed / noisy Hindi | `mobile tests (outbox, tracker, widget); device part NOT RUN` | — | — |
| 19 | Multi-tenant blocked for API, media, map, accounting, writes | `TenantIsolationTest::testCrossTenantReadsBlocked + …ReferenceIdsRefused` | PASS | PASS |
| 20 | Backup restore + migration rollback, non-production | `OpsTest::testFailedUpgradeThenRollbackWithRestoreMigrate` | PASS | PASS |

## All backend tests (MariaDB run)
| Test | MariaDB | PostgreSQL | ms |
|---|---|---|---|
| `AuthDeviceTest::testHealthIsPublicAndNoOtpRoutes` | PASS | PASS | 2 |
| `AuthDeviceTest::testPasswordLoginLockoutNoEnumeration` | PASS | PASS | 947 |
| `AuthDeviceTest::testRateLimitPerIpAndAccount` | PASS | PASS | 2645 |
| `AuthDeviceTest::testSecretsAreHashedAndNeverLogged` | PASS | PASS | 355 |
| `AuthDeviceTest::testWeakSecretsRefused` | PASS | PASS | 139 |
| `AuthDeviceTest::testLabourCannotUseWebDashboard` | PASS | PASS | 331 |
| `AuthDeviceTest::testMobileTokenNeedsItsDeviceId` | PASS | PASS | 262 |
| `AuthDeviceTest::testSecondDeviceBlockedUntilAdminApproval` | PASS | PASS | 723 |
| `AuthDeviceTest::testDeviceRejectKeepsOldPhone` | PASS | PASS | 329 |
| `AuthDeviceTest::testSecretPolicyResetAndMustChange` | PASS | PASS | 506 |
| `AuthDeviceTest::testLogoutRevokesServerSide` | PASS | PASS | 123 |
| `AuthDeviceTest::testSessionExpiry` | PASS | PASS | 129 |
| `AuthDeviceTest::testSuspendedFirmAndExpiredPlan` | PASS | PASS | 133 |
| `AuthDeviceTest::testPlatformOperatorSeparateFromFirmRoles` | PASS | PASS | 251 |
| `DatabaseEngineTest::testUniqueViolationCodeIsRecognised` | PASS | PASS | 2 |
| `DatabaseEngineTest::testUtf8mb4HindiAndStrictMode` | PASS | PASS | 130 |
| `DatabaseEngineTest::testDeadlockIsRetried` | PASS | PASS | 118 |
| `DatabaseEngineTest::testConcurrentIdempotentPaymentPostsOnce` | PASS | PASS | 305 |
| `DatabaseEngineTest::testOptionalJournalTriggersOnMariaDb` | PASS | SKIP | 156 |
| `DatabaseEngineTest::testJournalIsAppendOnlyInCode` | PASS | PASS | 1 |
| `DatabaseEngineTest::testVideoChunksBoundedByDeclaredSize` | PASS | PASS | 281 |
| `ErrorDisclosureTest::testDebugOnlyInLocalAndTest` | PASS | PASS | 135 |
| `ErrorDisclosureTest::testValidationErrorsCarryNoInternals` | PASS | PASS | 128 |
| `InstallerTest::testSetupTokenFileAndRotation` | PASS | PASS | 3 |
| `InstallerTest::testTokenRotatesAfterTenFailures` | PASS | PASS | 3 |
| `InstallerTest::testDatabaseStepRefusesForeignDbAndNeverEchoesPassword` | PASS | PASS | 14 |
| `InstallerTest::testFirstAccountsLockPermanently` | PASS | PASS | 207 |
| `InstallerTest::testProtectionCheckFailsSafe` | PASS | PASS | 145 |
| `InstallerTest::testProtectionWithoutInstallStateIsFailSafe` | PASS | PASS | 1 |
| `OpsTest::testBackupIsEncryptedAndVerifiable` | PASS | PASS | 331 |
| `OpsTest::testWrongKeyTamperAndTruncationDetected` | PASS | PASS | 362 |
| `OpsTest::testRestoreRoundTripIntoNewDatabase` | PASS | PASS | 713 |
| `OpsTest::testFailedRestoreLeavesTargetEmpty` | PASS | PASS | 739 |
| `OpsTest::testSchemaMismatchRefusedAndLegacyPlainNeedsFlag` | PASS | PASS | 738 |
| `OpsTest::testBackupCliRefusesWithoutProtectionAndWritesEncrypted` | PASS | PASS | 487 |
| `OpsTest::testUpgradeNeedsConfirmationProtectionAndWritesPreUpgradeBackup` | PASS | PASS | 343 |
| `OpsTest::testDestructiveOrModifiedMigrationsRefused` | PASS | PASS | 5 |
| `OpsTest::testFailedUpgradeThenRollbackWithRestoreMigrate` | PASS | PASS | 884 |
| `OpsTest::testPruneKeepsNewestBackups` | PASS | PASS | 3 |
| `RolesTest::testOnlyThreeRolesAndDriverIsNotARole` | PASS | PASS | 412 |
| `RolesTest::testManagerLimits` | PASS | PASS | 432 |
| `RolesTest::testManagerSiteScope` | PASS | PASS | 388 |
| `RolesTest::testStockReceiveSiteScope` | PASS | PASS | 984 |
| `RolesTest::testDriverLimits` | PASS | PASS | 387 |
| `RolesTest::testManagerCannotApproveOwnAssistedAttendance` | PASS | PASS | 404 |
| `RouteAuditTest::testEveryProtectedRouteRequiresAuth` | PASS | PASS | 5 |
| `RouteAuditTest::testLabourCannotReachStaffRoutes` | PASS | PASS | 322 |
| `TenantIsolationTest::testCrossTenantReadsBlocked` | PASS | PASS | 436 |
| `TenantIsolationTest::testCrossTenantReferenceIdsRefused` | PASS | PASS | 878 |
| `TenantIsolationTest::testLabourCannotSeeCoworkers` | PASS | PASS | 438 |
| `WorkflowTest::testConcurrentSitesAndPrefillPrefersAssignment` | PASS | PASS | 311 |
| `WorkflowTest::testSiteSwitchMidShiftPaysOneShift` | PASS | PASS | 353 |
| `WorkflowTest::testDoubleShiftAndIndividualRates` | PASS | PASS | 210 |
| `WorkflowTest::testAssistedAttendanceProvenance` | PASS | PASS | 424 |
| `WorkflowTest::testOffDutyStopsGpsAndHidesFromMap` | PASS | PASS | 324 |
| `WorkflowTest::testCronAutoOffDuty` | PASS | PASS | 7665 |
| `WorkflowTest::testVoiceReportsGroupIntoOneCardWithConflict` | PASS | PASS | 603 |
| `WorkflowTest::testVoiceInjectionAndPaymentToOtherNeverActs` | PASS | PASS | 301 |
| `WorkflowTest::testAdvancePaymentLedgerAndCashbookOnce` | PASS | PASS | 420 |
| `WorkflowTest::testStockLifecycleReconciles` | PASS | PASS | 199 |
| `WorkflowTest::testFoodCountsSeparateAndIdempotent` | PASS | PASS | 156 |
| `WorkflowTest::testCompletionNeedsPhotoAndUploadIdempotent` | PASS | PASS | 310 |
| `WorkflowTest::testSiteClosureGate` | PASS | PASS | 400 |

## HTTP end-to-end checks (Apache + MariaDB)
| Check | Result | Detail |
|---|---|---|
| API answers 503 not_installed before setup | PASS | 503 |
| installer shows setup-token page | PASS |  |
| installer sends nonce CSP + no-store | PASS |  |
| token file created with mode 0600 | PASS |  |
| setup token file not downloadable | PASS | 403 |
| wrong token refused | PASS |  |
| POST without CSRF refused | PASS | 400 |
| correct token → environment OK → protection step | PASS | Protection check · Lighthouse setupbody{font-family:"Noto Sans Devanagari",system-ui,sans- |
| protection check PASS on Apache (server-side probes) | PASS |  |
| no probe sentinel files left behind | PASS |  |
| database saved, password not echoed | PASS |  |
| config.php mode 0600 | PASS |  |
| config.php not readable over HTTP | PASS | 403 |
| migrations applied on MariaDB | PASS |  |
| 54 tables created | PASS | 54 |
| first admin created, installer locked | PASS |  |
| setup token deleted | PASS |  |
| lock file written | PASS |  |
| installer GET locked (403) | PASS |  |
| installer POST locked (403) | PASS |  |
| still locked after deleting lock file (DB row) | PASS |  |
| 29 private paths blocked (incl. case/encoding tricks) | PASS |  |
| dashboard served | PASS |  |
| CSP header with frame-ancestors + meta CSP, no CDN | PASS |  |
| header strict-transport-security | PASS | max-age=31536000 |
| header x-frame-options | PASS | DENY |
| header x-content-type-options | PASS | nosniff |
| header referrer-policy | PASS | no-referrer |
| no X-Powered-By / version leak | PASS |  |
| HTTP → HTTPS 301 redirect | PASS | https://lh.test/api/v1/health |
| plain HTTP never serves /install/ (301 to HTTPS or 403) | PASS | 301 https://lh.test/install/ |
| plain HTTP never serves /api/v1/auth/login (301 to HTTPS or 403) | PASS | 301 https://lh.test/api/v1/auth/login |
| plain HTTP never serves /app/config/config.php (301 to HTTPS or 403) | PASS | 403  |
| API health over HTTPS (mod_rewrite) | PASS |  |
| API Cache-Control no-store | PASS |  |
| API without mod_rewrite fallback path | PASS |  |
| dashboard deep link → index.html | PASS |  |
| admin login over HTTP | PASS |  |
| authenticated /me (Authorization header reaches PHP) | PASS | 200 |
| anonymous API call refused | PASS |  |
| Admin → Security check PASS over HTTP | PASS | PASS |
| malformed JSON → 400 without internals | PASS |  |
| cron backup writes encrypted + verified backup | PASS | backup ok (encrypted, verified): 20261107_033759_5842d04cb4b02cec tables=54 rows=34 |
| backup files contain no plaintext phone/hash | PASS |  |
| backup folder + files not downloadable | PASS |  |
| restore.php --verify on the live copy | PASS | verify ok: encrypted=yes tables=54 rows=34 schema=001_core_schema,002_password_auth |
| upgrade page: platform login, nothing pending | PASS |  |
| pending migration shows typed-confirmation form | PASS |  |
| lower-case confirmation refused | PASS |  |
| UPGRADE: pre-upgrade backup then migration | PASS | लाइटहाउस सेटअप · Lighthouse setupApplied: 003_e2e_probeEncrypted, verified pre-upgrade bac |
| pre-upgrade backup exists and is encrypted | PASS |  |
| config.php still prints nothing even when .htaccess is gone (PHP executes) | PASS | 200 len=0 |
| Security check detects exposure (FAIL) | PASS | FAIL |
| backups refused after a FAIL | PASS | REFUSED: private-folder protection not confirmed (see Admin → Settings → Security check). |
| restored .htaccess → PASS again | PASS |  |

## Flutter tests
See `evidence/flutter_test.txt` (20 tests: money, strings, session, API client, encrypted outbox on SQLite, duty tracker ×3, widgets ×8).
