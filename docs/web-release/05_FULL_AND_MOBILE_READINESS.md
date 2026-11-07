# Full product and mobile readiness: kept separate from the WEB release

A successful web launch is **not** a mobile release and **not** full product acceptance.

## Android build status (this session, 2026-11-07)
| Item | Result |
|---|---|
| Toolchain | Flutter 3.47.9 / Dart 3.13.7, OpenJDK 21, Android SDK platform 36 + build-tools 36.0.0 (downloaded from `dl.google.com`, now allowed in the `lightvala.com` environment) |
| `flutter analyze` / `flutter test` | No issues / 20 pass (see `evidence/`) |
| **Debug APK (staging)** | **BUILT.** `app-debug.apk`, SHA-256 `d4fd9e4ed5764d53291abd06ad69965af747db6de12e553a86c6ab258483f237`, 167.7 MB (debug, all ABIs). Built from the mobile tree committed as `e78a292` (rebuilt after the signing guard: same SHA-256) with `API_BASE=https://staging.lightvala.com/api/v1`, `FIRM_CODE=lh-staging` (the planned staging firm code: **not yet installed**; the login screen lets you edit the code) |
| Merged manifest (inspected with aapt2) | package `com.lightvala.lighthouse`, compileSdk/targetSdk 36; permissions INTERNET, FINE/COARSE location, FOREGROUND_SERVICE(+_LOCATION), POST_NOTIFICATIONS, RECORD_AUDIO, CAMERA; **no ACCESS_BACKGROUND_LOCATION**; `GeolocatorLocationService foregroundServiceType=location`; `allowBackup=false`; `usesCleartextTraffic=false`; `debuggable=true` (debug build only) |
| Bug found and fixed | The release config could not be configured at all (`shrinkResources` without minify). Fixed in `e78a292` |
| Bug found and fixed | Without `key.properties`, Flutter silently produced an **unsigned** `app-release.apk`. Release tasks now fail with a clear message (verified) |
| Signing pipeline | Proven with a **throwaway** 1-day key: signed `app-release.apk` (apksigner: signer `CN=THROWAWAY TEST ONLY`) and `app-release.aab` built. Key, `key.properties` and both artifacts were **deleted**; nothing was distributed |
| **Signed release APK/AAB** | **BLOCKED**: needs the owner's own release keystore (`mobile/README_BUILD.md` D2). Never send it in chat. Store it on your build PC, or save it as a secret only if a CI path is set up later |
| Play Store publication | Not authorized; NOT RUN |

## Device acceptance (D3–D14): all NOT RUN
These need 2–3 real phones (Samsung + one Xiaomi/Vivo/Oppo) and a running staging site. The debug APK above can be installed for D3–D13 once staging exists. D14 (Play location declaration) belongs with the release.

## Full product
Open gaps are listed in `REQUIREMENTS_TRACEABILITY.md` (MISSING / BLOCKED rows) and `docs/v0.2.1-rc1/FEATURE_GAP_REPORT.md`. Policy decisions are still open:
- partial/late/hourly/overtime rules
- geofence radius
- manager grants
- GPS/photo/audio retention
- speech provider
- map tiles
