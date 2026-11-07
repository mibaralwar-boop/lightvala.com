# 18: Production readiness and rollback checklist, v0.2.1-rc1

## Verdict: **Ready for STAGING. NOT approved for production.** Nothing has been deployed to lightvala.com.
Production may go ahead only when:
- gates G3–G9 have passed on `staging.lightvala.com` and on real phones, **and**
- you give explicit approval.

## Readiness gates
| Gate | Requirement | Status | Evidence / how to close |
|---|---|---|---|
| G1 | Backend suite passes | **PASS**: 63/63 MariaDB, 62 + 1 skip PostgreSQL | `evidence/backend_*.json` |
| G2 | Same suite on **MariaDB** | **PASS** (MariaDB 10.11.14, 3 consecutive runs). Hostinger's own MariaDB: staging S10 (optional) | `evidence/backend_mariadb.json` |
| G3 | Private files blocked on the **real LiteSpeed host** | PASS on Apache 2.4 (29 paths); **PENDING on Hostinger** | Staging S1, S4, S5 |
| G4 | HTTPS, HSTS and headers sent by the host | PASS on Apache; **PENDING on Hostinger** | Staging S2, S3, S6 |
| G5 | Hostinger cron: protection re-check, auto-off, encrypted backups | Logic tested; **PENDING on Hostinger** | Staging S7 |
| G6 | Backup → restore → rollback drill on MariaDB | **PASS in dev** (real failed migration → `restore.php --migrate` → login works); **PENDING on Hostinger** | `OpsTest`; Staging S8 |
| G7 | Flutter app compiles; signed APK/AAB | Analyze clean + 20 tests PASS; **APK BLOCKED** (no Android SDK here) | `mobile/README_BUILD.md` D1–D2 |
| G8 | Phone checks (PIN, forced change, device approval, duty, GPS screen-off, OEM battery, voice, photo, offline, driver) | **PENDING** | D3–D13 on 2–3 phones |
| G9 | Play Console location declaration | **PENDING** | D14 |
| G10 | No open High security findings | **PASS**: 3 High found and fixed this round (F1–F3) | `13_SECURITY_AUDIT_v0.2.1-rc1.md` |
| G11 | `APP_KEY` copied offline by the owner | **PENDING (you)** | Right after each install (DEPLOY §3a) |

## Pre-production checklist (tick on the day)
- [ ] Staging S1–S9 and S11 all PASS; results sent and approved
- [ ] APK built from the same commit; D3–D13 done on at least 2 phones; issues fixed and re-tested on staging
- [ ] `SHA256SUMS.txt` matches the ZIP you upload
- [ ] Hostinger full backup of the current `public_html` + database taken (if anything is live)
- [ ] Empty production database created (never reuse staging's)
- [ ] Install → DEPLOY §5 checks 1–16 PASS
- [ ] `APP_KEY` copied offline (G11); platform operator password stored safely
- [ ] Cron jobs added with production paths; next-day check 13 PASS
- [ ] Old v0.2.0 plain backups (if any) removed from the server

## Rollback checklist (production)
**Use when:** the upgrade fails, or the new version misbehaves after release.
1. [ ] Maintenance: rename `public_html/api` → `api_off` (the app stops writing).
2. [ ] Note the pre-upgrade backup name shown on the upgrade page, or the newest `…_preupgrade_…` folder.
3. [ ] Verify it: `php app/bin/restore.php --verify <dir>` → `verify ok … encrypted=yes`.
4. [ ] Create a **new** empty database. Never restore over the old one.
5. [ ] Upload the **previous** release ZIP (code must match the backup's schema).
6. [ ] `restore.php --migrate <dir>` with a temporary config pointing at the new database (DEPLOY §6a); expect `restore ok`.
7. [ ] Point `app/config/config.php` at the new database; rename `api_off` → `api`.
8. [ ] Checks 2, 4, 6 and 13: health, login, security check, next-day cron/backup.
9. [ ] Keep the old database untouched until the cause is understood; then delete it.

**Code-only rollback** (no migration involved, e.g. rc1 → v0.2.0): extract the previous ZIP over the files. `config.php` and `storage` are kept. Note that v0.2.0 cannot read rc1's encrypted backups; keep using rc1's `restore.php` for those.

## Delivered artefacts
| Artefact | Where |
|---|---|
| Hostinger deployment ZIP | `lightvala_lighthouse_deploy_v0.2.1-rc1.zip` (built by `tools/build_release.sh`; SHA-256 in `SHA256SUMS.txt`) |
| Complete source ZIP | `lighthouse_source_v0.2.1-rc1.zip` (`git archive` of tag `v0.2.1-rc1`) |
| MariaDB migrations | `public_html/app/migrations/001_core_schema.sql`, `002_password_auth.sql` (unchanged; no new migrations); `optional/002_mariadb_journal_triggers.sql` now executed in tests |
| Test results | `09_TEST_REPORT.md` + `evidence/` |
| Security audit | `13_SECURITY_AUDIT_v0.2.1-rc1.md` |
| Flutter source + build status | `mobile/`, `mobile/README_BUILD.md` |
| Feature gaps | `FEATURE_GAP_REPORT.md` |
| Changes | `public_html/app/docs/CHANGES_v0.2.1.md` |
| Staging procedure | `public_html/app/docs/STAGING_DEPLOY.md` |
