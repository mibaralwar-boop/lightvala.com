# WEB staging acceptance: `staging.lightvala.com`, v0.2.1-rc2

**Package:** `lightvala_lighthouse_deploy_v0.2.1-rc2.zip`, SHA-256 `239cad868495233d74dc6756e79d9511864cf9974302b0616c2884b0d43a9291`. It was built from `2a71faa`, and its `public_html` is byte-identical to the tested `e78a292` tree.

**Host:**
- Hostinger account `u245900320`
- subdomain root `/home/u245900320/domains/lightvala.com/public_html/staging-lightvala`
- own database `u245900320_lhstg`
- PHP 8.3.36 (CloudLinux `alt-php83`)
- `APP_ENV=staging`, firm `lh-staging`, test accounts only

**Access used:** the official Hostinger API (token saved as a network secret, injected by the session proxy) and public HTTPS. **Decision: WEB staging ACCEPTED on 2026-11-07 07:58 UTC.**

| Gate | Result on the REAL host | Evidence (`evidence-staging/`) |
|---|---|---|
| S1 | **PASS**: installer step 3 protection check (server-side probes on LiteSpeed) | `installer.json` |
| S2 | **PASS**: HSTS 1 y, XFO DENY, nosniff, no-referrer, CSP header incl. `frame-ancestors 'none'`, no X-Powered-By | `web_checks.json` |
| S3 | **PASS**: plain-HTTP requests made **from the server itself**: `/api/v1/health`, `/` and the apex all answer 301 → https | `drill_S3_S7_S8.txt` |
| S4 | **PASS**: Admin → Security check: 17 probes, method `server` | `web_checks.json` |
| S5 | **PASS**: 29 private paths refused, including `config.php`, `installed.lock.php`, source, migrations, storage, docs, `.htaccess`, `.user.ini` and encoding tricks | `web_checks.json` |
| S6 | **PASS**: `X-Robots-Tag: noindex, nofollow` | `web_checks.json` |
| S7 | **PASS**:<br>- manual `cron.php` (protection PASS, auto-off ran)<br>- `backup ok (encrypted, verified)`, folder mode `drwx------`<br>- **scheduled** `cron.php` ran on its own at 07:55:01 UTC<br><br>The scheduled daily backup (21:47 UTC) is not yet observed; the manual backup is proven | `drill_S3_S7_S8.txt`, cron output |
| S8 | **PASS**: `restore.php --verify` OK. `restore.php --migrate` into a NEW empty database (`u245900320_lhdrill`) rebuilt the schema and restored 53 tables/113 rows. Table counts identical; Admin password-hash fingerprint identical (same login works). The drill database was deleted afterwards | `drill_S3_S7_S8.txt` |
| S9 | **PASS**: upgrade page: wrong platform login 401; real login shows `Applied: 001_core_schema, 002_password_auth`, `Pending: none` | session log |
| S10 | **NOT RUN on host**: the shared DB user cannot `CREATE DATABASE`, which the suite needs. Same code: 64/64 on MariaDB 10.11 (`evidence/`) | — |
| S11 | **PASS**: Admin login, authenticated `/me` (Authorization survives LiteSpeed rewrite), overview, audit, deep link/F5 | `web_checks.json` |
| roles / isolation | **PASS**:<br>- second firm via the platform plane; firm-B Admin refused 6 reads/writes on firm-A records and sees 0 of its workers<br>- manager and driver refused 14 admin/pay/out-of-scope calls<br>- DRIVER is a MANAGER; a 4th role is refused<br>- labour: web login refused; mobile login works; no device id → 401; staff routes 403; second phone → pending Admin approval | `web_checks.json` |
| S12 | **PENDING**: real phones (debug APK built for this staging) | `05_FULL_AND_MOBILE_READINESS.md` |

## Host findings fixed on the host during staging (no code change)
1. lightvala.com was on **PHP 8.2.35**. It was switched to 8.3 (affects only lightvala.com and its subdomain).
2. After the switch, hPanel reported `sodium` enabled, but the running PHP **did not load it**, so the installer refused (correctly). Re-enabling it through the API fixed it (libsodium 1.0.18 loaded).
3. `/usr/bin/php` on this server is **PHP 8.2** (CLI). The cron command the installer suggests would therefore run 8.2. All cron jobs use `/opt/alt/php83/usr/bin/php`.
4. Hostinger cron commands are limited to 255 characters and do not expand `$VARIABLES`, so one-off operations use small scripts with absolute paths. Those scripts were removed afterwards.
5. The staging folder lies **inside** production's `public_html` (Hostinger subdomain layout), so it is also reachable as `https://lightvala.com/staging-lightvala/`. Its private files are still refused there (checked: 403). The API has no delete, so removing staging later is a File Manager job.
