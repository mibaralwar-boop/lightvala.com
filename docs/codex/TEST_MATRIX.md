# Test results

## Executed here

| Check | Result | Evidence and limits |
|---|---|---|
| Diagnostic Flutter analyzer | PASS | No issues; Flutter 3.44.0/Dart 3.12.0 container, not pinned project toolchain |
| Diagnostic Flutter unit/widget tests | PASS | 47 tests; all passed. Includes login/roles, secure restore, outbox ownership, delayed GPS response, Admin/staff and existing workflows |
| PHP/MariaDB regression suite | PASS | 95 tests, zero fail/skip on the current PHP source, including own-trip restore and different-driver isolation assertions |
| Local Android build | FAIL | Java proxy/trust corrected; Gradle/NDK/platform setup succeeded. Final dependency download from storage.googleapis.com/download.flutter.io returned 403 Forbidden. No APK produced. |
| Git diff whitespace | PASS | git diff --check |

Important diagnostic limitation: source was copied into a disposable container directory. Only there, pubspec SDK constraint was changed from ^3.13.7 to ^3.12.0 and nine dependency versions were resolved differently. Repository pubspec and lockfile remain unchanged. These results find implementation errors but do not substitute for pinned CI acceptance.

Logs on the prepared machine: /workspace/lightvala-dev/flutter-analyze.log, flutter-tests.log, flutter-pub.log, android-local-build.log. Tests use synthetic identities only.

## Required acceptance not yet established

| Scenario | Status | Needed evidence |
|---|---|---|
| Flutter 3.47.9 / Dart 3.13.7 analyze/tests | NOT RUN | Exact toolchain or inspected new CI |
| New green CI / staging and live APK SHA-256 | NOT RUN | GitHub API access + artifact download |
| Build #17/#19 independent inspection | NOT RUN | GitHub API Forbidden; attached report only |
| Actual Admin/Manager/Labour/Driver production phone login | NOT RUN | Owner-operated checks, no automated live login |
| Staged synthetic login/device approval/lockout/firm suspension | NOT RUN | Securely provisioned staging identities |
| Real session restore/permission denial/Android back navigation | NOT RUN | Emulator/physical device |
| Samsung + another OEM, screen-off GPS 30 minutes | NOT RUN | Real devices and server timestamp evidence |
| Hindi voice, camera, durable photo retry, offline reboot | NOT RUN | Android hardware/instrumentation |
| Financial/stock native management acceptance | NOT RUN | Remaining UI implementation + staging tests |
| Complete Admin native feature parity | NOT RUN | Still incomplete; overview is not full parity |
| Signed release APK / Play AAB | NOT RUN | Owner signing credentials + explicit release approval |
