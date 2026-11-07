# Audit: KSDD single-domain pattern vs Lightvala (2026-11-07)

## What was checked, and how
- **KSDD (ksdd.in)** was checked **read-only, file and folder names only**, through the Hostinger API listing:
  - the root folder, `api/`, `api/v1/` and `platform-admin/`
  - **No file contents, configs or databases of KSDD were opened.** The owner had asked that the other websites not be touched.
  - Behaviour, routes at runtime and security of KSDD are therefore **not verified**.
- **Lightvala** was checked from the branch `claude/new-session-qhuv3c` source and the live hosts:
  - production `lightvala.com` serves rc2 (`app.js` SHA-256 `de1d99e2…` = tag `v0.2.1-rc2`)
  - staging serves v0.3.0-rc2 (compared file by file)
  - Git auto-deploy is `is_enabled:false`

## KSDD pattern

| Pattern from the KSDD conversations | Verified (names only) | Lightvala equivalent |
|---|---|---|
| One canonical domain for site, logins, owner/platform admin and API | ✔ `ksdd.in` root holds `index.php`, `signin.php`, `owner.php`, `platform-admin/`, `api/v1/index.php` together | `lightvala.com` holds the dashboard (`index.html` + `app.js`), `/platform`, `/api/v1/`, `/install/` (locked) |
| `/api/v1/index.php` single API entry | ✔ `api/v1/index.php` + `.htaccess` exist | `api/index.php` routes `/api/v1/*` (with an `index.php/v1` fallback); one router (`App.php`) |
| `/platform-admin/` for the SaaS operator | ✔ `platform-admin/index.php` exists | `/platform` (same app, separate operator login and sessions, own API `/api/v1/platform/*`) |
| Owner dashboard `owner.php` | ✔ file exists | Admin dashboard, routed by role after login (no separate file) |
| Firm choice after sign-in | `choose.php` exists (purpose not verified) | 409 `choose_firm` only when the same mobile + secret open several firms; only those firms are listed |
| Self-registration | `register.php` exists (not verified) | **Missing on purpose**: firms are created by the operator console. Self-registration with billing needs an owner decision (A6/A7) |
| One central DB with tenant checks | Not verifiable without opening configs (not done) | One DB `u245900320_lhprod`; `tenant_id` on every business table; tenant only from the session (`TenantIsolationTest`) |
| Android → same API, never direct DB | Not verified for KSDD | Flutter → `https://lightvala.com/api/v1` only; a release build refuses any other API |

## Patterns seen in KSDD that Lightvala deliberately does NOT copy
The KSDD web root lists the following **public-root file names**:
- `install.php`, `reset-owner.php`, `reset.php`, `migrate.php`, `migrations.php`, `upgrade.php`
- `schema.sql`, `config.example.php`, `env.php`, `l43-handoff.php`

Whether KSDD protects them was **not checked** (contents not opened). Lightvala:
- keeps code, config, migrations, backups and logs under `app/` (denied twice: root `.htaccess` + `app/.htaccess`, plus the PHP "prints nothing" pattern)
- locks the installer permanently
- never has a reset or handoff script in the web root (one-off scripts were deleted after use)

**Recommendation for the owner:** have KSDD's exposure checked separately, as its own task. It is out of scope here and was not touched.

## Result
Lightvala now follows the same single-domain, single-backend, role-aware pattern (`SINGLE_DOMAIN_ARCHITECTURE.md`), with stricter public/private separation than the KSDD root listing suggests. No KSDD business logic was copied.
