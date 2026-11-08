# Complete Android/source audit — 2026-11-08

Scope inventory, not a completion certificate. Updated after d217cc3. The attached external check reports CI #19 passed 34 tests on d217cc3; that is supplied evidence, not a new run inspected here. Direct GitHub API access remains Forbidden.

## Module status

| Module | Status | Severity | Evidence / remaining work |
|---|---|---|---|
| Login / automatic routing | Partially implemented | P0 | Existing auth subscription patch plus new AdminHome route; diagnostic mock transitions pass. Exact-toolchain APK and owner-operated real-phone login still unverified. |
| Native Admin overview | Partially implemented | P0 | admin_home.dart calls /admin/overview, shows server money/duty/site values; staff list/create, device decisions, stock balances and cashbook views now native. Not a full financial/Admin suite. |
| Staff | Partially implemented | P1 | staff_create_screen.dart submits exact paise to existing idempotent /staff/onboard; explicit confirmation, optional login, phone types, server duplicate refusal. CSV import, editing, rates/history and reset UI still missing. |
| Device approvals | Partially implemented | P0 | Admin list + confirmed approve/reject uses existing server guards. Real replacement approval NOT RUN. |
| Manager / Driver permissions | Partially implemented | P1 | Driver assisted action now capability-gated; PHP remains authoritative. Comprehensive screen-by-screen action matrix outstanding. |
| Offline account isolation | Implemented and diagnostic-tested | P0 | Encrypted owner tuple includes server, firm, user. Other owners skipped; legacy/corrupt rows retained, not replayed; Settings warns. A→B→A and legacy tests pass diagnostically. Automatic recovery of unowned rows intentionally unsupported. |
| GPS upload concurrency | Implemented and diagnostic-tested | P1 | One in-flight upload; exact sample IDs acknowledged; duty generation invalidates stale results. Interval restarts source. Hardware behaviour NOT RUN. |
| Driver duty restore | Partially implemented | P1 | /duty/state reconciliation before controls; mounted/token guard. Own-trip restoration now uses additive /duty/state trip field. Backend source tested locally; deployment requires separate approval. Drop UI remains missing. |
| Labour attendance / money / work | Partially implemented | P1 | Existing personal screens/API paths. Revoked/stale refresh cannot restart tracking. No production/phone acceptance claim. |
| Hindi voice / photos | Partially implemented | P1 | Existing device capture, proposals and encrypted queue; camera/mic hardware, temporary photo-path durability and retry after reboot remain unverified. |
| Day/Night wages / advances | Partially implemented | P1 | Existing PHP integration tests include financial workflows; native Admin settlement/payout management remains missing. |
| Warehouse / transfers / vehicles | Partially implemented | P1 | PHP routes exist, Driver pickup/trip UI exists; stock-balance view added; native issue/transfer/receive/reconciliation and vehicle masters missing. |
| Ledgers / cashbook / P&L | Partially implemented | P1 | Existing PHP/web implementation; native date/account-filtered cashbook added; postings, party ledgers and P&L screens still missing. |
| SaaS operator / subscription | Partially implemented | P1 | Existing platform API and web portal; policies not reinvented; comprehensive end-to-end acceptance outstanding. |
| Hindi/English / accessibility | Partially implemented | P2 | Login accepts pasted +91/spaces/hyphens, brand wraps. Complete localization, narrow/large-font tests and physical accessibility remain outstanding. |
| Release / APK | Blocked | P0 | Exact Flutter SDK and GitHub API access blocked; newer source APK not yet verified. Release signing requires owner credentials and approval. |

## Exact backend route inventory

Routes below were extracted from public_html/app/src/App.php, with matching line numbers. Presence is not per-endpoint acceptance. The current 95-test PHP regression suite passed, including additional trip-state isolation assertions; every route still needs its documented native UI/security acceptance where applicable.

| Method | Path | Source line | Status |
|---|---|---|---|
| GET | `/health` | App.php:25 | Backend present; individual end-to-end verification not established |
| POST | `/auth/login` | App.php:27 | Backend present; individual end-to-end verification not established |
| POST | `/auth/secret/change` | App.php:28 | Backend present; individual end-to-end verification not established |
| GET | `/users` | App.php:29 | Backend present; individual end-to-end verification not established |
| POST | `/users/{id}/secret` | App.php:34 | Backend present; individual end-to-end verification not established |
| POST | `/auth/logout` | App.php:35 | Backend present; individual end-to-end verification not established |
| GET | `/me` | App.php:36 | Backend present; individual end-to-end verification not established |
| GET | `/me/dashboard` | App.php:38 | Backend present; individual end-to-end verification not established |
| GET | `/me/calendar` | App.php:39 | Backend present; individual end-to-end verification not established |
| GET | `/me/jobs` | App.php:40 | Backend present; individual end-to-end verification not established |
| GET | `/me/attendance` | App.php:41 | Backend present; individual end-to-end verification not established |
| GET | `/me/ledger` | App.php:42 | Backend present; individual end-to-end verification not established |
| GET | `/me/advances` | App.php:43 | Backend present; individual end-to-end verification not established |
| POST | `/me/advances` | App.php:44 | Backend present; individual end-to-end verification not established |
| GET | `/me/media` | App.php:45 | Backend present; individual end-to-end verification not established |
| GET | `/me/notifications` | App.php:46 | Backend present; individual end-to-end verification not established |
| POST | `/me/lang` | App.php:47 | Backend present; individual end-to-end verification not established |
| GET | `/duty/state` | App.php:49 | Backend present; individual end-to-end verification not established |
| POST | `/duty/start` | App.php:50 | Backend present; individual end-to-end verification not established |
| POST | `/duty/confirm-site` | App.php:51 | Backend present; individual end-to-end verification not established |
| POST | `/duty/change-site` | App.php:52 | Backend present; individual end-to-end verification not established |
| POST | `/duty/stop` | App.php:53 | Backend present; individual end-to-end verification not established |
| POST | `/duty/locations` | App.php:54 | Backend present; individual end-to-end verification not established |
| GET | `/duty/map` | App.php:55 | Backend present; individual end-to-end verification not established |
| POST | `/attendance/assisted` | App.php:57 | Backend present; individual end-to-end verification not established |
| GET | `/attendance/pending` | App.php:58 | Backend present; individual end-to-end verification not established |
| POST | `/attendance/{id}/decide` | App.php:59 | Backend present; individual end-to-end verification not established |
| POST | `/voice/reports` | App.php:61 | Backend present; individual end-to-end verification not established |
| POST | `/voice/confirm` | App.php:62 | Backend present; individual end-to-end verification not established |
| POST | `/voice/audio` | App.php:63 | Backend present; individual end-to-end verification not established |
| GET | `/approvals` | App.php:73 | Backend present; individual end-to-end verification not established |
| GET | `/approvals/{id}` | App.php:74 | Backend present; individual end-to-end verification not established |
| POST | `/approvals/{id}/decide` | App.php:75 | Backend present; individual end-to-end verification not established |
| POST | `/venues` | App.php:77 | Backend present; individual end-to-end verification not established |
| POST | `/parties` | App.php:78 | Backend present; individual end-to-end verification not established |
| POST | `/items` | App.php:79 | Backend present; individual end-to-end verification not established |
| POST | `/vehicles` | App.php:80 | Backend present; individual end-to-end verification not established |
| POST | `/events` | App.php:81 | Backend present; individual end-to-end verification not established |
| POST | `/sites` | App.php:82 | Backend present; individual end-to-end verification not established |
| POST | `/sites/{id}/status` | App.php:83 | Backend present; individual end-to-end verification not established |
| GET | `/sites/{id}/close-check` | App.php:84 | Backend present; individual end-to-end verification not established |
| POST | `/tasks` | App.php:85 | Backend present; individual end-to-end verification not established |
| POST | `/assignments` | App.php:86 | Backend present; individual end-to-end verification not established |
| POST | `/manager-sites` | App.php:87 | Backend present; individual end-to-end verification not established |
| GET | `/calendar` | App.php:88 | Backend present; individual end-to-end verification not established |
| GET | `/lookups` | App.php:89 | Backend present; individual end-to-end verification not established |
| GET | `/workers` | App.php:91 | Backend present; individual end-to-end verification not established |
| GET | `/workers/matches` | App.php:92 | Backend present; individual end-to-end verification not established |
| POST | `/workers` | App.php:93 | Backend present; individual end-to-end verification not established |
| POST | `/workers/quick-one-day` | App.php:94 | Backend present; individual end-to-end verification not established |
| POST | `/workers/{id}/rate` | App.php:95 | Backend present; individual end-to-end verification not established |
| POST | `/workers/{id}/category` | App.php:96 | Backend present; individual end-to-end verification not established |
| POST | `/workers/{id}/link-login` | App.php:97 | Backend present; individual end-to-end verification not established |
| GET | `/workers/{id}/ledger` | App.php:98 | Backend present; individual end-to-end verification not established |
| POST | `/staff` | App.php:99 | Backend present; individual end-to-end verification not established |
| GET | `/staff` | App.php:101 | Backend present; individual end-to-end verification not established |
| POST | `/staff/onboard` | App.php:102 | Backend present; individual end-to-end verification not established |
| POST | `/staff/import/preview` | App.php:108 | Backend present; individual end-to-end verification not established |
| POST | `/staff/import/commit` | App.php:109 | Backend present; individual end-to-end verification not established |
| GET | `/staff/workers/{id}` | App.php:114 | Backend present; individual end-to-end verification not established |
| POST | `/staff/workers/{id}/update` | App.php:115 | Backend present; individual end-to-end verification not established |
| POST | `/staff/workers/{id}/status` | App.php:116 | Backend present; individual end-to-end verification not established |
| POST | `/users/{id}/status` | App.php:117 | Backend present; individual end-to-end verification not established |
| POST | `/users/{id}/device/revoke` | App.php:118 | Backend present; individual end-to-end verification not established |
| POST | `/users/{id}/capabilities` | App.php:119 | Backend present; individual end-to-end verification not established |
| GET | `/admin/devices` | App.php:120 | Backend present; individual end-to-end verification not established |
| POST | `/admin/devices/{id}/decide` | App.php:121 | Backend present; individual end-to-end verification not established |
| GET | `/advances` | App.php:123 | Backend present; individual end-to-end verification not established |
| POST | `/advances/{id}/decide` | App.php:124 | Backend present; individual end-to-end verification not established |
| POST | `/advances/pay` | App.php:125 | Backend present; individual end-to-end verification not established |
| GET | `/payroll/preview` | App.php:126 | Backend present; individual end-to-end verification not established |
| POST | `/payroll/settle` | App.php:127 | Backend present; individual end-to-end verification not established |
| POST | `/finance/entries/{id}/reverse` | App.php:129 | Backend present; individual end-to-end verification not established |
| GET | `/finance/cashbook` | App.php:130 | Backend present; individual end-to-end verification not established |
| GET | `/finance/trial-balance` | App.php:131 | Backend present; individual end-to-end verification not established |
| GET | `/finance/pnl` | App.php:132 | Backend present; individual end-to-end verification not established |
| GET | `/finance/sites/{id}/pnl` | App.php:133 | Backend present; individual end-to-end verification not established |
| GET | `/finance/party/{type}/{id}` | App.php:134 | Backend present; individual end-to-end verification not established |
| POST | `/finance/{type}` | App.php:135 | Backend present; individual end-to-end verification not established |
| GET | `/stock/balances` | App.php:137 | Backend present; individual end-to-end verification not established |
| POST | `/stock/movements` | App.php:138 | Backend present; individual end-to-end verification not established |
| POST | `/stock/receive` | App.php:139 | Backend present; individual end-to-end verification not established |
| GET | `/stock/sites/{id}/reconcile` | App.php:140 | Backend present; individual end-to-end verification not established |
| POST | `/food/entries` | App.php:142 | Backend present; individual end-to-end verification not established |
| GET | `/food/sites/{id}/summary` | App.php:143 | Backend present; individual end-to-end verification not established |
| POST | `/trips` | App.php:145 | Backend present; individual end-to-end verification not established |
| POST | `/trips/{id}/end` | App.php:146 | Backend present; individual end-to-end verification not established |
| GET | `/trips/{id}/manifest` | App.php:147 | Backend present; individual end-to-end verification not established |
| POST | `/trips/{id}/pickup` | App.php:148 | Backend present; individual end-to-end verification not established |
| POST | `/trips/{id}/drop` | App.php:149 | Backend present; individual end-to-end verification not established |
| GET | `/expenses` | App.php:151 | Backend present; individual end-to-end verification not established |
| POST | `/expenses` | App.php:152 | Backend present; individual end-to-end verification not established |
| POST | `/expenses/{id}/decide` | App.php:153 | Backend present; individual end-to-end verification not established |
| POST | `/media/photos` | App.php:155 | Backend present; individual end-to-end verification not established |
| POST | `/media/videos/init` | App.php:156 | Backend present; individual end-to-end verification not established |
| POST | `/media/videos/{uid}/chunks/{index}` | App.php:157 | Backend present; individual end-to-end verification not established |
| POST | `/media/videos/{uid}/complete` | App.php:158 | Backend present; individual end-to-end verification not established |
| GET | `/media/{id}/url` | App.php:159 | Backend present; individual end-to-end verification not established |
| GET | `/media/{id}/file` | App.php:160 | Backend present; individual end-to-end verification not established |
| GET | `/admin/security-check` | App.php:162 | Backend present; individual end-to-end verification not established |
| GET | `/admin/overview` | App.php:168 | Backend present; individual end-to-end verification not established |
| GET | `/admin/audit` | App.php:169 | Backend present; individual end-to-end verification not established |
| POST | `/admin/settings` | App.php:170 | Backend present; individual end-to-end verification not established |
| GET | `/admin/ai` | App.php:171 | Backend present; individual end-to-end verification not established |
| GET | `/admin/system` | App.php:172 | Backend present; individual end-to-end verification not established |
| POST | `/admin/ai` | App.php:173 | Backend present; individual end-to-end verification not established |
| POST | `/platform/login` | App.php:175 | Backend present; individual end-to-end verification not established |
| POST | `/platform/logout` | App.php:176 | Backend present; individual end-to-end verification not established |
| GET | `/platform/tenants` | App.php:177 | Backend present; individual end-to-end verification not established |
| POST | `/platform/tenants` | App.php:178 | Backend present; individual end-to-end verification not established |
| POST | `/platform/tenants/{id}/status` | App.php:179 | Backend present; individual end-to-end verification not established |
| POST | `/platform/plans` | App.php:180 | Backend present; individual end-to-end verification not established |

## Native screens inspected

- `mobile/lib/screens/admin_home.dart`
- `mobile/lib/screens/admin_reports_screen.dart`
- `mobile/lib/screens/staff_create_screen.dart`
- `mobile/lib/screens/approvals_screen.dart`
- `mobile/lib/screens/assisted_screen.dart`
- `mobile/lib/screens/driver_home.dart`
- `mobile/lib/screens/duty_flow.dart`
- `mobile/lib/screens/hajiri_screen.dart`
- `mobile/lib/screens/kaam_screen.dart`
- `mobile/lib/screens/labour_home.dart`
- `mobile/lib/screens/login_screen.dart`
- `mobile/lib/screens/manager_home.dart`
- `mobile/lib/screens/notifications_screen.dart`
- `mobile/lib/screens/paise_screen.dart`
- `mobile/lib/screens/settings_screen.dart`
- `mobile/lib/screens/staff_create_screen.dart`
- `mobile/lib/screens/voice_sheet.dart`

## External gates

Apply saved network additions for api.github.com and storage.googleapis.com through environment settings. Then restore pinned Flutter 3.47.9 / Dart 3.13.7 and inspect new CI logs/artifacts. No staging mutation credentials were supplied or invented. No production login was attempted.
