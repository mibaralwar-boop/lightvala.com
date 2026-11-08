# Staging retirement plan — one Lightvala website only (NOT EXECUTED)

**Status: planned, nothing deleted.** Every destructive step below needs the owner's explicit approval **by name** and runs
only after the production gate (§1) is green. Never touch any other website, domain, database or mailbox on the account
(e.g. ksdd.com, apnoevent.com) — retirement is limited to the items listed in §2.

## 1. Gate — all must be ✓ first
- [ ] v0.7.0 uploaded to lightvala.com and the 19 checks in `HOSTINGER_FILE_MANAGER_DEPLOY_HINDI.md` §E are ✓ (Settings → System shows v0.7.0)
- [ ] Owner logged in on a real Android phone with the v0.7.0 test APK (Admin + at least one Labour or Manager); device approval worked
- [ ] No installed app points at staging: the v0.7.0 APK is compiled for `https://lightvala.com/api/v1` only (CI check fails on any staging host); ask testers to uninstall older "स्टेजिंग" test apps **after** they have no unsent offline entries (Settings screen shows the queue)
- [ ] Fresh production backup of files + database downloaded and a manual encrypted app backup shows ✓🔒 (deploy guide step A)
- [ ] Decision on unique staging data: staging held **synthetic test data** during rehearsals; if any real firm/worker/money record was entered only on staging, list it now — it is copied into production **by hand, owner-approved, never by overwriting**

## 2. Inventory (from the uploaded snapshot and the live read-only probe, 8 Nov 2026)
| Item | Observed | Shared with production? |
|---|---|---|
| Subdomain | `staging.lightvala.com` → serves its own app; `/api/v1/health` ok (live) | No (separate document root) |
| Folder | `domains/lightvala.com/public_html/staging-lightvala/` — 548 files, 3.1 MB; release `v0.6.1-hardening-rc1` (`01f6928`), schema `005_backup_tracking` | It sits **inside** production `public_html`; v0.7.0 already hides it on the main host (`/staging-lightvala/*` → 404) |
| Its config | `app/config/config.php`, `config.extra.php`, `installed.lock.php`, `initial_credentials.php` (0644), `staging_owner_admin.php` (0600) | No — never copy into production |
| Its runtime | 7 encrypted backup sets, 1 media file, 9 log/release files | No |
| Extra file | `staging-lightvala/default.php` (Hostinger "Coming soon" page) | No |
| Database | staging database (recorded earlier as `u245900320_lhstg`) + its DB user | No (production DB is separate) |
| Cron jobs | 2 staging cron jobs recorded at setup (backup + runner/cron for the staging path) | Must be identified by **path containing `staging-lightvala`** |
| DNS/SSL | `staging` subdomain record + its SSL certificate (Hostinger-managed) | No |
| CI | staging deploy workflows exist only on old branch `codex/hosting-access-check-20261108`; `main`/v0.7.0 have no staging deploy target | — |

Not verified from here (needs hPanel, owner): exact cron command lines, DNS record list, CDN setting for the subdomain, any
e-mail forwarders on `staging.`. Record them in the table before deleting.

## 3. Steps (each one: owner says "approve step N")
1. **Archive** (no deletion): hPanel File Manager → compress `public_html/staging-lightvala/` → download the ZIP to the owner's offline storage (it contains staging secrets; keep private, 30 days). Export the staging database the same way.
2. **Stop schedules:** hPanel → Advanced → Cron Jobs → delete only the jobs whose command contains `public_html/staging-lightvala/`. Write down their exact text first (rollback = recreate).
3. **Stop the subdomain from serving:** hPanel → Domains → Subdomains → delete `staging.lightvala.com` (or point it to an empty folder with a one-line `index.html` "moved to lightvala.com"). Check: `https://staging.lightvala.com/api/v1/health` no longer answers from the app.
4. **Move the folder out of the web root:** File Manager → move `public_html/staging-lightvala/` to `domains/lightvala.com/_retired_staging_20261108/` (outside `public_html`). Not delete yet.
5. **Remove plaintext credential files** inside the moved folder (`initial_credentials.php`, `staging_owner_admin.php`) after step 1's offline copy exists.
6. **After 30 days without problems:** delete `_retired_staging_20261108/`, drop the staging database and its DB user (hPanel → Databases; double-check the name is the staging one, never the production DB).
7. Rotate any credential that existed only for staging; if the same password was reused anywhere, change it there too.
8. Close out: mark historical guides as archived (§4), close/retire PRs and branches that deploy to staging.

## 4. Archived documents (history only — do not follow)
`public_html/app/docs/STAGING_DEPLOY.md`, `docs/web-release/03_WEB_STAGING_ACCEPTANCE.md`, `docs/web-release/09_RC3_LOGIN_UX_STAGING.md`,
`docs/deployments/staging_*`, staging parts of `docs/single-domain/HOSTINGER_DEPLOYMENT.md` and `docs/implementation/HOSTINGER_DEPLOYMENT_v0.4.0.md`,
branch `codex/hosting-access-check-20261108` workflows (`web-staging-safe-release.yml`, …). Testing now uses throw-away local/CI
environments only (MariaDB/PostgreSQL test databases, local Apache `lh.test`, Playwright fixtures) — never a second public site.

## 5. Rollback of the retirement
Steps 2–4 are reversible: recreate the cron lines, re-add the subdomain pointing to the moved folder, move the folder back.
Step 6 is the only irreversible step and therefore waits 30 days and needs a separate approval.
