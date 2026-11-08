# Implemented changes

| Issue | Exact implementation | Tests / effect |
|---|---|---|
| Admin landing was Manager page | main.dart routes ADMIN to admin_home.dart; real /admin/overview counts, balances, sites; staff list and device decisions | admin_home_test.dart, updated login_transition_test.dart |
| Native staff creation missing | staff_create_screen.dart calls /staff/onboard with confirmation, Indian phone validation, exact integer paise, optional role/login and server-forced secret change. Fixed idempotency key retained for unchanged retry payload. No offline credential queue. Duplicate detected by server is shown for manual review, not forced through. | staff_create_test.dart: no-phone ₹800 → 80000 paise, explicit confirmation, invalid form sends nothing |
| Cross-account offline replay | core/outbox.dart binds encrypted owner at action creation, checks before replay; retains other accounts, quarantines unowned rows; settings_screen.dart displays legacy warning | outbox_ownership_test.dart: A→B sends nothing, A relogin reuses key; legacy retained; auth queue rejected |
| GPS overlap / buffer corruption | duty_tracker.dart serializes uploads, removes exact acknowledged IDs, bounds buffer and invalidates old duty responses. Stop invalidates collection before awaits; source cleanup is serialized, and a delayed start cannot restart tracking after Off Duty. | duty_concurrency_test.dart delayed-response overlap and new-duty protection |
| Adaptive interval only changed a field | Restart source subscription after source.stop with generation checks | duty_concurrency_test.dart asserts FakeFixSource receives 120-second interval |
| Driver restart / unauthorized assisted action | driver_home.dart loads existing /duty/state, reconciles tracker and vehicle; gates assisted attendance; mounted guards | driver_restore_test.dart and PHP driver-isolation assertions pass; hardware checks outstanding |
| Stale Labour refresh after logout | labour_home.dart checks captured token and mounted state after awaited replay/state request before starting GPS | Source reviewed; broader concurrency integration pending |
| Pasted Indian mobile rejected / narrow branding | login_screen.dart strips supported separators and +91 prefix before strict validation; Expanded brand | Existing login tests pass; dedicated localization/320dp suite still pending |
| Ambiguous artifacts | android-build.yml checks compiled kernel API URL, verifies live APK signing structure, records commit/API/package in BUILD_INFO.txt | CI execution NOT RUN here; must inspect new job before accepting |

Duty.php now adds a minimal own-driver active-trip field to /duty/state; RolesTest.php checks correct restoration and rejects another driver’s trip. This is backward compatible, requires no schema migration, and is NOT deployed. No production configuration was changed. No financial write was sent to a live account.

Native read-only stock and cashbook: admin_reports_screen.dart calls existing tenant-scoped endpoints; admin_reports_test.dart verifies server balances and query account. Date defaults use IST. No floating-point accounting or fabricated zero balance.
