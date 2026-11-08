# Android build delivery — pending

Branch: codex/android-first-build-20261108. Existing draft PR #2: https://github.com/mibaralwar-boop/lightvala.com/pull/2

No new APK or green CI evidence is delivered yet. Do not use old artifacts as proof of these fixes.

The existing android-build.yml runs Flutter 3.47.9/Dart 3.13.7, Java 17, analyze, widget/unit tests, staging debug build and isolated live internal debug build. It fails on missing APK artifacts and verifies the internal package ID. Pushing this branch triggers CI without any Hostinger deployment. Current cloud GitHub API access is Forbidden, so run status, logs, SHA-256 and artifact download cannot yet be verified. Local Flutter download from storage.googleapis.com is also Forbidden. Alternative ghcr.io/cirruslabs/flutter:3.47.9 image was checked; registry returned manifest unknown. Network additions were saved as a configuration draft; they require application through environment settings.

Expected artifacts (names only, not claims of existence):
- lightvala-staging-debug-apk-<new run number>, staging.lightvala.com/api/v1
- lightvala-LIVE-internal-debug-apk-<new run number>, lightvala.com/api/v1

After access is restored: inspect Build #17 and the new run, fix any analyzer/test/build failures, download both artifact ZIPs, independently SHA-256 the ZIPs and contained APKs, compare APK hashes with SHA256SUMS.txt, inspect merged manifests/package IDs/signing certificates and compiled configuration, then record exact run URL, source commit and artifact IDs here. Staging tests require synthetic accounts securely provisioned by the owner; never automatically log into production.

Internal live package: com.lightvala.lighthouse.internal, label लाइटहाउस (लाइव टेस्ट). Debug signing is not a production release. Compare signing certificate to the installed app before updating; preserve unsent offline data. Production release APK/AAB needs the owner's securely supplied existing signing key and physical-device acceptance, followed by explicit release approval.

Owner checks after a verified build:
लाइटहाउस (लाइव टेस्ट) → सर्वर: lightvala.com → सर्वर कनेक्शन जाँचें → सुरक्षित तरीके से बदले हुए PIN/पासवर्ड से लॉगिन करें। नए फ़ोन की मंज़ूरी माँगे तो अपनी फर्म के Admin से device-change request जाँचकर मंज़ूर करवाएँ; बाइपास न करें। PIN या टोकन साझा न करें।

No production deployment, production mutation, main merge or Play publication occurred.
