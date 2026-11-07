# Admin Staff & Labour: changelog (v0.4.0-rc1)

**Base:** v0.3.0-rc2. **Branch:** `claude/new-session-qhuv3c`. **Production:** unchanged (rc2). **Staging:** v0.4.0-rc1, DB at `003`.

## Database: migration `003_staff_profiles` (additive)
- Adds nullable/defaulted columns to `workers`:
  - `staff_type VARCHAR(30)`, `skills_json TEXT`, `display_name VARCHAR(120)`, `joined_on DATE`, `notes VARCHAR(500)`
  - `shift_preference VARCHAR(10)`, `pickup_available SMALLINT DEFAULT 0`, `updated_at DATETIME`, `deactivated_at DATETIME`
  - plus index `ix_workers_tenant_type`
- Nothing is dropped, renamed or rewritten.
- `staff_type` is a job/skill group, never a login role (roles stay ADMIN/MANAGER/LABOUR).
- `003_staff_profiles.down.sql` is manual only and never run automatically.
- **Apply on production only through the upgrade page or `migrate.php up UPGRADE`.** Both take and verify an encrypted pre-upgrade backup first; this was proven on staging, `20261107_142902_preupgrade_…` verified.

## Backend
| File | Change |
|---|---|
| `app/src/Modules/Staff.php` (new) | `onboard`, `list` (+ today board), `profile`, `update` (audited old→new), `setWorkerStatus` (deactivate → login suspended + sessions ended; rehire), `setUserStatus` (suspend/activate; no self/last-admin lockout), `revokeDevice`, `importPreview`, `importCommit`, `nextCode` (MAX-based), public shapes |
| `app/src/App.php` | routes below; onboarding/import are idempotent, and the PIN/password is masked before the request hash |
| `app/src/Modules/Setup.php` | `addUser` returns **409 `phone_in_use`** instead of a raw unique-key 500 |
| `app/src/Modules/Workers.php` | employee code via `Staff::nextCode` (was COUNT+101, which could collide) |
| `app/src/Core/Db.php` | connection retry for the host's transient `[2002] Operation not permitted`: 4 retries (150/400/900/1500 ms), before any query only |

### New routes
| Method + path | Who | Notes |
|---|---|---|
| `GET /staff?status=ACTIVE\|INACTIVE\|ALL` | Admin (full); Manager/Driver (names, codes, staff type; **no phones, no wages**) | profiles + login state + today status + summary; Admin also gets logins without a profile |
| `POST /staff/onboard` | Admin | `Idempotency-Key` required. Body: `name_hi`*, `name_en`, `display_name`, `phone`, `phone_type` (SMARTPHONE/FEATURE/NONE), `staff_type`, `skills[]`, `joined_on`, `notes`, `rate_paise`, `rate_from`, `shift_preference`, `pickup_available`, `category`, `confirm_duplicate`, `login{enabled, role: LABOUR\|MANAGER\|ADMIN, template: site_manager\|driver, secret}` |
| `GET /staff/workers/{id}` | Admin | profile, login, rates, balance, attendance, jobs, advances, devices, audit |
| `POST /staff/workers/{id}/update` | Admin | profile fields; `phone` only while no login; `reason` |
| `POST /staff/workers/{id}/status` | Admin | `{status: ACTIVE\|INACTIVE, reason}` |
| `POST /users/{id}/status` | Admin | `{status: ACTIVE\|SUSPENDED, reason}` |
| `POST /users/{id}/device/revoke` | Admin | ends that phone's sessions and duty; the next login binds the new phone |
| `POST /staff/import/preview` | Admin | `{rows:[{name_hi, name_en, phone, phone_type, staff_type, skills, rate, rate_from, joined_on, notes}]}` ≤ 500; writes nothing |
| `POST /staff/import/commit` | Admin | `Idempotency-Key`; `{rows, allow_duplicate_rows:[n]}`; one transaction; profiles only |

Existing routes used by the UI, unchanged:
- `POST /workers/{id}/rate`, `POST /workers/{id}/link-login`, `POST /staff` (Manager login with `worker_id`)
- `POST /users/{id}/secret`, `POST /users/{id}/capabilities`, `POST /admin/devices/{id}/decide`

## Web (`app.js`, `app.css`, `i18n/*.json`)
- **Menu:** "👥 स्टाफ और लेबर" (old `#workers` bookmarks redirect).
- **CTA:** "+ लेबर / स्टाफ जोड़ें" on the Admin dashboard and the Staff page.
- **Staff page:**
  - search (name/phone/code/skill)
  - filters (active/inactive/all, login type incl. Driver, phone type)
  - Today tiles (on duty, present, pending, not reported, no phone, device pending)
  - cards with role/status pills and wages due (Admin)
  - logins without a profile
  - bulk CSV import
  - the one-day quick form (kept)
- **Wizard** (`#staffNew`), 3 steps:
  - profile; phone: Android/feature/none, so no invented numbers
  - pay: shift rule explained, effective date
  - login: Labour only with a smartphone; Manager scope Site manager/Driver; Admin warning; first PIN/password, never shown again
  - the draft is kept in the tab without the secret; one idempotency key per new person
  - duplicate review
  - summary with "Add another / Open profile / Assign duty"
- **Profile** (`#staffProfile:<id>`), tabs:
  - Overview: details, edit, rate change, employment
  - Attendance + work history
  - Wages & advances: balance, rate history, advance requests, settlement link
  - Login & device: reset, suspend/activate, revoke device, Manager template; or enable a login
  - Audit history: old → new
- Router supports parameters (`#route:param`).
- Visual fixes: link buttons, checkbox size.

## Tests
- `tests/StaffAdminTest.php` (11): smartphone labour, no-phone labour, Driver limits, Manager 403s, idempotency/duplicates, cross-firm ids, deactivate/rehire, device revoke, audit + prospective rate, Today board, CSV import.
- `tests/OpsTest.php`: migration list includes `003`; the probe migration was renamed to `099`.
- `tests/http/admin_staff_browser.js` (17 checks, desktop + Pixel 7, screenshots).
- `tests/http/remote_web_checks.php`: staff onboarding check on the real host.
