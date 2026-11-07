# Staging deployment (isolated): `staging.lightvala.com`, v0.2.1-rc1

Goal: prove everything on the **real Hostinger host** before production. Use a separate address, a separate folder, a separate **empty** database and separate accounts. Use only test data: no real workers' phone numbers or wages.

> Do **not** protect the staging folder with hPanel "Password Protect Directories". It uses HTTP Basic auth, which takes over the same `Authorization` header the API needs for its login tokens, and login would break. Staging is kept private by:
> - its own accounts
> - `X-Robots-Tag: noindex`
> - not publishing the address

## 1. Create the staging site
1. hPanel → Domains → **Subdomains** → create `staging`. Choose a **custom folder** (e.g. `staging_lightvala`), not a folder inside the main `public_html`.
2. Security → SSL: issue SSL for `staging.lightvala.com`. Wait until `https://staging.lightvala.com` loads.
3. PHP Configuration for the subdomain: PHP **8.3**, with `pdo_mysql`, `mbstring`, `gd`, `sodium`, `fileinfo`, `curl` and `exif` on.
4. Databases: create a **new** database + user, e.g. `u123_lh_staging`. Never reuse the production database.

## 2. Install
Follow `DEPLOY_LIGHTVALA.md` §2–§4 exactly, with the staging folder and `https://staging.lightvala.com/install/`.
- The installer writes `APP_ENV=staging` automatically.
- Firm code e.g. `lh-staging`. Use a different Admin password and a different platform operator password than you will use in production.
- Copy the staging `APP_KEY` offline as well (§3a). It is a different key from production.
- Add the two cron jobs, using the **staging** paths.

## 3. Checks on the real host. Send me the results (screenshots or copied text are fine)
| # | Check | Pass when |
|---|---|---|
| S1 | Installer step 3 (protection check) | **PASS** on the first try, method `server` |
| S2 | Run `curl -sI https://staging.lightvala.com/` from any computer, or use securityheaders.com | `strict-transport-security`, `x-frame-options: DENY`, `x-content-type-options: nosniff`, `content-security-policy … frame-ancestors 'none'` |
| S3 | `http://staging.lightvala.com/api/v1/health` (plain http) | 301 → https |
| S4 | Admin → Settings → **Security check** | PASS |
| S5 | DEPLOY §5 check 7: each private URL in a private window | 403/404, never contents |
| S6 | `https://staging.lightvala.com/api/v1/health` response headers | contains `X-Robots-Tag: noindex` |
| S7 | Next day: the cron output | `protectionCheck … PASS`, `backup ok (encrypted, verified)`, `autoOffDuty` present |
| S8 | **Backup → restore drill** (needs SSH or a one-off cron): create a second empty DB `u123_lh_drill`, run `restore.php --migrate <newest backup>` with a `rollback.env` pointing at it (DEPLOY §6a) | `restore ok` with the same row count as `restore.php --verify` |
| S9 | **Upgrade drill:** `/install/?action=upgrade`, type `UPGRADE` | "nothing to apply" (rc1 has no new migrations) |
| S10 | Full test suite on Hostinger's MariaDB (only if SSH is available): `php tests/run.php --driver=mysql --host=localhost --user=<db user with CREATE DATABASE> --pass=… --json=results.json` | 63 pass. Shared hosting users usually cannot `CREATE DATABASE`; if so, skip S10 (already proven on MariaDB 10.11 in development) |
| S11 | Login as Admin on a phone browser and on a PC | Dashboard loads; F5 keeps the session |
| S12 | Android app (when built) pointed at staging: `--dart-define=API_BASE=https://staging.lightvala.com/api/v1` | `mobile/README_BUILD.md` D3–D13 |

If **S1, S4 or S5 fails**: stop. Rename `api` → `api_off` in the staging folder and send me the result table. Do not go to production.

## 4. After approval
Production follows `DEPLOY_LIGHTVALA.md` with the **same ZIP** (same SHA-256). Staging can stay for future upgrades: always upgrade staging first.
