# LIGHTHOUSE — GitHub Technology Audit & Full Implementation Master Plan

**Date:** 06 November 2026  
**Status:** Architecture / repository-capability review only. Existing Lighthouse application source, database and production hosting were **not supplied or audited**. Nothing in this document should be interpreted as a completed integration or tested production build.

## 1. Project goal

Build one **voice-first, low-typing, multi-firm SaaS** for light decoration and event operations. Lighthouse is the first firm. Each firm has independently isolated users, sites, vendors, labour, inventory, finances, files and audit trail. One warehouse per firm initially; design for future multiple warehouses without exposing extra complexity.

### Fixed requirements from the discussion

- Firm-level screens and permissions: **Admin, Manager, Labour** only. A driver with transport responsibilities uses **manager-type granular permissions**; do not expose a fourth top-level section. SaaS platform administration is a **separate platform control plane**, not a fourth firm-role screen.
- **Labour sees only their own personal records**: duty, attendance, shifts, earned wages, advances, payments, sites worked, their submitted progress and photos. Never reveal coworkers' personal pay, attendance, identity documents or live location to labour.
- Labour can submit **suggestions** from voice, pictures or quick taps. Manager/Admin sees **one grouped work record**, with evidence and conflicting reports, rather than duplicate approval tasks. Final authorisation follows explicit permission policy, with Admin able to override.
- **On Duty** starts permissioned GPS tracking; **Off Duty** stops it and removes the person from the live map. Show stale/offline/last-fix status transparently. Historical route retention is limited and permissioned.
- Multiple event sites and vendors every day; a vendor may have multiple concurrent sites; a labourer may change sites within one shift. Shift wages must **not multiply** when moving sites.
- **Day + Night** are separately billable shifts at each worker's own fixed per-shift rate; full double shift = 2 × that worker's rate. Exact partial/late/early shift policies require Admin configuration.
- Fixed labour; some have feature phones or no phone. Use Manager-assisted identification and attendance, with who-entered/where/when evidence; manager GPS is never falsely attributed as the worker's GPS.
- Advance, cash/UPI/bank payments may occur at any time, not on a fixed payday. Admin has primary financial approval.
- Single warehouse initially: dispatched, received, installed, unused, moved between sites, returned, defective, missing and rented material states. Do not decrement physical warehouse twice for a progress suggestion.
- Food: breakfast/lunch/evening, **ordered vs received vs eaten** counts; voice updates; no double counting.
- Any worker may submit **work-progress photos**; photo required at verified work-completion stage, **video optional**. Final event closure requires evidence, material return reconciliation and financial checks.
- A phone is bound to one worker account; changing it creates an Admin approval request, revokes prior sessions on approval. Phone/app download itself cannot reasonably be blocked universally; **account/device access** is what is restricted.

## 2. GitHub repository capability findings

| Module | Repository | Verified capability / licence | Recommendation & limitation |
|---|---|---|---|
| GPS server / admin tracking | https://github.com/traccar/traccar | Real-time location, geofences, REST API, Apache-2.0 | **Candidate.** Separate Java tracking service; needs compatible VPS/hosting and secure per-firm access. Not a labour payroll system. |
| Flutter background tracking | https://github.com/traccar/traccar-client-sdk | Kotlin Multiplatform Flutter wrapper, Apache-2.0; supports background position updates to Traccar-compatible HTTP server | **Preferred POC.** Verify Flutter/Dart/Android SDK version requirements and real handset performance. Recent repo README lists Flutter 3.47+, Dart 3.13+, Android SDK 37+ / Kotlin 2.4.20+; choose mutually compatible pinned versions. |
| Geofence / position fixes | https://github.com/Baseflow/flutter-geolocator | Flutter geolocation, MIT | Use for foreground position, venue suggestions and check-in distance. Alone it does **not guarantee uninterrupted background tracking**. |
| Web dashboard map | https://github.com/maplibre/maplibre-gl-js | Interactive map, BSD-3-Clause | Good for Admin/Manager web dashboard. Requires a tile/style source; tile-provider terms/costs apply. |
| Flutter map | https://github.com/maplibre/flutter-maplibre-gl | Flutter map library, BSD-3-Clause | Candidate for in-app map. Confirm version/toolchain compatibility alongside the Traccar SDK. |
| Offline Hindi ASR | https://github.com/alphacep/vosk-api | Offline speech recognition incl. Hindi; Apache-2.0 | Optional offline fallback; test noisy venue speech and local names. Hindi availability ≠ reliable site vocabulary. |
| Whisper locally hosted | https://github.com/ggml-org/whisper.cpp | Multiplatform offline ASR, MIT | Optional server/on-device ASR. Check model download, latency, memory and model licensing. |
| Accounting reference | https://github.com/frappe/erpnext | Large ERP with accounting/inventory, GPL-3.0 | **Reference only for now**; do not merge ERPNext code or force its screens into this low-complexity SaaS. Distinct architecture and licence implications. |
| HR reference | https://github.com/frappe/hrms | Attendance, shift and HR, GPL-3.0 | **Reference only**. Do not assume its standard payroll matches the custom shift/site/advance rules. |

**Reality check:** These are repository/readme and documented-feature checks, not line-by-line code-security audits. Open-source projects provide components, **not** a complete Lighthouse product. The custom approval, voice interpretation, combined suggestions, double-entry-safe financial records and role-based SaaS isolation must be engineered separately.

## 3. Recommended architecture

1. **Flutter Android App**: A single app with permission-filtered Labour and Manager screens; one-tap On/Off Duty, big microphone, photo capture, offline drafts, personal ledger, feature-phone assisted attendance.
2. **Admin Responsive Web Dashboard**: Firm overview, multi-site live map, exceptions, grouped approvals, staff, events, warehouse, vendor/customer, cash/bank/UPI ledger, photos and reports.
3. **Backend + MySQL/PostgreSQL**: Immutable transaction principles, role/firm authorization on every request, ledger calculations, site/shift allocations, suggestion aggregation. Follow existing stack once source audit confirms it; do **not** create a second disconnected accounting database.
4. **Tracking service**: Pilot Traccar Client SDK + optional Traccar server. Worker starts tracking via explicit On Duty event; server enforces permission and hides tracking immediately on Off Duty. SDK and OS behaviour must be tested for background service interruption.
5. **AI Gateway**: Speech-to-text (hosted API or self-hosted) → structured extraction (known site/vendor/item IDs, number, units, confidence) → deterministic validation → suggestion grouping → authorised approval. Never put OpenAI/Gemini API keys in the mobile app.
6. **File storage**: Private object storage for photos/videos, with per-firm access checks, compression, quotas, retention and signed short-lived download URLs.
7. **Notification system**: One per-person pending-inbox item rather than notification spam; reminders for missing site, wrong location, missing photo, missing returns, financial pending, device change.
8. **Platform SaaS control plane**: Firm registration/onboarding, feature plans/subscription expiry, branding and billing, tenant isolation, support audit trail, backup/restore procedures. Keep this separate from the firm's 3 login sections.

### Suggested data entities (first-class tables)

`firms`, `firm_users`, `labour_profiles`, `device_bindings`, `manager_capabilities`, `venues`, `vendors`, `clients`, `events`, `event_sites`, `event_assignments`, `shifts`, `duty_sessions`, `site_movements`, `gps_fixes`, `assisted_attendance`, `work_tasks`, `work_reports`, `suggestion_groups`, `approval_decisions`, `photos`, `warehouse_items`, `stock_movements`, `equipment_assets`, `transports`, `vehicle_trips`, `pickup_manifest`, `food_orders`, `food_receipts`, `food_consumption`, `labour_earnings`, `labour_advances`, `payments`, `cashbook_entries`, `bank_ledger`, `vendor_ledger`, `client_ledger`, `audit_logs`, `notifications`.

Every business table must have a **firm/tenant ownership key**. API lookups must use both tenant and resource owner checks; never trust a tenant ID sent from a labour device without authenticating it.

## 4. Zero-typing user flows

### Labour's morning

1. Open app; show big **On Duty** button and microphone.
2. After On Duty + location permission, suggest event site from today's assignment, proximity, manager dispatch, worker's recent venue (in that order, never GPS alone for ambiguous venues).
3. App asks aloud, “आज Royal Garden में काम है?” User says “हाँ” or taps Yes. Site/shift/vendor prefilled. If multiple nearby sites, ask **one** clarifying question; if none match, create a pending-site proposal, not a phantom confirmed event.
4. Attendance record gets a source label: `self_gps`, `assisted_by_manager`, `manual_admin_correction`, etc. Clock times and permission state are retained.
5. During shift, worker says “20 PAR lights लगीं” or “15 लोगों का खाना आया”. AI resolves event, item, unit and task and creates a **suggestion**, not a permanent stock movement or payment.
6. On work completion, ask for a photo. Use photo metadata where available, but do not assume photo proves exact numbers or work quality.
7. On Off Duty, stop collecting and sending background locations, stop live map visibility, close duty timer, and show only a privacy-safe shift receipt.

### Driver/transport manager

- Runs with manager-scoped capabilities: start trip, pickup manifest, confirm worker names/IDs, destination, drop-off time, material loading and unloading, fuel/transport costs submitted for Admin review.
- Assisted attendance for people without smartphones; identity by profile photo/ID and site confirmation; manager's GPS stays labelled as manager/device evidence.
- A person temporarily without a phone can be assisted without creating duplicate worker identity or duplicate wages.

### Admin approval, no repeat cards

Group reports by `(firm_id, event_site_id, work_task_id, item_id, time_window, normalized_action)` with **separate evidence per worker**. Example: reports of 20, 20, 18 PAR lights should produce **one task card**, showing majority=20 and disagreement=18. Manager may validate simple progress; final irreversible decisions (stock adjustment, payments, changed wages, closure) require authorised Admin or a deliberately delegated capability. Grouping is not automatic truth.

## 5. Payroll and cashbook correctness

- Wage accrual = **per-worker shift rate × approved payable shifts**, not number of GPS points and not number of sites visited. Full Day+Night = 2 × worker rate. Partial shifts only under configurable firm policy.
- Within one shift, **site cost allocation** can be apportioned using verified active intervals; total allocated cost must equal the one-shift wage, not exceed it.
- **Advance** = payment/employee balance transaction, **not a second wage expense**. Outstanding = accrued payable wages − settled/advanced payments + validated corrections, subject to opening balance policy.
- Use transaction IDs/idempotency keys for all payment, stock and offline sync requests. Cashbook posts only after approved payment actually occurs; an advance request does **not** post cashbook.
- Cash, UPI and bank should be separate accounts with transfer/reconciliation support. Record who created, approved, paid, reversed each entry; no silent edits to posted transactions.
- Event P&L: revenue − recognized material/rental/transport/food/labour and other event costs. Distinguish **cash flow** from **profit** and accounts receivable/payable.

## 6. Inventory and food controls

- Warehouse → transit → site → installed/uninstalled → warehouse / damaged / missing / vendor return.
- A material report is not a stock transfer; require dispatch record, receipt acknowledgment, variance handling, return confirmation and audit history.
- Unique high-value assets (controllers, moving heads) may be QR/serial tracked; consumable cables/accessories can be quantity tracked.
- Food has independent entities **ordered**, **delivered**, **consumed**; don't infer consumption from attendance. Allow breakfast/lunch/dinner and repeated deliveries, without merging two truly separate deliveries as duplicates.

## 7. Privacy, safety and technical limits

- **Tracking scope:** explicit On Duty only. Server must reject or discard accidental Off Duty location pings; stop client tracker and revoke live visibility. Auto-expire forgotten sessions after notice and grace period. Restrict route-history access, retention and export.
- GPS can be inaccurate, spoofed or blocked by the OS. Show `last_seen`, `accuracy`, `stale` and `unverified`, not false real-time precision.
- Android location background-service permissions, battery optimization and Google Play disclosure rules must be evaluated on real handsets. Worker consent/notice and appropriate privacy policy are required.
- One-device restriction should bind an account to an approved device credential with Admin-controlled migration and session revocation. A device fingerprint alone is not a reliable sole identity measure.
- Staff cannot see other workers' private data, even through guessed API URLs. Manager sees only permitted team/firm operations, not automatically payroll/settings edits.
- Voice/audio/photo storage requires data minimisation, access limits, retention, and private storage. Keep AI provider as pluggable; audio must not be silently sent off-device without notice.
- Disable automatic monetary transfers by the AI. Payment approval is not payment execution.

## 8. Testing checklist (do not claim 'complete' until passed)

- [ ] 3 simultaneous sites; 2 under same vendor; GPS predicts correct site or asks for disambiguation.
- [ ] One worker works 2 sites in Day: only 1 Day wage, accurately divided site cost.
- [ ] Same worker works full Day and Night: exactly 2 shift wages at individual rate.
- [ ] Feature-phone/no-phone worker: manager-assisted attendance with correct evidence provenance.
- [ ] Driver picks up 5 workers and drops across 2 sites; transport GPS and trip history correct.
- [ ] Off Duty instantly stops client updates and live-map visibility, even across app restart; stale location labelled.
- [ ] 3 identical speech reports merge into one approval card, original voices/evidence preserved where policy allows.
- [ ] 20/20/18 reports show conflicting quantity, never silent stock write-off.
- [ ] Labour sees no other worker ledger/history, confirmed by API penetration tests.
- [ ] One worker attempts second phone: blocked until Admin approval; old session revoked.
- [ ] Replayed/offline payment cannot double-post; cashbook and worker ledger reconcile.
- [ ] Dispatch, site-to-site transfer, partial return and damaged/missing assets reconcile.
- [ ] Multiple food deliveries show ordered/received/eaten independently.
- [ ] Work photo required and video optional; upload and offline retry do not duplicate reports.
- [ ] Firm A cannot view Firm B via URL, API, file link, map coordinates or export.
- [ ] Backups, restore drill, concurrency, battery/data impact, low-end Android and noisy-Hindi voice tests passed.

## 9. Implementation work packages and acceptance gates

**Gate 0 — Existing Source Audit:** inspect actual Lighthouse source, database schema, hosting limits, existing API, build toolchain and financial data. Produce migration/rollback and gap report first.

**Gate 1 — Core model:** multi-tenant auth, 3 firm roles, shift records, labour personal view, events/venues/vendors, data-isolation tests.

**Gate 2 — Duty / movement / GPS:** on-off duty, permission & privacy controls, tracking pilot, manager-assisted attendance, site-switch handling.

**Gate 3 — Inventory / transport / food:** warehouse, inter-site transfers, driver trip, food ordered/received/eaten, proof photos.

**Gate 4 — Labour Ledger / Accounting:** individual shift rate, advance requests/approvals, partial settlements, cash/bank/UPI ledger, vendor/client receivables and event profit.

**Gate 5 — Voice AI / suggestion engine:** Hindi spoken UI, prefill, suggestion normalization/grouping, evidence/approval, offline drafts and low-literacy UX tests.

**Gate 6 — End-to-end release:** load testing, Android APK/AAB, signed build, security & privacy checks, rollback/runbooks, backup restore, approval before deployment.

> Gates are **implementation order**, not permission to omit any agreed module from the final product. No production deployment without owner approval.

## 10. Decisions still needed, not guessed

1. **Partial shift / late arrival:** full, half or hourly policy? Configurable per firm, Admin-only.
2. **GPS venue geofence radius:** configurable and tested per venue; allow venue overlap handling.
3. **Manager powers:** exactly which attendance corrections and stock/photo approvals are allowed, which require Admin.
4. **Photos and GPS retention:** firm-configurable within legal/privacy policy; not indefinite by default.
5. **Main hosting:** shared Hostinger vs VPS/server determines feasibility of Traccar and self-hosted Whisper.
6. **Speech preference:** OpenAI/Gemini cloud API, local Whisper, hybrid fallback; benchmark with real Hindi venue vocabulary and noisy field audio.
7. **Existing source:** new app vs integration into an existing codebase. Do not assume one is present.

## 11. Summary

**Best fit:** Flutter + custom secure multi-tenant financial/event backend + Traccar Client SDK for duty-scoped GPS + Geolocator for nearby-site suggestions + MapLibre for live admin maps + pluggable speech-to-text + custom deterministic suggestions/approval engine. Treat ERPNext/HRMS as architecture references, not a required copied backend. This maximises the desired **no typing, simple labour UI** without falsely automating financial truth or exposing employee locations off duty.

### Primary URLs verified in this research

- https://github.com/traccar/traccar
- https://github.com/traccar/traccar-client-sdk
- https://github.com/Baseflow/flutter-geolocator
- https://github.com/maplibre/maplibre-gl-js
- https://github.com/maplibre/flutter-maplibre-gl
- https://github.com/alphacep/vosk-api
- https://github.com/ggml-org/whisper.cpp
- https://github.com/frappe/erpnext
- https://github.com/frappe/hrms
- https://developer.android.com/develop/background-work/services/fgs/restrictions-bg-start
