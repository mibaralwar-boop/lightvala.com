# Admin Staff & Labour gap audit (2026-11-07)

- **Source audited:** branch `claude/new-session-qhuv3c` at `v0.3.0-rc2` (`ebb805e`) and docs head `cb7bc1d`. That is the state before this work; line numbers refer to it.
- **Live state:** production `lightvala.com` runs rc2 (unchanged by this work); staging runs v0.3.0-rc2.
- **Secrets:** no secret files were opened (`app/config`, `.env`, backups, keystores).

## Why the Admin could not add Labour / Staff / Users (the complaint)
| # | Finding | Evidence (path:line at v0.3.0-rc2) | Severity |
|---|---|---|---|
| 1 | The Labour page offered **only "One-day quick worker"**. There was no button or form to add a permanent labourer, although the API existed | `public_html/app.js:314` `workersView()`; `:322` only `oneDayForm()`; API `public_html/app/src/App.php:93` `POST /workers` → `Workers::create` (`Workers.php:11`) had no UI | **P0** |
| 2 | Creating a login was **hidden under Settings** ("नया लॉगिन बनाएँ"). A labour login needed a pre-existing worker; Manager/Driver logins were created without any employee profile | `app.js:461` `usersCard()`, `:485` heading, rendered from `settingsView` (`:502`); `POST /staff` (`App.php:99`, `Workers.php:116`) | **P0** |
| 3 | No profile page, no edit, no activate/deactivate/rehire, no login suspend, no device revoke (only approve/reject of pending requests) | no routes for these in `App.php` (only `/users/{id}/secret` at `:34`) | **P0** |
| 4 | **A duplicate mobile returned HTTP 500.** `Setup::addUser` inserted straight into `users` with `UNIQUE(tenant_id, phone)`, so `/staff`, `/workers` and `link-login` crashed on a repeat number | `Setup.php:65`; `001_core_schema.sql` `uq_users_phone` | **P0** |
| 5 | **Double-click created duplicates.** `POST /workers` and `POST /staff` were not idempotent | `App.php:93`, `:99` (plain `$auth`, no `Idempotency::run`) | **P0** |
| 6 | Employee code = `COUNT(*) + 101` could collide after deletions/imports (unique key → 500) | `Workers.php:19` | P1 |
| 7 | No staff type / skills / joining date / notes on the employee profile | `001_core_schema.sql:67` `workers` (no such columns) | P1 |
| 8 | No list search or filters, no "today" view (on duty / pending / not reported / no phone / device pending) | `app.js:314–323` | P1 |
| 9 | No bulk onboarding | — | P1 |

**Root cause:** missing UI plus missing lifecycle endpoints. It was not a permission bug: the core create APIs worked for Admins and correctly refused Managers.

## Code that already existed and was preserved (tested earlier)
- Three roles (CHECK constraint).
- Driver = `Perm::TEMPLATES['driver']` (`Perm.php:31`).
- Per-shift effective-dated rates (`worker_rates`, `Payroll::setRate/rateFor`).
- Assisted attendance with assistant-device labelling.
- Device binding with Admin approval (`AuthService::decideDevice`).
- PIN/password policy and lockout.
- Tenant checks (`Repo::must/ref`).
- Encrypted backups.
- Firm-less login.
- DB connect retry.

## Fixed in v0.4.0-rc1 (see `docs/implementation/ADMIN_STAFF_CHANGELOG.md`)
| # | Status now | Evidence |
|---|---|---|
| 1, 2 | **TESTED:** "स्टाफ और लेबर" menu; "+ लेबर / स्टाफ जोड़ें" on the dashboard and the Staff page; 3-step wizard creates profile + rate + optional login in one transaction | browser 17/17 (desktop + phone); `StaffAdminTest` |
| 3 | **TESTED:** profile tabs; edit (audited old → new); deactivate (suspends login, ends sessions) / rehire; suspend/activate login; reset PIN/password; revoke device; Manager template change | `StaffAdminTest`, browser |
| 4 | **TESTED:** 409 `phone_in_use` on every create path | `testDoubleSubmitAndDuplicatePhoneNeverDuplicate` |
| 5 | **TESTED:** `POST /staff/onboard` and `/staff/import/commit` are idempotent. The PIN/password is masked before hashing the request | same test (incl. "PIN never in idempotency log") |
| 6 | **TESTED:** MAX-based code (`Staff::nextCode`), used by both create paths | unit via onboarding/import |
| 7 | **TESTED:** additive migration `003_staff_profiles` (no data rewritten). Applied on staging through the safe upgrade (pre-upgrade encrypted backup verified) | `OpsTest`, staging upgrade log |
| 8 | **TESTED:** search, filters, Today board | `testTodayBoardShowsDutyPendingAndNotReported`, browser |
| 9 | **TESTED** (CSV): preview → validate → duplicate review → confirm → problem-row export. XLSX: **pending** (save as CSV) | `testBulkImport…`, browser |

## Not done / remaining (honest list)
| Item | Status | Why |
|---|---|---|
| Bank/UPI details on the profile | MISSING | Sensitive-data handling (encryption at rest, masking, access rules) needs an owner decision |
| Photo/avatar upload in the wizard | MISSING | The media pipeline exists; profile-photo purpose and UI not built |
| Default sites / smart site assignment in the wizard | MISSING | Assignment stays in Calendar (the summary links "Assign duty") |
| Partial/half shift and overtime rules | BLOCKED | Policy decision (`ADMIN_DECIDES` today) |
| FCM push delivery | BLOCKED | Needs a Firebase project and keys |
| Reports/analytics (employee-wise, payment ageing, profitability) | MISSING (P2) | — |
| XLSX import | MISSING | CSV works; XLSX is labelled pending |
| Voice-assisted Admin entry | MISSING (P2) | — |
| Real Android device checks | NOT RUN | No phone connected |
