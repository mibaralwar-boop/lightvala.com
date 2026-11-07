# WEB production deployment record: https://lightvala.com

| Field | Value |
|---|---|
| Decision | **NOT DEPLOYED.** Production is blocked until the WEB staging gates pass (`03_WEB_STAGING_ACCEPTANCE.md`) |
| Authorization | Owner authorized staging and web deployment to lightvala.com after the WEB checks pass (master prompt, 7 Nov 2026). Not used yet: the checks have not run |
| Blocker | This cloud session has no write access to Hostinger (no connector, no SSH/FTP). See `02_HOSTINGER_DEPLOY_CHECKLIST.md` Routes A/B/C |
| Live state at 2026-11-07 06:57 UTC | Domain connected (Hostinger CDN answers). Document root has no application files: `/` 403 (no index), `/api/...` 404. See `01_HOSTING_DIAGNOSIS_2026-11-07.md` |
| Candidate commit | `2a71faa00f0691d5b97af58a3a8b1646a17bd13e` (branch `claude/new-session-qhuv3c`; local tag `v0.2.1-rc2`: tag push refused by the session's git proxy, so create the tag on GitHub at this commit) |
| Candidate package | `lightvala_lighthouse_deploy_v0.2.1-rc2.zip`, SHA-256 `239cad868495233d74dc6756e79d9511864cf9974302b0616c2884b0d43a9291` (reproducible; identical to the tree tested at `e78a292`) |
| Migrations | `001_core_schema`, `002_password_auth`. No new migrations in rc1 |
| Existing production data | None observed at the document root. Databases unknown (hPanel needed). Never reuse a staging DB |
| Backup before deploy | Required by checklist B1.3 if the folder is not empty |
| Rollback | `public_html/app/docs/DEPLOY_LIGHTVALA.md` §6a and `docs/v0.2.1-rc1/18_PRODUCTION_READINESS_v0.2.1-rc1.md` |
| Canonical host | Not decided yet: apex `lightvala.com` (recommended) or `www`. Record it after deployment |

To be completed after deployment, from live checks only: time, package SHA, `/api/v1/health` JSON, headers, the private-path probe, installer lock, cron paths, first backup name. **Do not mark the site live until DEPLOY §5 checks 1–16 pass.**

## Re-verification: 2026-11-07 07:29 UTC (follow-up session)
- **Refs:**
  - remote branch head `ce69804`
  - local tags `v0.2.1-rc1` → `f149fe9`, `v0.2.1-rc2` → `2a71faa`
  - **no remote tags** (`git ls-remote --tags` empty)
  - `main` = `f6565be` (README only)
  - `public_html` is identical at `e78a292`, `2a71faa` and `ce69804` (0 diff lines)
- **Artifacts** present, and `sha256sum -c` OK:
  - deploy `239cad868495233d74dc6756e79d9511864cf9974302b0616c2884b0d43a9291`
  - source `1e6b8541347e6dcb08f4d79245d78ab79817aa0ee150c89b2b12c15a8d954bc2`
  - staging debug APK `d4fd9e4ed5764d53291abd06ad69965af747db6de12e553a86c6ab258483f237`
  - The deploy ZIP was extracted and `diff -r` against `git archive e78a292:public_html` shows **no differences**.
- **Live** (read-only, unchanged since 06:57):
  - `/` 403
  - `/index.html` 404
  - `/api/v1/health` 404 (Hostinger default page)
  - `staging.lightvala.com` unreachable (gateway 502)
- **Hostinger access:** none.
  - No connector (`ListConnectors` empty), no linked computer folder, no saved credentials, no SSH/FTP.
  - A request for a Hostinger API token (host `developers.hostinger.com`) was **declined by the owner**.
- **Result:** document root, permissions, databases and cron **could not be inspected**. No backup could be taken, no staging created, **nothing deployed**. Production stays blocked; no check was waived.
