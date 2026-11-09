# Lightvala v0.7.4 — UI/UX audit implementation + TEST_MATRIX

Branch `claude/admin-control-v0.7.3` commit `55ca718`; ZIP sha256 `25f0fd4ee155f3cfd13e0e25abe849610223c03042a49993c73ea2e26ea0220b` (104 files). **Deployed: NO** (live = v0.7.3, verified by fingerprint).
The review patch mentioned in the 9 Nov UI/UX audit was not attached, so each audit item was implemented directly on v0.7.3.

## Audit items → outcome
| Audit item | Outcome | Evidence |
|---|---|---|
| P0 browser `confirm()` for device revoke, firm suspend, advance (+ `prompt()` for suspend/deactivate reason) | **Done**: `confirmDialog()` native `<dialog>`, variants info/warning/destructive/money, Cancel focused, Escape cancels, optional reason input; also used for expense post/reject and device reject | ui_ux_browser: Cancel/Escape send 0 requests, confirm double-click sends 1; 0 native dialogs across Admin/Manager/Labour flows |
| P0 stacking toasts | **Done**: one reusable `role=status` toast | ui_ux_browser |
| P1 labels without `for` | **Done**: `field()` ties every label to its control (incl. nested password row) | 0 unlinked labels in Settings |
| P1 `aria-live` on whole `#app` | **Done**: removed; only toast/alerts announce | ui_ux_browser |
| P1 wide tables clipped | **Done**: tables scroll inside cards ≤640px | no overflow at 320/360/375 px on home, cashbook, finance, audit, staff |
| P1 dashboard shortcuts | **Done**: Finance/Cashbook/Stock, permission-filtered | Admin sees them; Manager without finance.post does not |
| P2 reduced motion, safe area, touch targets | **Done** (CSS) | — |
| P2 double-tap on posting/approval buttons | **Done** for device approve/reject and expense decide via `onclickBusy`; finance forms already busy-guarded | ui_ux_browser |
| P2 calendar agenda view | **NOT IMPLEMENTED** | — |
| Roadmap: active sessions / logout all devices | **Done (API + UI)**: `POST /users/{id}/sessions/revoke` (Admin, own firm; own current session kept), `POST /auth/logout-all` (self, keeps current; allowed for Labour web) | SessionControlTest 3/3 |
| Roadmap: events wizard, QR serials, trip checklist, quotation→invoice PDF, CRM, notification rules, branding | **NOT IMPLEMENTED** (needs data model + owner decisions) | — |

## TEST_MATRIX
| Test | Result |
|---|---|
| MariaDB 10.11 full suite | **PASS 141/141** |
| PostgreSQL 16 full suite | **PASS 140/141, 1 SKIP** |
| Browser: ui_ux 16 · admin_center 17 · admin_controls 11 · login_hardening 21 · unified_login 21 · admin_staff 22 (+ usability unit 12) | **ALL PASS** (2 older tests updated from native popups to the new dialog) |
| Apache e2e | **PASS 55/55** |
| Rehearsal v0.7.0 → v0.7.4 → rollback | **PASS 41/41** |
| Rehearsal v0.7.3 (live) → v0.7.4 → rollback | **PASS 41/41** |
| Package validator | **PASS** |
| Android | unchanged since v0.7.3 (build 73, 108/108 tests, APK run 42513071166) |
| Live deploy / real phone / LiteSpeed itself | **NOT RUN** |
