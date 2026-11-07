# Lightvala single-domain architecture (v0.3.0-rc2)

**Status (2026-11-07):**
- Implemented and tested; running on **staging only** (test system, `noindex`, not customer-facing).
- **Production `lightvala.com` still runs rc2** until the owner explicitly approves the release.

## 1. One domain, one backend, one database
```
https://lightvala.com  ─┬─ /                 one app (index.html + app.js), Hindi-first, responsive
                        ├─ /login            → same app, login form
                        ├─ /app              → same app, the user's own dashboard
                        ├─ /admin/<page>     → same app, start page (role check decides)
                        ├─ /manager/<page>   → same app, start page (role check decides)
                        ├─ /labour/<page>    → same app, start page (role check decides)
                        ├─ /platform         → same app, SaaS operator console (operator login)
                        ├─ /api/v1/*         → ONE PHP REST API (api/index.php → App.php) for web AND Android
                        ├─ /install/         → permanently locked after install (403)
                        └─ /app/*            → private (config, code, migrations, backups, logs): always 403
                                       │
                         MariaDB u245900320_lhprod (one DB, every business row has tenant_id)
Android (Flutter) ── HTTPS ──► https://lightvala.com/api/v1  (release builds refuse any other server)
```
- **No** `admin.`, `manager.`, `labour.` or `app.` sub-sites.
- `www.lightvala.com` serves the same site.
- `staging.lightvala.com` is a temporary test system with its own DB and test accounts. A retirement plan is in §7.

## 2. One login, everything derived on the server
1. The user types a **mobile number + password/PIN**. The SaaS operator types an e-mail instead.
2. There is no firm code, role or section field.
3. The server (`AuthService::login` → `verifyCandidates`):
   - finds ACTIVE accounts with that mobile (≤ 10)
   - checks the secret against each unlocked account
   - **one match:** session in that account's firm; role and capabilities come from the DB
   - **several firms match the same mobile + secret:** `409 choose_firm` listing only those firms, no session yet. The person taps their firm and the login is repeated with it. To switch firm later: log out and choose again.
   - **no match:** one generic `401`, identical for an unknown mobile (no enumeration). Every unlocked account of that mobile counts one failure; lock after 8 for 15 min. A locked account's secret is never checked.
   - **suspended firm:** `402`, no session.
4. Rate limits: per IP 40, per mobile 20, per firm+mobile 20 (per 15 min).
5. The client never supplies a tenant, role, user id or permission that is trusted. Every request re-derives them from the bearer token (`guard()` → `Ctx`).

## 3. Automatic dashboards
| Account | Web (lightvala.com) | Android app |
|---|---|---|
| ADMIN | Admin dashboard: all modules of the own firm | Manager/Admin screens |
| MANAGER | Manager panel; menu from capabilities; pages outside them redirect to the user's dashboard | Manager screens |
| MANAGER with the `driver` template (Driver) | Restricted panel: no wages, payroll, cashbook, map or settings | Driver screens (vehicle duty, trips, pickup without wages or phones) |
| LABOUR | **Own self-service:** dashboard, attendance, money (balance, ledger, advance requests + new request), jobs (upcoming/previous), PIN change. All read from `/me/*`, scoped to the own `worker_id` | Full labour app: duty On/Off, GPS while on duty, attendance, voice reports, photos |
| Platform operator (not a firm role) | `/platform`: list/create/suspend/activate firms; no firm operational data | — |

**Labour web rule (One Labour – One Device):**
- A Labour WEB session is limited **by the server** to `AuthService::LABOUR_WEB_ROUTES`:
  - `GET /me`, `/me/{dashboard,calendar,jobs,attendance,ledger,advances,media,notifications}`, `/duty/state`, `/media/{id}/url`
  - `POST /me/advances`, `/me/lang`, `/auth/secret/change`, `/auth/logout`
- Everything else (duty, GPS, attendance marking, voice, photos, any staff route) answers `403 labour_app_only`.
- A web login never creates or changes a device binding.
- Web sessions last 8 h (staff 12 h; mobile 30 days, device-bound).

## 4. Tenant isolation (unchanged, re-tested)
- Every business table has `tenant_id`; the tenant comes only from the session.
- Every referenced id is checked against the tenant (`Repo::must/ref`), so a foreign id is refused even for Admins.
- Site scope for Managers (`Perm::canSite`); media via signed tenant-bound URLs (5 min).
- Tests: `TenantIsolationTest`, `PermissionMatrixTest` (all routes × 4 roles), `RouteAuditTest`, `UnifiedLoginTest`, `LabourWebTest`; staging live checks (firm B → firm A refused on 6 calls).

## 5. Android
- `AppConfig.apiBase` defaults to `https://lightvala.com/api/v1`.
- `main()` throws in **release** mode if the API is anything else.
- Debug test builds may use `--dart-define=API_BASE=https://staging.lightvala.com/api/v1`.
- There is no firm field (firm chooser only on `choose_firm`).
- Secrets are kept in the Android Keystore; the outbox is encrypted; there is no DB access from the phone.
- Compatibility: the new app needs the v0.3.0 backend, because rc2 requires a firm code. Old apps work with both backends.

## 6. Shared-hosting fit (Hostinger Premium)
- PHP 8.3 + MariaDB only; no daemons, Redis, Docker or WebSockets.
- Cron: `cron.php` every 5 min, `backup.php` daily (encrypted, verified).
- GPS: batched HTTPS uploads while on duty, with last-seen/STALE labels.
- **`[2002] Operation not permitted`:**
  - Observed twice on staging, as 5 and 12 refusals within 1 s.
  - Both times during a burst of ~100 requests from the server itself (the shared account's connection/process limit).
  - Fix: `Db::fromConfig` retries **only this error, only while opening the connection** (before any query), twice (150 ms, 400 ms). It can therefore never repeat a write.
  - Writes are additionally idempotent (`Idempotency-Key`, `client_submission_id`).
  - After the fix: 39/39 without throttling.
- Private files live under `app/` with two deny layers plus PHP files that print nothing. They are checked by the installer, the Admin Security check (17 server-side probes), the Apache e2e test and live checks. `.htaccess` is never assumed to work without testing.

## 7. Staging (test only) and retirement
Staging stays only until the production release is verified. Then, with owner approval:
1. Take a final encrypted backup (kept offline for 30 days).
2. Delete the staging cron jobs.
3. Delete the `staging` subdomain.
4. Move `public_html/staging-lightvala/` out of the web root. This also ends the `lightvala.com/staging-lightvala/` alternate path; since v0.3.0 that path cannot load a working app anyway, because assets are root-absolute.
5. Delete the staging DB and its user.
6. Confirm a 404.

No other website or database on the account is touched.
