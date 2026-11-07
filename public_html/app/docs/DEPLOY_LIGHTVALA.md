# Lighthouse v0.2.0: deploying to lightvala.com (Hostinger Premium, PHP 8.3 + MariaDB)

**Package:** `lightvala_lighthouse_deploy_v0.2.0.zip`. Its contents are the web root itself: no enclosing folder, no SSH, no build step.

> ⚠️ **Before you start:**
> - If `public_html` already contains a live website, **download a backup of it first**. Extracting will overwrite any `index.html` or `.htaccess` already there.
> - Strongly recommended: do a full trial on a subdomain first (e.g. `app.lightvala.com` → its own folder in hPanel), then repeat on `lightvala.com`.

## 1. Prepare hPanel (once)
1. **Websites → lightvala.com → Advanced → PHP Configuration**
   - PHP version **8.3**
   - Extensions **on**: `pdo_mysql`, `mbstring`, `gd`, `sodium`, `fileinfo`, `curl`, `exif`
2. **Security → SSL**: SSL active for lightvala.com. The installer refuses plain HTTP.
3. **Databases → Management**: create a **new, empty** MySQL/MariaDB database and user. Note the database name, user and password (the host is usually `localhost`).

## 2. Upload and extract
1. **Files → File Manager → `public_html`**. Turn on **Settings → Show hidden files**, because the `.htaccess` files must be visible and kept.
2. Delete Hostinger's placeholder `default.php`, if present.
3. **Upload** `lightvala_lighthouse_deploy_v0.2.0.zip` into `public_html`.
4. Right-click the ZIP → **Extract** → destination `public_html` (not a sub-folder).
5. Check that `public_html` now directly contains:
   - folders: `app/`, `api/`, `install/`, `i18n/`
   - files: `index.html`, `app.js`, `app.css`, `.htaccess`, `.user.ini`
6. Delete the ZIP from `public_html`.

## 3. Run the installer: `https://lightvala.com/install/`
1. **Setup token.** The first visit creates `public_html/app/config/setup_token.php`. Open it in File Manager (**Edit**), copy the `SETUP TOKEN` and paste it on the page.
   - The token is valid for 48 hours and rotates after 10 wrong tries.
   - Only someone with access to your hosting account can read it.
2. **Environment.** Every row must show OK (PHP 8.3, HTTPS, extensions, writable `app/config` and `app/storage`, `display_errors` off). Fix anything that fails in hPanel, then reload.
3. **Protection check.** Click **Run protection check**. The server plants random sentinel files in every private folder and fetches them through `https://lightvala.com/...`.
   - **PASS** (every file blocked): setup continues.
   - **FAIL**: setup stops. Usually a `.htaccess` file is missing (hidden files weren't shown or extracted), or the ZIP was extracted into a sub-folder.
   - **UNREACHABLE** (the server can't call its own domain): your browser runs the same probes. A leak seen by the browser still fails.
4. **Database.** Enter host / port (3306) / name / user / password → **Test & save**.
   - This writes `app/config/config.php` (PHP file, mode 0600, with a new random `APP_KEY`). The password is never shown again.
   - A non-empty database that isn't Lighthouse's is refused.
5. **Migrations.** **Create / update tables** applies `001_core_schema` and `002_password_auth`. Both are additive and checksummed.
6. **Accounts.**
   - Firm code (e.g. `lightvala`), firm names.
   - **First Admin**: name, mobile, password (≥ 10 characters, letters + digits).
   - **Platform operator**: e-mail + a different password. Used for future upgrades and new firms.

   Submitting creates the accounts and **locks the installer permanently**: the lock file is written and the setup token is deleted. The installer also stays locked from the database side, even if the lock file is removed.

## 4. Cron (hPanel → Advanced → Cron Jobs → Custom)
The installer's last page shows the exact paths. They look like this:

| Schedule | Command |
|---|---|
| every 5 minutes | `/usr/bin/php /home/u123456789/domains/lightvala.com/public_html/app/bin/cron.php` |
| daily (e.g. 02:30) | `/usr/bin/php /home/u123456789/domains/lightvala.com/public_html/app/bin/backup.php` |

If hPanel shows a different PHP binary for 8.3 (e.g. `/opt/alt/php83/usr/bin/php`), use that one.
- `cron.php` re-runs the protection check every hour; on failure it alerts the Admins.
- `backup.php` refuses to write while protection is unconfirmed.

## 5. Post-install checks (do all of them on the live host)
| # | Check | Expected |
|---|---|---|
| 1 | `https://lightvala.com/` | login page (Hindi) |
| 2 | `https://lightvala.com/api/v1/health` | `{"ok":true,"data":{"status":"ok","db":true,...}}` |
| 3 | `https://lightvala.com/api/index.php/v1/health` | same JSON (works even without rewrite) |
| 4 | Sign in (firm code + Admin mobile + password), open Approvals, then press **F5** | stays signed in, same page |
| 5 | `https://lightvala.com/some/deep/link` | the app (not a 404 page) |
| 6 | **Settings → Security check (private files)** | **PASS** (about 17 probes) |
| 7 | In a private window, open each: `/app/config/config.php`, `/app/migrations/001_core_schema.sql`, `/app/src/bootstrap.php`, `/app/storage/`, `/app/storage/backups/`, `/.user.ini`, `/.htaccess`, `/install/.htaccess` | **403** (or 404) for every one; never file contents |
| 8 | `https://lightvala.com/install/` | 403 "Setup is complete and permanently locked" |
| 9 | Wrong password 8× on one account | then "account locked" for 15 min; Admin can reset it in Settings |
| 10 | Settings → **Create a login** → Manager with a temporary password; log in as them in a private window | forced password change first; then Settings/payroll not in the menu; admin-only actions refused (403) |
| 11 | Labour account (PIN) on the web login | refused ("use the mobile app") |
| 12 | `https://lightvala.com/install/?action=upgrade` → platform operator login | "Pending: none" |
| 13 | Next day: `app/storage/logs/` / cron output in hPanel | `protectionCheck: PASS`, backup created |

If **6 or 7 ever fails**, take the site offline (rename `api` → `api_off`) and contact the developer. Don't ignore it.

## 6. Updating to a later version
1. Take a backup (Hostinger backup + the cron backup).
2. Upload the new ZIP into `public_html` and extract it over the existing files. Your `app/config/config.php`, lock file and `app/storage` are not inside the ZIP and are kept.
3. Open `https://lightvala.com/install/?action=upgrade` → platform operator login → apply pending migrations. Only additive migrations run; destructive ones are refused.

## 7. What was NOT verified before delivery
- No MariaDB, LiteSpeed/Apache or Hostinger account was available to the developer environment.
- `.htaccess` rules, the HTTPS redirect, the live protection check, cron paths and MariaDB DDL execution are verified **only** by steps 3 and 5 above, on your hosting.
- The local runs used PostgreSQL and an `.htaccess` *emulation* (see `CHANGES_v0.2.0.md`).
