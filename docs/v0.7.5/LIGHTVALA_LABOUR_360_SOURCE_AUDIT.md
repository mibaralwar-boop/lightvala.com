# Lightvala Labour 360 — Source Audit (v0.7.4 baseline → v0.7.5)

Date: 09 Nov 2026 · Auditor: Claude (code + automated tests only; no phone, no live login)

## 0. What was audited
| Item | Result |
|---|---|
| Uploaded server snapshot `lightvala_com__1_.zip` | `public_html/app/release.json` = **v0.7.4**, commit `55ca718`, schema `005_backup_tracking`. Every deployable file is byte-identical to our v0.7.4 ZIP (only 10 guard `index.html` files are missing on the server). → **live = v0.7.4** (from the snapshot; not re-probed over HTTP today). |
| Source branch | `claude/admin-control-v0.7.3` @ 55ca718 (v0.7.4) → new branch `claude/labour-360-v0.7.5` |
| Baseline tests re-run before changes | MariaDB 141/141 PASS |
| Secrets | `.env`, `app/config/*`, `.git` exist in the snapshot. Their values were **not opened or printed**. |

### Server leftovers found in the snapshot (risk)
`public_html/` on the server also holds `.git/`, `.env`, `mobile/` (Flutter source), `docs/`, `tests/`, `design/`, `tools/`, `.github/`, a nested `public_html/` copy, `staging-lightvala/` and repo `*.md` files.
* Already blocked by v0.7.4: dot files/folders (`.git`, `.env`), `app/`, `staging-lightvala/`, `*.md/*.sql/*.yml…`.
* **Not blocked in v0.7.4 (fixed in v0.7.5 `.htaccess`)**: `mobile/`, `docs/`, `tests/`, `design/`, `tools/`, nested `public_html/` — e.g. Flutter `.dart` source, internal HTML reports, test scripts were servable. v0.7.5 answers 404 for all of them (rehearsed on Apache). Nothing is deleted; deleting them is an owner decision after backup.

## 1. Labour function status matrix (before v0.7.5)
Legend: EXISTING = works and tested · PARTIAL = exists, gap found · MISSING · BROKEN = real defect

| # | Function | Source (v0.7.4) | Status | Finding |
|---|---|---|---|---|
| L01 | Worker create / one-day / link login / deactivate | `Workers.php`, `Staff.php` | PARTIAL | `POST /workers` created a **silent duplicate** for an existing phone. Deactivation ended duty with a raw UPDATE → open attendance was never checked out (**BROKEN**). `Duty::start` did not check worker status. |
| L02 | Assignments, Day/Night shifts, midnight | `Masters.php`, `Payroll::ensureShift/currentShift` | EXISTING | One row per Night shift crossing midnight; overlap refused; multi-site per shift allowed. |
| L03 | On/Off Duty, GPS | `Duty.php`, `duty_flow.dart`, `duty_tracker.dart`, `labour_home.dart` | **BROKEN (app)** | GPS stops locally first ✓, but: (a) a stop that failed with a server error was **not queued at all**; (b) on the next refresh a stale `ON_DUTY` from the server **restarted GPS**; (c) network errors silently kept old state on screen. No Admin remote end. |
| L04 | Attendance one per worker+shift, segments, flags | `Attendance.php` | PARTIAL | Correct uniqueness and admin flags. **Reject / correct / partial shift without a reason** was allowed (worker sees no reason). No filterable review list / export. |
| L05 | Wage engine | `Payroll.php` | PARTIAL | One effective-dated rate per worker — **Day and Night could not differ**. Earnings stored rate snapshot ✓ but not the rule used. Examples B/C/D already correct (verified). Overtime: none (correct until policy). |
| L06 | Tiffin | `Food.php`, `food_entries` | MISSING (per worker) | Only site-level ORDERED/RECEIVED/CONSUMED batches. |
| L07 | Work updates / voice / photo | `Voice/*`, `Media.php`, `kaam_screen.dart` | PARTIAL | Voice proposals + photos exist; no structured "काम शुरू / पूरा" timeline with review. |
| L08 | Driver assisted attendance, trips | `Attendance::assisted`, `Transport.php` | EXISTING | Driver limited to workers he dropped; assisted ≠ approved; second approver rule ✓. Trip checklist: NOT BUILT (not in this scope). |
| L09 | Labour dispute / correction request | — | MISSING | |
| L10 | Notification rules | `Notify.php` | PARTIAL | Dedupe key only; no Admin enable/disable, cooldown or quiet hours. App showed raw codes (`ATTENDANCE_APPROVED`); no "mark read" API. |
| L11 | Offline queue | `outbox.dart` | PARTIAL | Encrypted, owner-bound ✓; no screen to see / retry / discard; parked items invisible. |
| L12 | Admin Labour control screen | `app.js` attendance page | PARTIAL | Pending list only; no overview, filters, rates, tiffin, disputes, rules. |
| OPS-001 | Admin login & pending migration | `App::handle`, `ReleaseRunner` | PARTIAL | Migrations never run in a request ✓, but with a pending migration **every** route incl. login was 503 → Admin could not see why. |
| OPS-002 | Only lightvala.com, clean ZIP | `.htaccess`, build tool | PARTIAL | See leftovers above. |
| APP-001 | Signed Android update | `MobileUpdates.php`, `update_gate.dart` | BLOCKED | Needs the owner's persistent release keystore. Debug APKs differ per CI run. |

## 2. Schema diff (005 → 006)
Existing tables re-used unchanged: `workers, worker_rates, shift_instances, assignments, attendance, attendance_segments, earnings, earning_site_allocations, earning_settlements, advance_requests, food_entries, duty_sessions, location_samples, trips, voice_reports, notifications, audit_log, journal_*`.
Added (additive only): `worker_shift_rates`, `worker_meals`, `labour_disputes`, `labour_dispute_events`, `work_updates`, `labour_settings`, column `earnings.rate_source` (NULL on old rows). Day/Night rates live in their **own table** so v0.7.4 code (rollback) never misreads them as general rates.

## 3. Owner decisions still open (safe defaults used)
| Decision | Default in v0.7.5 |
|---|---|
| Overtime | OFF ("pending owner policy") |
| Tiffin wage deduction | OFF (count only) |
| Half shift | Admin sets fraction + mandatory reason |
| Manager approval | Allowed for clean attendance in own sites (Admin switch); flagged = Admin |
| Event-specific rate override | Not built (needs approval) |
| Driver as 4th role | No — stays a scoped capability |
| GPS retention period | Existing setting unchanged |
| Release keystore / Play Store | Owner — BLOCKED |
