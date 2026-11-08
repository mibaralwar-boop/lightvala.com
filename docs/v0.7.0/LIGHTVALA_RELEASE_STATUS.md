# Lightvala v0.7.0 — Release status (8 Nov 2026, 15:45 IST)

| Fact | Status |
|---|---|
| LIVE on lightvala.com now | **v0.7.0 DEPLOYED 8 Nov 2026 15:42 IST** on the owner's instruction, via the guarded release workflow (GitHub Actions run 42470129726): package validated (103 files), DB step NOOP 005→005, 78 files activated, result DEPLOYED. Independent read-only probe after deploy: live `app.js?v=c568cfc23525` / `app.css?v=0447083cf75c` = package; health ok, `upgrade_pending:false`; 19 private paths 403; `www` → 301; `/staging-lightvala/*` → 404. No pre-deploy app backup was taken by the runner (NOOP upgrade → backup skipped); scheduled daily encrypted backups are the recovery point. CI-built ZIP sha256 `731c9680…` (same commit/content as the File Manager ZIP; ZIP bytes differ only by compressor build) |
| Deploy ZIP built + tested | **YES** — `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip`, sha256 `30e40f14b94ba87fdbcbc4a0c0f6825052f74b43c4e2666966ef3953f456d006`, 103 files, commit `4a7335f`, no DB change |
| Rollback ZIP | **YES** — byte-identical to live v0.6.0, sha256 `08002e57e1042d01d2ccecfc16971a2f3c238267eced50bf006b72574b2bc479` |
| Backend tests | MariaDB 125/125, PostgreSQL 124+1 skip, Apache e2e 55/55, upgrade/rollback rehearsal 41/41 |
| Web browser tests | 21/21 + 22/22 + 22/22 + 12/12 |
| Flutter analyze / tests | No issues · 77/77 (GitHub Actions) |
| Android APK | Build in progress on GitHub Actions (branch `claude/single-domain-v0.7.0`); earlier builds blocked by GitHub release-download 504s, mirrors added. Artifact name `lightvala-v070-LIVE-internal-debug-apk-<run>` — debug-signed internal test, **not** production |
| Real phone tests | **NOT RUN** (owner) |
| Signed release APK/AAB | **BLOCKED** — owner keystore |
| staging.lightvala.com | Still live; retirement **planned, not executed** (needs approval) |
| Credential rotation | Recommended (archive with .env/config was shared) — owner action |
