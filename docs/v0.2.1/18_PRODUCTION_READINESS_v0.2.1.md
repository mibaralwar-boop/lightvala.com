# 18: Production readiness report and remaining work, v0.2.1

## Verdict: **NOT production-ready. Do not deploy to lightvala.com yet.**
The code is ready **for staging**. Several critical requirements can only be verified on Hostinger, on MariaDB and on real Android phones, and none of those has been run yet.

## Readiness gates
| Gate | Required for production | Status | How to close it |
|---|---|---|---|
| G1 | Backend test suite passes | **PASS** on PostgreSQL (73/73) | — |
| G2 | Same suite passes on **MariaDB** | **NOT RUN** | `STAGING_DEPLOY.md` §6 → send `results.json` |
| G3 | Private files blocked on the **real LiteSpeed host** | **NOT RUN** (emulation only) | Staging installer step 3 + checks S4/S5 |
| G4 | HTTPS, HSTS and security headers sent by the host | **NOT RUN** | Check S2 (`curl -I`) |
| G5 | Hostinger cron: protection re-check, auto-off, encrypted backups | **NOT RUN** | Check S7, next day |
| G6 | Backup → restore → rollback drill on MariaDB | **NOT RUN** (PG: PASS) | Check S8 |
| G7 | Flutter app compiles; signed APK/AAB | **PENDING** (no Flutter SDK here) | `mobile/README_BUILD.md` D1–D2 |
| G8 | Phone checks: PIN login, forced change, device approval, On/Off Duty, GPS screen-off, OEM battery, voice, photo, offline sync, driver | **PENDING** | D3–D13 on 2–3 real phones |
| G9 | Play Console location declaration | **PENDING** | D14 |
| G10 | Security audit: no open High findings | **PASS** (1 High found and fixed) | — |
| G11 | `APP_KEY` stored offline by the owner | **PENDING (you)** | After the production install |

Production can go ahead only when G2–G9 have passed on staging. G11 is done right after the production install.

## Remaining bugs and unfinished features (honest list)
### Known issues / risks (none known to be High)
1. **MariaDB-only code paths are not yet executed:**
   - unique-violation code 1062
   - deadlock retry 1213
   - DDL auto-commit inside a failing migration (risk: half-applied migration → restore from the pre-upgrade backup)
2. **Protection-state edge case:** `Cron::recordProtection` silently records nothing if the `install_state` row is missing. That only happens on a DB not created by the installer. Backups then refuse, which fails safe.
3. **PIN strength:** a 6-digit PIN with the current limits allows about 768 guesses per account per day. Acceptable for self-only labour data; could be tightened.
4. **Plain outbox:** the phone's offline outbox is plain sqflite inside the app sandbox (SQLCipher pending).
5. **Manual food vendor bill:** food counts never post a vendor bill automatically; it is a manual vendor-bill entry. This is by design, but it means a manual step.
6. **Server ASR untested:** `/voice/audio` (server speech-to-text) has never been executed; it needs your API key.
7. **Map tiles:** the dashboard map is a self-contained SVG with no street tiles. Choosing a tile provider is your decision.

### Unfinished features (PENDING)
- **Platform and plans:**
  - per-plan feature entitlement enforcement
  - online subscription payments (needs your approval)
  - platform operator web UI
- **Branding:** logo upload UI.
- **Labour and voice:**
  - site readiness % score
  - hourly rates / overtime
  - labour dispute/correction requests
  - SMS/IVR for feature phones
  - admin UI to approve new voice aliases
  - offline ASR
- **Finance and stock:**
  - quotations/estimates, refunds UI, bank reconciliation
  - PDF/Excel/CSV export
  - serial/QR asset tracking
- **Media:** thumbnails.
- **Security and privacy:**
  - general per-token API throttling
  - privacy data export/deletion
- **Notifications:** push notifications (needs a Firebase project); in-app notifications work.
- **Flutter screens:** notifications, video upload UI, settings/language.

The full list with code references is `01_FEATURE_STATUS_MATRIX.md`: rows marked PENDING (20), BLOCKED (3) and IMPL-UNVERIFIED (7).

## What changed in this round
See `CHANGES_v0.2.1.md` and `13_SECURITY_AUDIT_v0.2.1.md`.
