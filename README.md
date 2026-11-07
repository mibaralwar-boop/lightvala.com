# lightvala.com: Lighthouse

A voice-first, multi-firm SaaS for light-decoration and event operations. The first firm is Lighthouse.

**Current: v0.2.1-rc1 + 2026-11-07 hardening. Ready for STAGING; NOT deployed.** lightvala.com currently serves Hostinger's default 403/404 pages because no application files have been uploaded. See `docs/web-release/` (diagnosis, deploy checklist, staging gates, deployment record, mobile readiness) and `REQUIREMENTS_TRACEABILITY.md`.

| Path | What |
|---|---|
| `public_html/` | Hostinger deploy tree: PHP 8.3 API, web installer, dashboard. Docs in `public_html/app/docs/` (DEPLOY, STAGING, CHANGES) |
| `mobile/` | Flutter Android app (Labour / Manager / Driver mode). Build: `mobile/README_BUILD.md` |
| `tests/` | Backend tests, run against real MariaDB/PostgreSQL: `php tests/run.php --driver=mysql`. `tests/http/`: Apache end-to-end and browser tests |
| `docs/web-release/` | 2026-11-07 hosting diagnosis, Hostinger checklist, WEB staging/deploy records, permission matrix, fresh evidence |
| `docs/v0.2.1-rc1/` | Security audit, test report + evidence, feature gaps, readiness and rollback checklist |
| `docs/v0.2.1/`, `docs/planning/`, `design/` | Earlier reports, plans and the design package (as uploaded) |
| `tools/build_release.sh` | Builds the Hostinger ZIP and the source ZIP from a git tag, with SHA-256 |
