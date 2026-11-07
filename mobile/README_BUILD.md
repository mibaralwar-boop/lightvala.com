# Lighthouse Android app: build and device checks (v0.2.1-rc1)

## What exists and what has been verified

**Verified here (Flutter 3.47.9 / Dart 3.13.7, Linux):**
- `flutter analyze` reports no issues.
- `flutter test` passes 20 tests:
  - money formatting
  - Hindi/English strings
  - session and install ID
  - API client headers and errors
  - the **encrypted** offline outbox, on real SQLite via FFI
  - the duty tracker (GPS only while On Duty)
  - widget tests for:
    - the labour home (exactly 5 actions)
    - the consent → start → one-question site flow
    - Off Duty stopping GPS *before* the server call, including offline
    - a new phone being refused
    - the role router
    - the grouped approval card with a conflict
    - voice confirmation

**Not verified here:**
- **No APK or AAB has been built.** The Android SDK cannot be downloaded in this environment: its network policy refuses `dl.google.com`.
- No real phone has been tested: GPS, OEM battery killers, microphone, camera and speech recognition are untested.

## D1: Build (on a PC with Android Studio, or any machine with the Android SDK)
```
flutter --version                     # 3.47.x stable
cd mobile
flutter pub get
flutter analyze && flutter test       # must be clean / all pass
flutter build apk --debug --dart-define=API_BASE=https://staging.lightvala.com/api/v1 --dart-define=FIRM_CODE=lightvala
```

## D2: Signed release (your keystore; never commit it, never send it in chat)
```
keytool -genkey -v -keystore ~/lighthouse-release.jks -keyalg RSA -keysize 4096 -validity 10000 -alias lighthouse
```
Create `mobile/android/key.properties`. It is gitignored:
```
storePassword=...
keyPassword=...
keyAlias=lighthouse
storeFile=/home/you/lighthouse-release.jks
```
Then build:
```
flutter build appbundle --release --dart-define=API_BASE=https://lightvala.com/api/v1
```
Without `key.properties`, a release build **fails**; it does not silently fall back to the debug key.

## Privacy and security design (for review)
- **Location:**
  - collected only between ON DUTY and OFF DUTY
  - uses a foreground service with a visible notification
  - `ACCESS_BACKGROUND_LOCATION` is explicitly removed from the merged manifest
  - OFF DUTY stops the location stream on the phone **first**, then tells the server; if the phone is offline, the stop is queued
  - the server also rejects samples sent after Off Duty
- **Session:**
  - the token and a random install ID are kept in Android Keystore-backed `flutter_secure_storage`
  - the server binds the account to that phone; a different phone gets "waiting for Admin approval"
- **Offline outbox:** SQLite rows hold only AES-256-GCM ciphertext. The key is in secure storage. Retries reuse the original Idempotency-Key and `client_submission_id`, so nothing is applied twice.
- `allowBackup=false` and data-extraction rules exclude everything from cloud backup and device transfer.
- Cleartext HTTP is disabled, and the API client refuses a non-HTTPS base URL.
- **The APK holds no secrets:** `lib/config.dart` has only the API URL and the firm code. OpenAI/Gemini keys stay on the server.

## D3–D14: Real-phone checklist (2–3 phones: one low-end, one Xiaomi/Vivo/Oppo, one Samsung)
| # | Check | Pass when |
|---|---|---|
| D3 | Labour PIN login | Hindi home shows 5 big actions |
| D4 | Forced PIN change (Admin-set PIN with must-change) | Only the change screen is shown until done |
| D5 | Second phone, same account | "नया फोन है…"; Admin approves on the web; the old phone is logged out |
| D6 | ON DUTY | Disclosure dialog → permission → notification "ड्यूटी चालू…"; the Admin live map shows the worker |
| D7 | Screen off 30 min, phone in pocket | Map keeps updating (or shows STALE honestly) |
| D8 | OEM battery saver on (Xiaomi/Vivo) | Note behaviour; add "no restrictions" guidance if killed |
| D9 | OFF DUTY | Notification disappears at once; the worker leaves the live map; no new GPS rows |
| D10 | Voice "बीस PAR लाइट लग गई" | Suggestion created; manager sees ONE card |
| D11 | Completion photo in flight mode, then online | Queued, sent once, no duplicate |
| D12 | Advance request by voice | Asks हाँ/नहीं; Admin sees the request; no money moves |
| D13 | Driver (manager + driver template) | Vehicle duty, trip, pickup list without wages or phone numbers |
| D14 | Play Console | Location permission declaration (foreground only, duty purpose) and privacy policy URL |
