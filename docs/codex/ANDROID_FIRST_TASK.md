# Codex task — Build the Lightvala Android application FIRST

**Repository:** `mibaralwar-boop/lightvala.com`  
**Working branch:** `codex/android-first-build-20261108`  
**Production website:** `https://lightvala.com` (DO NOT MODIFY OR DEPLOY)  
**Backend:** existing PHP/MariaDB production APIs at `https://lightvala.com/api/v1`  
**Main goal:** deliver a working installable Android APK from the existing native Flutter app, not a WebView or screenshots.

## Scope and order
1. Audit `mobile/` and its Android build configuration. Do not rebuild the app from scratch.
2. Run `flutter pub get`, `flutter analyze`, `flutter test` with Flutter **3.47.9 / Dart 3.13.7**.
3. Make the Android CI workflow at `.github/workflows/android-build.yml` pass. Fix source/build failures and rerun checks, never hide failures.
4. Produce an **installable staging debug APK** as an Actions artifact, bound strictly to `https://staging.lightvala.com/api/v1`, for safe trial accounts.
5. Prepare production-specific debug/internal-testing builds ONLY after explicit checks of production URL, credentials protection and device-binding compatibility. Do not ship a debug APK publicly.
6. Prepare separately signed **release APK + Play AAB**. Never commit/print/upload a keystore, password, API key or token. If a production keystore is missing, report the blocker; do not sign with a debug/throwaway key and call it production.
7. Provide a concise downloadable artifact link, checksum, build log, versionCode and instructions for install on Android.

## Existing code to preserve
- `mobile/lib/config.dart`: release uses `https://lightvala.com/api/v1`; no firm or role selection.
- `mobile/lib/main.dart`: server-driven ADMIN/MANAGER/LABOUR routing; Driver is limited MANAGER, NOT a fourth role.
- `mobile/lib/services/duty_tracker.dart`: location only during ON DUTY and an explicitly visible foreground service. OFF DUTY stops collection locally first.
- `mobile/lib/services/voice.dart`: hi-IN speech recognition and TTS; voice submissions require review.
- `mobile/lib/screens/labour_home.dart`: five large actions, own data only.
- `mobile/README_BUILD.md`: D3–D14 real-device plan.
- Existing PHP backend, finance, inventory and database are **out of scope for modification without necessity and approval**.

## Critical real-device acceptance tests
- D3: Labour mobile/PIN login, automatic role, Hindi home, no firm-code field.
- D4: Admin-set PIN mandatory change.
- D5: One-labour/one-phone; a replacement waits for Admin approval; old session revoked.
- D6: ON DUTY consent + correct site/shift, GPS foreground-service notification and location visible on Admin dashboard.
- D7: Screen locked or app minimised for 30 minutes; location updates or honestly reports STALE.
- D8: Test battery saver/OEM restrictions on a Samsung plus at least one other brand.
- D9: OFF DUTY ends collection and notification immediately; no post-duty samples.
- D10: Hindi mic: `बीस PAR लाइट लग गई` becomes a suggestion, not unapproved stock mutation; merge matching suggestions.
- D11: Offline completion photo uploads once on reconnect; optional video stays optional.
- D12: Voice advance request requires confirmation and Admin approval; no money auto-paid.
- D13: Driver restricted Manager permissions; pickup/assisted attendance without payroll/settings access.
- D14: Permissions, privacy policy, Play Console disclosures; HTTPS-only network traffic.
- Check session expiry, server errors, duplicate requests, low bandwidth, app relaunch and cross-firm isolation.

## CI and testing constraints
The repository contains a separate staging-debug APK workflow. It must **never deploy to Hostinger** or run migrations. Do not make GitHub Actions call production APIs with test credentials. Do not include secrets in Gradle, Dart defines, artifacts, logs or screenshots.

A build passing `flutter test` is NOT a real-phone validation. Maintain a test matrix marked `PASS / FAIL / NOT RUN` with evidence. Do not claim background/locked-screen GPS is verified until it has been observed on a real device.

## Definition of done
- GitHub Actions APK job successful with artifact.
- Actual APK file exists with verified SHA-256 and install instructions.
- No missing permissions, malformed manifest or insecure network settings.
- Real-device cases reported honestly; fix blockers before calling a production release ready.
- Source commits, CI run URL, APK artifact URL, complete status, known limitations and rollback strategy delivered.
- Do not change `lightvala.com`, MariaDB, Hostinger, main branch, auto-deploy or real customer data.

Start working now on the existing branch. Prefer concrete code changes and working artifacts over plans.
