# Lightvala v0.7.0 — Release status (8 Nov 2026, 15:30 IST)

| Fact | Status |
|---|---|
| LIVE on lightvala.com now | **v0.6.0** (verified by public asset hashes). v0.7.0 is **NOT deployed** — owner uploads via File Manager (Hindi guide) |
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
