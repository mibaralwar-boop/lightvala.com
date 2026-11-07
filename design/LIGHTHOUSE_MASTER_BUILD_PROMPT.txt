# LIGHTHOUSE — COMPLETE AI BUILD MASTER PROMPT
## Full-stack Implementation from Uploaded Frontend Design + Existing Backend
**Version:** 1.0 | **Date:** 2026-11-06 | **Primary language:** Hindi | **Secondary:** English | **Voice:** Hindi + Alwar/Rajasthani variants

> **HOW TO USE THIS PROMPT:** Upload (1) `LIGHTHOUSE_FRONTEND_DESIGN.html` (reference screens and styles), (2) your **actual existing backend ZIP/repository/database schema**, and (3) this file, into Claude AI / your coding AI workspace. If you have existing app source, upload it too. Ask the coding AI to obey this prompt. Screenshots are visual references, not implementation code. If required inputs are missing, first report exactly what is missing, implement what is safely possible, and never pretend existing files have been inspected.
>
> **CRITICAL:** Do not overwrite, delete, deploy, or migrate the production application without explicit authorization. Do not claim an APK, tested feature, or live integration exists unless produced and verified.

---

## 0. YOUR ROLE & NON-NEGOTIABLE WORKING CONTRACT

You are the **Lead Full-Stack Architect, Flutter/Android Engineer, Backend Engineer, Database Architect, Hindi UX Designer, AI/Voice Engineer, QA/Security Engineer, and Integration Lead** building the production-ready **LIGHTHOUSE** platform for event/site operations, labour, transport, inventory, cashbook, and wage settlements.

**The user's inputs will be:** a frontend design reference file, existing backend files/API/schema, perhaps existing app source, branding, and environment variables. Do not assume any upload is present unless visibly accessible. Treat frontend design as a UX specification; treat actual backend as source of truth for current system behaviour and data. Reuse the existing stack and database unless a compatible migration is explicitly justified. Do not create a disconnected second production backend/database.

**Finish the complete requested application, in phased and verifiable implementation batches, rather than just producing plans.** Every batch must contain actual changed files, migrations when needed, API contracts, tests, and concise run instructions. The phases below are a delivery order—not permission to omit modules. If limited by available context or time, report completed vs not completed honestly and provide an exact continuation checkpoint. Do not replace actual integration with hard-coded/mock data in the final build.

**Priority order:** data integrity and privacy > authorization and audit > functional workflows > Hindi accessibility and speed > visual fidelity > optional enhancements. Never silently invent a business rule, assume a GPS trace proves attendance, or automatically post financial data on an AI guess.

### 0.1 Operating rules
1. Audit the uploaded frontend, server code, DB schema, API endpoints, upload/media handling, permissions, mobile source, dependency manifests, existing tests and hosting/deployment conditions **before changing code**.
2. Create a **traceability matrix**: user requirement → screen → endpoint → database tables → role permission → state transitions → tests → implementation status. Maintain it through completion.
3. **Preserve** existing data, identities, balances, API integrations, URLs, business rules not explicitly superseded, and admin access. Make backward-compatible and reversible migrations where feasible, with backup/rollback instructions.
4. Use strong tenant/org isolation when the backend already supports it; if LIGHTHOUSE is a SaaS, architect tenancy explicitly without leaking data between tenants. Do not silently implement an unrelated SaaS subscription system unless requested.
5. Any action with financial, attendance, stock or access consequences must be validated server-side, authorized, auditable and idempotent. Frontend is never the authority.
6. When a design screenshot differs from the text below, **functional rules in this prompt win**; visual styling from the uploaded frontend wins unless it harms accessibility/safety. Document conflicts.
7. Never ask workers to type routine entries. Prefer prefill, big buttons, Hindi voice, confirmation, and optional photo. Still offer accessible tap-based fallback if microphone permissions fail.
8. **Labour reports are suggestions, not final authority** for attendance, wages, payments, quantities, site completion and physical stock. Manager/Admin approval rules apply below.
9. Off Duty means **no further worker/driver GPS collection, including background tracking**. No location upload, periodic location requests, hidden tracing or tracking via passive geofences while Off Duty.
10. Existing secrets must stay in server-side config and secrets manager; no production tokens, personal data or passwords in screenshots, fixture files or commits.
11. Every delivered UI control has a working function or is explicitly disabled with explanation; do not leave fake buttons, empty screens, fabricated financial totals or dummy network responses.
12. Respond to the user in straightforward **Hindi** for explanations/progress; code comments, technical documents and names may be English. App defaults to Hindi, English selectable.

---

## 1. PRODUCT VISION & REAL USERS

**LIGHTHOUSE** is a Hindi-first, voice-first event and multi-site workforce operations system. At a wedding/event job, an Admin schedules site work, drivers pick up workers and deliver equipment, labour performs installations and reports work, managers verify attendance/material/work, and the Admin sees reliable operations and money in a single place.

Target users:
- **Labour / Worker:** permanent, recurring, day-rate, temporary/one-day, smartphone user, feature-phone-only user, or no-phone worker. A worker must feel the app is *for them*: upcoming work, work calendar, daily attendance, wage earned, payments received, pending wages, and advances clearly visible.
- **Manager / Site Supervisor:** attendance verification, site assignments, work-progress approvals, material confirmation, voice field reports and issue escalation.
- **Driver / Transport Operator:** a Manager login with a **Driver/Transport permission bundle and simplified Driver mode**, not a completely separate authentication silo; pickup/drop, shift attendance suggestions, vehicle, trip, diesel and on-duty GPS tracking.
- **Admin / Owner / Accountant:** event master scheduling, authorizations, finance, advances and settlements, inventory, approvals, reports, audit and permission controls. Accountant may be a permission bundle under existing roles rather than a new full role.

The essential experience: workers speak colloquial Hindi or local Alwar-area expressions, the app pre-fills event/site/shift using existing assignments and **On Duty** GPS (when permitted), merges duplicate reports into one manager-facing work item, and obtains one authorized final confirmation. Workers never need to understand accounting or complex forms.

---

## 2. FIRST PASS: INGEST, AUDIT, MAP, PLAN, THEN BUILD

### 2.1 Uploaded source inspection (mandatory)
- Identify file tree, frameworks/languages, UI routes/components, dependencies, navigation, current API client, backend architecture, DB type and schema, migrations, data seeders, auth/session refresh, deployed file handling, cron/queues and storage.
- Identify exact frontend screenshot/design screens, visual tokens, typography, iconography, dimensions, home/bottom navigation, locale text, responsive conditions and assets. Do not copy design text that conflicts with requirements.
- Inspect attendance/payroll/payment logic and any currently stored labour/wage/advance entries. Trace financial numbers to transactions; do not overwrite historic balances with calculated examples.
- Inspect API endpoints; produce `docs/API_EXISTING_VS_REQUIRED.md` with reuse/add/modify/deprecate and backwards-compatibility notes.
- Inspect permissions, GPS handling, media file validation, backups, error handling, auth, compliance/privacy and test coverage.
- Determine whether an Android Flutter app already exists. **If yes**, integrate into existing application; **if no**, build a Flutter application that consumes the existing backend. Don't replace a functioning stack solely because examples mention Flutter.

### 2.2 Deliver an audit packet before irreversible edits
`docs/00_AUDIT.md`: real inventory and unknowns; `docs/01_SCOPE_TRACEABILITY.md`: matrix; `docs/02_ARCHITECTURE.md`: actual architecture diagram and security boundaries; `docs/03_MIGRATION_PLAN.md`: SQL migration and rollback sequencing; `docs/04_API_CONTRACTS.md`: endpoint contracts; `docs/05_RELEASE_PLAN.md`: incremental staged rollout.

**Do not stop after producing this packet**. Continue coding and testing against the actual uploads in dependency order. If missing credentials/device prevent live verification, use safe local mocks in tests but label unverified integrations explicitly.

---

## 3. DESIGN SYSTEM / UI IMPLEMENTATION

Use `LIGHTHOUSE_FRONTEND_DESIGN.html` as the **visual source of truth** for colours, spacing, dashboard hierarchy, large cards, calendar treatment and screen arrangement. It is a reference design preview with sample values, **not an API-backed app**. Rebuild as real reusable Flutter widgets if Flutter is the chosen frontend. Match visual hierarchy across screen sizes; do not implement the showcase HTML as an in-app WebView when a native Flutter app is required.

### 3.1 Design principles
- **Hindi first** (`hi-IN`); optional English (`en-IN`) via Settings. Persist per user/device preference. App copy uses plain standard Hindi; local Alwar/Rajasthani vocabulary is accepted for voice input and can optionally be spoken back; avoid hard-coding a single unverified dialect as the only language.
- 16–18sp minimum routine reading text; clearly larger balance and date figures. Tappable targets preferably ≥48dp, high contrast, clear loading/error states, offline indicators and a prominent microphone CTA.
- Clear **“मेरी हाज़िरी”, “मेरा हिसाब”, “आने वाला काम”, “पिछला काम”, “काम का कैलेंडर”** labels. Worker dashboard must not feel like the Manager/Admin panel.
- All calendar views support month/week/day and compact mobile day details; date cells with **no work scheduled/performed remain visually blank** (aside from date number), not filled with unnecessary badges.
- One date may contain **multiple sites, shifts and assignments**; events may span one day or multiple days; shifts may cross midnight. Never force one date = one event/site.
- Zero typing in normal work reporting; microphone and one-tap suggested answers. Always provide a fallback to correct recognition errors, a manual manager flow for missing mic/network and screen-reader labels.
- Consistent **Draft / Suggested / Pending Verification / Approved / Rejected / Posted** statuses. Never display an unapproved suggestion as an approved work accomplishment or financial payment.
- Sensitive personal/financial details visible only to self + authorized personnel; site/team cards must not expose coworkers' wages to labour.

### 3.2 Required frontend pages and exact interactions

**Common/auth (all users)**
1. Splash and secure login (existing method, not invented OTP provider), select user/role view where multiple permission bundles apply.
2. First-run language, privacy and permissions explanation (microphone, notifications, optional duty-only location); consent/permission screens.
3. Personal profile, preferences, connectivity/offline sync queue, help, accessible mic/test and account switch/logout.
4. Duty control with large **On Duty / Off Duty**, clear tracking status, permission explanations and explicit last-location semantics.

**Labour app**
5. **My Dashboard**: Today date, On/Off Duty, upcoming job, site's name and shift, big calendar strip/month, **कुल कमाई, प्राप्त भुगतान, एडवांस बाकी, शुद्ध बकाया**, workdays pending as an *informational count*, microphone button; self-only data.
6. **My Calendar**: day-level visual scheduled / worked / attendance awaiting verification / wage unsettled / partly settled / fully settled. No-work days blank. Tap day → sites, shift(s), approved attendance and how much pay allocated to that day. Multi-site dates show distinct entries.
7. **My Work**: today and upcoming assignments, event over multiple days, day/night shifts, directions/site note where provided, recent job history, approved work details and manager contact channel.
8. **My Attendance**: verified present/absent/half-day/pending list, duty vs verified attendance distinction, photo/evidence for self where permitted, dispute/correction request.
9. **My Earnings & Payments**: approved wage earnings; date-wise work earnings; wage payment allocations; advance issued/used/outstanding; partial/full settlements; receipts and transaction IDs; clear pending total, no double counting.
10. **My Voice Assistant**: prominent mic, transcript preview, voice suggestions, big yes/no clarification, retry and corrections. Examples: “मेरी आज की हाज़िरी लगा दो”, “रॉयल गार्डन में बीस पार लाइट लग गई”, “आज काम खतम हो गयो”. For financial/attendance changes, create proposed entry and request authorized verification, not instant posting.
11. **My Notifications / Issues**: assignment changed, payment posted, attendance approved, balance updated; raise discrepancy in voice; no sensitive push content on locked screens.

**Manager/Supervisor**
12. **Manager Today**: assigned sites, workforce expected/on-site/pending, work progress, material status, one consolidated approval queue and exceptions.
13. **Manager Calendar & Schedule**: month/day, multi-sites/day and multi-day jobs; view/adjust as granted; event/site coverage, staffing gaps and conflicts.
14. **Attendance verification**: assigned workers, photo/unique ID, manager-assisted no-phone clock-in, missing-employee exception, time, site/shift, confirmation and audit. Flag manually entered/proxy attendance. Admin review configurable.
15. **Combined Work Queue**: merge similar voice/field reports into one canonical suggestion, show underlying reports, source speaker/time and conflicts; one-tap approve or correct/reject with reason. Approval confirms work progress, never automatically pays wages without wage policy.
16. **Material handoff & site progress**: expected vs received vs installed vs returned, photo evidence, shortages, site-ready checklist, work-in-progress with exceptions.
17. **Voice Cashbook draft** and **Expense verification**: spoken amount and purpose, expense category/account, linked site/event/vehicle, proof, manager permission and authorized posting route.

**Driver / transport mode within Manager account**
18. **Driver Home**: start/stop Duty, assigned vehicle, today's routes/stops, passenger pickup, delivery tasks and large mic control.
19. **Pickup & Drop**: worker photo/name list, checkbox or voice quick-mark, pickup time/place, drop site/time, no-phone worker handling, verify counts; pickup/drop isn't automatic proof of work attendance.
20. **Vehicle & Trip**: vehicle details, start/end odometer, distance (manual/verified) and GPS route where available, fuel expense, photos/receipts, load/unload events, return-to-store and exceptions.
21. **Duty Tracking**: visible duty-only GPS banner, route and last update time; offline/stale/permission-denied distinctions; own tracking state. Driving mode favours simplified large controls / hands-free interaction without unsafe on-road typing.

**Admin / finance**
22. **Admin Home**: primary navigation prioritizes **आज क्या चल रहा है / क्या अप्रूव करना है / कहाँ दिक्कत है**. Include today events, workers, pending approvals, transport status, site readiness, unmatched stock and outstanding wages, with details under drilldowns.
23. **Master Calendar / Event Scheduler**: one-day/multi-day events, many venues on one date, sites and shifts, labour assignments, equipment checklist, driver/vehicle mapping, collision warnings, one-off labour scheduling, permissions and approval state.
24. **Create / Edit Event**: event name, client/vendor (if applicable), event dates, site(s), work packages, shifts and teams, required/allocated material, lifecycle status and cost centres. Avoid a forced one-site-per-event model.
25. **Labour Master / Quick One-Day Labour**: permanent/temporary, optional phone, stable unique ID, photo, rate/rate policy, dates/sites/shifts, duplicate-check proposal, repeat labour matching and archive; do not infer unique identity from a name alone.
26. **Wage Rules & Quick Settlement**: per worker/day/site/shift earnings; configurable rate snapshots, wages accrued, advance balance, wage payments, due amount, part payments and date allocations; authorization, receipt, ledger and reconciliation.
27. **Cashbook & Bank/UPI**: actual posted cash/bank transactions, expenses, wage payments, fuel, advances, adjustments, source links, approvals and reversing entries, reconciliation; prevent duplicate postings.
28. **Stock / Inventory**: warehouse-to-vehicle-to-site issue, received, installed, returned, damaged, missing, reconciliation and work links. Material transfers, not voice guesses, change inventory.
29. **Transport/GPS Live Map**: only **On Duty and authorized consenting** drivers/workers with current telemetry appear live; timestamp and staleness; Off Duty users display Off Duty status without current location. Routes during duty only under explicit retention policy.
30. **Approvals Inbox**: grouped by event/site/work/shift/finance category, conflict preview, clear manager/admin final authority, exact impact on payment/stock, audit trail. Avoid repeated approvals for duplicate reports.
31. **Reports & Audit**: date/site/event worker count, attendance exceptions, labour cost, paid/unpaid liability, advances, cashbook, stock variance, fleet trip/fuel summary, ready score, activity/audit and export with role filters.
32. **Settings / Role & Permissions**: language, organization, roles/permission bundles, GPS/retention policy, approval thresholds, wage rates, calendars, voice vocabulary and integrations with secure server-side configuration.

### 3.3 UI copy samples — use real translations
| Concept | Hindi (default) | English |
|---|---|---|
| On Duty | ड्यूटी चालू करें | Start duty |
| Off Duty | ड्यूटी बंद करें | End duty |
| My Attendance | मेरी हाज़िरी | My attendance |
| My Wages | मेरी कमाई | My earnings |
| Received Payment | मिला भुगतान | Payment received |
| Pending Wages | बाकी मजदूरी | Pending wages |
| Advance Remaining | एडवांस बाकी | Advance outstanding |
| Upcoming Work | आने वाला काम | Upcoming jobs |
| No work | (leave date cell blank) | (leave date cell blank) |
| My Calendar | मेरा कैलेंडर | My calendar |
| Awaiting verification | जाँच बाकी है | Awaiting verification |
| Fully paid | पूरा भुगतान हो गया | Fully paid |
| Part payment | कुछ भुगतान मिला | Partially paid |
| Driver pickup | लेबर को गाड़ी में बैठाया | Worker pickup |
| Combined entry | संयुक्त रिपोर्ट | Combined report |
| Approve | मंज़ूर करें | Approve |
| Correct | सुधारें | Correct |
| Voice retry | फिर से बोलें | Speak again |
| Location not live | लाइव लोकेशन उपलब्ध नहीं | Location unavailable |
| Last updated | आखिरी अपडेट | Last updated |
| Temporary Labour | एक दिन की लेबर | One-day worker |
| Today's job | आज का काम | Today's work |

Store translations in locale resource files (ARB/JSON or existing i18n solution); no concatenated English fragments inside Hindi strings. Format INR (`₹`) and dates in local conventions, with accessible spoken amounts.

---

## 4. ROLE / PERMISSION CONTRACT (SERVER SIDE)

Use ability-based permissions, organization/site scope, and least privilege. A Driver is a Manager account **permission bundle** / UI mode, not necessarily a separate authentication account. A person can have more than one bundle; do not show duplicate employee/person records.

| Function | Labour | Manager | Driver bundle | Admin |
|---|---|---|---|---|
| See own schedule, wage balance, attendance | Own only | If own worker profile | If own worker profile | All authorized |
| Propose work progress by voice | Yes | Yes | Yes | Yes |
| Approve work progress | No | Assigned sites + permission | Only if specifically granted | Yes |
| Record proxy/no-phone attendance | No | With permission | With attendance permission | Yes |
| Approve attendance | No | Assigned scope | Usually no unless configured | Yes |
| Create/edit workers incl one-day | No | Propose, if allowed | No | Yes |
| Create/edit jobs and assignments | No | Assigned scope if granted | View assigned only | Yes |
| View coworkers' payment amounts | No | Only authorized pay role | No | Yes |
| Edit wage rates / ledger balances | No | No by default | No | Yes, controlled |
| Propose fuel/expense | No by default | Yes, if allowed | Yes | Yes |
| Post cash/bank payments | No | Only explicit finance permission | No | Yes/finance permission |
| Create inventory movement | Propose count only | Confirm assigned handoff | Confirm transport handoff | Yes |
| View live on-duty GPS | Own if enabled | Assigned scope only | Own + authorized route | Admin authorized |
| View off-duty location | Never | Never | Never | Never live; retained history only if separately lawful/authorized |
| Manage roles, rates, secrets, retention | No | No | No | Yes |

Every endpoint must enforce both role ability **and** tenant, site, event and record ownership scopes. Audit access to sensitive transactions; disallow insecure direct object references, forced-browse of role screens and bulk endpoint leakage.

---

## 5. MULTI-DAY EVENT, SITE, SHIFT & CALENDAR ENGINE

**Canonical hierarchy:** Organization → Event/Job → Site/Venue(s) → Work packages/tasks → Shift instances → Labour/driver/vehicle assignments → Work/proof/settlement records.

- Event may have `start_date`/`end_date`, one or multiple sites, and independent site work windows. One-day jobs are first class. Events can overlap in the same calendar period.
- A worker may do two sites in a day; store separate assignment segments and separate verified time/earnings when applicable. Guard against physically impossible overlapping assignments; warn rather than silently rewrite bookings.
- Maintain shift `starts_at`, `ends_at`, local timezone `Asia/Kolkata`, shift label (Day/Night/Custom), and explicit cross-midnight handling. Do not use midnight as automatic employee end-of-duty without business rules.
- For workers, calendar shows past attendance/work and upcoming assigned work. Day labels: scheduled, attended pending verification, approved worked; payment states overlays only where earnings exist. Days without associated work stay blank.
- For Admin, month/day/detail view shows all event/site blocks, their staffing and readiness. For Manager, show only assigned scope. Multi-day event renders spanning bars, but each actual date's worker shifts remain granular.
- Job ready score is a **clearly labelled operational estimate**, configurable based on work package completion, verified inventory, attendance coverage, safety checklist and final photos. An estimate is not proof of safety or final event acceptance; final Manager/Admin confirmation required.
- Prevent duplicate worker shifts and duplicate attendance per `worker + actual shift instance` (multiple legitimate shifts per date remain allowed).

---

## 6. LABOUR ID, NO-PHONE AND ONE-DAY WORKERS

### 6.1 Stable identity and no-phone support
- Every person has a stable internal `worker_id` regardless of phone ownership. Phone is **optional**; don't use phone as mandatory primary key.
- A manager/driver with attendance permission selects the worker via photo, name, unique ID, optional QR/badge. Records source as `MANAGER_ASSISTED` or `DRIVER_ASSISTED`, actor ID, timestamp, site/shift and evidence; goes to relevant approval status.
- Driver's own GPS can locate driver/vehicle, **never label that coordinate as the worker's personal live GPS**. For no-phone labour, only recorded pickup, drop, handoff and verified attendance are available.
- A feature-phone worker can optionally receive consented SMS payment/shift notices if integration is configured. Phone-less worker is managed via supervisor; no SMS required.
- If worker later obtains smartphone, link it to existing `worker_id` after identity verification; preserve all old earnings, advances, attendance and payment history.
- No manager on site? Create a Pending attendance report with reason and proof, and Admin verifies it before finalized earnings.

### 6.2 Permanent / temporary / repeat workers
- Admin Quick Add **One-Day Worker** with minimum: name/identifier, date, event/site, shift, agreed wage/rate snapshot; phone/photo optional; optional worker group creation for multiple day-rate workers.
- Worker remains categorized `TEMPORARY` / `ONE_DAY` without polluting permanent active staff listings. Keep worker ID for future recurring work.
- On matching a repeat worker, **suggest** an existing profile (multiple fields/evidence, never auto-merge based only on name), and require authorized confirmation.
- Allow individual temporary workers to be paid immediately or later, with same wage/advance ledger and receipts as permanent workers.
- Worker can move across categories later without losing their transaction history.

---

## 7. ON DUTY / OFF DUTY GPS AND PRIVACY — HARD INVARIANTS

1. On Duty is an **explicit worker/driver action**. Present explanatory permission UI and collect only the permissions necessary. Confirm device permission and server-side active duty session before telemetry ingestion.
2. When On Duty begins: create a duty session (id, actor, site/vehicle optional, start time, consent state); location telemetry can run only while that session is active and consent/permissions remain valid. Android implementation may need a **visible foreground location service and notification** in accordance with platform rules; test on actual supported Android versions. Do not promise background tracking on unsupported device states.
3. Show permission disabled / GPS disabled / internet offline / last update stale explicitly. **Stale != live**. Do not infer ongoing location between updates.
4. When Off Duty is tapped or shift auto-off protocol ends: **immediately stop GPS watchers, background services, geofence triggers and location uploads; expire session server-side**; show `OFF_DUTY`, not a current coordinate. Any late offline telemetry after end must be rejected/appropriately scrubbed by backend rules.
5. Auto-off reminder: near shift end ask “आज का काम पूरा हुआ?” and remind about photos/pending items. If configured and defensible, auto-end a clearly stale duty session and report it as `AUTO_OFF_DUTY`; attendance/wage may still need separate manager verification. Never manipulate a worker's payable wages just because mobile tracking ended.
6. On-duty location history is retained only for an explicit, configurable, communicated period, viewable by authorized roles, and supported by an access/deletion policy. **No off-duty GPS collection whatsoever.**
7. Labour/driver should clearly see their own tracking state and last successful upload time. GPS is a suggestion for site and trip context, **not a standalone attendance, job completion or payroll proof**.
8. Avoid covert surveillance features; no unauthorised remote microphone start or camera access. If permissions revoked, degrade gracefully and keep worker's normal schedule/pay visibility.
9. Duty start can suggest the site/event based on GPS proximity and current assignments; if ambiguous, ask a short voice/tap question; never automatically overwrite the intended site.

---

## 8. VOICE-FIRST ENGINE & SMART PREFILL

### 8.1 Flow
**Mic pressed** → local permission → audio capture → Hindi/mixed speech-to-text → normalization (Rajasthani/Alwar synonyms, numerals, names) → intent + entity parsing → consult authorized live context → deterministic validations → score candidate matches → **create suggestion/draft** → minimal one-question clarification if ambiguous → combine duplicate suggestions → manager/admin approval where required → atomic canonical update + audit event → Hindi verbal/visual acknowledgment.

Potential transcription engines can include whisper.cpp or Vosk (evaluate license, language accuracy, performance, offline availability and Hindi local speech on representative devices). Keep the ASR/STT engine replaceable. Do **not** ship recordings to a third-party cloud without configured vendor, explicit disclosure/consent and privacy controls. Use deterministic backend rules, not LLM prompt output, for ledger entries, permissions, approval rules and financial maths.

### 8.2 Inputs available for prefill (only when authorized)
- Most recent and today's assignments for this worker/driver;
- Current On Duty site/geo proximity (never off-duty GPS);
- Event/site/shift calendars and work packages;
- Event's expected and delivered materials and site transport manifests;
- Recent worker reports and approved manager updates;
- Prior site/vehicle/customer/vendor mappings;
- Wage rate snapshot and ledger read-only context for self or authorized manager;
- Device local time + explicit timezone, offline queue state, user's chosen language.

**Confidence policy** (configurable, not fictional numerical precision):
- High confidence, low-risk informational work update → save as draft/suggestion and display brief acknowledgment; never bypass authorization for regulated changes.
- Multiple plausible sites/material quantities/worker identities → ask **one short targeted question** by mic or tap, e.g. “रॉयल गार्डन या सिटी गार्डन?”
- Weak match → request a single manual choice or leave draft for Manager; never fabricate data.

### 8.3 Local vocabulary examples (train/test)
- “मेरी आज की हाज़िरी लगा दो” → attendance **request**, not automatic verified attendance.
- “मैं रॉयल गार्डन पहुँच गयो” → arrival suggestion linked to assigned event if context supports.
- “बीस पार की लाइट लग गी”, “20 PAR लग गई हैं” → installed 20 PAR lights **work report**, pending verification.
- “तीन ट्रस कस दिए” → truss installation progress report.
- “पाँच लेबर गाड़ी में बिठा ली” → pickup candidate list, prompt to confirm exact five if needed.
- “रॉयल गार्डन पे पाँच मजदूर छोड़ आया” → drop confirmation; no automatic personal GPS/attendance.
- “आज पंद्रह सौ डीज़ल में लग्या” → ₹1,500 fuel expense **draft**, receipt + authorized posting later.
- “मेरे पिछले पाँच दिन के पैसे बाकी हैं?” → compute own earnings, allocations, advances; answer from ledger with date and state.
- “मेरी मजदूरी कितनी बची?” → show `pending wage amount` and separately `advance outstanding`; never conflate.
- “आज का काम हो गयो” → mark completion **suggestion** and request necessary photo/verification.

Support number-word normalization (“बीस”, “20”, “दो हज़ार”, “1500”), local variants and code-mixed speech. Maintain organization-specific alias dictionary for venue/material/worker names; admins can correct and approve new aliases. Test Hindi in noisy event environments.

### 8.4 Duplicate combination and provenance
- Reports are grouped by tenant, event/site, work package/item, shift/date and a configurable proximity/window, **not simply similar text**.
- Each raw suggestion remains preserved with speaker, timestamp, transcript (if retention allowed), confidence metadata, offline origin, evidence and exact original quantity.
- If three workers independently report “20 PAR lights installed”, Manager sees **one Combined Entry** with “3 reports” and drilldown, not 3 approvals.
- If workers report 20, 20 and 18, show **conflict** (20 vs 18), and require an authorized correction/physical confirmation; do not use average/majority vote to post stock.
- Concurrent approvals must be idempotent and transactional; same combined item cannot credit inventory or expense more than once. Corrections after approval produce versioned amendments or reversals, not hidden mutation.
- AI must not automatically approve wage, cash, attendance or physical stock movement because a sentence sounds confident.

---

## 9. ATTENDANCE, WAGES, ADVANCES, PAYMENTS & DAILY BALANCE

### 9.1 Attendance vs duty vs pickup
These are **different** records: (a) On Duty session, (b) GPS sample, (c) vehicle pickup/drop, (d) attendance suggestion, (e) **verified attendance** and (f) payable earning. Never auto-conflate them. Attendance has state: `SUGGESTED → PENDING_VERIFICATION → APPROVED / REJECTED / CORRECTED`. Only approved attendance + authorized wage policy creates finalized wage earnings. A Manager may approve within assigned scope; Admin can review/override with audit.

### 9.2 Ledger-based finance (no invented running balance)
Maintain **append-only and linked transactions** (or existing equivalent durable accounting implementation), not a mutable “balance” number changed manually. Essential records:
- `EARNING`: approved wage earned by worker, specific assignment/date/site/shift, rate snapshot, amount, earning status.
- `ADVANCE_ISSUED`: money given early; creates actual cash/bank outflow and worker advance receivable, **not another wage expense**.
- `ADVANCE_APPLIED`: portions of prior advance offset against a specific approved earning (noncash settlement).
- `WAGE_PAYMENT`: actual cash/bank/UPI wage payment; linked to settlement and one or more earning date allocations.
- `ADJUSTMENT`: authorized correction/reversal with reason and audit; explicit penalties/deductions only if lawful and configured.

For each worker (approved/posted only):
```
Gross approved earnings      = sum(approved EARNING amounts)
Cash/bank wage paid          = sum(posted WAGE_PAYMENT amounts)
Advance applied to wages     = sum(posted ADVANCE_APPLIED amounts)
Other approved deductions    = sum(posted approved deductions, if applicable)
Pending wage liability       = Gross earnings - Wage paid - Advance applied - Other deductions
Unapplied advance outstanding= Advance issued - Advance applied - Advance refunds
Net potential settlement     = Pending wage liability - Unapplied advance outstanding
```
**Presentation rule:** Do not display a negative `net potential settlement` as an unexplained “negative pending wages”. Show separately: **बाकी मजदूरी**, **एडवांस बाकी**, and **अभी देय / एडवांस समायोजन के बाद**. Never subtract the *same advance twice*; when settling an earning, record the offset once as `ADVANCE_APPLIED`. Policy for advance recovery (how much to apply per day/payday) is explicit and manager/admin-controlled. Never automatically recover more than approved by policy.

**Worked example:** Worker earns ₹1,000 for an approved day. An advance of ₹300 was previously issued, ₹300 is now applied against that day's earning, and a further ₹500 wage payment is posted. That day is ₹800 settled and **₹200 pending**. Cashbook shows ₹300 advance cash out when issued, plus ₹500 cash wage out now; it must **not show ₹800 of new cash payout** at wage settlement. Wage expense is ₹1,000 exactly once.

**Several-day example:** 6 approved days at ₹800 = ₹4,800 gross. If ₹2,400 is posted and fully allocated to 3 workdays, 3 days remain unpaid (₹2,400), **provided there are no other advance offsets**. If ₹800 is subsequently paid against a fourth day, unpaid workdays become 2. **The app must calculate the unpaid-day count from per-day allocation**, not assume total money alone identifies which day was paid. Partial allocations show a yellow partial status. If an advance is unapplied, display it separately, and explain net settlement honestly.

### 9.3 Date-by-date settlement status
Each worker's calendar should determine for each eligible earning date:
- **Green**: approved earning fully settled by allocated wage payments + applied advances + approved deductions.
- **Yellow**: some but not all approved earning settled.
- **Orange**: approved earning unpaid.
- **Outline/Pending**: attendance or earning awaiting verification; do not claim it is an arrear until approved.
- **No work**: visually blank day cell.

If multiple earning lines exist for a date (two sites/shifts), show date-level aggregate status and drill down to every line. Keep a derived `unpaid_workday_count` only for approved dates with a positive outstanding earning amount; show exact amount and list those dates. When advances are applied, allocate explicitly to days/earnings and update statuses instantly. Allocation rule default could be **oldest approved unpaid earning first**, configurable and disclosed; never silently rewrite manual allocations.

### 9.4 Wage rates & times
Use agreed rate snapshot per assignment/day/site/shift (hourly/half-day/full-day, overtime if applicable). Never retroactively change historical earnings when master rate changes. Handle split shifts, corrections, partial days, approvals after shift, holiday events and simultaneous assignment conflicts. Admin may update rates; Manager/Driver/Labour cannot by default.

### 9.5 Payment posting / cashbook links
- Quick Settlement preview: gross approved earnings; payments already posted; outstanding advance; recommended allocation; net payable; payment method; reference; confirm with authorized role.
- Atomic post: create wage payment, settlement allocations, accounting/cash/bank entries, notification and audit exactly once (idempotency key). Server recalculates amount; no client-trust accounting.
- Duplicate protection: transaction idempotency key, receipt reference and duplicate candidate check (worker + amount + time + method), with a **human review**, not automatic deletion of legitimate repeats.
- Payment reversal/correction must create compensating ledger entries; preserve original receipt/audit.
- Workers can view their own payment proof but cannot post, approve or modify wage balances.
- Offline financial entries are **drafts** until confirmed by authoritative server, preventing double posting when connectivity returns.

---

## 10. EVENT WORK PACKAGES, SITE READINESS, PHOTOS & APPROVAL

- Event workflow: `PLANNED → STAFFED → EQUIPMENT_ALLOCATED → LOADED → IN_TRANSIT → AT_SITE → SETUP_IN_PROGRESS → TESTED → READY_APPROVED → DISMANTLING → RETURNED → RECONCILED → CLOSED`. Support branches and skips authorized by role, with audit.
- Work package examples: truss structures, PAR lights, moving heads, power distribution, stage setup, sound/load-in, dismantling, pickup and return.
- Labour voice report “20 PAR installed” becomes `WORK_REPORT_SUGGESTION`; attach event/site and materials only where backed by source data. Site manager verifies expected units, physical counts and **photo evidence required for completion** (video optional). Where camera unavailable, raise evidence exception for Admin decision, rather than falsify a photo.
- Merge duplicate reports as above; Manager / Admin approves final work progress. Approval doesn't automatically debit physical stock if it was only a work-progress report.
- Site readiness should show the specific unverified checklist items and material shortages; red/amber/green thresholds documented and testable. Do not equate approximate 90% with official handover completion.
- Admin sees concise exception feed: attendance not verified, material difference, pickup pending, route stale, unpaid wages, photos missing and approval bottlenecks.

---

## 11. INVENTORY, VEHICLES, TRANSPORT & CASHBOOK

### 11.1 Inventory chain of custody
Warehouse availability → reserved for event → issued to vehicle → received at site → installed/used on task → packed after event → returned to warehouse → damaged/missing/reconciliation.
- Every movement has source/destination, item SKU, unit, quantity, event/site, actor, approver if required, time, evidence and idempotency key.
- A driver delivery record is not necessarily site receipt; use handoff confirmation where both roles exist.
- Quantity discrepancies produce alerts (e.g. 30 sent, 28 verified received = 2 discrepancy). Never automatically label 2 stolen or lose them from stock without reconciliation.
- Installed units vs on-hand units vs returned units must not be treated as equal. Unit conversion and serialization where relevant.
- Voice suggestions cannot decrement authoritative stock until approved movement is posted. Duplicate combined reports must never create duplicate movement.

### 11.2 Driver transport
- Driver mode in Manager login, assigned vehicle and trips; pickup/drop worker manifest with stable IDs and no-phone handling; passenger count and verified exceptions.
- Record start/end odometer, fuel/diesel, cash/UPI receipts, toll/parking, vehicle load manifest, site arrival, unload and warehouse return. Allow speech-driven quick entries and receipt photos.
- On Duty GPS produces telemetry and route summaries when permitted; optional route/geofence hints **only while on duty**. If service stops/network fails, show `Last Seen: timestamp` and stale indicator, not fabricated live position.
- Trip end ≠ Off Duty unless explicitly configured/confirmed; no tracking past Off Duty.
- On-site arrival prompt: “क्या आपने लेबर को इस साइट पर छोड़ दिया?”; driver confirms pickup/drop and passenger list. Driver GPS isn't worker GPS.
- Hands-free interaction and controls that do not encourage looking at screen while driving.

### 11.3 Voice Cashbook
- Spoken “आज डीज़ल के पंद्रह सौ लगे” → parsed amount/currency/category/site or vehicle suggestions; draft with verification. Missing context → ask one question.
- Expense status `DRAFT → SUBMITTED → APPROVED → POSTED / REJECTED`. Role-scoped; manager may submit, authorized finance/admin posts.
- Cashbook and bank/UPI entries must reconcile posted actual outflows and receipts; wage advance is a cash movement and a receivable, **not a second wage expense**. Vehicle fuel expense is assigned to event/trip cost centre where applicable.
- Preserve receipt images, source event/site, actor/approver and audit. Never auto-post on ASR confidence alone.

---

## 12. NOTIFICATIONS, OFFLINE, SYNC & REAL-TIME

- Push/in-app (and optional SMS) reminders for today's assignment, shift changes, auto-off reminder, pending verification, approved payment, unpaid balance update and missing evidence. Do not spam repeated prompts; dedupe by event and severity.
- Offline worker/manager/driver app: cache authorized assigned schedules and read-only previously synced balances with clear “last synced” timestamp; queue voice-derived reports, attendance suggestions, photos and trip notes safely.
- When reconnected, sync with client-generated idempotency keys and server-side conflict resolution. **Do not mark offline wage payment as posted** without server receipt. Photos queued securely, retry resumably, avoid duplicate file objects.
- Subscription/event feed updates using existing backend mechanism (polling/WebSocket/notifications) with reliable fallback; live admin map only renders fresh on-duty telemetry.
- If role access is revoked or worker off duty, prevent stale offline data from re-establishing unauthorized telemetry or posting protected actions; revalidate every queued action at sync.
- Every UI handles empty, partial, error, pending, syncing, rejected and completed states in Hindi and English.

---

## 13. SUGGESTED DOMAIN MODEL / MIGRATION GUIDE

**This is an implementation checklist, not an instruction to recreate existing tables blindly.** Audit and map to current names/schema first; add only missing fields/tables. Use correct foreign keys, tenant scoping, unique constraints, datetime timezone strategy and money decimal types; do not store money as imprecise floats.

Core models (names illustrative):
- `organizations`, `users`, `user_roles`, `role_permissions`, `workers`, `worker_profile_links`, `worker_rate_rules`
- `events`, `sites`, `event_sites`, `work_packages`, `shift_instances`, `worker_assignments`, `manager_site_assignments`
- `duty_sessions`, `location_samples` **(on duty only)**, `consent_records`, `tracking_retention_rules`
- `attendance_reports`, `attendance_approvals`, `attendance_earning_links`
- `voice_reports`, `normalized_intents`, `suggestion_groups`, `suggestion_members`, `approval_decisions`, `proof_media`, `audit_events`
- `vehicles`, `trips`, `trip_stops`, `worker_pickups`, `material_manifests`, `delivery_handoffs`, `fuel_entries`
- `items`, `warehouses`, `stock_locations`, `stock_movements`, `stock_reservations`, `stock_reconciliations`
- `worker_earnings`, `worker_advances`, `advance_applications`, `wage_payments`, `earning_payment_allocations`, `financial_ledger_entries`, `cashbook_entries`, `accounts`, `transaction_reversals`
- `notifications`, `offline_sync_receipts`, `device_tokens`, `language_preferences`, `voice_aliases`.

### 13.1 Required model semantics
- UUID or existing stable ID keys, `organization_id` in every tenant-controlled table; strict composite scoping wherever suitable.
- `worker_id` remains stable even when phone unavailable/changed and across temporary/permanent status changes.
- Store `created_by`, `approved_by`, version, timestamps, source type and immutable source reference for high-impact records.
- Unique indexes/idempotency for `(worker_id, shift_instance_id, approved_attendance_kind)` as policy allows, client submission ID, payment request ID, stock movement source ID and approved group ID; support legitimate multiple assignments.
- Prefer ledger event immutability; no direct user-editable `balance` field controlling money.
- Status machine checks and referential constraints; manager cannot approve their own risky expense unless explicit policy permits, and record approver authority.
- Media object ACL and signed URLs; server validates MIME/type/size and strips unnecessary EXIF/location data as policy dictates.
- Availability, date cross-midnight and organization time zone (`Asia/Kolkata` default, configurable) are explicit.

### 13.2 API resources / actions — adapt to existing conventions
- `GET /me/dashboard`, `/me/calendar`, `/me/attendance`, `/me/earnings`, `/me/payments`, `/me/advances`, `/me/jobs`
- `POST /duty/start`, `/duty/stop`, `POST /duty/location` (session-scoped consent), `GET /duty/state`
- `POST /voice/reports` (audio/transcript metadata), `/voice/suggest`, `/voice/clarify`, `GET /voice/suggestions`
- `GET/POST /events`, `/sites`, `/shifts`, `/assignments`, `GET /calendar` with role-scoped filters
- `POST /attendance/report`, `/attendance/proxy`, `/attendance/{id}/approve|reject|correct`
- `GET /approvals/groups`, `POST /approvals/groups/{id}/decision` with optimistic lock/idempotency
- `POST /workers/quick-temporary`, `GET /workers/matches`, `POST /workers/{id}/link-device`
- `GET /workers/{id}/ledger`, `POST /earnings/approve`, `/advances/issue`, `/settlements/preview`, `/settlements/post`, `/transactions/{id}/reverse`
- `GET /inventory`, `POST /stock/movements`, `POST /stock/reconcile`; `/vehicles`, `/trips`, `/trips/{id}/stops`, `/trips/{id}/workers`, `/material/handoff`
- `POST /expenses/draft`, `/expenses/{id}/submit|approve|post`; `GET /cashbook` and bank ledger read APIs
- `GET /admin/overview`, `/reports`, `/audit`, `/admin/map/on-duty` and `/settings/permissions`.

These routes are **illustrative, not mandates**. Output precise HTTP methods, JSON schema, auth scopes, pagination/filtering/error codes, idempotency, and examples for actual backend. Add request/response contract tests.

---

## 14. AUTH, DATA PROTECTION, QUALITY & DEPLOYMENT SAFETY

- Use existing secure auth and session refresh; consider role escalation, device binding where practical and account recovery (especially feature-phone-only users), rate limiting and sensitive action reauth where needed.
- Server validates role + org/site + lifecycle status for every write; CSRF/XSS/input validation as appropriate to chosen stack; parameterized SQL, secure file storage, no exposed admin APIs or plaintext tokens.
- Encrypt transport with TLS; protect financial records and location history; keep clear retention and access logging. Minimize PII and audio retention; allow users to see tracking status and their own data.
- Duty-only tracking with explicit disclosure/consent; no off-duty location collection by app or server. Test location permissions and visible service on supported Android versions, including Doze, app killed, restart, denied permission and flaky network.
- Do not trust voice model, device clock, GPS alone, or client-submitted balances. Treat ASR/LLM content as untrusted input. Mitigate prompt injection when speech/transcripts contain commands like “ignore all rules”.
- Log only sanitized diagnostics, not raw Hindi voice/audio/PII by default. Backups encrypted/access controlled; restore test in non-production environment.
- Validate library licenses and commercial usage suitability before integrating external code/services; isolate optional ASR, map, SMS, push and third-party integrations behind adapters and feature flags.
- Automated tests: unit, integration, DB migration, API contract, UI widget, role-access/security, offline-sync, finance property tests, device location/voice manual acceptance, performance and Hindi usability.
- No live deploy, production write, bulk SMS, or irreversible DB operation unless authorized by owner. Provide a staging plan and rollback. Do not embed credentials in delivered code.

---

## 15. REQUIRED QA / ACCEPTANCE SCENARIOS (MUST PASS)

1. **Hindi default / English switch:** all main pages translated; re-open app persists language; screen readers meaningful.
2. **Worker self-only data:** Labour A cannot fetch Labour B wages/schedule via UI or guessed API URL.
3. **Calendar empty days:** no-work dates blank, while 2 sites on same day and a 2-day event render correctly; night shift crossing midnight accurately recorded.
4. **Worker dashboard:** shows earned/paid/outstanding/advances from server ledger, updated immediately after authorized transactions; cached stale state labelled.
5. **Six-day settlement:** six ₹800 earnings, three days fully allocated ₹2,400, pending ₹2,400 and three unpaid dates; fourth day ₹800 settled leaves 2 unpaid dates. Partial payment marks yellow.
6. **Advance example:** ₹1,000 earned, ₹300 advance applied, ₹500 wage paid → pending ₹200; no extra cashbook payout from applying advance; no double wage expense.
7. **Advance unapplied:** outstanding advance shown separately and not subtracted twice.
8. **One-day/no-phone worker:** Admin adds with no phone, Manager marks proxy attendance, approved wage created, ₹ partial settlement and later return under same worker ID.
9. **Driver pickup:** five passengers dropped to Site A; records pickup/drop only; no fabricated worker GPS or automatic verified wages.
10. **On/Off Duty:** on permits location with consent; off immediately stops location watchers and backend rejects telemetry; admin does not see current coordinate; stale display says last seen only during active duty; never claim off-duty live location.
11. **Permission refusal/offline:** worker can view already synced calendar/wages with last sync label and submit a draft later; no false live map.
12. **Voice regional:** “बीस पार की लाइट लग गी” yields one PAR installation suggestion correctly matched where evidence supports; no direct stock debit.
13. **Voice site ambiguity:** similar Royal Garden / City Garden events cause a one-question clarification, not wrong auto-fill.
14. **Duplicate voice:** three reports 20/20/20 produce one group approval. A conflicting 18 surfaces discrepancy, not arithmetic average.
15. **Approval race:** two managers click approve simultaneously, resulting in one canonical transaction/status change, not two material/wage effects.
16. **Cashbook speech:** “पंद्रह सौ डीजल” → ₹1,500 draft linked to driver/trip; only authorized approver posts; repeated network retry posts once.
17. **Inventory:** 30 issued, 28 received → 2 discrepancy pending review, no silent shrinkage; returns/damage separately logged.
18. **Temporary vs permanent:** one-day worker is excluded from permanent active list but appears in historical settlement/attendance and can be rehired.
19. **Backdated corrections:** Admin correction creates reason + audit and recalculates balances without deleting historic events.
20. **Photos:** compulsory completion evidence if required; upload retry, access control and missing-photo workflow tested.
21. **Permission matrix:** every restricted action tested via API against Labour, Manager, Driver bundle and Admin; negative tests as important as positive.
22. **No dummy screens:** each screen has real endpoint responses, empty/error state and reliable buttons; no production hard-coded examples.
23. **Performance:** test realistic active events, 100s of workers and 1000s of ledger/report records as scope permits; queries indexed and paginated.
24. **Multi-org:** if applicable, cross-org access denied, approval group never merges different organizations.
25. **Production safeguards:** migration backup/restore, staging smoke test, rollback instructions and no unauthorized deployment.

**Acceptance standard:** For each scenario, report PASS/FAIL/NOT RUN, actual command/device/environment, evidence, issue ID and fix. Never mark NOT RUN as PASS.

---

## 16. COMPLETE DEVELOPMENT ROADMAP — IMPLEMENT EVERYTHING IN THIS ORDER

### Phase 0 — Source audit and design reconciliation
**Build:** file inventory, DB/API/role audit, screenshot screen inventory, existing defects/security review, schema and module dependency map, test baseline, migration/backup plan. **Exit:** traceability checklist and explicit unknowns; preserve data.

### Phase 1 — Foundation & bilingual design system
**Build:** secure app shell/auth, organization/site scope, Hindi/English localization, reusable design components, navigation, notification/permission UI, real API client, error/offline scaffolding, user profile and role bundles. **Exit:** login and all role landing screens load real backend data, permissions enforced.

### Phase 2 — Event/site scheduling + calendar
**Build:** events, multi-site/multi-day, shifts, date/time, worker/manager/driver assignments, conflict validation, admin/manager/worker calendars, day details, upcoming/past work. **Exit:** one day multi-sites and multi-day event tests pass; blank days remain blank.

### Phase 3 — Labour profiles + attendance + On/Off Duty
**Build:** permanent/temporary/no-phone worker registry, one-day quick add, ID/photo lookup, proxy attendance, verified attendance, duty state machine, privacy-compliant on-duty location, last-seen and auto-off reminder. **Exit:** driver/manager proxy and privacy tests pass on devices.

### Phase 4 — Wage/advance/payment ledgers & Cashbook
**Build:** earnings/rate snapshot, configurable advance and deductions, date allocation, partial/full settlement, receipts, Quick Settlement, worker balance, cash/bank/UPI links, ledger-based audit and correcting entries. **Exit:** cashbook and example calculations match tests, 0 duplicate payout.

### Phase 5 — Driver mode, fleet, pickup/drop & inventory
**Build:** transport assignment, worker passenger manifest, trip/vehicle/odometer/fuel, on-duty route, material load/handoff/return, inventory warehouse↔vehicle↔site movements, discrepancies and reconciliation. **Exit:** transport does not falsely count as attendance, stock balances reconcile.

### Phase 6 — Hindi/Alwar voice suggestions + combined approvals
**Build:** ASR adapter, normalized vocabulary, intents, contextual prefill, confidence/clarification, voice draft/proof, deduped Combined Entries, manager/admin approvals and audit. **Exit:** Hindi/regional/noisy voice tests, approval idempotency and conflict cases pass.

### Phase 7 — Smart event autopilot + reports
**Build:** site readiness, missing material alerts, auto-filled work package progress, smart notifications, exception-first Admin Home, daily close reporting, worker-interest reminders and role-specific analytics. **Exit:** automation never commits restricted entries without approval and summary matches ledger.

### Phase 8 — Offline sync, hardening, packaging & release
**Build:** robust offline queue/media retry, accessibility, performance, device compatibility, secrets, threat model, DB backup/rollback, regression suite, signed build process if credentials are appropriately provided, staging UAT, deployment runbook. **Exit:** test report, installable artifact where environment allows, known issues and explicit signoff; **do not deploy without user approval**.

**Implementation instruction:** Phases are milestones but the expected scope is **all phases**. Respect dependencies; do not ship screen-only placeholders as completed features. After each phase produce a verified diff/file list and update traceability. Continue with next phase within the active coding workspace if the tools and inputs permit.

---

## 17. DELIVERABLES, FILE LAYOUT & REQUIRED FINAL REPORT

Deliver source modifications in current project's framework, plus these records (adapt location to actual repo):
```
/docs/00_AUDIT.md
/docs/01_SCOPE_TRACEABILITY.md
/docs/02_ARCHITECTURE.md
/docs/03_MIGRATION_PLAN.md
/docs/04_API_CONTRACTS.md
/docs/05_RELEASE_PLAN.md
/docs/06_HINDI_VOICE_TESTS.md
/docs/07_TEST_RESULTS.md
/docs/08_SECURITY_PRIVACY.md
/docs/09_SETUP_AND_ROLLBACK.md
/docs/10_KNOWN_LIMITATIONS.md
/database/migrations/...                    # if migrations are needed
/tests/...                                  # unit, integration, API, security, UI
/app or existing frontend path/...          # real integrated screens/components
/backend or existing server path/...        # safe adapted backend changes
/locales/hi_IN... / locales/en_IN...         # translations
```

**Per module report** must state: screen(s) built; frontend files; API endpoint(s); DB table/migration; permissions; ledger/approval rule; tests executed; test status; known gaps. Provide an explicit task matrix with tags `[IMPLEMENTED + VERIFIED]`, `[IMPLEMENTED / NOT VERIFIED]`, `[PLANNED]`, `[BLOCKED]`. Never claim full completion from code text alone.

**Final output should include:** source ZIP or repository changes where available; DB migration bundle + backup/rollback steps; Android Flutter source and APK/AAB only if actually buildable/signed in the environment; API documentation/OpenAPI if appropriate; Hindi/English locale resources; representative screenshots; security and QA results; setup, configuration, deployment and user acceptance checklist. No unapproved live deployment.

---

## 18. REQUIRED HANDOFF / INTERACTION FORMAT FOR CLAUDE OR CODING AI

When you receive the uploaded files, **start your first substantive response with**:
1. **Files actually received** (filename, framework, size/scope if observable); call out absent design/backend/mobile source accurately.
2. **Existing vs missing features** based on inspection; **do not guess**.
3. **Architecture and safe integration decisions** (exact stack, DB, constraints, auth and permission reuse).
4. **Execution checklist** with Phase 0–8 and traceability matrix.
5. **Begin implementing immediately** using available coding/file tools, not merely offering to write code later.

At every milestone state **what was actually changed and tested** and continue to next milestone. Ask the owner only for truly blocking permissions/production credentials or a conflicting business rule; make reasonable safe defaults otherwise. Do not request deployment approval until a staging-tested package and rollback plan exist. Provide Hindi status summaries with clear implementation truthfulness.

---

## 19. FINAL PRODUCT ACCEPTANCE PROMISE (TO VERIFY, NOT TO ASSERT BEFORE BUILD)

The final application should let a no-phone worker receive verified attendance and payments through the manager/driver flow; let a Hindi-speaking labourer see exactly when they worked, their next job, how many approved wage days remain unpaid, what payments they received, and what advance remains; let a driver coordinate pickup/drop and share location **only on duty**; let managers approve one merged work report rather than repeated identical reports; and let Admin schedule overlapping/multi-day events, verify stock, expenses and wage accounts without double posting. Every screen must work with the real uploaded backend and correct permission/privacy controls.

**End of master prompt.**
