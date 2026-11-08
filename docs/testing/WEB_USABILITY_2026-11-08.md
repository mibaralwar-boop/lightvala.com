# Web usability improvements — 8 November 2026

## Source and scope

Based on `claude/new-session-qhuv3c` at `a35a37ffb540c297ecb11674f6531850ee004800`, the branch documenting the v0.6.0 production deployment. The live demo account successfully opened the Admin dashboard and Staff & Labour screen during this review. The dashboard displayed v0.6.0. `main` still describes an older release; this change is based on the current application branch to avoid reverting newer work.

Only web presentation and navigation change. Existing same-origin PHP API, automatic account role selection, capabilities and firm isolation remain authoritative. No database changes or migrations; no records, credentials, account permissions or financial transactions modified. No production deployment or merge performed.

## Changes

- Staff result count follows search, phone, login and daily filters instead of always showing the unfiltered total.
- No-match results provide a clear-filters action restoring the existing Active Staff defaults.
- Daily filter buttons update locally, retain keyboard focus and expose their pressed state without fetching the full screen again.
- Staff filter labels use Hindi/English descriptions instead of internal English field keys.
- Dashboard count cards open the corresponding allowed navigation destination. The On Duty card opens the matching staff filter; previous staff searches are cleared for that explicit shortcut. Counts for inaccessible routes remain plain cards.
- Added a compact row of permitted calendar, staff and approvals shortcuts.
- Grid minimums shrink to available width; long staff names wrap; staff filter selects share rows on wider screens. Compact wizard steps and calendar cells on narrow screens; visible keyboard focus styles.

## Validation

- `node --check public_html/app.js`: passed.
- `node --check tests/http/usability_browser.js`: passed.
- `python3 -m py_compile tests/http/usability_fixture.py`: passed.
- `node tests/http/usability_unit.js`: **12/12 passed**. Executes real view code with a minimal DOM adapter: search count and rendered cards, empty state/reset, daily filter toggles, pressed state, no redundant render, translated labels, Admin shortcuts and restricted Manager shortcuts.
- Live browser: demo Admin sign-in, dashboard and staff screen inspected. Existing records were only viewed.
- **Changed UI browser checks remain pending.** The shared browser could not reach the local fixture (`ERR_CONNECTION_REFUSED`). Local Playwright found system Chromium, but it could not start because the execution environment denied its process-singleton socket (`Operation not permitted`). No viewport or visual pass is claimed. PHP/backend integration tests were not run; no PHP code changes are included.

## Reproduce browser checks

With Node, Playwright, Chromium and Python available, start `python3 tests/http/usability_fixture.py` from the repository root, then run `node tests/http/usability_browser.js` in a second terminal. The fixture uses synthetic records, binds port 8765 for local testing and rejects every write request. Do not deploy the fixture. Stop it after testing.

The browser checks cover Admin links, staff filters, English copy, 320/375/768px card bounds, mobile drawer and restricted Manager links. Also visually check the Staff screen, dashboard and staff wizard in Hindi and English at those widths before release.

## Release status

Draft for review. Re-run browser checks in a working environment and verify on staging before any production approval or release. Deploy through the existing backup, health-check and rollback workflow; do not copy this partial checkout over production. This change supplies no alternate backend or Sites deployment.
