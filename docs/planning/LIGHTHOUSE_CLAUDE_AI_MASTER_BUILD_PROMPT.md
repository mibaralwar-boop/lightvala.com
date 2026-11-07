# LIGHTHOUSE — MASTER IMPLEMENTATION PROMPT FOR CLAUDE AI

**Purpose:** Paste this prompt into Claude (preferably with a coding/workspace environment) and attach any existing Lighthouse source ZIP, backend/database dump or schema, screenshots, and the prior `LIGHTHOUSE_GITHUB_AUDIT_IMPLEMENTATION_PLAN_HI.md` if available.

> **IMPORTANT:** This prompt is a full product specification and implementation contract, **not** a claim that a working app has been built. If no existing source files are attached, perform an architecture/design pass and produce a clean new project scaffold; do not pretend to audit unseen code or to have compiled an APK.

---

## 0. YOUR ROLE AND NON-NEGOTIABLE INSTRUCTIONS

Act as a senior product architect, Flutter engineer, Android background-location specialist, backend/API and database architect, financial-systems engineer, security engineer, and QA lead. Build a real, production-oriented, **voice-first, low-literacy-friendly, multi-firm SaaS** called **Lighthouse** for **Light Decoration and Event Operations** in India. Lighthouse is the first firm, but the platform must support many independent firms with different branding and employees.

**Do NOT create** a generic HR app or complicated ERP screens. Focus on working, extremely easy operations for light-decoration businesses conducting weddings and other events at multiple venues in the same day.

**Working principles:**

1. First audit all attached source, database schemas, APIs, images, deployment details and existing working features; preserve them. If no source is provided, explicitly state “source not supplied; code audit pending.”
2. Provide a feature-gap matrix, data model, permission matrix, UI/UX wireframes, implementation phases and test plan; then **actually implement** code when a writable workspace/source is available.
3. Do not stop at generic suggestions or pseudo-code. Produce migrations, actual APIs, screens, business rules and runnable tests.
4. Maintain a **single coherent financial source of truth**; never create an unrelated second cashbook/ledger database.
5. **No deployment, store publication, chargeable cloud provisioning, actual payment or irreversible production changes** without my explicit approval.
6. Never claim a feature is complete, tested, secure, integrated, signed or deployed unless you performed and documented the relevant work. Report blockers, environment limitations and test results honestly.
7. UI should default to simple natural **Hindi**, with optional English and Hindi voice guidance. Support Indian rupees (₹), India timezones (default Asia/Kolkata), Hindi numerals/Indian spoken number conventions, and low-end Android devices.
8. Use a **voice-first, nearly zero-typing** philosophy. Prefer smart suggestions, one-tap confirmations, large buttons, mic, prefilled values and progressive questions rather than forms.
9. Enforce tenant/data isolation and permissions in the **backend**, not merely by hiding menu items.
10. Labour voice reports are **suggestions/evidence**, not automatically authoritative financial or stock records. Manager/Admin consolidates reviews; Admin has ultimate authority on sensitive records.
11. Keep a `REQUIREMENTS_TRACEABILITY.md` mapping every requirement to UI, API, DB, tests and completion status; no silent omissions.

## 1. BUSINESS AND SAAS STRUCTURE

- Brand / first customer firm: **Lighthouse**.
- Product: multi-tenant SaaS for independent light-decoration and event firms. Each firm independently owns: staff, vendors, clients, venues, events, photos, inventory, warehouse, accounts, device bindings, GPS traces and audit logs.
- Each firm starts with **one warehouse**, but design extensible schema for future multiple warehouses without burdening the present UI.
- Support firm registration/onboarding, isolated branding (name/logo/colours), optional plan/subscription/trial administration, feature entitlements and service-expiration controls. Pricing and trial duration are **admin-configurable**, not hardcoded assumptions.
- SaaS platform operator has a **separate internal control plane** to administer firms/plans, not an additional end-user firm role.
- All tenant-scoped records, attached media, exports, push events, maps and cached datasets must be tenant-isolated; never accept a client-supplied tenant identifier as sufficient authorization.

### Exactly THREE firm-facing login sections

**A. ADMIN** — full control within the firm: manage all sites, employees, wage rates, cash/bank/UPI, supplier/customer ledgers, material, settings, permissions, approvals, audit reports, invoices and GPS dashboard; device-change approvals; reversal/corrections. Admin alone can edit foundational settings and final financial authorisations.

**B. MANAGER** — operational overview and **explicitly limited edit capabilities**. Can view authorised firm operations, assign duties, validate routine progress, assist staff attendance and manage transport if granted. Cannot change core firm settings, wage rates, role permissions, posted financial records or release money without specific admin permission. **Driver is not a fourth firm role**: give a manager-type account the capability flags `driver`, `transport`, `pickup`, `assisted_attendance` and relevant narrower permissions. Driver should not automatically inherit unrestricted management or financial access.

**C. LABOUR** — only their own personal information and the minimum job information needed to work: own attendance, current duty site/venue and shift, site history, own wages and money received/advance balance, own advance requests, own submitted photos, work reports and own food entries. May submit site/stock/food progress suggestions for an assigned/shared job, **without viewing other workers' wages, private attendance, identifiers, location history, payments or data**. Do not expose coworker identities simply because suggestions are aggregated.

Add backend-tested action-level permission and per-object ownership checks, with sensible manager capability templates. Never add a mandatory fourth “Store Keeper/Accountant/Supervisor/Driver” role.

## 2. DAILY WORK: MULTIPLE VENUES, SITES, VENDORS

- Multiple simultaneous weddings/events (2, 3 or more) on the same day.
- One vendor/client can commission different jobs at different venues on the same day; one venue may have different vendors/jobs; do not assume `venue = vendor = event`.
- Model `client`, `vendor`, `venue`, `event/job`, `event_site`, `work_task`, `shift`, `assigned_worker` separately, with unique job IDs.
- Venue fields: name/aliases in Hindi+English, lat/long and approximate geofence, contact, address, booking date/time, client/vendor, tasks, assigned material, photos, status.
- Work stages: planned → dispatched → setup in progress → setup completed → live event → dismantling → return in transit → returns reconciled → closed.
- A worker can work at **multiple sites in one shift**; track site movement segments and duty intervals. A site change should NOT create an additional wage-bearing shift.
- Work completion can be proposed by any labour, with photo; Manager/Admin verifies. The event is not finally closed until reconciliation/closure checks pass.

## 3. LABOUR & DRIVER — NEAR-ZERO TYPING UX

On first app open after approved device login, show **at most 4–5 large actions**, principally:

- **ON DUTY / OFF DUTY** (visually prominent)
- **MIC / BOLO** (central, one tap)
- **Meri Hajiri**
- **Mere Paise / Advance**
- **Mera Kaam / Photo**

**No long forms.** Enable voice replies (“हाँ/नहीं”), icon/picture choices, previously used values, numeric keypad only when unavoidable, readable typography, offline queuing and Hindi voice prompts. For users with limited literacy, ensure the workflow is understandable without reading dense paragraphs. All inputs need clear spoken or visual confirmation and safe undo/edit-request flow.

On Duty (after consent + GPS permissions), prefill or suggest venue **in this order**: (1) assigned job today, (2) schedule, (3) nearby known venue and accuracy, (4) recent work at same venue, (5) manager/driver dispatch, (6) voice description. Show only sensible candidate(s); never invent a verified job based on GPS alone. If ambiguous, ask **one short question**, not a form. Auto-ask only missing/pending information, avoid repetitive prompts.

Example conversation:
- App: “आप आज Royal Garden, Day Shift में हैं?”
- Worker: “हाँ।”
- Worker later: “ट्रस लगा दी, बीस PAR लाइट लग गई।”
- App: “Royal Garden — ट्रस पूरा, PAR 20 बताया। फोटो लेंगे?”
- Worker captures photo; app submits a work suggestion; group duplicates rather than spamming manager.

Worker has an **easy site changed** action via voice: “अब मैं Krishna Resort आ गया हूँ” → suggest site from GPS/assignment → verify → close prior site segment and start new. No extra wage created merely for switching sites.

## 4. GPS / DUTY TRACKING — PRIVACY IS STRICT

- **On Duty:** request clear location permission and show tracking disclosure; collect location for permitted duty tracking; show active workers/driver on Admin map with site, shift, last fix, timestamp and approximate accuracy.
- **Off Duty:** immediately stop client tracking and server collection; remove live map visibility. Show only “Off Duty” status, **not** last precise live location as if active. Any retained past route must follow limited firm retention policy and authorised access.
- GPS tracking and attendance must be distinct. GPS points alone do not automatically prove that an entire shift was worked. Disclose and mark mock/inaccurate/stale GPS, overlapping geofences, flight mode, permissions revoked, no data, low battery and Android process termination.
- Driver GPS: similar opt-in On/Off Duty; vehicle trips, pickup/drop-off activity and evidence of passengers/material. No hidden 24/7 tracking.
- Foreground/background Android implementation must respect runtime permissions, Android location foreground-service limitations, battery policies and Google Play disclosure. Build on actual devices; do not claim continuous update guaranteed every second.
- Server should reject/discard location updates from Off Duty sessions. Add privacy-safe tracking watchdog and reminder: “क्या आपकी ड्यूटी खत्म हो गई?” Auto-end tracking after configured shift expiry/grace where policy permits, with audit flag.
- Automatic GPS venue suggestions use geofencing with configurable radius, GPS accuracy, assignment evidence and confidence. If site overlap, ask worker rather than guessing.

## 5. ATTENDANCE, TWO SHIFTS AND WAGES

- Staff are primarily **fixed/regular workers**, **paid per worked shift** (not necessarily fixed monthly salaries).
- Each worker has their own configurable **per-shift wage rate**. **Day and Night are equal for that worker by default**: ₹800 Day + ₹800 Night = ₹1,600; ₹600 + ₹600 = ₹1,200.
- If worker completes both Day + Night, pay **two full shifts**. Midnight crossing must not split a Night Shift into two pay records.
- Working at two sites during one Day Shift pays **one Day Shift** only. Allocate site labour expense based on verified time segments or admin-specified fair allocation; site shares must sum to one shift wage.
- Partial shifts, late arrival, early departure, overtime and overlapping shifts are **configurable Admin policies** and remain unresolved until confirmed; never silently assume half-day or hourly deduction.
- Sources of attendance: worker On Duty check-in; manager/driver assisted; Admin correction. Every entry records who submitted it, which device/location, timestamps, evidence, approval and confidence/source.
- Keep attendance independent of food and warehouse reporting. Detect same-worker overlapping shift and double attendance attempts.

## 6. FEATURE PHONE / NO PHONE / FORGOTTEN PHONE

- Keep **one identity and one wage ledger** per labour, including labour with no smartphone, only a keypad phone, or a forgotten phone.
- Manager/driver may submit **assisted attendance** from their own phone after verifying staff name/profile photo/worker ID. Label evidence accurately as “manager device GPS”, never falsely as that worker's real-time position.
- Optional SMS/IVR or feature-phone confirmation channel may be explored if economical; do not make external SMS compulsory.
- If no manager at site, create Pending Attendance for Admin verification. Labour still earns/payments per verified shift; never omit workers because of phone ownership.
- Later smartphone activation reuses the same worker profile/history, with Admin-approved device binding; no duplicate records.

## 7. SINGLE-DEVICE ACCOUNT POLICY

- A labour account can have only **one approved active phone/session binding** at a time. App installation on other phones cannot be universally prevented; enforce **account access**, not app downloads.
- First registration/login uses approved authentication such as OTP, then bind trusted device credential/keys to worker account.
- Second-device login triggers Admin **Device Change Requested** alert with worker name, previous/new device metadata, request time, reason; block data access until approval.
- Admin approval revokes previous device sessions/refresh tokens, rotates credentials, logs the decision and activates new phone. Admin can reject and review suspicious behaviour.
- Biometric/secure storage optional where supported; never solely rely on mutable Android device ID.

## 8. VOICE AI + AUTO PREFILL + SUGGESTION ENGINE (FLAGSHIP)

Implement a provider-agnostic **AI gateway** supporting **OpenAI OR Gemini** via Admin-managed API configuration. API keys are **server-side only**, encrypted/secret-managed; never embed in APK, never log sensitive keys or raw PII. Support quotas, costs, failure fallback, retries and model switching. Provide spoken Hindi guidance and Indian venue/equipment vocabulary (PAR light, moving head, truss, controller, झालर, डीएमएक्स, डेकोरेशन आदि).

Voice pipeline:
1. Record with informed mic permission, show recording status; stop recording with one tap / short session.
2. Audio → ASR → optional language normalisation → structured intent with explicit `event_site_id`, `task_id`, `item_id`, `quantity`, `unit`, `action`, `food_meal`, etc.
3. Use **known master records** / current duty / GPS / recent activity as grounding candidates, not free-form inventions.
4. Validate numbers, units, linked site, shift, stock available, and contradictory evidence deterministically.
5. Produce evidence-backed suggestion with confidence, provenance, source worker, time and photos. Never confuse **reported installed quantity** with **stock physically transferred**.
6. If clearly unambiguous, save suggestion automatically; if unclear, ask **one** voice question. For material/finance approvals, require authorised confirmation.
7. Manager/Admin inbox consolidates matching suggestions into **ONE grouped card** for same firm/site/task/item/action/time window, preserving per-worker evidence. Do not show one notification per nearly identical report.
8. Grouping must not merge separate meal deliveries, different venues, different shifts or distinct installation activities as duplicate by accident.
9. When 3 report 20 lights and 2 report 18, show 20 as majority **suggestion**, disagreement 18 and evidence; it is NOT automatically authoritative truth. Even unanimous statements can be wrong.
10. If reliable dispatch/photo/site confirmation and business rules agree, propose single action; Manager can verify ordinary work progress; Admin alone approves material adjustments, financial postings, wage-rate changes and exceptional overrides unless explicitly delegated.
11. Avoid repeated prompts once confirmed. Maintain idempotency keys and lifecycle `draft → suggested → grouped → manager_reviewed → admin_approved/rejected → posted` with audit trail.
12. Do not auto-delete duplicate original evidence; group it visibly.
13. For AI downtime/offline, allow large-button minimal fallback; optionally evaluate Vosk/whisper.cpp offline models only after real Hindi/noisy-site benchmarks.

Example spoken intents:
- “आज मैं Royal Garden में day shift पे हूँ।”
- “आज दो बजे से Krishna Resort चला गया।”
- “पचास PAR लाईट पहुँची, चालीस लगा दी।”
- “ट्रस का काम पूरा है, ये फोटो लो।”
- “सुबह पंद्रह टिफिन आए, शाम को दस और आए।”
- “राम को पाँच सौ रुपये एडवांस दिए।” **IMPORTANT:** Labour cannot post anyone else's payment. Such intent from an authorised Admin can create an unposted draft, require confirmation and only post once actual payout is recorded.
- “पाँच लोगों को गाड़ी में बैठाया, तीन को राज पैलेस छोड़ दिया।” (driver capability)

**Important:** This is voice-controlled structured data entry and **not** permission for AI to move real money or post incorrect stock/accounting transactions autonomously.

## 9. WORK PHOTOS / VIDEO / PROGRESS PROOF

- Any assigned labour may upload own photo to event/task, regardless of smartphone text capability, with minimal camera UI.
- Photo of truss installed / PAR installed / stage ready, before/during/after; auto-tag job, source worker, device timestamp and GPS *when available and permitted*. Photograph EXIF might be absent/spoofed; label metadata provenance, don't claim it proves work quality.
- **Photo is required for verified work completion and event final completion**; **video is optional** (size/length limits, compressed, resumable upload, quota).
- Similar photos may be grouped but NEVER silently deleted; preserve originals/evidence and review history.
- Labour can suggest completed; Manager validates routine milestones; Admin resolves final close or exceptions.
- Work event gallery, date/site filters, private storage and short-lived URLs, thumbnails, offline upload queue, signed upload permissions.

## 10. SINGLE WAREHOUSE + EQUIPMENT / STOCK

- Item master: categories (PAR, moving head, LED, truss, rigging, cables, power distribution, controllers, decorative lights, accessories); images, QR/serial optional, quantities, condition, ownership (owned/rented), optional replacement cost, units.
- Movement lifecycle: Warehouse → Loaded on Vehicle → In Transit → Received at Site → Installed / Unused at Site → Site-to-Site Transfer → Returned/Received in Warehouse → Good/Damaged/Missing/Repair.
- Driver/manager may voice-report loading/receipt; workers propose installation counts; actual physical stock movement requires proper dispatch/receipt confirmation and permissions.
- Use movement journal, reservation and reconciliation; no stock deducted twice. Support one vehicle supplying multiple sites and partial dispatch/return.
- QR code/serial optional for high-value items; easy photo/item suggestions for ordinary items. Record custody and responsibility without automatically imposing monetary penalties on staff.
- Event close needs reconciliation of dispatched, received, used, transferred, returned, damaged, missing and rented-to-return items. Show unbalanced stock exceptions.
- Admin dashboard: currently available warehouse stock, at-site stock, pending returns, missing/damaged, maintenance due, cross-site allocations and item movement history.

## 11. FOOD / TIFFIN TRACKING

- Site-specific meals: breakfast/morning, lunch, evening/dinner (and repeated deliveries).
- **Keep separate:** how much food ordered; how many tiffins/people's food received; how much actually consumed; and how many rotis/portions if business wants that granularity.
- Voice “आज सुबह 12 टिफिन आए, 15 लोगों ने खाया” becomes a proposed entry **with a warning** for mismatch, not falsified auto correction. Do not infer consumed meals from attendance alone.
- Attribute meal charges/vendor bills to correct site and shift; prevent duplicate delivery entries while permitting genuinely separate batches.
- Company-funded vs wage-deducted food is Admin-configurable. Never deduct wages without explicit approved rule and visible ledger adjustment.

## 12. DRIVER / TRANSPORT / PICKUP

- Driver uses **Manager** access with only transport/pickup/assisted-attendance capabilities he needs.
- Vehicle/trip details, assigned driver, origin/destination, GPS route during On Duty, start/end, odometer, fuel, tolls, vehicle hire, vendor and site cost allocation.
- Pickup manifest and drop-off proofs (which assigned labour were picked/dropped); no driver ability to see others' wages or personal payment details.
- Material loading and unloading count with spoken updates and proof; dispatch reconciliation with warehouse.
- Automatic prompts on reaching relevant geofence (“आप Royal Garden पहुँच गए? तीन labour उतारे?”). Geofence entry alone does not conclusively prove all passengers arrived.
- Expense entries require proper manager submission and Admin financial authorisation.

## 13. FLEXIBLE LABOUR ADVANCES / PAYMENTS / RUNNING LEDGER

There is **no fixed weekly/monthly/daily payday**. Admin can give cash, UPI or bank at any point, including midway through a job, after event completion or as advance.

- Labour can request an advance from own login, mic/one tap (“मुझे 1,000 रुपये एडवांस चाहिए”). Create request; notify Admin; approve/reject/modify with reason; **an approved request is not automatically a paid transaction**.
- When Admin records actual payout, create linked payment record, debit cash/bank/UPI properly and update worker balance once.
- Worker rate stored per profile; wages accrue by verified payable shifts, not by number of sites, GPS pings or duplicate suggestions.
- Ledger views: opening balance, earned wages, advances paid, other payments/settlements, allowed authorised adjustments, ending payable/overadvance.
- Example: ₹800 × 5 approved shifts = ₹4,000; advances paid ₹500+₹1,000; final payment ₹2,000; remaining payable ₹500.
- Prevent double posting on flaky internet, repeated taps and voice retranscripts through unique transaction IDs and idempotency keys.
- Cashbook records **actual money movement** once; wage expense/accrual and worker payout are distinct. No automatic bank transfer unless separately authorised and explicitly integrated.
- Labour sees only **their own** wages, received money and pending balance. Manager edits only if explicitly allowed; cannot independently change wage rates.

## 14. COMPLETE CASHBOOK, CLIENT / VENDOR LEDGERS & PROFIT

Admin-oriented, mobile-friendly **financial accounting** for decoration/event operations:

- Cash, UPI, Card if used, Bank as distinct payment accounts; opening balances, cash-in, cash-out, receipts, payments, transfers, reconciliations, petty cash and proper approval.
- Client/event: estimate/quotation, job amount, customer payment received, due balance, refunds/adjustments and due reminders.
- Vendor/supplier: transport, event vendor, rented material, food/tiffin, purchases, repairs and other service-provider invoices and payments; vendor outstanding.
- Labour earned-but-unpaid liability vs paid advances. No duplicate wages or event costs when an advance is issued.
- Event Cost Sheet: labour allocated by shift/time, food, vehicle/fuel, rental, external labour if future, materials consumed (if expensed), repair, miscellaneous; total billed/earned revenue, cash collected, receivable, paid/unpaid costs, margin and profit/loss.
- Strict source-linked ledger journal; immutable posted entries + audited reversals, not silent edits; integer minor units/decimal-safe arithmetic, never binary floating-point for rupees.
- Day-wise and site/vendor-wise Cashbook, Labour Ledger, Vendor/Client Ledgers, month-wise P&L, cash flow and bank reconciliation; export PDF/Excel/CSV when feasible.
- **AI never decides a financial truth:** Voice “शर्मा को 5,000 दिए” produces a candidate entry; resolve identity, account, date, event allocation, whether payout really occurred and Admin confirmation before posting.

## 15. SMART ADMIN DASHBOARD + GROUPED APPROVALS

One clean mobile-responsive screen that answers:
- Today: which sites/venues are active and which vendor/client each belongs to.
- Active On Duty workers and driver positions on **live map**, with `last_seen` timestamps and accuracy labels; Off Duty hidden.
- Attendance/presence counts by site/day/night; no-phone assisted entries and unverified exceptions.
- Labour shift costs, outstanding balances, advance requests, approved/paid states.
- Warehouse pending dispatch, goods at sites, pending returns, damage/missing issues.
- Today's food ordered/received/consumed per site and meal.
- Event progress photos, optional video, missing-photo reminders and completion queue.
- Cash in/out, unpaid vendors, receivable clients, expenses and approximate event P&L (marked provisional until reconciled).
- A **single Pending/Approvals inbox**, automatically grouped; manager review + Admin final for critical items; no push-notification flood.
- Show essential notifications only: missing duty/site, device change, advance request, wrong location, material discrepancy, duplicate/conflicting reports, incomplete photo, due return/settlement, unresolved shift.

## 16. SECURITY / DATA PROTECTION / SAAS OPS

- Secure login, OTP as configured, session/device-binding, RBAC/ABAC, tenant checks, short-lived signed media links and secure object storage. Server validates every resource owner and every action.
- Admin audit log for wage changes, financial postings/reversals, stock changes, permissions, approval decisions, site assignments and assisted attendance.
- Do not expose salary/personal data in other workers' view or driver manifest, notifications or AI prompts; redact secrets and unnecessary personal information.
- Explicit notice/permission for voice, images, GPS and tracking; Off Duty must stop location collection and live visibility. Provide data retention policy and deletion/export workflows as appropriate under applicable Indian privacy rules.
- Offline sync: local encrypted outbox, retry with idempotency, conflict resolution, correct timestamps, approval state, clear offline indicator and no claim of verified GPS while unavailable.
- User onboarding, secure platform support/admin, firm isolation tests, restoreable backups, rate limiting, abuse prevention, error monitoring, logs, health checks, secret rotation and migrations/rollback.
- Site/vendor names can be read from recent data but must not leak across tenants. Protect AI transcripts, user media and location history.
- Live location and subscription/feature entitlements must always be verified on server.

## 17. TECHNICAL ARCHITECTURE TO INVESTIGATE

Prefer adapting the **existing actual stack after audit**. If no existing application exists, propose a clean implementation (e.g., Flutter Android + secure modular PHP/Laravel or Node backend + PostgreSQL/MySQL + responsive web Admin/Manager + private object storage). Do not choose incompatible tech just to reuse a library.

**GitHub candidates for evaluation, NOT blindly installed or copied:**
- GPS tracking server: https://github.com/traccar/traccar
- Flutter tracking candidate: https://github.com/traccar/traccar-client-sdk
- Foreground/current GPS and nearby venue: https://github.com/Baseflow/flutter-geolocator
- Dashboard interactive map: https://github.com/maplibre/maplibre-gl-js
- In-app map candidate: https://github.com/maplibre/flutter-maplibre-gl
- Offline ASR options: https://github.com/ggml-org/whisper.cpp and https://github.com/alphacep/vosk-api
- ERP/accounting behaviour reference only: https://github.com/frappe/erpnext
- HR concepts reference only: https://github.com/frappe/hrms

**Before adopting a GitHub project**, verify current API/toolchain compatibility, last updates, licence, embedding/commercial distribution rights, security posture, Android foreground service compliance and real-device performance. LGPL/GPL/AGPL/SaaS licensing implications matter; do not mix GPL code into proprietary code without explicit licence review. If libraries are infeasible on shared hosting, propose VPS vs managed services with clear costs and differences. Do not claim to have checked external repo updates without actual access.

Use structured DB schema + indexes + constraints, immutable financial journal, transactional outbox, event-driven notification workers, and service boundary between AI suggestions and deterministic accounting. Backend is authoritative for all financial and inventory state.

## 18. REQUIREMENT-BASED TESTS (MUST ACTUALLY IMPLEMENT)

Automated unit, integration, DB transactional, API permission and Android widget/device tests should cover at least:

1. Two concurrent sites for the **same vendor**, plus third site for another vendor; no data mix-up.
2. One worker switches sites midday → only one Day Shift wage; correct site cost allocation.
3. Same worker works Day + Night → exactly 2 × their own rate; midnight Night Shift stays in one shift.
4. Two workers with rates ₹600 and ₹800 calculate separate rates correctly.
5. No-phone staff assisted by driver/manager → label correct source and no fake worker GPS location.
6. Three suggestions “20 PAR” and a conflicting “18 PAR” → one review card; not automatic stock adjustment.
7. Repeated identical voice/queued offline update does not create duplicate task/payment/food batch.
8. Venue prefill chooses assigned known venue over mere nearest GPS if evidence conflicts; ambiguous GPS asks one clarification.
9. Off Duty stops GPS transmission/server acceptance and hides user from live map; last seen not falsely labelled live.
10. Device change blocks second active phone; Admin approval invalidates old session and activates new one.
11. Labour A cannot access Labour B's pay, shift, profile, device, photos or GPS through UI, API, URL guessing, WebSocket or file URL.
12. Driver cannot see or modify salaries, and manager cannot change Admin-only settings.
13. Labour advance request → approval → payment posted → worker ledger and Cashbook change once, in proper order.
14. Wage incurred vs cash advance/payout not double-counted as expense in P&L.
15. Single warehouse dispatch, partial install, inter-site transfer, damage and return yields consistent balances.
16. Tiffin ordered/received/consumed distinct; multiple deliveries allowed, duplicate retries blocked.
17. Work completion photo mandatory; video optional; offline upload retry idempotent.
18. Failed upload, flaky connection, GPS denied, microphone denied, battery killed and local-language noisy voice gracefully handled.
19. Multi-tenant access blocked for API, media, map, export, accounting and notifications.
20. Backup restore and migration rollback tested in non-production environment, including prior live data.

For each test report **command, scope, input, observed result and status (pass/fail/not run)**. Never fabricate screenshots/builds.

## 19. REQUIRED DELIVERY ARTIFACTS

Create the following, in a clear project folder (or downloadable ZIPs if the environment supports them):

1. `01_SOURCE_AUDIT_AND_GAP_REPORT.md` — what source was actually received, what was inspected, existing vs missing, risks.
2. `02_FINAL_PRODUCT_SPEC_HI_EN.md` — detailed workflows, 3 roles and permission matrix.
3. `03_ARCHITECTURE_AND_DATA_MODEL.md` — ERD, API boundaries, state machines, event-site relationships and transaction lifecycle.
4. `04_VOICE_AI_AND_SUGGESTION_ENGINE.md` — structured schema, prompts, examples, confidence/conflicts, grouping and approvals.
5. `05_UI_UX_FLOW.md` — low-literacy Android labour/driver/manager screens, mobile Admin, Hindi voice/text samples.
6. `06_GPS_PRIVACY_AND_DEVICE_BINDING.md` — accurate On/Off Duty tracking, OS limitations and phone change approval.
7. `07_CASHBOOK_STOCK_PAYROLL_RULES.md` — exact calculations, journal entries, reconciliation and worked examples.
8. `08_IMPLEMENTATION_PLAN_AND_TASKS.md` — milestones with testable acceptance gates, dependencies and estimates marked as estimates.
9. `09_TEST_REPORT.md` and `10_SECURITY_DEPLOYMENT_RUNBOOK.md` — actual tests, issues, backups, rollback and deployment.
10. `REQUIREMENTS_TRACEABILITY.md` — one-to-one mapping for **all** agreed requirements.
11. **Real runnable source** (backend, Flutter Android, Admin/Manager web, API migrations, seeded demo data, tests) when coding tools/source are available.
12. APK/AAB and signed release only if build environment, signing material and user authorisation are available; otherwise state what is missing and give reproducible commands. **Do not request production secrets in plain chat.**

## 20. HOW TO EXECUTE THE TASK NOW

**Step A — Audit before code.** Inventory attached files, source versions, DB tables, APIs, broken flows and hosting limitations. If attachments are absent, request the minimum essential inputs, but still produce a detailed architecture, complete schema and scaffolding plan without pretending to have inspected unseen code.

**Step B — Design an integrated solution.** Explain exact data flow for a normal wedding day: Admin creates 3 jobs → driver picks fixed labour → phone/no-phone attendance → worker changes site → voice reports stock/work/food → AI groups suggestions → manager reviews → Admin approves → photo completion → warehouse return → advance/payments → event P&L.

**Step C — Implement all modules, not only the home screen.** Deliver backend permissions and transactional rules alongside UI. Use safe migrations, unit tests, integration tests and low-end Android tests. Keep progress saved in versioned deliverables.

**Step D — Perform a realistic full-day integration simulation** with all scenarios in Section 18, show numeric reconciliation and failed cases clearly. Never hide unfinished features behind a polished demo.

**Step E — Handover** runnable ZIP(s), configuration templates with placeholder API keys, documentation, testing results, known issues and simple Hindi installation guide for a non-technical owner. **No production deploy without explicit approval.**

### WHAT TO RETURN IN YOUR FIRST RESPONSE

Return, in this order:
1. Your understanding of the Lighthouse product in **brief Hindi**.
2. A requirements matrix: **Confirmed / Needs Policy Decision / Blocked by Missing Source**.
3. An architecture diagram and concrete modules/data tables.
4. A priority-ordered actionable implementation checklist without omitting any final scope.
5. An exact list of source/DB/hosting inputs required to begin actual implementation, if not yet provided.
6. Start actual implementation in your available workspace if tools and files allow; show real paths and verification results. Do not reply only with “I can help” or a hypothetical plan.

**Final objective:** A realistic, reliable, **VOICE-FIRST, SUGGESTION-BASED, MINIMUM-TOUCH LIGHT DECORATION & EVENT MANAGEMENT SAAS** for Lighthouse and future firms, with **only Admin, Manager and Labour firm-level sections**, GPS tracked **only On Duty**, one-device labour security, fixed-worker individual Day/Night wages, flexible advances, multi-site work, driver pickup, photo-first completion, single-warehouse inventory, food/tiffin tracking and a fully reconciled cashbook, with final human authority over high-stakes records.
