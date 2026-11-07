# WEB staging acceptance: `staging.lightvala.com`, v0.2.1-rc1 (f149fe9)

Status as of **2026-11-07 07:10 UTC**: **NOT STARTED.** `staging.lightvala.com` does not answer: the gateway reaches no upstream, most likely because the subdomain or DNS is not created. This session also has no Hostinger write access.

Legend: **PASS-NOW** = passed in this session on the real host · **LOCAL** = passed on the Apache 2.4 + mod_php 8.3 + MariaDB 10.11 replica in this session (not Hostinger) · **NOT RUN** · **BLOCKED** (with reason).

| Gate | Requirement | Real Hostinger | Local replica (this session) | Next action |
|---|---|---|---|---|
| S1 | Installer protection sentinel check PASS on the host | NOT RUN | LOCAL PASS | Install staging (checklist B2) |
| S2 | HTTPS; HSTS, XFO, nosniff, CSP `frame-ancestors` headers | NOT RUN | LOCAL PASS | Claude re-runs after install |
| S3 | Plain-HTTP API → 301 HTTPS, never JSON | **BLOCKED** from this cloud session (HTTPS-only egress) | LOCAL PASS | Check from any PC: `curl -sI http://staging.lightvala.com/api/v1/health` |
| S4 | In-app Security check PASS | NOT RUN | LOCAL PASS | Admin → Settings → Security check |
| S5 | Sensitive paths denied by real LiteSpeed (sentinel files exist, but are refused) | NOT RUN | LOCAL PASS (29 paths) | Claude re-runs `tests/http/e2e_apache.php` checks against staging (read-only subset) |
| S6 | `X-Robots-Tag: noindex` on staging | NOT RUN | unit-tested (`APP_ENV=staging`) | after install |
| S7 | Cron logs: protection PASS, auto-off, `backup ok (encrypted, verified)` | NOT RUN | logic tested | hPanel cron output |
| S8 | Backup verify → restore into a NEW empty DB, row counts match, login works | NOT RUN on host | LOCAL PASS (`OpsTest`, MariaDB) | needs SSH or a one-off cron (DEPLOY §6a) |
| S9 | Typed `UPGRADE`, no pending migrations | NOT RUN | LOCAL PASS | `/install/?action=upgrade` |
| S10 | Backend suite on a Hostinger test DB | NOT RUN (shared users usually lack `CREATE DATABASE`) | **PASS-NOW locally: 63/63 MariaDB** | optional |
| S11 | Mobile + desktop Admin login, `/me`, F5, deep link | NOT RUN | LOCAL PASS (browser 7/7) | after install |
| S12 | Android app against staging | **BLOCKED**: needs staging + phones | debug APK: see `05_FULL_AND_MOBILE_READINESS.md` | — |

**WEB staging decision:** pending. Nothing is waived.
