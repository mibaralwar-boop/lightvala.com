# Android test matrix

PASS means executed with observed success. Source review and newly written tests are not execution evidence.

| Scenario | Status | Evidence / remaining gate |
|---|---|---|
| Git branch recovery and latest-source inspection | PASS | Fetched requested branch, baseline 850634d; preserved commits |
| Build #17 status/log inspection | NOT RUN | GitHub API Forbidden |
| Login first tap / duplicate POST / pending indicator | NOT RUN | Existing UI guard; transition regression added |
| Admin / Manager / Labour / Driver login and auto-routing | NOT RUN | Mock transition tests added; Admin remains limited Manager UI |
| Public health, live API host | NOT RUN | UI/source present; production health denied by current network policy |
| Invalid credentials, locked/suspended account, choose-firm, approval | NOT RUN | Existing server guards reviewed; full client matrix incomplete |
| Timeout / TLS / HTML response handling | NOT RUN | Code changes and timeout/HTML tests added |
| Secure save, restore, corrupt cache, logout | NOT RUN | New regression tests added |
| Backend regression suite (includes tenant isolation and financial tests) | PASS | PHP 8.3.36 / MariaDB 10.11.19: 95 tests, 95 pass, zero fail/skip; Android behaviour remains unverified |
| Duty consent, immediate local stop, GPS foreground service | NOT RUN | Existing automated tests; hardware verification required |
| Hindi voice, AI suggestions, photo/camera, offline replay | NOT RUN | Existing tests not executed; hardware cases outstanding |
| Salary, advance approval, ledger, stock, site costs | NOT RUN | Comprehensive audit still outstanding |
| Flutter analyze / Flutter tests / compilation | NOT RUN | Flutter unavailable; download blocked |
| APK manifest, live compiled target, SHA-256, installability | NOT RUN | New artifact not yet available |
| Samsung + other OEM, 30-minute screen-off GPS | NOT RUN | No physical devices attached |
| Repository diff whitespace | PASS | git diff --check |

No physical-device test has passed in this session. No signing/store-release acceptance implied.
