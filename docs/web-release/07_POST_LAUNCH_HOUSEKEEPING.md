# Post-launch housekeeping: lightvala.com (from deployment record `c3664f2`)

## 0. Live state re-verified at 2026-11-07 08:10 UTC
- `https://lightvala.com/api/v1/health`, `https://www.lightvala.com/api/v1/health` and `https://staging.lightvala.com/api/v1/health` all return `{"status":"ok","db":true}`.
- `/install/`, `/app/config/config.php`, `/.env` and `/.git/HEAD` on production all return **403**.

## 1. Git auto-deploy: DISABLED (2026-11-07 08:10:40 UTC)
| | Value |
|---|---|
| Before | `{"is_enabled":true,"owner":"mibaralwar-boop","repository":"lightvala.com","branch":"main","directory":""}`: every push to `main` would deploy the whole repository into the web root |
| Action | `PUT …/websites/lightvala.com/git/auto-deployments/settings` with the same repository/branch/directory and `"is_enabled": false`. Hostinger documents this as "keeps the repository link but ignores pushes". Nothing was deleted, so it is reversible in hPanel → Git |
| Read back | `{"installation_uuid":"01a18785-…","is_enabled":false,"owner":"mibaralwar-boop","repository":"lightvala.com","branch":"main","directory":""}` |
| Live site unchanged | Web-root listing before/after: 337 entries, same path+size fingerprint `3809ee4fa533c1b9`. Live `index.html`/`app.js` SHA-256 unchanged (`c84e58b8…`, `de1d99e2…`). Health OK afterwards |
| PR #1 | **Not merged.** Even with auto-deploy off, `main` must not be wired to the web root again. Future web releases use the verified ZIP + `tools/hostinger_upload.py`, or a Git deploy of a payload-only branch into the web root (never the whole repository) |

## 2. First scheduled daily encrypted backups: VERIFIED (checked 2026-11-07 21:58 UTC)
| | Production (`lightvala.com`) | Staging |
|---|---|---|
| Cron | `zcAwTE0drC`, `17 21 * * *` UTC | `doQYd5ca65`, `47 21 * * *` UTC |
| Scheduled run (cron output) | `backup ok (encrypted, verified): 20261107_211701_1aee4653dc133353 tables=56 rows=608` | `backup ok (encrypted, verified): 20261107_214702_649e26f3d73122bf tables=56 rows=1550` |
| Timestamp | **2026-11-07 21:17:01 UTC** (02:47 IST), on schedule | **2026-11-07 21:47:02 UTC** (03:17 IST), on schedule |
| Independent integrity check (`restore.php --verify`, one-shot job) | **verify ok**: encrypted=yes, 56 tables, 608 rows, schema 001–004 | **verify ok**: encrypted=yes, 56 tables, 1,550 rows, schema 001–004 |
| Storage | folder mode **700**; 59 files; no plaintext `*.gz`; `/app/storage/backups/` over HTTPS **403** | same: 700, 59 files, no plaintext, **403** |
| Retention (keep 7 daily + 3 pre-upgrade) | 5 "scheduled"-kind + 1 pre-upgrade: within limits, nothing pruned yet | 2 + 3: within limits |

**Scheduled vs manual:** `backup.php` labels every run "scheduled", so the scheduled backups are identified by the cron time (21:17:01 / 21:47:02) and the cron output.
- **Production manual backups** (not scheduled):
  - `20261107_080410_072141aec7121692` (first backup after go-live)
  - `20261107_084201_aaa0311fddf0418c` (before the Admin password reset)
  - `20261107_161128_a10b9737e7201587` and `20261107_163201_8f74ffbe3eedcf56` (v0.5.0 deployment preflight)
  - `20261107_163401_preupgrade_8d19927f5d73fe4a` (automatic pre-upgrade)
- **Staging manual backups** (not scheduled):
  - `20261107_074802_8c798c1cf668b0cf` (first manual)
  - three pre-upgrade backups from the upgrade rehearsals

**Follow-up (next release):** give manual runs their own kind (`backup.php --manual`). Today they count toward the 7 "daily" slots of the retention, so the oldest scheduled backups could be pruned earlier than intended.

The one-off check script and its cron job were removed (`app/bin` holds only the release files; no temporary cron jobs remain).

## 3. Staging: kept available; alternate production-path exposure and relocation plan
**Current state:**
- Hostinger subdomain `staging.lightvala.com`, root `/home/u245900320/domains/lightvala.com/public_html/staging-lightvala`, database `u245900320_lhstg`, PHP 8.3.
- Used by the staging debug APK (`API_BASE=https://staging.lightvala.com/api/v1`, `FIRM_CODE=lh-staging`).

**Exposure** (measured 2026-11-07 08:11 UTC), because the folder lies inside production's web root:
| URL | Result |
|---|---|
| `https://lightvala.com/staging-lightvala/` | **200**: the staging dashboard shell |
| `https://lightvala.com/staging-lightvala/api/v1/health` | **200** (with `X-Robots-Tag: noindex, nofollow`): the staging API works under the production hostname |
| `https://lightvala.com/staging-lightvala/app/config/config.php`, `/install/` | 403 |

- **Risk:** low to medium. There is no data leak: private files are refused, and staging has its own DB and test accounts only. But it gives a second, unexpected address for a test system under the production name.
- **Why it isn't fixed now:**
  - production code (`.htaccess`) must not change outside a release
  - the API has no file delete or rename
  - the owner asked to keep staging available for Android testing

**Relocation plan** (keeps `https://staging.lightvala.com` and its API unchanged, so the APK does not need a rebuild). Run it after Android testing, or in a quiet window. Expected downtime: about 5–15 minutes.
1. Take an encrypted staging backup and verify it (one-off script, as in S7/S8).
2. `DELETE …/websites/lightvala.com/subdomains/staging`. This removes only the subdomain mapping; the files stay.
3. `POST /api/hosting/v1/orders/1007313523/onboardings` with `domain: staging.lightvala.com`. Staging becomes its own website with root `/home/u245900320/domains/staging.lightvala.com/public_html`, **outside** production. Poll the setup until it is `completed`.
4. Install SSL; set PHP 8.3 and re-enable `sodium` (lesson from staging); confirm with php-info.
5. Upload the same rc2 tree (`tools/hostinger_upload.py … staging.lightvala.com ""`). With a one-off script, copy the old staging folder's `app/config/config.php`, `installed.lock.php`, `storage/` (media + backups) into the new root. This keeps the same `APP_KEY` and the same DB, so existing backups stay readable.
6. Re-point the two staging cron jobs to the new path.
7. Re-run `tests/http/remote_web_checks.php` against staging (S2, S4, S5, S6, S11), plus staging login from the APK.
8. With a one-off script, move the old folder out of the web root (`mv …/public_html/staging-lightvala ~/staging-lightvala.old`). Then check that `https://lightvala.com/staging-lightvala/` → 404. Delete the old copy after a week.

- **Rollback:** recreate the subdomain on the old folder (step 2 in reverse).
- **Needs owner approval** (it changes staging DNS and hosting layout).

## 4. Owner credential handoff and APP_KEY: COMPLETED
Credentials were never shown in chat and are not in git. Please do this yourself:
1. hPanel → Websites → lightvala.com → **File Manager** → `public_html/app/config/initial_credentials.php` → **Edit** (view only).
2. Go to https://lightvala.com/ and log in with firm code `lightvala`, your mobile, and the password from the file.
3. Change the password straight away: Settings → change password (at least 10 characters, letters and digits). Keep the new one in a password manager.
4. In the same folder, open `config.php` and copy **only the `APP_KEY` line** (64 hex characters) to an **offline** place: paper in a safe, or a password manager that isn't on this server. Never in chat, e-mail or WhatsApp. Without it, encrypted backups can't be restored.
5. Save the platform-operator password from the file in your password manager.
6. Reply "password changed, APP_KEY saved". Claude then deletes **only** `initial_credentials.php`, using a one-off server command, and confirms it returns 404/403 and is gone from the listing. The staging copy (`staging-lightvala/app/config/initial_credentials.php`) stays until Android testing ends.

| Step | Status |
|---|---|
| Admin password reset (owner-authorized) | **DONE** 08:42 UTC. New password only in `admin_password_reset.php`; live login verified HTTP 200 |
| Owner login + own password change | **DONE**: owner confirmed login, own password set, APP_KEY and platform credentials saved offline |
| APP_KEY offline copy | **DONE** (owner confirmed) |
| Delete production `initial_credentials.php` and `admin_password_reset.php` | **DONE**, 2026-11-07 09:14 UTC, one-off script. Both existed and were unlinked. `config.php` fingerprint identical before and after, APP_KEY present, mode 600. The Hostinger file API now lists `app/config` = `.htaccess`, `config.php`, `installed.lock.php`. Health `db:true`. The staging copy is kept for Android testing |

### 4a. Admin login failure report: diagnosed 2026-11-07 08:30–08:36 UTC (no reset needed)
The owner reported "फर्म कोड, मोबाइल या पासवर्ड/PIN गलत है।" on https://lightvala.com (phone browser). It was diagnosed with one-off, read-only CLI scripts run by Hostinger cron. They printed no credentials and no hashes, and were removed afterwards (`app/bin` holds only the 4 release scripts again; the temporary cron jobs were deleted).

| Check | Result |
|---|---|
| Config / DB | `app/config/config.php`, `APP_ENV=production`, database `u245900320_lhprod` (correct production DB) |
| Firm | `lightvala` exists, `ACTIVE`, no expiry |
| Admin account | exactly 1 user, mobile 92…84 (10 digits), role `ADMIN`, status `ACTIVE`, bcrypt hash present, `must_change_secret=0` |
| Lockout | `failed_logins=2` (lock at 8), `locked_until=NULL`: not locked. The screen showed the 401 message, not the 423 lock message |
| Handoff file vs DB | the password in `initial_credentials.php` **verifies** against the Admin hash. It is 16 characters (upper, lower and digits; no symbols; no 0/O/1/l/I) |
| Owner's attempts | 2 × `login.failed` (web) at 08:28:33 and 08:28:51 UTC. The owner's screenshot shows 11 characters typed, against the 16 required |
| Live login with the handoff password | **HTTP 200** on `https://lightvala.com` and `https://www.lightvala.com` (server-side test). Afterwards `failed_logins=0` and not locked |

- **Cause:** the password entered did not match: it was too short or mistyped. Firm code, mobile, DB, account status and the server are all correct.
- **Action:** no password reset; no data, config, APP_KEY or handoff file changed.
- **Note:** the two test logins opened two web sessions. Their tokens were discarded unseen; they expire within 12 h, and the owner's password change revokes them.

### 4b. Owner still could not log in: browser flow checked, Admin password reset (2026-11-07 08:40–08:55 UTC)
**Checked**, with no credentials displayed and only dummy values typed in the browser:

| Check | Result |
|---|---|
| Account state | ACTIVE, `failed_logins=0`, not locked, no new failed attempts after 08:28:51 UTC (only the 2 owner attempts) |
| Dashboard payload (live `app.js`, Pixel 7 emulation; request intercepted and never sent) | Sends `firm` (trimmed), `phone` exactly as typed, `secret` exactly as typed, `client=web`. The live `app.js` SHA-256 equals the rc2 package |
| Server input handling | `V::str()` trims every field, including the secret, **before** verification. The phone is normalised (`+91`, spaces) and the firm is lowercased. A leading/trailing space from paste or autofill, keyboard capitalisation of the firm, or a formatted phone **cannot** cause the failure (the variant `Lightvala` / `+91 92610 44484` was proven with HTTP 200 on the live site; regression test added) |
| Web server request logs | not readable on this hosting plan (only PHP error logs; there are no app errors for lightvala.com) |
| Confirmed code bug | **none**. The exact characters the owner entered cannot be observed, so the cause is not proven. Likely candidates: a browser-saved/autofilled password for lightvala.com, or a mistyped 16-character mixed-case password |

**Reset**, because the owner authorized it and the existing password could not be entered on the phone:
- Done through the supported mechanism: the same DB effect as `AuthService::setSecret`, run as a one-off CLI script that deleted itself:
  - `validateSecret` and `hashSecret` (bcrypt)
  - `must_change_secret=1`, `failed_logins=0`, unlock
  - all 5 of the Admin's open sessions revoked
  - audit `secret.reset` (`via: owner_authorized_cli`)
- Only this Admin row changed.
- An encrypted pre-reset backup `20261107_084201_aaa0311fddf0418c` was taken first and verified (54 tables / 80 rows). It is a manual backup, not a scheduled one.
- The new password is phone-friendly: 4 groups of 4 lowercase letters and digits joined by hyphens, with no look-alike characters. It is written **only** to the protected handoff file `public_html/app/config/admin_password_reset.php`: mode 600, HTTP 403, prints nothing, not in chat, logs or git.
- Verified server-side:
  - the file's password verifies against the DB
  - live login on `https://lightvala.com` and `https://www.lightvala.com` returns **HTTP 200**, role `ADMIN`, `must_change_secret=true`; `/me` 200; logout 200
  - capitalised firm plus `+91`-formatted phone also returns 200
  - afterwards: `failed_logins=0`, no open sessions
- `initial_credentials.php` is unchanged; its Admin password is now superseded, while its platform-operator password still applies.

**Owner next step:**
1. Open `admin_password_reset.php` in File Manager.
2. Type the password exactly (all lowercase, with hyphens).
3. The dashboard then shows only "change password". Set your own password.
4. Reply "login successful".

Both handoff files (`admin_password_reset.php` and `initial_credentials.php`) are deleted only after that confirmation and the APP_KEY offline copy.

**UX hardening (rc3 candidate, NOT deployed to production or staging):**
- The dashboard login now has a "दिखाएँ/छिपाएँ" (show/hide password) button.
- Firm and password fields have `autocapitalize/autocorrect/spellcheck` off; the phone field is `type=tel`.
- Checked locally in Pixel 7 emulation: the toggle works, the payload is unchanged, no page errors (`evidence-production/login_show_password_local.png`).
- Backend suite on MariaDB 10.11: **65/65**, including the new whitespace/format regression test.
- It goes live only through a normal release (staging gates first). Production still runs the rc2 package.

## 5. Tags
`v0.2.1-rc1` → `f149fe9` and `v0.2.1-rc2` → `2a71faa` exist locally only; this session's git proxy refuses tag pushes. Create them on GitHub (Releases → Draft release → choose tag → target commit).
