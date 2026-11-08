# Lightvala v0.7.0 — Audit findings (8 Nov 2026)

Review branch `claude/single-domain-v0.7.0` (GitHub `mibaralwar-boop/lightvala.com`). Deploy package built from commit
`4a7335fdad234a7ac24f84483578f0ad35c3d697`. Nothing has been deployed to lightvala.com by this work.

## 1. Ground truth established first

| Question | Evidence | Result |
|---|---|---|
| What runs on lightvala.com now? | Anonymous GET probe from GitHub Actions run 42465237165 (14:29 IST): `index.html` references `app.js?v=c46d488906c2`, `app.css?v=331d9d410df9`; `/api/v1/health` ok, `upgrade_pending:false` | **v0.6.0** (commit `c3691b2`), schema `005_backup_tracking` |
| Uploaded production snapshot vs git | `diff -r` of snapshot (excluding runtime/secrets) against `git archive c3691b2` | Identical except build-stamped `index.html` asset versions and `release.json`; the snapshot is missing 10 blank `index.html` directory guards |
| Uploaded staging snapshot vs git | same diff against `origin/main` | Identical to `main` (v0.6.1 hardening) + an extra `default.php` ("Coming soon" page) |
| Unmerged work | branch comparison | Only `codex/android-first-build-20261108` (22 commits: Android login fixes, native Admin screens, outbox isolation, GPS races, `Duty.php` own-trip field). Hardening + usability branches are already in `main`; `codex/hosting-access-check-20261108` only adds staging CI files |
| Reconciliation | `main` + merge of the Android branch (no conflicts) | No newer change lost: v0.6.0 ⊂ v0.6.1 (`main`) ⊂ v0.7.0 |

Raw hosting archive (`public_html (2)(7).zip`): 1,351 entries / 1,281 files, no traversal/symlinks/duplicates, but it contains
`.env`, `.git/`, live `app/config/config.php`, `config.extra.php`, `installed.lock.php`, 10 encrypted backup sets, logs,
release state and the whole `staging-lightvala/` tree (with `initial_credentials.php` and `staging_owner_admin.php`).
It was used **only as read-only evidence**; secret files were never opened or printed. `tools/validate_release_zip.py`
rejects it (FAIL ×3). SHA-256 of all 1,281 files: `evidence/RAW_ARCHIVE_SHA256_INVENTORY.txt`.

## 2. P0 — Android / website login

The owner's exact phone failure could **not** be reproduced here (no real device, no real account — by design).
The following are **confirmed defects** on the login path, each reproduced by a failing test before the fix.

| ID | Sev | Finding (reproduction) | Root cause | Fix | Regression test |
|---|---|---|---|---|---|
| LOGIN-01 | P0 | A correct PIN typed on a **Hindi keyboard** (`४८२९१३`) is refused as "wrong PIN" and counts toward the 8-try lock — on app **and** website | PINs are stored as ASCII digits; `password_verify` compares bytes. The PIN field uses a text keyboard (staff passwords share it), so Gboard Hindi sends Devanagari digits | Server `AuthService::canonicalSecret()` (only for all-digit secrets) in login, set, change, onboarding; same rule in Flutter (`core/phone.dart`) and web (`app.js`) so it also works against the current v0.6.0 server | `MobileLoginContractTest::testDevanagariDigitPinIsTheSamePin`, `login_v070_test.dart` (4 unit + 2 widget), `login_hardening_browser.js` |
| LOGIN-02 | P1 | App rejected `919876543210` and `09876543210` (server accepts both) before sending anything | Client regex stricter than `AuthService::normalizePhone` | `normalizeIndianMobile()` mirrors the server rule exactly | 13 cases in `login_v070_test.dart` + `MobileLoginContractTest::testPhoneFormatsNormaliseToOneAccount` |
| LOGIN-03 | P1 | On a `422 missing_field: firm` the app silently retried with a **hard-coded firm** `lightvala` | Temporary rc2 shim; violates multi-tenant rule (could log into the wrong firm's account if slugs collide) | Removed `AppConfig.legacyLiveFirm`; the app now shows a firm-code field and asks the person | `login_transition_test.dart` "older server that needs a firm code…" |
| LOGIN-04 | P1 | If Android Keystore/secure storage throws (seen after reinstall/restore on some OEMs) the app crashed before the first frame, or login "did nothing" | `Session.load()` / `save()` let platform exceptions escape | Reads fail-safe (forget value, show "storage reset, log in again"); save failure → `SessionStoreError` with a specific Hindi message, never a half-saved session | `login_v070_test.dart` broken-storage tests |
| LOGIN-05 | P1 | Forced PIN/password change screen: double submit possible, no confirmation field, **no way out** (logout) | Minimal screen | Busy state, confirm field, client rules (6–8 digit PIN), logout action, Hindi-digit handling | 2 widget tests |
| LOGIN-06 | P1 | "New phone — waiting for Admin" did not say what to do; every fresh install of a test APK triggers it, which looks like "login doesn't work" | Message only | Message names where to approve (lightvala.com → Settings → Devices) and shows a short request reference | widget tests (old + new) |
| LOGIN-07 | P2 | Login error rendered at the bottom of the page (under the keyboard on small phones) | Layout | Result box directly under the button, `liveRegion` for TalkBack; 56 dp button | widget tests |
| LOGIN-08 | P1 | Website: Enter + click (or double click) sent **two** login POSTs → two failed attempts; offline showed raw "Failed to fetch" | No in-flight guard | `busy` guard + disabled button + Hindi network/5xx messages | `login_hardening_browser.js` (fails on old `app.js`, 22/22 on new) |
| (merged) | P0 | Role router not subscribed to auth changes; old delayed 401 could wipe a new session; session published before secure write | Fixed earlier on the Android branch (Codex), **merged here** and covered by its tests | — | `login_transition_test.dart`, `api_failures_test.dart` |

Server login contract (unchanged, now pinned by `MobileLoginContractTest`, 5 tests): firm-less login, `choose_firm` 409 with
`firms[{slug,name_hi,name_en}]`, `device_change_pending` 403 with `request_id`, `install_id` ≥ 16 chars, mobile token useless
without `X-Device-Id`, 423 lock after 8 failures, approval of a new phone revokes the old token.

## 3. P1 — Finance integrity

| ID | Sev | Finding | Fix | Test |
|---|---|---|---|---|
| FIN-01 | P1 | Reversing an advance payout left the request **PAID** (cannot be paid again; Labour app shows "paid") | `reverseSettlementEntry` re-opens the request (`APPROVED`, payment link cleared) | `FinanceIntegrityTest::testReversedAdvancePayoutCanBePaidAgainExactlyOnce` |
| FIN-02 | P1 | Reversing an advance that was already **adjusted against wages** made the worker-advance balance negative | Refused with `advance_already_applied` (reverse the adjustment first); worker row locked like `settle()` | `…testAppliedAdvanceCannotBeReversedBeforeItsAdjustment` |
| FIN-03 | P2 | A reversed expense stayed `POSTED` in the expense list | Marked `REVERSED` (link to original entry kept) | `…testReversedExpenseIsMarkedReversedAndKept` |
| FIN-04 | P2 | `GET /finance/pnl?month=2026-13` returned a January-1970 report | Month must be `YYYY-01…12` | `…testMonthValidationAndReversalAuthority` |
| FIN-05 | P3 | Reversal date always computed in Asia/Kolkata | Uses the firm's timezone | covered by the same tests |

All four tests **fail on the old code and pass on the fix** (verified). Journal stays append-only; no row is ever updated
in `journal_entries`/`journal_lines`; trial balance balanced in every test.

## 4. Single domain / hosting

| ID | Sev | Finding (live evidence) | Action |
|---|---|---|---|
| DOM-01 | P0 (owner policy) | `staging.lightvala.com` serves a second, independent Lightvala app with its own healthy API/DB | **Not deleted.** Exact retirement manifest + approval gate: `LIGHTVALA_STAGING_RETIREMENT_PLAN.md` |
| DOM-02 | P1 | `https://lightvala.com/staging-lightvala/` serves the staging copy's pages and `default.php` (200) on the canonical host | `.htaccess`: `RedirectMatch 404 ^/staging-lightvala(/.*)?$` (tested on Apache; does not affect the staging subdomain) |
| DOM-03 | P2 | `www.lightvala.com` serves the app without redirect (two origins, two sessions) | `.htaccess`: 301 → `https://lightvala.com` keeping path/query (tested) |
| DOM-04 | P2 | Android CI built a staging APK; manual release workflow offered a `staging` target | CI builds only the live-API APK and fails if a staging host is compiled in; release target list = production only |
| SEC-01 | P1 | The uploaded archive contains `.env` and live config (DB credentials, app key, any API tokens) and was shared into an AI chat | Never opened/printed. **Recommendation:** rotate the DB password and any tokens in `.env` through hPanel at a planned time. Do **not** change `APP_KEY` casually (it decrypts backups) |
| SEC-02 | P1 | Staging tree contains `initial_credentials.php`, `staging_owner_admin.php` (mode 0644) inside the web root; HTTP returns 403 (verified) | Remove during staging retirement after the owner keeps an offline copy |
| SEC-03 | P3 | Live tree lacks the blank `index.html` guards present in git (listing is already off via `Options -Indexes`) | Restored by the package (defence in depth) |
| OPS-01 | P2 | Private paths on live: all 19 probed return 403 (`.env`, `.git`, config, storage, backups, logs, src, migrations, bin, docs, `.htaccess`) | No change needed; re-checked on Apache 55/55 and in the upgrade rehearsal |
| CI-01 | P3 | `flutter analyze \| tee` could hide analyzer failures | `set -o pipefail` |
| TEST-01 | P3 | `tests/http/dashboard_browser.js` still expects the firm-code field removed in v0.3 (fails identically on `main`) | Recorded as obsolete; superseded by `unified_login_browser.js` (21/21) |

## 5. Areas reviewed without new defects found
`Perm`, `Repo` tenant lookups, `Idempotency` (key in the business transaction, replay/409), `Ledger` (balanced, append-only,
one reversal per entry), `Payroll` settle/plan/accrual rounding, `Stock` (row locks, no negative, shortfall stays on vehicle),
`Attendance` (optimistic version lock, second approver, overlap guard), `Request` path hardening, `RateLimit`, `Media`
(v0.6.1 hardening), installer lock, `.htaccess` protections. Existing suites already cover these (see test report).

## 6. Not fixed here (truthful)
See `LIGHTVALA_MISSING_FEATURE_MATRIX.md`: native Android payroll/finance/stock postings, QR assets, quotations/CRM,
exports, bank reconciliation, push notifications, offsite backup, signed release — PARTIAL / NOT IMPLEMENTED / BLOCKED.
