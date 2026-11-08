# Production v0.6.0: backup categories, retention, restore test, alerts (2026-11-08)

Approved by the owner ("deploy all pending"). Deployed only after all tests and staging passed.

## What changed
1. Backups now have categories: `scheduled`, `manual` (`backup.php --manual`) and `preupgrade` (release runner). The category is recorded in `backup.json` and in the `backup_runs` table (migration `005_backup_tracking`).
2. Each category has its own retention, set in `app/config/config.extra.php`: `BACKUP_KEEP_SCHEDULED=14`, `BACKUP_KEEP_MANUAL=5`, `BACKUP_KEEP_PREUPGRADE=5`.
3. Manual and pre-upgrade backups are counted separately, so they never push out scheduled backups. Backups made before v0.6 ("legacy") are **never** deleted automatically.
4. An automatic restore test runs daily (cron) and on demand (`bin/restore_test.php`).
   - It restores into a **separate database with its own DB user**: `u245900320_lhrtprod` in production, `u245900320_lhrtstg` on staging.
   - It checks counts, ledger, firms and Admin logins, then wipes that database again.
   - An owner marker guarantees it never wipes any other database.
5. Encrypted offsite copy (S3-compatible): implemented and tested against a mock S3, but **not enabled**. It needs a storage account and keys from the owner; see "Not done".
6. Admin → System & Updates shows:
   - last backup
   - last restore test (result, backup, rows)
   - offsite status
   - last failure
   - retention per category (count / legacy / keep / newest)
7. A backup watch (26 h) and the restore test send Admin notifications on failure.
8. Existing backups were preserved: production still has all 7 legacy scheduled backups, plus 1 legacy pre-upgrade backup. Financial records are unchanged (fingerprints below).

## Tests
**Local (combined v0.5.1 + v0.6.0 tree)**
| Suite | Result |
|---|---|
| MariaDB | 102/102 |
| PostgreSQL | 101 pass + 1 skip |
| Apache e2e | 55/55 |
| Browser: Admin staff | 22/22 |
| Browser: unified login | 21/21 |
| System page shows DB 005 and the backup section | yes |

**Staging**
- Deploy: DEPLOYED. The 5-minute cron fallback ran the upgrade 004 → 005: SUCCEEDED, pre-upgrade backup verified.
- Manual backup: OK.
- **Restore test: PASSED** (57 tables, 1776 rows).
- Browser 22/22, API 14/14.
- Phone System page: restore test shown as passed, retention shown, no horizontal scroll.
- The temporary firm was removed (`rows_left: 0`).

## Production
| Step | Result |
|---|---|
| Preflight encrypted backup | `20261108_025502_c65ceecd9881139a` (56 tables, 849 rows), verify OK |
| Deploy (`PRODUCTION_v0.6.0_deploy_report.json`) | **DEPLOYED** |
| DB upgrade | **SUCCEEDED** `004_release_runs → 005_backup_tracking`, pre-upgrade backup `20261108_025701_preupgrade_bc2b8da08056f1f3`, verified |
| CDN purge / served files | 200, all 5 served files identical to the package |
| Server health | HEALTHY |
| Manual backup | OK, `20261108_030201_manual_041bf67f869b7655` |
| **Restore test (isolated DB)** | **PASSED**, 57 tables, 858 rows |
| Smoke (rolled-back transaction) | **24/24 PASS** |
| Browser (temporary firm, Pixel 7 emulation) | **22/22 PASS** |
| API (temporary firm) | **14/14 PASS**; live `v0.6.0` @ `c3691b2`, DB `005_backup_tracking`, nothing pending |
| Data fingerprints (users, firms, workers, journal, attendance, stock, advances) | identical before vs after, and identical to those before v0.5.1 |
| `audit_log` | 30 → 31 (non-financial) |

### Served file checksums (SHA-256)
| File | SHA-256 |
|---|---|
| package | `e3cc6deecb23518790f0cdc2ada2dfd1baa5663439b733a671a8ee411dd0ad21` |
| index.html | `bc6ca084b3bcea35ba55be4e4c8aa6784300859f8c434edc2363dd8940cbf286` |
| app.js | `c46d488906c235a9711b6ef71495f6783d5d24cebc082e6ca808ef257c50f2ba` |
| app.css | `331d9d410df92d68951ab07a35e3e2a28e1628f0fef77758f5dcf3866e036c0c` |
| i18n/hi.json | `f3715f172dcd40c9a53e7d0b8b3f2458be7adffb258ead181d6bd62930f2f48b` |
| i18n/en.json | `0a2692a471efd99cb84679c3e4674ced00c19b21b9caca2f2e1b1a319c320681` |

## Not done / not proven
- **Offsite copy: NOT ENABLED.** The owner must create an S3-compatible bucket (e.g. Backblaze B2, Cloudflare R2, AWS S3) and provide the keys through the secure environment settings, never in chat. The keys then go into `OFFSITE_*` in `config.extra.php`.
- **Failure alert on a real server: not triggered.** It is covered by the local tests only (`BackupPolicyTest`); no real backup failure was forced in production.
- The first automatic daily restore test runs at the next cron day. Today's run was triggered manually.
- **Android real-device tests: NOT RUN.**
- **GitHub Actions deploy secrets and environments:** the owner must create them.
