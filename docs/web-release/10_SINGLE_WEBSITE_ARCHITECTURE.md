> **Superseded by `docs/single-domain/` (v0.3.0-rc2):** Labour now has a real own-data web dashboard (server-enforced), clean role paths, an asset-path fix. See `SINGLE_DOMAIN_ARCHITECTURE.md`, `GAP_MATRIX.md`, `SECURITY_TEST_REPORT.md`, `HOSTINGER_DEPLOYMENT.md`. The text below is the v0.3.0-rc1 record.

# LightVala: single-website architecture (v0.3.0-rc1)

**Decision (owner, 2026-11-07):** `https://lightvala.com` is the ONE production website for the whole Lighthouse SaaS.
- One central MariaDB database.
- One authentication system.
- Three firm roles: Admin, Manager and Labour. Driver = Manager with restricted permissions.
- The Android app uses the same production API.
- Staging is for development and testing only.

**Status:**
- Implemented and tested.
- Running on **staging only**.
- **Not deployed to production**: waiting for the owner's explicit approval.

## How it works
```
                       https://lightvala.com  (one site, one DB: u245900320_lhprod)
                                   │
  ┌──────────────── one login form: mobile number + password/PIN ───────────────┐
  │  (no firm code, no role choice — both come from the account)                │
  │                                                                             │
  │  server: find ACTIVE accounts with this mobile → verify secret →            │
  │   • exactly one match  → session in THAT firm, role + permissions from DB   │
  │   • several firms match the same mobile+secret → "choose your firm"         │
  │     (only those firms are listed; no session until chosen)                  │
  │   • none → one generic error (no enumeration); lockout per account          │
  │   • firm suspended → refused, no session                                    │
  └─────────────────────────────────────────────────────────────────────────────┘
        │ ADMIN                 │ MANAGER (incl. Driver template)     │ LABOUR
        ▼                       ▼                                     ▼
  Admin dashboard          Manager dashboard, menu limited by     website shows "your work is in the
  (all modules of the      capabilities; any page outside them   mobile app" (Hindi); the Android app
  own firm)                redirects to its own dashboard        (voice-first, device-bound) logs in
                                                                 with the same mobile + PIN
  SaaS operator: the same login form with an e-mail address → platform console (#platform):
  list / create / suspend / activate firms. Separate operator accounts and sessions; no firm operational data.
  Android app → https://lightvala.com/api/v1 (release builds refuse any other server).
```

## Requirements: status
| # | Requirement | Status in v0.3.0-rc1 | Evidence |
|---|---|---|---|
| 1 | One production domain | `lightvala.com` (apex and `www` serve the same site). No other production site or subdomain. Staging is a test system only | 04, this doc |
| 2 | One central DB | `u245900320_lhprod`. Every firm is a `tenant_id` in the same schema | 04 |
| 3 | One unified authentication | One `/auth/login` for all firm users (web and app). The operator uses the same login form (e-mail) | browser 15/15 |
| 4 | Firm, role and permissions from the authenticated user | **New:** the firm code is optional; the server finds the account from mobile + secret. Role and capabilities always come from the DB | `UnifiedLoginTest` (6 tests) |
| 5 | Automatic redirect to the authorised dashboard | Admin → Admin dashboard; Manager/Driver → Manager panel with a limited menu. **New:** typed or bookmarked pages outside the permissions redirect to the user's own dashboard. **New:** Labour on the web gets a Hindi "use the app" page; the app routes Labour/Driver/Manager to their screens | browser checks 2–8 |
| 6 | Exactly three firm roles | DB CHECK constraint plus tests ("no fourth role accepted") | staging 39/39 |
| 7 | Driver = restricted Manager | `driver` template (no wages, payroll, cashbook, map or settings) | browser check 4, staging |
| 8 | All modules in the same website, subject to permissions | The menu is built from capabilities; the server enforces every permission again (permission matrix) | `PermissionMatrixTest` |
| 9 | Flutter app → the same production API | Default `API_BASE` = `https://lightvala.com/api/v1`. **New:** a release build refuses any other server. No firm code in the app | Flutter 22/22 |
| 10 | Strict multi-firm isolation | Unchanged: every query is tenant-scoped. Firm-less login never crosses firms (a session is always in the matched account's firm; naming the wrong firm gives 401) | `TenantIsolationTest`, `UnifiedLoginTest`, staging isolation checks |
| 11 | Preserve users, passwords, transactions and financial records | **No schema change, no migration, no data change.** Existing passwords and PINs keep working. Old app versions that still send a firm code keep working | backend suites |
| 12 | SaaS administration on the same domain | **New:** platform console at `https://lightvala.com/#platform` via the same login (operator e-mail). `POST /platform/logout` added | browser checks 10–13, `UnifiedLoginTest` |
| 13 | Mobile-responsive, easy, Hindi voice-first labour | Dashboards are responsive (bottom navigation on phones; **new:** firm name shown on phones); Hindi first; Labour voice workflows in the app | screenshots |
| 14 | No manual role choice | No role field anywhere. The firm chooser appears only for a person whose same mobile and password exist in several firms | browser check 1 |
| 15 | Preserve the full feature scope | No module removed; all existing suites pass | below |

## Code changes (v0.2.1-rc3 → v0.3.0-rc1)
- **Backend**
  - `AuthService::login`: `firm` optional; `verifyCandidates()`:
    - at most 10 accounts per mobile
    - a failure counts on every unlocked account of that mobile
    - a locked account's secret is never checked
    - 409 `choose_firm` with only the matching firms
    - suspended firm → 402, no session
  - `Platform::logout`; the tenants list includes `name_hi`.
  - `Db::fromConfig`: retries only the host's transient `[2002] Operation not permitted`, twice (150 ms, 400 ms).
- **Web (`app.js`, `app.css`, i18n)**
  - one login form (mobile, or e-mail for the operator) with show/hide
  - firm chooser
  - Labour info page
  - permission redirect
  - firm name in the header
  - platform console
- **Flutter**
  - no firm field; firm chooser; PIN show/hide
  - firm saved from the account
  - release-build API guard; `FIRM_CODE` removed
- **Tests**
  - `tests/UnifiedLoginTest.php`
  - `tests/http/local_ui_env.php` + `tests/http/unified_login_browser.js`
  - `remote_web_checks.php`: firm-less login check; optional `LH_THROTTLE_MS`
  - Flutter: 2 new widget tests

## Test results (`evidence-single-site/`)
| Suite | Result |
|---|---|
| Backend, MariaDB 10.11 | **71/71** |
| Backend, PostgreSQL 16 | **70/70** + 1 skip (MariaDB-only trigger migration) |
| Apache 2.4 end-to-end (installer, private paths, headers, HTTPS, API, backups) | **55/55** |
| Browser, single-site login (Pixel 7, real local backend) | **15/15**, no JS errors (screenshots `01…08`) |
| Flutter | `analyze` clean, `test` **22/22** |
| Real staging host (`remote_web_checks.php --mutate`, includes firm-less login) | **39/39**. First run 31/39, all failures HTTP 500 from host DB refusals (`[2002] Operation not permitted`, 12× in 1 s). With a 300 ms gap: 39/39. **With the new DB retry and no gap: 39/39** |

## Artifacts
- Staging debug APK `lighthouse_v0.3.0-rc1_staging-debug.apk`, SHA-256 `5a25a1c6bf9ef62831ea41bc394d610bf7d38a696fc38aa318197e762b2417ed` (see 08).
- Web package: `lightvala_lighthouse_deploy_v0.3.0-rc1.zip`, built from the commit that carries this document (`tools/build_release.sh v0.3.0-rc1`). Its SHA-256 is recorded in the commit message and in the PR description.

## Compatibility and deployment order (needs owner approval)
1. **Backend and web first.** Upload the changed files to production:
   - `app.js`, `app.css`, `i18n/*.json`
   - `app/src/App.php`
   - `app/src/Auth/AuthService.php`
   - `app/src/Modules/Platform.php`
   - `app/src/Core/Db.php`

   No migration and no data change. Take an encrypted backup first, then re-run the production checks.
2. **Then the app.** The new app omits the firm code, which **requires** the new backend. A new app against the old rc2 backend would fail login (`firm` required). Old apps that send a firm code work with both backends.
3. **Release APK/AAB**: needs the owner's keystore; it points only to `https://lightvala.com/api/v1`.

## Staging: test-only, retirement plan (needs approval)
- **Now:** `staging.lightvala.com` (own DB `u245900320_lhstg`, `noindex`, test accounts only) runs v0.3.0-rc1 for testing. It is not linked from anywhere and is not customer-facing.
- **Retire** after production is verified and the owner approves. No production data is involved.
  1. Take a final encrypted staging backup and keep it offline for 30 days.
  2. Delete both staging cron jobs.
  3. Delete the `staging` subdomain.
  4. Move `public_html/staging-lightvala/` out of the web root. This also removes the `lightvala.com/staging-lightvala/` path exposure.
  5. Delete the staging DB `u245900320_lhstg` and its user.
  6. Remove `staging.lightvala.com` from the session environment.
  7. Check that `https://lightvala.com/staging-lightvala/` returns 404.
- **Future testing:** a temporary staging site can be recreated from the release ZIP when needed. Alternatively, it can be relocated per 07 §3 if a permanent test system is wanted.
