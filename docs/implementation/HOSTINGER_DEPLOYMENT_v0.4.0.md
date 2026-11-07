# Hostinger deployment plan: v0.4.0-rc1 to lightvala.com (prepared, NOT executed)

**Gate:** only after the owner's explicit approval. No DNS change, no deletion, no PR merge, no auto-deploy.

## Release manifest (production rc2 → v0.4.0-rc1)
- **Contains** v0.3.0 (single domain, unified login, Labour web, platform console) + v0.4.0 (Staff & Labour management).
- **Deploy ZIP:** `lightvala_lighthouse_deploy_v0.4.0-rc1.zip`. Its SHA-256 is in the PR description and `SHA256SUMS.txt`; it is built by `tools/build_release.sh v0.4.0-rc1` from the tag that carries this document. It contains no config, lock, token, keystore, `.env`, backup or storage file (the build refuses them).
- **DB:** one additive migration, `003_staff_profiles`. No data is rewritten. APP_KEY and `config.php` are untouched.

| File under `public_html/` | A/M | SHA-256 |
|---|---|---|
| `app.css` | M | `3bc1bbd5acc25fa6f93d46f074a4c377c79b85fe8a8b46672da1e587918e8e79` |
| `app.js` | M | `a246d1158a3aad723ef5054d827a398aab2e9a264aa2c79bbd2fbc5fea588ee3` |
| `app/migrations/003_staff_profiles.down.sql` | A | `a24d8b83dfe99d67e1838840feab4588a1effae2b6a5337976f57fc345a66099` |
| `app/migrations/003_staff_profiles.sql` | A | `7c9adf351d57f9f700f50ef79fadda61f00314864112ba28c1e3cdb15412f494` |
| `app/src/App.php` | M | `2d443ae19f77ce1b27c0142f66215df475e0102e70adcdb5e9e8c03cb45fa182` |
| `app/src/Auth/AuthService.php` | M | `acd1de639b27fc231547ca89c9b534a6c56c56e9b729741c35878bb4aaed0ccd` |
| `app/src/Core/Db.php` | M | `48fcbf95e224ffb88280898981178f3c16f3b03a5c4e79510d29a67bff79fc79` |
| `app/src/Modules/Platform.php` | M | `85297bec2053cde63761794255e9aadb89d312c8dd2f1777ef35622a5dcf0bcf` |
| `app/src/Modules/Setup.php` | M | `4795bb7d8358a135ab648a61186724759d787cde494cc31d13d3deab7f974721` |
| `app/src/Modules/Staff.php` | A | `ef63eb636c4a6e4e7134fbf01f242312a1983d5fffa4b588bde2e2e8eb7a9764` |
| `app/src/Modules/Workers.php` | M | `f1f0dbf4d9942174c448e269e747aad9170702b20069e2ea291c034bd8ed7f19` |
| `i18n/en.json` | M | `e1618356d8e95108b90662cde09bb35b89e4f31bd6edc2d103cd6912da839f77` |
| `i18n/hi.json` | M | `149626d1e70499a673e91c9d0285450b63fa602b42bdcad5c280f4e34ecd2885` |
| `index.html` | M | `83984e2b34f05f29f206a4b91adbfa95a58c96e60337f58e6a850b6104b8ac99` |

## Procedure (≈ 10 min, no downtime)
1. **Pre-checks:**
   - health `db:true`
   - auto-deploy `is_enabled:false`
   - live rc2 hashes unchanged (`docs/single-domain/HOSTINGER_DEPLOYMENT.md`)
   - `migrate.php status` = 001, 002 applied
2. **Encrypted backup:** `backup.php` + `restore.php --verify` (one-shot cron, php83). Record the folder.
3. **Upload only `app/migrations/003_staff_profiles.sql`**, then run `migrate.php up UPGRADE`. It takes and verifies its own pre-upgrade backup. The rc2 code keeps working with the extra nullable columns. Exactly this was done on staging.
4. **Upload the remaining files** with `tools/hostinger_upload.py` (per file, override, never deletes). Verify sizes/hashes; purge the CDN.
5. **Acceptance:**
   - `remote_web_checks.php` (non-mutating on production) via a one-shot server-side cron; no credential leaves the server
   - firm-less Admin login
   - Staff & Labour page opens
   - the owner's own login and one test profile **only if the owner agrees** (otherwise read-only checks)
   - Pass = all green
6. **Rollback:**
   - **Files:** re-upload the rc2 versions from tag `v0.2.1-rc2` and delete the new `Staff.php` with a one-shot script; ≈ 2 min.
   - **DB:** the 003 columns are additive and harmless to rc2, so normally nothing is needed. If data must be reverted, restore the step-2/step-3 backup into a **new** DB (S8 drill) and switch `DB_NAME`.
7. Record the results in `docs/web-release/04_WEB_DEPLOYMENT_RECORD.md` and the PR.

**Android:** the app is unchanged in v0.4.0. The firm-less app (v0.3.0) needs this backend. A release APK/AAB still needs the owner keystore.

## GO / NO-GO (2026-11-07)
- **Staging:** **GO (done).** v0.4.0-rc1 runs there, DB upgraded with a verified backup, live checks 40/40.
- **Production web (v0.4.0-rc1):** **GO recommended, waiting for the owner's explicit approval.**
  - Evidence: MariaDB 87/87, PostgreSQL 86 + 1, Apache e2e 55/55, browser 17/17 + 21/21, staging 40/40.
  - Risk: shared-host DB refusals under bursts; mitigated by the bounded retry, and seen only with self-generated bursts.
- **Android release:** **NO-GO** until (a) this backend is live, (b) the owner keystore is used for signing, and (c) the real-phone checks D3–D14 pass.
- **Staging retirement:** **NO-GO** until production is verified and the owner approves.

## Measurable next steps
1. Owner approval → steps 1–7 above. Target: all checks green, rollback unused.
2. Real phones: D3–D14 (08 sheet) on 2 phones, with results recorded.
3. Owner decisions: bank/UPI fields policy, partial/overtime rules, Firebase project for push, self-registration/plans.
