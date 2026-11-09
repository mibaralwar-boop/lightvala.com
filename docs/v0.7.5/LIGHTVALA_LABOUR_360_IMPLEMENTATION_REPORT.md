# Lightvala v0.7.5 "Labour 360" — implementation report

Branch `claude/labour-360-v0.7.5` (from v0.7.4 @ 55ca718). Website = only `https://lightvala.com` (+ `www` → apex); same `/api/v1`, same MariaDB. No new framework, no WebView, no second database, no staging site.

**Not done (honest):** v0.7.5 is **not deployed** to lightvala.com · staging is **not** retired · **no real-phone test** · **no release-signed APK** (debug test APK only).

## 1. Bugs fixed (root cause → fix)
| # | Bug | Root cause | Fix |
|---|---|---|---|
| B1 | After Off Duty with bad network the phone could **start GPS again** | `LabourHome._refresh` restarted the tracker whenever the server said `ON_DUTY`; a stop that failed with a server error (not "offline") was never queued | `DutyStopMarker` (secure storage) remembers the pressed stop; while it exists GPS is never restarted for that duty; the same idempotent stop is re-sent until the server agrees; a *new* duty id clears it |
| B2 | Network failure kept showing old duty state as truth | errors swallowed | "सर्वर से जुड़ नहीं पाए…" banner + "फोन पर लोकेशन बंद; सर्वर अपडेट बाकी" banner with "फिर से भेजें"; last-sync time |
| B3 | Deactivating / suspending a worker left today's attendance **open** | `Staff::suspendUser` ended duty with a raw UPDATE | now `Duty::end()` (checks out attendance + closes segments) |
| B4 | Inactive worker profile could start duty if a session survived | no status check in `Duty::start` | 403 `worker_inactive` (history kept) |
| B5 | Reject / correct / partial shift without a reason | optional reason | reason required (Hindi error `reason_required`); web asks in the in-page dialog |
| B6 | `POST /workers` silently created a second worker for the same phone | no duplicate check | 409 `duplicate_worker` + matches; `confirm_new` to create anyway; never auto-merge |
| B7 | App notifications showed raw codes; nothing could be marked read | missing | Hindi texts per kind, unread style, `POST /me/notifications/{id}/read`, `/read-all` |
| B8 | Old folders in live `public_html` (`mobile/`, `docs/`, `tests/`, `design/`, `tools/`, nested `public_html/`) were servable | `.htaccess` blocked only dotfiles/app/staging | 404 rules (mod_rewrite + mod_alias); nothing deleted |
| B9 | With a pending DB migration even Admin login was 503 | gate covered every route | allow-list: `/health`, login, `/me`, logout, `/admin/system`; business routes still 503; web shows "सिस्टम अपडेट बाकी" page with pending list |

## 2. New features
**Backend (PHP 8.3, new module `Modules/Labour.php`, migration `006_labour_360`)**
* Day/Night rate per worker (`worker_shift_rates`), effective-dated; rule: Day/Night rate → general rate → `no_rate`. Earnings store `rate_source`. `GET /workers/{id}/rates` (history + today's Day/Night), `POST /workers/{id}/rate` (+`shift_kind`, `note`). Admin only.
* Tiffin per worker: `GET/POST /me/meals`, `POST /labour/meals/assisted`, `GET /labour/meals` (per-site reconciliation vs `food_entries` RECEIVED), `POST /labour/meals/{id}/verify`. One row per worker+date+meal; second reporter = corroborate or CONFLICT (Admin). No wage deduction.
* Corrections: `GET/POST /me/disputes`, `POST /me/disputes/{id}/reply`, `GET /labour/disputes`, `POST /labour/disputes/{id}/decide` (review / need_info / approve / reject / close, reason required, version check, event trail, SLA "overdue" marker — never auto-approves; approval never edits attendance/money by itself).
* Work updates: `GET/POST /me/work-updates`, `GET /labour/work-updates`, `POST /labour/work-updates/{id}/decide` — assigned site only, scoped reviewer, never stock/money, not self-review.
* `GET /labour/overview` (firm or manager-site scoped tiles; money only for Admin/payroll.view), `GET /labour/attendance-review` (filters, pagination, rate source, MULTI_SITE flag).
* `GET/POST /admin/labour-settings`: manager may approve clean attendance (switch), dispute SLA, tiffin self-report, back-dating, quiet hours, notification rules per group (on/off, cooldown) — optimistic `version`, audit before/after, history. Fixed (not editable): overtime OFF, tiffin deduction OFF, GPS off-duty OFF, half shift = Admin.
* `Notify::user` applies the rules (disabled → not sent; cooldown; quiet hours → `push_status=QUIET`, still in the app list).
* `POST /duty/{id}/end` — Admin ends a duty remotely with a reason; phone gets `tracking: STOP`.

**Web (`app.js`)** — new menu **👷 लेबर कंट्रोल** with tabs सारांश · हाज़िरी जाँच · दिन/रात दर · टिफिन · शिकायतें · काम अपडेट · नियम व सूचना (tabs shown by permission; server re-checks everything). In-page dialogs only, Cancel first, reasons/fractions validated, busy buttons, CSV export, stale-settings conflict + reload. Map: Admin "ड्यूटी बंद करें". Labour web: "मेरी शिकायत / सुधार". Old attendance page now asks a reason too.

**Android (Flutter, version 0.7.5+75)** — duty stop marker + banners (B1/B2), "भेजना बाकी" queue screen (Retry; Discard only for safe drafts — never duty stop or money), सुबह/शाम टिफिन card, शिकायत/सुधार screen with ready sentences (typing optional), काम शुरू / काम पूरा buttons + "मेरे काम की स्थिति" timeline, Hindi notifications. Still exactly five big actions on Home.

## 3. Changed files
PHP: `App.php`, `Auth/AuthService.php`, `Core/Repo.php`, `Modules/{Attendance,Duty,Labour(new),Me,Notify,Payroll,Staff,Workers}.php`, `migrations/006_labour_360(.down).sql`, `.htaccess`, `app.js`, `i18n/{hi,en}.json`.
Flutter: `core/{app_scope,duty_stop_marker(new),outbox,strings}.dart`, `services/duty_tracker.dart`, `screens/{labour_home,duty_flow,kaam_screen,notifications_screen,tiffin_card(new),sync_screen(new),corrections_screen(new)}.dart`, `pubspec.yaml`, `test/labour360_test.dart`.
Tests/tools: `tests/Labour360Test.php` (13 tests), `tests/http/labour_center_browser.js` (30 checks), `tests/http/upgrade_rehearsal.php` (migration + leftovers), `OpsTest`, `ReleaseRunnerTest`, `run.php`, CI branch list.

## 4. Test results (this environment; synthetic data)
| Suite | Result |
|---|---|
| PHP backend MariaDB 10.11 | see `LIGHTVALA_V075_TEST_EVIDENCE.txt` (final run) |
| PHP backend PostgreSQL 16 | see evidence file (1 MariaDB-only skip) |
| Browser: labour_center (new) | 30/30 PASS |
| Browser regression: ui_ux 16, admin_center 17, admin_controls 11, login_hardening 21, unified_login 21, admin_staff 22, usability 15 | all PASS |
| Apache 2.4 + mod_php end-to-end | 55/55 PASS |
| Upgrade rehearsal v0.7.4 → v0.7.5 (+ DB runner) → rollback v0.7.4 | 59/59 PASS |
| ZIP validator | PASS |
| Flutter analyze + tests + debug APK | GitHub Actions — see evidence file |
| Real Android phones, TalkBack, OEM battery, screen-off GPS | **NOT RUN** |
| Live lightvala.com | **NOT DEPLOYED / NOT VERIFIED** |

## 5. Owner decisions pending
Overtime rule · tiffin deduction (and price) · event-specific rate override · GPS retention period · Driver as separate role (kept as capability) · release keystore + Play Store · cleanup of leftover folders and the old staging copy.
