# Security test report: v0.3.0-rc2 (2026-11-07)

All results come from real runs in this session. Logs are in `docs/web-release/evidence-single-site/`.

## Suites
| Suite | Environment | Result |
|---|---|---|
| Backend (router-level, real auth) | MariaDB 10.11.14, PHP 8.3 | **76/76** (`backend_mariadb.txt`) |
| Backend | PostgreSQL 16 | **75/75** + 1 skip (MariaDB-only trigger migration) |
| End-to-end on Apache 2.4 + mod_php 8.3 + MariaDB (installer, protection, private paths, headers, HTTPS, API, backups, broken-host scenario) | local `lh.test` | **55/55** (`apache_e2e.json`) |
| Browser, Pixel 7 emulation against a real local backend | local | **21/21**, no JS errors (`browser_unified_login.txt`) |
| Flutter | `analyze` / `test` | clean / **22/22** |
| Live checks on the real Hostinger staging host (`remote_web_checks.php --mutate`) | staging.lightvala.com | **39/39** + 1 INFO (`staging_web_checks.json`) |

## Firm isolation
- Firm B Admin was refused on 6 reads/writes of firm A ids, and sees 0 of firm A's workers. Tested on live staging and in `TenantIsolationTest`.
- Foreign ids are refused on write, even for Admins (`testCrossTenantReferenceIdsRefused`).
- The firm-less login never crosses firms:
  - a session is always in the matched account's firm
  - naming a firm where the secret is wrong → 401
  - the firm chooser lists only firms where the same secret is valid, and creates no session (`UnifiedLoginTest`)
- Media: signed, tenant-bound URLs (5 min). A labour gets 403 for an Admin receipt of their own firm and for another firm's media (`LabourWebTest`).

## Roles and devices
- Exactly three firm roles; a fourth is refused; Driver is a MANAGER template (`RolesTest`, live staging).
- Manager/Driver: 14 admin-only, pay and out-of-scope calls are refused (live staging; `PermissionMatrixTest` covers all routes × 4 roles).
- Labour web session: `LABOUR_WEB_ROUTES` only.
  - 15 device-bound or staff calls give 403 `labour_app_only` (`LabourWebTest`).
  - Live staging: duty start and workers list are refused; the own ledger works.
  - No device binding is created or changed by a web login.
- Mobile: one ACTIVE device; a second phone gets a pending Admin approval and no session; a token without its device id → 401 (`AuthDeviceTest`, live staging).
- Advance requests: own worker only (`worker_id` in the body is ignored), idempotent, never post money.

## Authentication
- No user enumeration: an unknown mobile and a wrong secret return an identical error body.
- Lockout: 8 failures, 15 min. A locked account's secret is never verified.
- Rate limits: IP 40, mobile 20, firm+mobile 20 (per 15 min). In the browser test, repeated runs from one IP hit this limit; that is the intended behaviour.
- Suspended firm: no session at login (402) and 402 on existing sessions.
- Secrets: bcrypt (`password_hash`); PIN 6–8 digits (weak PINs refused); staff ≥ 10 characters with letters and digits.
- Session lengths: web 12 h (Labour web 8 h), mobile 30 days device-bound. The operator has a separate session table, and logout revokes (`UnifiedLoginTest`).
- **Residual risk:** a Labour PIN (6 digits) now also works on the website. Online guessing is bounded by the lockout and rate limits (at most about 768 tries a day per account against 1,000,000 PINs), and a web session can only read own data and ask for an advance. Recommended: Admin-visible audit of labour web logins (already in `audit_log` as `session.open`).

## Public/private files
- 29 private paths are refused on the real host and on Apache, including case and encoding tricks (`APP/…`, `%61pp/…`, `%00`, `/./`, `api/../`).
- `config.php`, `installed.lock.php`, source, migrations, storage, docs, `.htaccess` and `.user.ini` are all protected.
- The installer is permanently locked: GET/POST 403, lock file plus DB row.
- Headers: HSTS, `X-Frame-Options: DENY`, nosniff, no-referrer, CSP with `frame-ancestors 'none'`; no `X-Powered-By`.
- Errors are generic on staging/production (`ErrorDisclosureTest`).
- **Found and fixed:** relative asset paths broke nested deep links (`/admin/settings` loaded `/admin/app.js`). This made a blank page, not an exposure. Assets are now root-absolute.

## Secrets in the release
- `tools/build_release.sh` refuses `config.php`, lock/token files, keystores, `.env`, `*.enc` and runtime storage.
- The v0.3.0-rc2 ZIP has 96 files and no secrets.
- No credentials are in git, chat or logs.
- The production handoff files were deleted after the owner confirmed (07 §4).

## Not tested / limits
- Real phones (D3–D14).
- LiteSpeed behaviour for the new paths on **production** (tested on staging LiteSpeed).
- Concurrency limits of the shared host under real user load (only observed via self-generated bursts).
- KSDD security (out of scope; names only).
