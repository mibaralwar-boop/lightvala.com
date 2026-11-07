# Gap matrix: Lightvala vs the single-domain master prompt (2026-11-07, branch head after v0.3.0-rc2)

**Status values:**
- **TESTED:** implemented and tested; the evidence column names the test or live check.
- **UNVERIFIED:** implemented but not proven by a test or device.
- **MISSING:** not implemented.
- **BLOCKED:** needs an owner decision, access or an outside account.

**Deployment** (`Where` column):
- **prod**: live on lightvala.com (rc2)
- **stg**: staging only (v0.3.0-rc2), production pending approval

Severity: H = needed for a correct, safe launch of the feature; M = important; L = nice to have.

## Single domain, login, roles (prompt §2–4)
| Requirement | Status | Where | Code | Evidence | Sev |
|---|---|---|---|---|---|
| lightvala.com is the only production site; no role sub-domains | TESTED | prod | `.htaccess`, `index.html`, `api/` | live checks 23/23 apex + www | H |
| One DB, one REST API for web and app | TESTED | prod | `App.php`, `Db.php` | backend suites, staging/production checks | H |
| One login; no firm code, role or section field | TESTED | stg | `AuthService::login`, `app.js loginView`, `login_screen.dart` | `UnifiedLoginTest`, browser 21/21, Flutter 22/22, staging 39/39 | H |
| Firm/role/permissions derived server-side; client values never trusted | TESTED | prod+stg | `guard()`, `Ctx`, `Perm` | `PermissionMatrixTest`, `RouteAuditTest`, `UnifiedLoginTest` | H |
| Multi-firm person: only the authorised firms, after authentication; nothing leaked on failure | TESTED | stg | `verifyCandidates` | `testSamePhoneAndSecretInTwoFirms…`, `testNoEnumeration…` | H |
| Switch firm while logged in | UNVERIFIED (by re-login only) | stg | — | log out → choose firm | L |
| Three firm roles only; Driver = restricted Manager | TESTED | prod | `users.role` CHECK, `Perm::TEMPLATES` | `RolesTest`, staging "no fourth role" | H |
| Platform operator console on the same domain | TESTED | stg | `platformView`, `Platform::*` | browser checks, `UnifiedLoginTest` | M |
| Automatic redirect to the authorised dashboard; forbidden pages redirect | TESTED | stg | `render()` | browser (Manager → `/admin/settings`, Labour → `#workers`) | M |
| Clean paths `/login /app /admin /manager /labour /platform` | TESTED | stg | `pathAlias()`, `.htaccess` rule 5 | browser 3 checks | L |
| **Labour web dashboard** (own attendance, wages, payments, advances, jobs, PIN) | TESTED | stg | `LVIEWS`, `/me/*` | `LabourWebTest` ×5, browser, staging | H |
| Labour sees only own data | TESTED | prod (app) + stg (web) | `Me::*` (`wid`), `Media::canView` | `LabourWebTest::testCannotSeeOtherPeoplesMediaOrFirms`, isolation tests | H |
| One Labour – One Device; device change via Admin | TESTED | prod | `device_bindings`, `decideDevice`, `LABOUR_WEB_ROUTES` | `AuthDeviceTest`, staging; real phones NOT RUN | H |
| Labour camera/voice tools **in the browser** | MISSING (by design: app-only, device rule) | — | — | — | L |
| Firm self-registration `/register` | MISSING / BLOCKED (billing + approval decision) | — | — | — | M |
| Plans/entitlements enforced per endpoint | MISSING | — | `plans` stored only | — | M |
| Subscription payments | BLOCKED (provider + owner) | — | — | — | M |

## Operations scope (prompt §5): existing modules preserved
| Area | Status | Code | Evidence |
|---|---|---|---|
| Fixed labour directory, individual rates, Day/Night/both = 2×, multi-site in one shift = one wage, allocation | TESTED | `Payroll` | `WorkflowTest` (double shift, site switch) |
| Partial shift / overtime rules | BLOCKED (policy: `ADMIN_DECIDES`) | `Payroll` | — |
| On/Off Duty, GPS only on duty, stop at once, STALE labels, auto-off | TESTED (server + Flutter tests) / device NOT RUN | `Duty`, `DutyTracker` | `OffDutyStopsGps…`, Flutter tests |
| Voice-first Hindi labour flow, suggestions, advance needs a "yes" | TESTED (server + widget) / device NOT RUN | `Voice/*`, `voice_sheet.dart` | `VoiceReportsGroupIntoOneCard…` |
| Driver pickup/drop, assisted attendance labelled, driver GPS ≠ worker GPS | TESTED | `Transport`, `Attendance::assisted` | `AssistedAttendanceProvenance`, `RolesTest` |
| Concurrent venues/clients/vendors, job cards | TESTED | `Masters` | `WorkflowTest` |
| Warehouse → dispatch → receipt → transfer → returns/damage, reconciliation | TESTED | `Stock` | `StockLifecycleReconciles` |
| Completion photo required, video optional, EXIF stripped, signed URLs | TESTED | `Media` | `CompletionNeedsPhoto…` |
| Food ordered/delivered/consumed, cost | TESTED | `Food` | `FoodCountsSeparateAndIdempotent` |
| Consolidated suggestions, conflicts, one approval, never auto-final | TESTED | `Suggestions` | same voice test |
| Cash/Bank/UPI books, receivables/payables, advances, P&L | TESTED | `Finance`, `Ledger` | `AdvancePaymentLedgerAndCashbookOnce` |
| Idempotent, atomic, append-only journal, reversals | TESTED | `Idempotency`, `Ledger` | `ConcurrentIdempotentPaymentPostsOnce`, `JournalIsAppendOnly` |
| AI keys server-side only, encrypted | TESTED (fake transport) / live BLOCKED | `AiGateway` | — |
| Quotations, refunds UI, reminders, bank reconciliation, exports | MISSING | — | — |
| Serial/QR assets, maintenance, thumbnails | MISSING | — | — |
| Labour correction/dispute requests | MISSING | — | — |
| Push / SMS / maps tiles | BLOCKED (accounts) | — | — |

## Hosting and security (prompt §6–7)
| Requirement | Status | Evidence |
|---|---|---|
| No daemons/Redis/Docker; cron-only | TESTED | cron observed on Hostinger every 5 min |
| `[2002]` refusals investigated; safe bounded retry | TESTED | staging 31/39 → 39/39 with retry; retry only before any query |
| MariaDB integration tests | TESTED | MariaDB 76/76 (also PostgreSQL 75 + 1 skip) |
| Private files outside reach / proven deny rules | TESTED | Apache e2e 55/55, live 29-path checks, Admin Security check |
| Deep links on nested paths (`/admin/settings`) | TESTED (bug fixed in v0.3.0-rc2: assets were relative) | browser |
| Encrypted backups, verify, restore, rollback | TESTED | `OpsTest`, staging restore drill |
| First scheduled daily backup on Hostinger | UNVERIFIED (runs 21:17/21:47 UTC; check scheduled 21:55) | — |
| Real-phone acceptance D3–D14 | UNVERIFIED (NOT RUN) | `08_ANDROID_ACCEPTANCE_D3_D14.md` |
| Signed release APK/AAB | BLOCKED (owner keystore) | — |
