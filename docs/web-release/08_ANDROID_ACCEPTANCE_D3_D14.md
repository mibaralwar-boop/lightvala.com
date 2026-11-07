# Android acceptance D3–D14: staging debug APK

**Status 2026-11-07: every device check is NOT RUN.**
- No real phone has been connected.
- This cloud machine has no KVM, so no emulator either. An emulator would not count as a phone anyway.
- **Full mobile readiness is NOT claimed.** The owner-signed release APK/AAB remain **pending**: they need the owner's keystore (`mobile/README_BUILD.md` D2).

## What to install
| Item | Value |
|---|---|
| APK | `lighthouse_v0.2.1-rc2_staging-debug.apk`, SHA-256 `d4fd9e4ed5764d53291abd06ad69965af747db6de12e553a86c6ab258483f237` (debug-signed, test phones only, **not for Play**) |
| Server | `https://staging.lightvala.com/api/v1` (live, WEB staging accepted) |
| Firm code | `lh-staging` (prefilled) |
| Accounts | Staging Admin (test) and platform login: see `staging-lightvala/app/config/initial_credentials.php` in File Manager. Create Labour test accounts as Admin in the staging dashboard (Labour → add, with a 6-digit PIN), and a Manager with the "driver" template for D13 |
| Phones | at least 2: one Samsung, and one Xiaomi/Vivo/Oppo/Realme (strict battery manager); ideally one low-end Android 10–11 |
| Install | Settings → allow installs from this source → open the APK. Note the Android version and model for each phone |

## Checks (record PASS / FAIL / NOT RUN with phone model, Android version, time)
| # | Check | How | Pass when | Status |
|---|---|---|---|---|
| D3 | Labour PIN login | Labour phone: firm `lh-staging`, mobile, PIN | Hindi home with exactly 5 big actions | NOT RUN |
| D4 | Forced PIN change | Admin resets the worker's PIN with "must change" | App shows only the PIN-change screen until done | NOT RUN |
| D5 | Second phone | Same account on phone 2 | "नया फोन है…" shown; Admin approves on staging web → phone 1 is logged out (401), phone 2 works | NOT RUN |
| D6 | ON DUTY | Tap ड्यूटी चालू करें | Disclosure → permission → persistent notification; Admin live map shows the worker (LIVE) | NOT RUN |
| D7 | Screen off 30 min | Phone in pocket, screen off | Map keeps updating, or shows STALE honestly (never fake LIVE) | NOT RUN |
| D8 | OEM battery saver | Xiaomi/Vivo with battery saver on | Note whether tracking stops; if killed, record the OEM setting needed | NOT RUN |
| D9 | OFF DUTY | Tap ड्यूटी बंद करें, also once in flight mode | Notification gone at once; worker leaves the live map; no new GPS rows after the stop | NOT RUN |
| D10 | Voice report | Say "बीस PAR लाइट लग गई" on 2–3 phones | Manager sees ONE combined card | NOT RUN |
| D11 | Offline photo | Flight mode → completion photo → back online | Sent once, no duplicate | NOT RUN |
| D12 | Advance by voice | "मुझे 1000 रुपये एडवांस चाहिए" | हाँ/नहीं prompt; Admin sees the request; no money posted | NOT RUN |
| D13 | Driver mode | Manager with driver template | Vehicle duty, trip, pickup list without wages or phone numbers | NOT RUN |
| D14 | Play Console | Location declaration (foreground, duty only) + privacy policy URL | Accepted by Play review | NOT RUN (needs the signed AAB and owner Play account; publication not authorized) |

## Already verified without a phone (supporting evidence only; does not replace D3–D14)
- `flutter analyze` clean; `flutter test` 20/20 (encrypted outbox, duty tracker, 5-action home, consent-before-GPS, Off Duty stops GPS before the server call, new-phone refusal, grouped approval, voice confirmation).
- Built APK manifest:
  - no `ACCESS_BACKGROUND_LOCATION`
  - foreground location service
  - `allowBackup=false`, cleartext off
- On the real staging server (`evidence-staging/web_checks.json`), the same API the app uses:
  - Labour web login refused
  - mobile login works
  - a token without its device ID gets 401
  - staff routes return 403
  - a second phone gets a pending Admin approval
  - Manager/Driver limits hold

## Re-check 2026-11-07 08:55 UTC
- `flutter analyze`: no issues. `flutter test`: **20/20** passed.
- Staging API health 200. The staging debug APK is unchanged (same SHA-256).
- D3–D14 remain **NOT RUN**: no real phone has been used yet.

## Reporting
Send results as a table (check, phone, Android version, PASS/FAIL, note or screenshot). Never send PINs, passwords or tokens. Claude records them here and fixes failures on staging first.

## Owner's test Admin on staging (2026-11-07 ~09:45 UTC)
- **Why:** the owner tried the production login (firm `lightvala`) on `staging.lightvala.com` and in the staging APK. Staging has a separate DB with no `lightvala` firm, so "गलत है" was expected; nothing is wrong with the app.
- **What was done:** at the owner's request, an extra **Admin** account for mobile 9261044484 was added to the **staging** firm `lh-staging`, in the staging DB only.
  - Created with `Setup::addUser` and audited.
  - `must_change_secret=1`.
  - Production was not touched.
- **Password:** only in the protected file `public_html/staging-lightvala/app/config/staging_owner_admin.php` (mode 600, HTTP 403).
- **Verified:** staging web login HTTP 200, role ADMIN, firm `lh-staging`, forced change; `/me` 200.
- **Note:** the Android app is for **Labour** (PIN). Admin/Manager work happens on the website.

## New staging debug APK: v0.3.0-rc1 (single-website login), 2026-11-07 12:35 UTC
- **File:** `lighthouse_v0.3.0-rc1_staging-debug.apk`, SHA-256 `5a25a1c6bf9ef62831ea41bc394d610bf7d38a696fc38aa318197e762b2417ed`. Debug-signed, test phones only, API `https://staging.lightvala.com/api/v1`.
- **Changes:** no firm-code field (the firm comes from mobile + PIN/password); a firm chooser appears only if the same mobile + PIN exist in several firms; PIN show/hide.
- **Manifest:** no `ACCESS_BACKGROUND_LOCATION`; foreground service type `location`; `allowBackup=false`; cleartext off.
- **Use it with staging:** staging already runs the v0.3.0-rc1 backend. The older rc2 APK still works there, because it sends a firm code.
- **D3–D14 remain NOT RUN** until performed on real phones.
