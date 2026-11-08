# Lightvala API contract (v0.7.0) — web and Android share it

**One API:** `https://lightvala.com/api/v1` (fallback path without mod_rewrite: `/api/index.php/v1`). Same PHP backend and
MariaDB for the website and the native Android app. The full per-route list (112 routes, handler, runtime role result,
callers, tests) is generated from the code: `ROUTE_SCREEN_PERMISSION_TRACE.csv` (`tools/route_trace.py`).

## Envelope (every route)
```json
{"ok": true,  "data": { ... }}
{"ok": false, "error": {"code": "stable_code", "message_hi": "…", "message_en": "…", "<extra>": "…"}}
```
* `error.code` is stable and machine-readable; extra keys sit **next to** `code` (e.g. `field`, `firms`, `request_id`, `available`, `flags`, `version`).
* Headers on every API response: `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`.
* 500s never contain internals (exception text only in local/test, `ErrorDisclosureTest`).

| Status | Meaning | App behaviour |
|---|---|---|
| 401 `unauthenticated` / `session_invalid` / `device_not_active` | no/expired/revoked token, or phone no longer bound | Android: clear session **only if the 401 belongs to the current token**, stop GPS, show login |
| 402 `firm_suspended` / `subscription_expired` | firm off / plan expired (reads still allowed when expired) | show server text |
| 403 `forbidden`, `admin_only`, `missing_capability:<cap>`, `site_out_of_scope`, `labour_app_only`, `secret_change_required`, `device_change_pending` | not allowed / action required | specific screens below |
| 404 `not_found` / `no_route` | id not in **your** firm (cross-firm ids look like "not found") | — |
| 409 `choose_firm`, `idempotency_key_reused`, `already_decided`, `stale_version`, `insufficient_stock`, `advance_already_applied`, … | conflict | — |
| 422 `missing_field` / `invalid_field` (+`field`), `bad_phone`, `weak_pin`, … | validation | — |
| 423 `account_locked` | 8 wrong secrets → 15 min lock | show server text |
| 429 `rate_limited` | 40 logins/IP/15 min, 20/account/15 min | show server text |
| 503 `upgrade_pending` / `not_installed` | DB older than code / not installed (health stays up) | retry later |

## Mutations: idempotency
Every POST carries `Idempotency-Key` (8–100 chars `[A-Za-z0-9_\-:.]`). Money/stock/attendance/approval routes
(`$idem` in `App.php`: advances/pay, payroll/settle, finance/*, finance reverse, stock/movements, stock/receive, food, expense
decide, approvals decide, staff onboard/import) store the key **inside the business transaction**: same key + same body → the
stored response with `"_replayed": true`; same key + different body → 409. Android outbox keeps the key per queued action.

## Authentication (no OTP)
### `POST /auth/login` (public)
Request:
```json
{"phone": "9876543210", "secret": "482913", "client": "mobile", "install_id": "and-<16+ chars>", "device_label": "Android", "firm": "<optional slug>"}
```
* `phone`: any of `9876543210`, `+91 98765 43210`, `+91-98765-43210`, `919876543210`, `09876543210` → 10 digits starting 6–9.
* `secret`: edge whitespace trimmed (tested); inner characters exact. **v0.7.0:** a secret of only digits may use Devanagari digits (`४८२९१३` = `482913`). Never logged or echoed.
* `client`: `mobile` needs `install_id` (≥16 chars, random per installation, kept in Android secure storage); `web` does not.
* `firm`: optional. Without it the firm is found from phone + secret.

Responses:
| Case | Status / code | Body extras |
|---|---|---|
| success | 200 | `data.token` (opaque, ≥32 chars), `data.expires_in` (mobile 30 d, web 12 h / Labour 8 h), `data.user {id,name,role∈ADMIN/MANAGER/LABOUR, capabilities[], worker_id, lang, firm{slug,name_hi,name_en,branding,timezone}, must_change_secret(bool)}` |
| same phone+secret in ≥2 firms | 409 `choose_firm` | `firms: [{slug,name_hi,name_en}]` (only the matching firms) — resend with `firm` |
| unknown phone / wrong secret / inactive user | 401 `login_failed` (identical, no enumeration) | — |
| locked | 423 `account_locked` | — |
| mobile, account already bound to another installation | 403 `device_change_pending` | `request_id`; **no token**; Admin approves via `POST /admin/devices/{id}/decide` |
| missing `install_id` | 422 `missing_field` | `field: "install_id"` |
| older server needing firm (pre-v0.3) | 422 `missing_field`, `field: "firm"` | app shows a firm-code field (v0.7.0; no hard-coded firm) |

### Authenticated requests
`Authorization: Bearer <token>`; **mobile sessions also need `X-Device-Id: <install_id>`** (else 401 `device_not_active`).
* `GET /me` → `{user, read_only}`. Allowed even when `must_change_secret` is true.
* `POST /auth/secret/change {current, new}` → `{ok}`; revokes the user's other sessions. Labour PIN: 6–8 digits, not trivial; staff password ≥10 with letter+digit.
* `POST /auth/logout` → server-side revoke.
* `GET /admin/devices` (Admin) → `{requests:[{id,user_id,name,device_label,reason,requested_at,current_device}]}`; `POST /admin/devices/{id}/decide {decision: approve|reject, reason?}` → approve revokes the old binding + its sessions and ends any GPS duty from the old phone.

## Role routing after login (Android `RoleRouter`, web `render()`)
`must_change_secret` → change screen · `ADMIN` → Admin Home · `LABOUR` → Labour Home · `MANAGER` with `driver` and without `events.manage` → Driver Home · other `MANAGER` → Manager Home. Server permissions decide every action; UI hiding is convenience only.

## Main business routes used by the apps (all tenant-scoped)
| Area | Routes (method path) | Who |
|---|---|---|
| Labour self-service | GET `/me/dashboard` `/me/calendar` `/me/jobs` `/me/attendance` `/me/ledger` `/me/advances` `/me/media` `/me/notifications`; POST `/me/advances {amount_paise, client_submission_id}` `/me/lang {lang}` | Labour (web: own data only) |
| Duty/GPS (phone only) | GET `/duty/state`; POST `/duty/start {consent: "gps-v1"}` `/duty/confirm-site` `/duty/change-site` `/duty/stop` `/duty/locations {points[]}`; GET `/duty/map` | Labour/Manager; map needs `map.view` |
| Attendance | POST `/attendance/assisted`; GET `/attendance/pending`; POST `/attendance/{id}/decide {decision, version, payable_fraction?}` | assist/approve caps; second approver rule |
| Payroll | GET `/payroll/preview?worker_id&apply_advance_paise&pay_paise`; POST `/payroll/settle` (idem) `/advances/pay` (idem) `/advances/{id}/decide`; GET `/advances` `/workers/{id}/ledger` | Admin / `finance.post` / `payroll.view` |
| Finance | POST `/finance/{client-invoice|client-receipt|vendor-bill|vendor-payment|transfer|opening}` (idem); POST `/finance/entries/{id}/reverse {reason}` (Admin, idem); GET `/finance/cashbook?account&from&to` `/finance/trial-balance` `/finance/pnl?month=YYYY-MM` `/finance/sites/{id}/pnl` `/finance/party/{type}/{id}` | Admin / `finance.post` |
| Stock | GET `/stock/balances`; POST `/stock/movements {kind,item_id,qty,from,to,…}` (idem) `/stock/receive {expected_qty,received_qty,…}` (idem); GET `/stock/sites/{id}/reconcile` | staff with `stock.handoff`; Admin-only kinds |
| Transport | POST `/trips` `/trips/{id}/end {odo_end?}` `/trips/{id}/pickup` `/trips/{id}/drop`; GET `/trips/{id}/manifest` | `transport` cap, own trip |
| Media | POST `/media/photos` (multipart `file`), `/media/videos/init` `…/chunks/{index}` `…/complete`; GET `/media/{id}/url` → short-lived signed `/media/{id}/file` | scoped to firm/uploader/site |
| Voice | POST `/voice/reports {transcript}` → suggestion only; `/voice/confirm {report_id, answer}`; `/voice/audio` (server ASR if configured, else `{transcribed:false, fallback:"DEVICE_ASR_OR_TAP"}`) | never posts money/stock by itself |

Money is always **integer paise**; dates `YYYY-MM-DD` in the firm's timezone; timestamps UTC `YYYY-MM-DD HH:MM:SS`.

## Changes in v0.7.0 (backward compatible)
* Devanagari-digit secrets accepted (login, set, change, onboarding). Old apps/web unaffected.
* `POST /finance/entries/{id}/reverse`: new 409 `advance_already_applied`; side effects keep `advance_requests` / `expenses` consistent.
* `GET /finance/pnl`: `month` must be a real month (422 otherwise).
* `GET /duty/state` adds `trip` (the driver's own active trip or null; from the Android branch, additive).
* No route added or removed; schema unchanged (`005_backup_tracking`).
