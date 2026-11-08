# Android audit — 2026-11-08

Status: implementation in progress; Android execution blocked by cloud network policy. No claim of successful compilation, APK delivery or real-device login.

Inspected branch baseline: 850634d, including the repaired login patch following db600cf and 0b03ab5. Existing draft PR: https://github.com/mibaralwar-boop/lightvala.com/pull/2. Build #17 requested at https://github.com/mibaralwar-boop/lightvala.com/actions/runs/42448078816; API read returned Forbidden. Status/logs/artifacts remain unverified.

| ID | Severity | Finding / reproduction | Change | Evidence |
|---|---|---|---|---|
| LOGIN-ROUTE | P0 | Login calls authChanged.changed(), but a constant RoleRouter has no direct subscription. MaterialApp rebuild can retain its unchanged home widget. Authenticate without replacing the root. | RoleRouter directly listens to authChanged. | New full LighthouseApp transition tests for Admin, Manager, Labour, restricted Driver, logout and restore. NOT RUN. |
| AUTH-RACE | P0 | Previously every 401 invoked revocation, including login; async revocation could compete with new credentials. | Public login/health omit bearer and revocation; authenticated responses compare the original bearer with current session. | Public-login and delayed old-401 regression tests. NOT RUN. |
| SESSION-STORE | P1 | Session.save published in-memory login before secure writes; corrupt stored JSON could prevent launch. | Validate role/token, write token last, publish only after writes; clear malformed cached auth while retaining installation ID. | Restore/corrupt-cache tests. NOT RUN. |
| LOGIN-ERROR | P1 | TLS failures fell through to generic error; network timeout was indistinguishable. | Catch TLS and show TLS/time-out-specific guidance. Dispose login controllers; freeze inputs during POST; clear stale firm choices on secret edit. | Timeout/HTML tests added, NOT RUN. |
| ADMIN-GAP | P0 | main.dart sends Admin to ManagerHome, whose body is ApprovalsScreen. | Unresolved: a full permitted native Admin suite is not implemented by this patch. | Source inspection only. |

The reported production failure has NOT been reproduced on a physical device or against a synthetic staged account. The routing issue is a source-level diagnosis with a proposed regression test, not proof of the owner's exact failure.

## Contract and security review

AuthService.php accepts a server-assigned role, returns user/token and enforces tenant status and one-phone binding. A different installation creates/reuses PENDING and throws device_change_pending; no bypass added. Multiple valid firm matches require choose_firm. Login uses mobile client and persistent install ID. Website success alone does not establish mobile device approval. API health is public and read-only. No production login was attempted.

Android manifest includes INTERNET, microphone, camera, location and foreground-location service; explicitly removes background location, disables backup and cleartext. Merged manifest, SDK compatibility and signing identity still need actual build inspection.

Existing automated tests cover duty stop before network, offline stop queue, encrypted outbox, idempotency, voice suggestion confirmation and permission contracts. They were not executed in this session. Real GPS, OEM battery behaviour, voice recognition, camera, reboot, accessibility and performance remain NOT RUN.

Salary, advances, ledger, stock, site reports, staff administration and full Admin screens require further endpoint-by-endpoint audit and native feature work. This report does not classify these as complete. Driver remains a Manager capability template; no fourth role introduced.

## Boundaries

No Hostinger deployment, main merge, production database/schema change, real login, device-binding reset or store publication. No actual PIN, token or customer identity included. Rotate the previously exposed PIN using the secure Admin workflow. Existing signing identity must be checked before installing updates; do not uninstall an app with unsent offline data to resolve a signature conflict.
