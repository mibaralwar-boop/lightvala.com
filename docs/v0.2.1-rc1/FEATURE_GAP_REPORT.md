# Remaining feature-gap report, v0.2.1-rc1

This compares the complete master prompt (`docs/planning/LIGHTHOUSE_CLAUDE_AI_MASTER_BUILD_PROMPT.md`) with what exists. Rows are honest: **DONE+TESTED** means an automated test exercised it in this round.

## Changed status since v0.2.0
| Item | v0.2.0 | v0.2.1-rc1 |
|---|---|---|
| Full test suite on real MariaDB | PENDING | **DONE+TESTED** (63/63 on MariaDB 10.11) |
| `.htaccess` rules, HTTPS redirect, headers | IMPL-UNVERIFIED | **TESTED on Apache 2.4**. LiteSpeed/Hostinger: PENDING (staging) |
| Installer on a real web server | TESTED under `php -S` | **TESTED on Apache + MariaDB** (full web flow) |
| Encrypted backups, verify, restore, rollback | PENDING / plain | **DONE+TESTED** |
| Safe upgrade (typed confirmation + pre-upgrade backup) | one-click | **DONE+TESTED** |
| Encrypted offline outbox on the phone | PENDING (SQLCipher) | **DONE** (AES-256-GCM, key in Keystore storage), unit-tested; device PENDING |
| Flutter: notifications screen, settings/language screen | PENDING | **DONE** (not on device) |
| Flutter Android app as a whole | IMPL-UNVERIFIED, source not supplied | **Rebuilt.** Analyze clean, 20 tests; **not compiled to an APK** (SDK blocked here) |

## Still PENDING (not built)
| Area | Item | Note |
|---|---|---|
| Platform | Per-plan feature entitlement enforcement | Plans are stored; endpoints don't check them yet |
| Platform | Online subscription payments | Needs your approval and a payment provider |
| Platform | Platform-operator web UI | API exists; currently operated via API/installer |
| Branding | Logo upload UI | Name/colours work |
| Labour | Site readiness % score | Close-checklist exists |
| Labour | Hourly rates / overtime | Needs your policy decision; fractional shifts already supported |
| Labour | Labour dispute / correction request | — |
| Labour | SMS/IVR for feature phones | Optional; needs a vendor |
| Voice | Admin UI to approve new spoken aliases | — |
| Voice | Offline ASR (Vosk / whisper.cpp) | Not feasible on shared hosting; benchmark first |
| Finance | Quotations/estimates, refunds UI, due reminders | — |
| Finance | Bank statement reconciliation | — |
| Finance | PDF / Excel / CSV export | — |
| Stock | Serial / QR tracking of high-value assets, maintenance due | — |
| Media | Thumbnails | — |
| Media | Flutter video upload UI | Server API is tested; app UI not built |
| Security | General per-token API throttling | Login/upgrade are rate-limited |
| Privacy | Data export / deletion workflow | Needed for DPDP compliance work |
| Optional | Biometric unlock | — |
| Map | Street tiles on the dashboard map | Your choice of tile provider; SVG map works |

## BLOCKED (needs an account or input from you)
| Item | Needs |
|---|---|
| APK / AAB build and signing | A machine with the Android SDK (or allow `dl.google.com` in this environment) + **your** release keystore |
| Push notifications | A Firebase project (in-app notifications already work) |
| Live OpenAI / Gemini calls, server ASR `/voice/audio` | Your API key, entered in Admin → AI settings (stored encrypted, never in the app) |
| Real SMS | SMS vendor + DLT template (optional) |

## IMPLEMENTED but NOT VERIFIED on real devices or hosting
- **Phone:**
  - Android foreground GPS: OEM battery killers, screen-off behaviour
  - on-device Hindi speech recognition and TTS
  - camera upload
- **Hosting:** Hostinger LiteSpeed behaviour, cron paths, SSL.
- Geofence arrival prompt for drivers; monthly P&L view; food charge → vendor bill (FOOD category).
- One-day worker quick add and repeat-worker match; later smartphone activation keeping the same worker ID.

## Decisions still needed from you (unchanged, from plan §10)
1. Partial shift / late arrival policy: full, half or hourly.
2. Geofence radius per venue (default 150 m).
3. Exact manager powers per capability.
4. Photo and GPS retention days (default GPS 30 days).
5. Speech provider: on-device only, or OpenAI/Gemini with your key.
6. Map tile provider.
