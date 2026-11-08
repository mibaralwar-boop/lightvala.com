# Production hotfix v0.5.1: old Labour UI shown to Admin (2026-11-08)

## Root cause (confirmed with evidence)
- **Production files were already v0.5.0-rc5.** On the server: `app.js` `8de6546c…`, `index.html` `83984e2b…`. The backend, Admin permissions and DB (`004_release_runs`) were correct.
- **The browser received the old rc2 `app.js` (`de1d99e2…`) from the Hostinger CDN.**
  - Edge `bos-edge9` returned `x-hcdn-cache-status: HIT`, `last-modified` 07 Nov 08:00:47, `age` 47 155 s.
  - The CDN sent `cache-control: public, max-age=604800` (7 days) for `.js` and `.css`.
  - The asset URL had no version, so a new release was not a new URL.
- **The deploy tool never purged the CDN.** It called the wrong path and got HTTP 404.
- **The staging check revealed a second gap.** Purging `lightvala.com` does **not** clear `staging.lightvala.com`. After the main-domain purge (200), edge `bos-edge12` still served the rc2 `app.js` for staging (HIT, age 65 159 s). It cleared only after the subdomain purge.
- **Conclusion:** stale cached assets caused the bug, not missing code. The backend was not rebuilt; the DB step was NOOP.

## Fix (frontend + deploy tool only)
- `index.html` loads `app.js?v=<sha12>` and `app.css?v=<sha12>`.
  - `tools/build_release.sh` injects the version and refuses the build if it fails.
  - i18n JSON uses the same version.
- `.htaccess`: `Cache-Control: no-cache` for js, css and json (revalidated on every load).
- `tools/deploy_release.py`:
  - Purges the CDN with the correct endpoint, for **both** the `--base` website and the main domain.
  - Checks the served bytes of `index.html`, `app.js` and `app.css`, plus the versioned URLs, 12× each without cache-busting.
- Phone layout:
  - A ☰ menu drawer (backdrop, Escape, closes after navigation).
  - No horizontal scrolling.
- Existing features stay as before:
  - "+ लेबर / स्टाफ जोड़ें" on the Admin dashboard.
  - The "स्टाफ और लेबर" page.
  - `#staff`, `#staffNew` and profile routes.
  - One-day temporary labour as a secondary option.

## Tests before deploy (local)
| Suite | Result |
|---|---|
| MariaDB backend | 95/95 |
| PostgreSQL backend | 94 pass + 1 skip |
| Apache e2e | 55/55 |
| Browser: unified login | 21/21 |
| Browser: Admin staff, incl. phone drawer, no horizontal scroll, reload | 22/22 |
| API roles (`tests/http/role_api_check.py`) | 14/14 |

## Staging (staging.lightvala.com)
- Deploy run 1 found the subdomain CDN gap (stale `app.js` on one edge). After the tool fix, the re-run reported **DEPLOYED**.
- Browser 22/22 and API 14/14 passed, using a temporary firm `zz-verify-s6935c2`. Cleanup: `rows_left: 0`.

## Production (lightvala.com)
| Step | Result |
|---|---|
| Pre-deploy encrypted backup | `20261108_021001_4d36efa855c3ec29`, 56 tables, 809 rows, `restore.php --verify` OK |
| Deploy (`docs/deployments/PRODUCTION_v0.5.1_deploy_report.json`) | **DEPLOYED**. DB upgrade NOOP (004 → 004). CDN purge 200, cache clear 200. Server health HEALTHY |
| Live version (`/api/v1/admin/system`) | `v0.5.1`, commit `abb46c7a12d2d9a4c285fce59c43014d1d6ad28c`, DB `004_release_runs`, nothing pending |
| CDN | 175 requests over 11 edges, 0 stale or mismatched, all `no-cache` |
| Smoke (`tools/prod_smoke.php`, rolled-back transaction) | Run 2: **24/24 PASS** |
| Data fingerprints, before vs after (users, tenants, workers, journal, attendance, stock, advances) | **all 7 identical** |
| Real-browser Admin test, temporary firm `zz-verify-pef47ed` | **22/22 PASS** in run 3 (see notes) |
| API test | **14/14 PASS** |
| Cleanup of the temporary firm | `rows_left: 0` |

Smoke run 1 had 4 "unchanged" failures. I had started the temporary verification firm at the same moment, so its 1 firm, 3 users and 1 worker appeared in the counts. The smoke's own data was rolled back ("no temporary firm left": PASS). Run 2, after the cleanup, passed 24/24.

### Deployed file checksums (SHA-256, served = package)
| File | SHA-256 |
|---|---|
| package `lightvala_lighthouse_deploy_v0.5.1.zip` | `15ce5bcc0390c05711e119062d4e896570954a331c0c0163786a0af18c478398` |
| index.html | `52996859e46fec7bd89c19cb8d59fc024b43e005234ea85cb43a47568d675800` |
| app.js (`?v=88cbfe94cb24`) | `88cbfe94cb24db100c06ed9e33fd5d9a0bf34b764bda9b9b272e68d2f3f46818` |
| app.css (`?v=331d9d410df9`) | `331d9d410df92d68951ab07a35e3e2a28e1628f0fef77758f5dcf3866e036c0c` |
| i18n/hi.json | `25e7ea08f51ecba4bea874d40e8de349f51ac777a68c40fb1d30291217bab5e7` |
| i18n/en.json | `5e2339c49e845b86c6d56cdd18118e17856df9ae43046c0c3381617600d495bf` |

## Honest notes
- **Screenshots** in `docs/testing/evidence-hotfix-v0.5.1/production_screenshots/` come from headless Chromium emulating a Pixel 7, against real production, using the **temporary verification firm**.
  - They are not from the owner's own phone or the owner's real Admin session. No owner password was used or requested.
  - The owner should still open https://lightvala.com once on their phone. A normal reload is enough now, because index.html is `no-cache` and the asset URLs are versioned.
- **The production browser run was intermittent.** Runs 1 and 2 stopped at the first wizard field after the UI checks (9/9 PASS). Run 2's log is in `production_browser_run1_failed.txt`.
  - A separate diagnostic on production showed the wizard rendered with every field and no errors.
  - Run 3 passed 22/22. Its full log was not saved; the summary line and the screenshots were.
  - Likely cause: the per-number login rate limit after many Admin logins in a few minutes. **Not proven.**
- `audit_log` grew 28 → 30 during the window (non-financial). The two entries are not identified.
- Git tag `v0.5.1` exists locally. The proxy refused to push tags; `app/release.json` records the commit.
- Real-device Android checks: **NOT RUN**.
