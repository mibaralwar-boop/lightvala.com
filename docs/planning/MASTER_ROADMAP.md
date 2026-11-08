# Prioritized completion roadmap

| Phase | Work | Dependency | Acceptance | Relative effort |
|---|---|---|---|---|
| P0 | Source/deployment evidence, route matrix and real DB tests | Current source access | Honest SHA/schema/test manifest | Small; source done, live blocked |
| P1 | Media, path, operator and driver/owner media authorization hardening | P0 | All regression tests plus staged upload/rewrite smoke | Implemented here; stage pending |
| P2 | Serial/QR equipment, kits/reservations, dispatch/return/damage; quote→booking | Agreed custody/reservation rules | Concurrent reservation, split-return and ledger reconciliation tests | Large; feature gap |
| P3 | Invoices/refunds/dues, payroll disputes/overtime/exports | Accountant/owner policy | Paise balance, reversals, approvals, locked periods, export permissions | Large; feature gap |
| P4 | Native completion, offline/GPS/voice and device acceptance | PR #2 integration and physical devices | Account switch, revocation, screen-off GPS, camera and speech proof | Large; partly implemented elsewhere |
| P5 | Safe staged then production release | Hosting access, verified backup/rollback and passed smoke | Served hashes/schema/permissions match approved release | Blocked by access |
| Optional | Billing, plans/quotas/payment provider | Explicit monetization/provider approval | Entitlements and webhook replay tests | Not authorized as an implicit payment integration |

Owner has requested fixing and deployment. Do not repeatedly request that permission. Do not infer tax, retention, salary or paid subscription policy from the broad request. Preserve current business behavior while implementing small reviewable increments.
