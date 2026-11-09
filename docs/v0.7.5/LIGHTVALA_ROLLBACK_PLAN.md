# v0.7.5 rollback plan (live today: v0.7.4)

## A. Code-only rollback (recommended, rehearsed 59/59)
Use `LIGHTVALA_ROLLBACK_v0.7.4_CURRENT_LIVE.zip` (byte-identical to the live v0.7.4 files in the uploaded snapshot).
1. hPanel → File Manager → `domains/lightvala.com/public_html/`.
2. Upload the rollback ZIP → Extract **here** (overwrite). Do not delete anything.
3. Open `https://lightvala.com/api/v1/health` → `"upgrade_pending": false`. Log in as Admin → Admin → System shows v0.7.4.

Why safe: v0.7.4 needs schema 005; a 006 database satisfies it. v0.7.4 ignores the new tables and the NULL column.
What changes after a code rollback:
* Day/Night rates (`worker_shift_rates`) are **ignored** by v0.7.4 → NEW approvals use the general worker rate. Wages already approved keep their stored amount (never re-priced).
* Tiffin, corrections, work updates and labour rules stay stored but are not visible until v0.7.5 is uploaded again.
* Files added by v0.7.5 that stay on the server harmlessly: `app/src/Modules/Labour.php`, `app/migrations/006_labour_360.sql` / `.down.sql`, guard `index.html` files. Deleting them is optional; **never delete `006_labour_360.sql` while the database has it applied** (checksum record).
* The new `.htaccess` protection for leftover folders goes back to v0.7.4 behaviour (`mobile/`, `docs/` … servable again) — another reason to keep v0.7.5 or remove those folders.

## B. Database rollback (only if data is damaged — never needed for a code problem)
1. Admin → System: note the pre-upgrade backup name (`…_preupgrade_…`).
2. Create a NEW empty database in hPanel; run `php app/bin/restore.php --migrate <backup_dir>` against it (SSH/support) — restores exactly the 005 schema + data.
3. Verify counts/balances, then switch `app/config/config.php` DB name, then upload the v0.7.4 ZIP.
4. Work entered after the upgrade (attendance, payments) exists only in the old database → reconcile manually. That is why B is the last resort.
`006_labour_360.down.sql` is manual only and permanently removes the new tables — export them first.

## C. Flutter app
The v0.7.5 test APK talks to the same API. With a code rollback the new app screens (tiffin, corrections, work updates) show the "server error / retry" state; duty, attendance and money keep working. Debug test APKs from different CI runs have different signatures → uninstall before installing another build.
