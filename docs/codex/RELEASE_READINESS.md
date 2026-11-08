# Release readiness — incomplete

Implementation source: 74609be (pushed). Branch: codex/android-first-build-20261108. Existing Draft PR #2: https://github.com/mibaralwar-boop/lightvala.com/pull/2 . Do not merge or publish.

This increment adds native Admin overview/staff onboarding/device approvals and fixes offline account isolation and GPS upload races. Native cashbook and stock-balance views are added; full accounting postings, payroll, stock movements, CSV/import/edit and Driver drop remain incomplete. Own-trip restoration is implemented and requires the separately approved additive Duty.php deployment for live use. See ANDROID_COMPLETE_AUDIT.md for route inventory and residual gaps. The owner's exact phone login failure is not proven resolved by mock tests.

Pinned CI: Flutter 3.47.9/Dart 3.13.7, Java 17, AGP 9.1.0, Kotlin 2.4.0, Gradle 9.3.1. Staging API https://staging.lightvala.com/api/v1. Live internal API https://lightvala.com/api/v1; package com.lightvala.lighthouse.internal; label लाइटहाउस (लाइव टेस्ट). Android min/target and signing must be checked in the new merged APK, not inferred from old build #11.

No verified new APK, ZIP checksum, artifact ID or successful new CI run is available yet. Existing CI auto-triggers on this branch. Expected artifact names: lightvala-staging-debug-apk-<run> and lightvala-LIVE-internal-debug-apk-<run>; names alone do not establish existence. Updated CI includes BUILD_INFO.txt, APK SHA256SUMS.txt, compiled host checks and apksigner verification. Download new artifacts privately, compute ZIP/APK SHA-256 independently, compare with job outputs and record source SHA before handing off.

Local diagnostic SDK obtained from ghcr.io/cirruslabs/flutter:stable, digest sha256:46691e311715845de03a3ba4753a475476936805b29431b1f00f1816981033f8. It contains Flutter 3.44.0/Dart 3.12.0, Java 21 and Android platform 36. Diagnostic analyzer and 47 tests pass in a temporary copy with an older SDK constraint/dependency resolution; repository requirements remain pinned. This is not exact-toolchain certification. Local build proxy/trust was corrected, Gradle 9.3.1 and required NDK/platform installed. Final APK build FAILED: storage.googleapis.com/download.flutter.io/io/flutter/flutter_embedding_debug/... returned 403 Forbidden. No new APK was produced. Details: android-local-build.log. No verification was disabled.

GitHub API access and exact SDK downloads remain blocked by network policy. Apply saved environment domain additions, then inspect CI, download/verify artifacts and run staged/physical acceptance. Release signing is separately blocked pending securely supplied owner-held key and approval; never substitute debug signing for release.

Rollback: retain the prior installed app and its offline data. Compare signing certificates before updating; do not uninstall to fix signature mismatch without a secure pending-data recovery plan. For source rollback, revert this increment through review; no production migration or database restore is needed because this task deployed nothing. The only PHP change adds an optional trip field without migrations; reverting that source restores the previous response contract. Existing unowned encrypted queue rows are retained; automatic ownership assignment would be unsafe.

Hindi handoff after verified artifact delivery: नया निजी APK डाउनलोड करें → signing/update जाँचें → लाइटहाउस (लाइव टेस्ट) → सर्वर: lightvala.com → सर्वर कनेक्शन जाँचें → सुरक्षित बदले PIN/पासवर्ड से लॉगिन। नया फ़ोन हो तो Admin → नए फ़ोन की मंज़ूरी में पहचान पुष्टि करें। PIN/टोकन साझा न करें।

No Hostinger deployment, main merge, production data mutation, real login attempt, signing-key creation or store publication occurred.
