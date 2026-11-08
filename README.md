# lightvala.com: Lighthouse

A voice-first, multi-firm SaaS for light-decoration and event operations. The first firm is Lighthouse.

**Release status (8 November 2026):** audit hardening is unreleased. Latest recorded web deployment is v0.6.0 on the application branch; the current live SHA/schema was not verified in this run. Main and older release reports are not a current live manifest. See `docs/audit/FULL_SOURCE_AUDIT_2026-11-08.md`, `docs/testing/TEST_PLAN_AND_RESULTS.md` and `docs/deployments/SAFE_HOSTINGER_RELEASE.md`. Android completion remains separate in PR #2; no signed production mobile release is claimed.

| Path | What |
|---|---|
| `public_html/` | Hostinger deploy tree: PHP 8.3 API, web installer, dashboard. Docs in `public_html/app/docs/` (DEPLOY, STAGING, CHANGES) |
| `mobile/` | Flutter Android app (Labour / Manager / Driver mode). Build: `mobile/README_BUILD.md` |
| `tests/` | Backend tests, run against real MariaDB/PostgreSQL: `php tests/run.php --driver=mysql`. `tests/http/`: Apache end-to-end and browser tests |
| `docs/web-release/` | 2026-11-07 hosting diagnosis, Hostinger checklist, WEB staging/deploy records, permission matrix, fresh evidence |
| `docs/v0.2.1-rc1/` | Security audit, test report + evidence, feature gaps, readiness and rollback checklist |
| `docs/v0.2.1/`, `docs/planning/`, `design/` | Earlier reports, plans and the design package (as uploaded) |
| `tools/build_release.sh` | Builds the Hostinger ZIP and the source ZIP from a git tag, with SHA-256 |

