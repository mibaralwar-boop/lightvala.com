# v0.2.1-rc3 (login UX): staging only, 2026-11-07

| Item | Value |
|---|---|
| Change vs rc2 | Dashboard login form only: a "दिखाएँ/छिपाएँ" (show/hide password) button; `autocapitalize/autocorrect/spellcheck` off on the firm and password fields (also on the change-password form); phone field `type=tel`. Files: `app.js`, `app.css`, `i18n/hi.json`, `i18n/en.json`. **No PHP/API/DB change** |
| Why | The owner could not see what was typed (07 §4b). No server bug was found: the server already trims and normalises firm, phone and secret. A regression test now proves this |
| Tag / commit | local tag `v0.2.1-rc3` → `acfb140` |
| Package | `lightvala_lighthouse_deploy_v0.2.1-rc3.zip`, SHA-256 `9edc71dc93eae6d200e107e0de80195925a5698ae8039fe75a8cc8670c481c2f` (96 files). The extracted tree is `diff -r`-identical to `public_html` at `acfb140`. Source ZIP SHA-256 `230090f782b1b3830a1634a0588322c3f3ad1e4ff2eedd38dc3b08e4bf5e6ea4` |
| Tests | Backend 65/65 on MariaDB 10.11 (incl. `testEdgeWhitespaceFromPasteOrAutofillIsTolerated`). `flutter analyze` clean; `flutter test` 20/20 (app unchanged) |

## Staging deployment (09:16 UTC)
- Uploaded only the 4 changed files to `staging-lightvala/` through the Hostinger API (`override`, nothing deleted). Verified 4/4 paths and sizes.
- The live staging `app.js`, `app.css` and `i18n/*.json` are SHA-256-identical to the rc3 package.
- **Production was NOT changed**: the live `app.js` is still rc2 (`de1d99e2…`).

## Staging acceptance
| Check | Result |
|---|---|
| Full `remote_web_checks.php --mutate` against `https://staging.lightvala.com` | **38/38 PASS** + 1 INFO (`evidence-staging/rc3_web_checks.json`): headers, health, noindex, 29 private paths, installer lock, admin login, `/me`, Security check, platform plane, firm isolation, manager/driver refusals, no 4th role, labour mobile/device binding.<br>The run used the existing staging test credentials, taken server-side from the protected staging handoff file into a 0600 temp file outside `public_html`. It was deleted afterwards, and nothing was printed |
| First run of the same suite (09:18 UTC) | 37/38: 5 manager/driver calls returned **500**. Staging PHP log at that second: `PDOException SQLSTATE[HY000] [2002] Operation not permitted`. The **shared host refused the DB connection** for a moment, a host resource limit; the app correctly returned a generic 500. Re-run: 38/38. Not caused by rc3, which is frontend only. Recorded as a hosting risk: watch for repeats |
| Real staging login page, Pixel 7 emulation (login request intercepted, dummy values) | Toggle shows/hides the password, label changes, payload unchanged, no page errors. Screenshot `evidence-staging/rc3_login_show_password.png` |

## Production
**Not deployed.**
- It needs owner approval; production code is changed only through a release.
- To promote: upload the same 4 files from the rc3 package to `public_html/`, re-run `remote_web_checks.php` (non-mutating) on production, and record the result in 04.

## Clean-up
- The temporary scripts (`lv_*.php`) deleted themselves.
- `app/bin` holds only `backup.php`, `cron.php`, `migrate.php`, `restore.php` and `.htaccess`.
- No temporary cron jobs remain.
