# Security threat model

| Actor | Allowed scope | Boundary and evidence |
|---|---|---|
| Platform operator | Firm provisioning/plan metadata | Separate session table; operational firm records require firm session |
| Firm Admin | Own firm records | Repo/Ctx tenant identity; TenantIsolationTest |
| Manager | Granted sites and explicit capabilities | Perm requireSite/capability; PermissionMatrixTest and RolesTest |
| Driver | Restricted Manager template; own-trip actions where explicitly modeled | No payroll by default; media now requires site grant |
| Labour | Own records, assigned-site evidence and consented duty | /me routes, assignments and media owner checks |
| Unauthenticated visitor | Health, login, valid short-lived signed media URL | Public route allowlist; RouteAuditTest |

Threats: guessed foreign IDs, stolen/revoked device tokens, rotating-IP guessing, duplicate payments, malicious compressed images, partial/concurrent uploads, abandoned files, ambiguous rewrites, leaked backups and UI-only permission assumptions.

Mitigations retained: server-side session tenant, immutable journal with compensating entries, idempotency, private media, HMAC media URLs, encrypted verified backup/recovery, upgrade-before-activation and no raw secrets in artifacts.

New controls: account+IP login rate limits; atomic limiter first-hit counting; strict path boundaries; bounded decoded image memory; serialized media lifecycle, immutable chunk retries, exact indexes/lengths, init mismatch rejection, owner replay guard, driver site scope, bounded active reservations and expiry.

Residuals: physical-device acceptance, account recovery/retention decisions, per-token throttling, distributed testing across multiple application hosts, full privacy export/deletion and optional MFA/provider work remain outside this patch. Tenant filesystem locks assume one Hostinger shared filesystem; do not use this design unchanged across independent storage nodes. Do not delete accounts/payroll or weaken TLS to work around access failures.
