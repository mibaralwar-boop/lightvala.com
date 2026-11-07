# Lighthouse v0.2.0: source audit and changes (for lightvala.com on Hostinger shared hosting)

## Source audited
The existing project in the workspace (`/home/claude/lighthouse`), identical to `lighthouse_source_v0.1.0.zip` (verified by `diff -r`).

**Stack:**
- PHP 8.3 REST API, no Composer, PDO
- MariaDB schema (migration 001, 53 tables)
- vanilla-JS dashboard (Hindi/English)
- Flutter Android source (never compiled)
- cron, backup/restore
- 55 backend tests (PostgreSQL stand-in)

## Audit findings against the new requirements
| # | Finding | Severity |
|---|---|---|
| 1 | Deployment needed `lighthouse_app/` **above** `public_html`, which is impossible with "everything inside public_html" | blocker |
| 2 | Secrets in a plain-text `config/app.env`: downloadable if it were inside the web root and `.htaccess` failed | high |
| 3 | Login was OTP-only (API, dashboard, Flutter, seed, tests), with an SMS dependency | blocker (requirement) |
| 4 | No installer: manual phpMyAdmin import; first admin via platform API or dev seed; nothing protected or locked setup | high |
| 5 | **Bug:** `bin/migrate.php` treated `phpmyadmin_001_install.sql` as a migration, so it would re-run CREATE TABLE after an import | high |
| 6 | Dashboard map loaded MapLibre + tiles from external CDNs (not packaged; CSP allowed unpkg) | medium |
| 7 | API worked only with mod_rewrite (no `index.php/...` fallback) | medium |
| 8 | `display_errors` never forced off; no in-webroot protection for storage, backups or logs | high |
| 9 | **Bug:** the backup tool listed tables only from migration 001 (found while adding 002) | medium |

## Material changes
**Layout.** Everything now lives inside `public_html`:
- `api/` — only PHP entry for the API
- `install/` — installer
- `app/` — code, migrations, config, storage. HTTP-blocked by root rewrite rules plus its own deny `.htaccess` in every private folder (Apache 2.4 + 2.2 syntax, LiteSpeed-compatible), and a blank `index.html` in each folder.

**Configuration.** `app/config/config.php` is a PHP file that *returns* an array, written by the installer with mode 0600. If it is ever requested over HTTP it executes and prints nothing. The setup token and lock file are PHP files for the same reason. `.env` loading remains for local development only.

**Installer (`/install/`):**
1. setup token from File Manager
2. environment + HTTPS checks
3. live private-file protection check — must PASS
4. DB credentials tested and saved
5. versioned migrations
6. first Admin + platform operator, then **permanent lock** (lock file, *and* DB `install_state`)

Also: CSRF, strict session cookie, CSP nonce. A platform-operator **upgrade page** (`?action=upgrade`) applies future migrations without SSH.

**Protection check (`Core/Protection`):**
- Plants random sentinels in 10 private folders and also probes real private files.
- Status must be 401/403/404 *and* the sentinel must not appear in the body.
- Results: FAIL → hard stop. UNREACHABLE → browser re-check (a leak still fails).
- Re-run hourly by cron and on demand from Admin → Settings.
- A failed check alerts every Admin and **blocks backups**.

**Migrations (`Core/Migrator`):**
- Forward-only, ordered, checksummed (a changed applied file is refused).
- A non-empty foreign DB is refused.
- Destructive SQL (DROP / TRUNCATE / DELETE / RENAME) is refused unless explicitly approved in its header.
- `*.down.sql` is never auto-run. `phpmyadmin_001_install.sql` was removed (bug 5).
- New **002_password_auth** is additive: password/lockout columns, checksum column, `install_state`. The OTP tables from 001 are kept unused, so no data is dropped.

**Authentication (OTP removed entirely; `/auth/otp/*` now 404):**
- `POST /auth/login`: firm code + mobile + **password** (staff, ≥ 10 characters, letters + digits) or **PIN** (labour, 6–8 digits, trivial PINs refused). bcrypt via `password_hash`.
- Same error for unknown user and wrong secret, with equalised timing.
- Per-IP and per-account rate limits. Lockout after 8 failures for 15 minutes (audited).
- Admin-only `POST /users/{id}/secret` (revokes the user's sessions) and `GET /users`.
- Self-service `POST /auth/secret/change`.
- Admin-created staff must change their password before any other API works (`secret_change_required`).
- Device binding (one phone per labour login, Admin approval for changes) is unchanged.

**Permissions.** Unchanged model (Admin / Manager + capabilities / Labour), now enforced by two automated audits:
- Every non-public route rejects anonymous calls.
- A labour token gets no 200 on any staff/admin route.

**API routing.** `/api/v1/...` (rewrite) and `/api/index.php/v1/...` (no rewrite) both work. The dashboard detects which one is available. A clean 503 `not_installed` is returned before setup.

**Dashboard:**
- Password login and forced-change screen.
- "Reset PIN/password" and "Security check" in Settings.
- Self-contained live-duty map (SVG drawn to scale with venues, plus an "open in maps" link) — **no external scripts, styles or tiles**.
- CSP tightened to `'self'`.
- Deep links / refresh fall back to `index.html` (routes are hash-based).

**Hardening:**
- `display_errors` off (bootstrap + `.user.ini`).
- CLI scripts return 404 if hit over HTTP. Dev-only scripts (`devserver`, `seed_demo`) excluded from the ZIP.
- Backups go to unguessable `<timestamp>_<random>` folders.
- Root `.htaccess`: HTTPS redirect, dotfile block, sensitive-extension block, security headers.

**Flutter.** Login is now firm + mobile + PIN. The default API base is `https://lightvala.com/api/v1`. Still not compiled.

## Checks executed locally (this environment)
- **Backend suite:** `php backend/tests/run.php` → **61 passed, 0 failed** (PostgreSQL 16 stand-in for MariaDB).
  - New suites: password login/lockout/no-enumeration, secret policy/reset/must-change, route-auth audit (every protected route → 401), labour-cannot-reach-staff audit, migrator safety (empty / foreign / tampered / destructive), protection-check logic incl. leak detection and browser fallback, installer flow + permanent lock.
- **ZIP structure:** top level = `.htaccess .user.ini api app app.css app.js i18n index.html install`. No config, secrets or tokens in the package. 53 PHP files lint clean.
- **HTTP, phase 1** — PHP built-in server, which ignores `.htaccess` (= a host that doesn't honour it):
  - The installer's protection check reported **FAIL** (15 exposed) and refused to continue.
  - The setup-token file served as 0 bytes (PHP).
- **HTTP, phase 2** — router *emulating* the shipped `.htaccess` rules:
  - Full installer: token → PASS → DB saved (password not echoed; config 0600) → 2 migrations → weak password refused → accounts → locked.
  - Locked installer: 403 for GET and POST. Still 403 after deleting the lock file.
  - Routing / refresh / deep link / no-rewrite fallback.
  - 14 private paths → 403.
  - Login, forced change, manager and labour denials, device-less token refused.
  - Security check PASS (17 probes). Cron protection PASS.
  - Backup written to an HTTP-blocked folder; backup refused after a failed check.
  - Upgrade page works.
- **Browser (Chromium):** login, 6 pages, security-check button, refresh keeps session; **0 external requests**, 0 page errors.

## Requires the real hosting (NOT executed)
- LiteSpeed/Apache actually honouring the `.htaccess` files on Hostinger.
- The HTTPS redirect.
- The server reaching its own domain for the protection check.
- MariaDB execution of migrations 001 and 002.
- hPanel cron paths, upload limits and `.user.ini` effect.
- Performance on shared hosting.
- Flutter build and device tests.
- SMS is no longer needed. AI, FCM and map tiles remain optional, external and unverified.
