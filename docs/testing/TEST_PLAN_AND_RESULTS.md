# Test plan and results — 8 November 2026

## Fresh executed evidence

GitHub Actions run 42453555019, source commit `1a588db4d8bcf377f7797ea0a94d42ac19a723a5`:
- PHP 8.3.36 / MariaDB 10.11.19; full suite: **116 PASS, 0 FAIL, 0 SKIP**, 58 tables.
- PHP syntax: PASS.
- 14 new HardeningTest methods: PASS (paths, exact/immutable chunks, metadata, quotas/expiry, held-lock contention, missing/corrupt parts, video completion/hash/replay, tenant/user/driver media scope, image dimensions/storage failure, known/unknown operator throttles).
- Web: 12 view checks and 15 Chromium checks PASS, including 320/375/768px bounds and permission-aware navigation, using synthetic records.
- CI uploads backend-results.json, backend-tests.txt and route-role-runtime.json as hardening-backend-evidence.

A final integer-index route validation and its regression assertions were added after this first successful run. Final validation must reference the subsequent commit/run before release; do not call the initial run proof of those later assertions. Documentation-only changes do not change executable behavior.

Commands: `php tests/run.php --driver=mysql --host=127.0.0.1 --user=root --pass=root --json=backend-results.json` (throwaway CI MariaDB only); `node tests/http/usability_unit.js`; run read-only Python usability fixture and `node tests/http/usability_browser.js`.

## Separate Android evidence

Latest inspected Android PR #2 at `893ebe8` has existing successful Flutter CI with 47 tests and debug builds. This hardening task does not modify Flutter or rerun those device tests. The old shared APK #11 is not the newly built binary. No signed production APK/AAB acceptance claimed.

## BLOCKED / not executed

No authenticated Hostinger channel, current live SHA/schema comparison, staging upload/rewrite smoke, hosted backup/restore drill for this release, or real-phone GPS/microphone/camera/device acceptance. Local PHP/MariaDB/Flutter executables are unavailable; CI supplied real backend/browser runtimes. A successful synthetic browser test is not live site acceptance.
