# WEB production deployment record: https://lightvala.com

> **Current release: v0.5.0-rc5, deployed 2026-11-07 16:35 UTC with the automatic upgrade pipeline (DB 002 → 004).** See `docs/deployments/PRODUCTION_v0.5.0-rc5.md`. The table below is the original rc2 go-live record.

| Field | Value |
|---|---|
| Decision | **DEPLOYED and LIVE (WEB only)**, 2026-11-07 08:01–08:05 UTC, under the owner's authorization, after WEB staging was accepted (`03_WEB_STAGING_ACCEPTANCE.md`) |
| Commit | Package built from `2a71faa00f0691d5b97af58a3a8b1646a17bd13e` (local tag `v0.2.1-rc2`). Its `public_html` is byte-identical to `e78a292`, where every suite ran, and to the branch head |
| Package | `lightvala_lighthouse_deploy_v0.2.1-rc2.zip`, SHA-256 **`239cad868495233d74dc6756e79d9511864cf9974302b0616c2884b0d43a9291`**. The extracted tree was `diff -r`-identical to `git archive e78a292:public_html` before upload |
| Method | Official Hostinger API: TUS per-file upload of the 96 package files into `/home/u245900320/domains/lightvala.com/public_html`. **Nothing deleted or overwritten** outside the package's own paths (`.env`, `README.md`, `.git` and the staging folder were untouched). The API's "deploy archive" endpoint was deliberately **not** used (it overwrites the whole site) |
| Upload verification | 96/96 remote paths + sizes match. `index.html`, `app.js`, `app.css` and `i18n/*.json` served from the live site are SHA-256-identical to the package (after a CDN purge) |
| Pre-deploy backup | The root held only `README.md` (from `main`), `.env` (contents unreadable via API, never printed) and `.git` (Hostinger Git deploy at `f6565be`). Copied byte-exact to `/home/u245900320/lightvala_preflight_backup/` (mode 700, outside `public_html`); copy checksums equal the originals. No previous database existed |
| PHP | 8.3.36 (`alt-php83`), `sodium` loaded, `display_errors` Off |
| Database | New, empty `u245900320_lhprod` (own user). Migrations `001_core_schema`, `002_password_auth`; pending: none |
| Install | Web installer steps 1–6 PASS, including the **server-side protection check on the live host**. Installer locked (GET/POST 403; lock file + DB row). `config.php` mode 600. Setup token deleted by the installer |
| Environment | `APP_ENV=production` (no debug detail, no staging noindex) |
| Firm / accounts | Firm code `lightvala`. Admin login = mobile 9261044484. Platform operator = sanjaymeenaalwar@gmail.com. Passwords were generated randomly and are **not in any chat or repo**: they are in `public_html/app/config/initial_credentials.php` (HTTP 403, prints nothing). **The owner reads it in File Manager, changes the password, keeps `APP_KEY` offline, then deletes the file** |
| Live checks (2026-11-07 08:02 UTC) | **23/23 on `https://lightvala.com` and 23/23 on `https://www.lightvala.com`** (`evidence-production/web_checks*.json`):<br>- Hindi dashboard shell, deep link<br>- HSTS / XFO / nosniff / referrer / CSP `frame-ancestors`, no PHP-version leak<br>- `/api/v1/health` and the `index.php` fallback → `{"status":"ok","db":true}`<br>- installer 403<br>- 29 private paths refused<br>- Admin login and authenticated `/me`<br>- Security check PASS (17 probes, server)<br>- generic errors, overview and audit<br><br>Headless Chromium through the proxy: real login 7/7, no console errors, no external requests (`browser.txt`, screenshot) |
| HTTP → HTTPS | Verified server-side: `http://lightvala.com/` → 301 https (Hostinger HTTPS redirect is on; the app also enforces it) |
| Canonical host | Both `lightvala.com` and `www.lightvala.com` serve the same site over HTTPS. Apex recommended for sharing; no redirect between them configured yet |
| Cron | `*/5` `/opt/alt/php83/usr/bin/php …/public_html/app/bin/cron.php`. **Scheduled run observed at 08:05:01 UTC.** Daily `17 21 * * *` (02:47 IST) `…/bin/backup.php`: first scheduled run pending (tonight) |
| First backup | `20261107_080410_072141aec7121692`: encrypted, verified (54 tables, 48 rows), folder 700 |
| Rollback | Previous state = empty web root (+ `README.md`, `.env`, `.git` preserved). To take the app offline, rename `public_html/api` → `api_off` and `index.html` → `index.html.off`. Data rollback per `public_html/app/docs/DEPLOY_LIGHTVALA.md` §6a (restore into a NEW DB; drill proven on this host in staging S8) |
| Smoke data | None created in production. The Admin was logged in by the checks; one deliberate wrong-password attempt was made per run (lockout needs 8) |

## Open items after go-live (updated 2026-11-07 08:15 UTC, see `07_POST_LAUNCH_HOUSEKEEPING.md`)
- **Git auto-deploy: DISABLED** at 08:10:40 UTC (`is_enabled:false`, read back). The live web root was unchanged. PR #1 is still not merged.
- **Admin login: RESOLVED.** Password reset (owner-authorized, 08:42 UTC); the owner confirmed login, set their own password and saved APP_KEY and platform credentials offline. Both production handoff files were deleted at 09:14 UTC and verified via the API (07 §4).
- **Git auto-deploy re-checked** at 08:40 UTC: still `is_enabled:false`.
- **rc3 (login UX only)** is accepted on staging (38/38, `09_RC3_LOGIN_UX_STAGING.md`). **Not deployed to production**, which still runs rc2 `239cad86…`, pending owner approval.
- **Hosting risk:** one transient `PDO [2002] Operation not permitted` burst on staging (09:18 UTC); watch for repeats.
- **First scheduled daily backups: VERIFIED.** Production `20261107_211701_1aee4653dc133353` (21:17:01 UTC, 56 tables / 608 rows) and staging `20261107_214702_649e26f3d73122bf` (21:47:02 UTC, 1,550 rows): encrypted, independently verified, mode 700, HTTP 403, within retention. Details in 07 §2 and `evidence-production/first_scheduled_backups_2026-11-07.txt`.
- **Staging:** kept for Android testing. It is also reachable under `https://lightvala.com/staging-lightvala/` (private files 403). A relocation plan is in 07 §3.
- **Mobile:** D3–D14 NOT RUN (needs real phones; sheet in `08_ANDROID_ACCEPTANCE_D3_D14.md`). Owner-signed APK/AAB pending.

## Earlier history
- **06:57 UTC:** diagnosis; the document root had no app files.
- **07:29 UTC:** blocked, with no Hostinger access.
- **07:33 UTC:** the owner supplied a Hostinger API token, and all of the above followed.
