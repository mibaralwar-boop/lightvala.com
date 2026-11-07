# Hostinger deployment: v0.3.0-rc2 to lightvala.com (prepared, NOT executed)

**Gate:** this release goes to production **only after the owner's explicit approval**. No DNS change, no deletion, no PR merge and no auto-deploy are part of it.

## Release manifest
- **Source:** branch `claude/new-session-qhuv3c`, local tag `v0.3.0-rc2` → `ebb805e`. The docs-only commits after it do not change `public_html`.
- **Deploy ZIP:** `lightvala_lighthouse_deploy_v0.3.0-rc2.zip`, SHA-256 `f073cfc3f1260dbcc6c44618efb7982b9f0d0a03d386bb66ce5b1b4dce6da2a7` (96 files; refuses secrets and runtime files).
- **Source ZIP:** `lighthouse_source_v0.3.0-rc2.zip`, SHA-256 `1c911a11088c96f6559226ce1fe509a44463dd408327c3b3465625c5f584be0e`.
- **Database:** **no migration, no schema or data change.** APP_KEY and config are untouched.

### Changed files vs production (rc2): only these 9 are uploaded
| File (under `public_html/`) | New SHA-256 | Live rc2 SHA-256 (rollback copy = tag `v0.2.1-rc2`) |
|---|---|---|
| `index.html` | `83984e2b34f05f29f206a4b91adbfa95a58c96e60337f58e6a850b6104b8ac99` | `c84e58b83bd9f457…` |
| `app.js` | `04b942a338bf0687ca8cf7c06638636ca01a38dfd35dc167a9c4b1ce68abdd4f` | `de1d99e2f122e144…` |
| `app.css` | `255412e5ff8058849dd301442653de4fa75af970bfc85b6c870b3f47d60cc255` | `a1bab2a1579752dd…` |
| `i18n/hi.json` | `ab66143ab5257f3c9c64a02ccfa5433f666841002acacee1548a61fc9db34a6d` | `c2c15cfb97fae954…` |
| `i18n/en.json` | `2020e028b0d7cfc8be5e9dfafece2da55504a18637686ab9e8d58b84522d26f4` | `2f2129aca8300c53…` |
| `app/src/App.php` | `43fe0044864b7fd2d36c423ca44f7e1c2f83818ff306ebe734dcba66daad2a0b` | `cc92b76e497fde74…` |
| `app/src/Auth/AuthService.php` | `acd1de639b27fc231547ca89c9b534a6c56c56e9b729741c35878bb4aaed0ccd` | `e36e57625892b303…` |
| `app/src/Core/Db.php` | `88ec3db9247178c5603c661085fc0cd7cb9114d2128152dc1b0e70e2ee2f5388` | `9cf2eb0c75af78dc…` |
| `app/src/Modules/Platform.php` | `85297bec2053cde63761794255e9aadb89d312c8dd2f1777ef35622a5dcf0bcf` | `96ce9e6de2448958…` |

## Procedure (after approval)
1. **Pre-checks:**
   - production health `db:true`
   - auto-deploy still `is_enabled:false`
   - the live 9 files still have the rc2 hashes above (nothing changed underneath)
2. **Backup:**
   - run `app/bin/backup.php` once (one-off cron, php83 path)
   - verify it with `restore.php --verify`
   - record the folder name and keep it as the rollback point
   - **APP_KEY** must stay the same; the owner already holds it offline
3. **Upload** the 9 files with `tools/hostinger_upload.py` (per file, `override`, never deletes). Verify paths, sizes and SHA-256 of the served static files; purge the CDN.
4. **Acceptance on production** (non-mutating `remote_web_checks.php`, run server-side from a one-shot cron with the owner's Admin credentials never leaving the server):
   - headers, private paths, installer lock, health
   - login **without a firm code** and `/me`
   - generic error on a wrong password
   - Security check PASS
   - the Admin dashboard in a phone browser
   - the owner's own login. **Pass condition:** all checks green. A single failure means rollback.
5. **Rollback (≈ 2 min, files only):** upload the 9 rc2 files from tag `v0.2.1-rc2` (byte-identical to today's live copies) and purge the CDN. No DB rollback is needed (no schema or data change). If ever needed, the encrypted backup from step 2 restores into a **new** DB (proven on this host in the staging S8 drill).
6. **Then the Android app:** the new app omits the firm code, so it requires this backend. Build the release APK/AAB only with the owner's keystore (API fixed to `https://lightvala.com/api/v1`). Old installed apps keep working.
7. **Record** the results in `docs/web-release/04_WEB_DEPLOYMENT_RECORD.md` and the PR description.

## Staged acceptance already done (staging = same hosting, same PHP 8.3, LiteSpeed)
- Staging serves exactly the v0.3.0-rc2 files (6/6 + 2 earlier, sizes and hashes match).
- Live staging checks: **39/39** (`evidence-single-site/staging_web_checks.json`), including:
  - firm-less login
  - Labour web own-data/app-only rule
  - firm isolation
  - Manager/Driver refusals
  - device binding
- Shared-host DB refusal retry: verified under a burst, 39/39 without throttling.

## Staging retirement (separate approval, after production is verified)
1. Take a final encrypted staging backup, keep it offline for 30 days.
2. Delete the 2 staging cron jobs.
3. `DELETE …/websites/lightvala.com/subdomains/staging`.
4. Move `public_html/staging-lightvala/` out of the web root with a one-shot script.
5. Drop DB `u245900320_lhstg` and its user.
6. Check that `https://lightvala.com/staging-lightvala/` and `https://staging.lightvala.com` no longer serve the app.

Never touch any other website or DB on the account.

## GO / NO-GO
- **Web (v0.3.0-rc2 → lightvala.com): GO, recommended, pending the owner's explicit approval.**
  - Small, file-only change (9 files), no data or schema change, a 2-minute rollback.
  - Every suite is green: MariaDB 76/76, Apache e2e 55/55, browser 21/21, staging 39/39.
- **Android release:** **NO-GO** until (a) the backend above is live, (b) the owner's keystore is used for signing, and (c) the real-phone checks D3–D14 pass.
- **Staging retirement:** **NO-GO** until production v0.3.0 is verified and the owner approves.
