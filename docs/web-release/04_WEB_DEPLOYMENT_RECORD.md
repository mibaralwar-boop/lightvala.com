# WEB production deployment record: https://lightvala.com

| Field | Value |
|---|---|
| Decision | **NOT DEPLOYED.** Production is blocked until the WEB staging gates pass (`03_WEB_STAGING_ACCEPTANCE.md`) |
| Authorization | Owner authorized staging and web deployment to lightvala.com after the WEB checks pass (master prompt, 7 Nov 2026). Not used yet: the checks have not run |
| Blocker | This cloud session has no write access to Hostinger (no connector, no SSH/FTP). See `02_HOSTINGER_DEPLOY_CHECKLIST.md` Routes A/B/C |
| Live state at 2026-11-07 06:57 UTC | Domain connected (Hostinger CDN answers). Document root has no application files: `/` 403 (no index), `/api/...` 404. See `01_HOSTING_DIAGNOSIS_2026-11-07.md` |
| Candidate commit | `f149fe9910f3bfc9d5e75aaf331d32331ef3bcf8` (branch `claude/new-session-qhuv3c`) |
| Candidate package | `lightvala_lighthouse_deploy_v0.2.1-rc1.zip`, SHA-256 `0e3864d86aef5a1bbcba3ecb8cd3695645277a254a6775f453b619c807595063` (reproducible build, re-verified) |
| Migrations | `001_core_schema`, `002_password_auth`. No new migrations in rc1 |
| Existing production data | None observed at the document root. Databases unknown (hPanel needed). Never reuse a staging DB |
| Backup before deploy | Required by checklist B1.3 if the folder is not empty |
| Rollback | `public_html/app/docs/DEPLOY_LIGHTVALA.md` §6a and `docs/v0.2.1-rc1/18_PRODUCTION_READINESS_v0.2.1-rc1.md` |
| Canonical host | Not decided yet: apex `lightvala.com` (recommended) or `www`. Record it after deployment |

To be completed after deployment, from live checks only: time, package SHA, `/api/v1/health` JSON, headers, the private-path probe, installer lock, cron paths, first backup name. **Do not mark the site live until DEPLOY §5 checks 1–16 pass.**
