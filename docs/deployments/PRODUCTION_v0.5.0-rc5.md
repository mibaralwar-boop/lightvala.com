# Production deployment record: v0.5.0-rc5 on https://lightvala.com (2026-11-07)

**Result: DEPLOYED, live and verified.** Approved by the owner on 2026-11-07 ("I explicitly approve deploying v0.5.0-rc5 to https://lightvala.com").

| Item | Value |
|---|---|
| Release | tag `v0.5.0-rc5` → `14fe64ed156f4778a7a8286a6a61c83bb1f3a868` |
| Package | `lightvala_lighthouse_deploy_v0.5.0-rc5.zip`, SHA-256 `3d38ca5153a70293d7bf407cd70af658990e8e29fceabbcd4e58dba80fdec8ee`. A rebuild from the tag is byte-identical |
| PR | #1 merged into `main` (merge commit `8c786e028b900d199779935b24e65f274089da9c`). Before merging, Hostinger Git auto-deploy was checked as `is_enabled:false`; afterwards it was re-checked as still false, and no repository files appeared in the web root |
| Pipeline | `tools/deploy_release.py` (the same tool the GitHub workflow calls), run from the release session with the existing Hostinger API access |
| Live version | **v0.5.0-rc5**: `app.js` `a246d115…` / `index.html` `83984e2b…`; both match the package |
| Database version | **`004_release_runs`** (applied 001, 002, 003, 004; nothing pending; no problems). MariaDB 11.8.9 |

## Timeline (UTC)
| Time | Step | Result |
|---|---|---|
| 16:05–16:09 | Local rehearsal of the exact production path: rc2 + data → toolchain → runner → activation → smoke | runner SUCCEEDED (002 → 004), smoke 24/24 |
| 16:32 | Preflight on production | DB ok, schema 001+002, protection OK (16:00), **encrypted backup `20261107_163201_8f74ffbe3eedcf56` written and independently verified** (54 tables / 410 rows), data fingerprints recorded |
| 16:30 | PR #1 merged | site unaffected |
| 16:32:31 | Phase 0: package verified, live healthy | ok |
| 16:32:48 | Phase 1: upgrade toolchain uploaded (20 files) | ok |
| 16:34:05 | Phase 2: release runner | **SUCCEEDED**: second verified pre-upgrade backup `20261107_163401_preupgrade_8d19927f5d73fe4a` (410 rows); applied `003_staff_profiles`, `004_release_runs`; health checks all green |
| 16:34:55 | Phase 3: application activated (85 files), only after phase 2 succeeded | ok |
| 16:35 | Phase 4: HTTPS health `db:true`, `upgrade_pending:false`; served `index.html` + `app.js` = package; server health HEALTHY | ok |
| 16:39–16:41 | Post-deploy fingerprints + functional smoke | see below |

## Verification after the deployment
- **Existing accounts and financial records unchanged.** SHA-256 fingerprints before and after are identical for:
  - users (incl. password hashes, roles, status)
  - firms
  - staff
  - journal (cashbook/ledger)
  - attendance
  - stock balances
  - advance requests

  Row counts are unchanged except `audit_log` +1 (the upgrade's own audit entry).
- **Functional smoke on production: 24/24 PASS** (`PRODUCTION_v0.5.0-rc5_smoke.txt`). It ran in ONE transaction that was rolled back, so **nothing was stored**. Covered:
  - firm-less Admin login
  - Admin dashboard and system panel
  - staff creation (Android labour + PIN, no-phone labour, Manager, Driver as MANAGER)
  - Manager refusals
  - Labour web own-data only and app device binding
  - driver-assisted attendance → approval → one shift wage
  - Driver refusals
  - cashbook payment
  - inventory stock-in
  - **tenant isolation against the real firm**
  - "no temporary firm left", all fingerprints unchanged
- **HTTPS (outside):**
  - HSTS, X-Frame-Options DENY, nosniff, no-referrer, CSP present; no X-Powered-By
  - private paths 403: config, lock, source, migrations, runner, storage/releases, schema_state, logs, backups, release.json, install, .env, .htaccess (the case variant `/APP/…` returns the app shell, no file content)
  - new paths `/login /admin/staff /labour/myMoney /platform` serve the app
  - anonymous `/api/v1/staff` and `/api/v1/admin/system` return 401
  - `www` and staging healthy
- **Clean-up:** temporary scripts removed (`app/bin` = backup, cron, migrate, release, restore, .htaccess); no temporary cron jobs left (only the 2 production + 2 staging regular jobs).
- **Not tested with the owner's own account:** its password is known only to the owner. Its record is proven unchanged by fingerprint; please log in once to confirm.

## Rollback readiness (unused)
| Layer | Ready |
|---|---|
| Files | rc2 package `239cad86…` extracted locally; byte-identical to the previous live files; ≈ 2 min re-upload |
| Database | two verified encrypted backups from before the change (`…163201…`, `…163401_preupgrade…`); restore into a new DB per `docs/implementation/DB_UPGRADE_RECOVERY.md` (drilled on staging) |
| Schema | 003/004 are additive; the rc2 code works on them |

## Not done / blockers
- **GitHub environments `staging` / `production` and secret `HOSTINGER_API_TOKEN`:** not configured. This session has no tool to create GitHub environments or secrets; the owner must create them in GitHub → Settings → Environments. Until then, releases run with `tools/deploy_release.py` from a session that has Hostinger access, as done here.
- Staging kept (as instructed). Git auto-deploy stays disabled.
