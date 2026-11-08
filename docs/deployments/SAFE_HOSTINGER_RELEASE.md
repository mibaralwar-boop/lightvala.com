# Safe Hostinger release — current hardening patch

Owner approval: explicit fix-and-deploy instruction on 8 November 2026 in this conversation. Do not ask again for generic deployment permission. Actual release remains BLOCKED by missing authenticated hosting access and staging/production verification.

1. Re-read current hosted version/schema and served index/app assets; compare with approved source. Do not assume the old main branch or stale README is production.
2. Integrate this patch with the v0.6 application branch; native Android PR #2 is separate and has an additive Duty.php dependency requiring its own review. Do not overwrite newer backend modules with an older branch.
3. Build with the existing tools/build_release.sh from the exact approved commit/tag. Produce a deploy-only payload with generated release manifest and content-addressed asset references. Tests/docs/mobile source, .git, config/secrets, runtime media/backups and raw repository ZIP must not enter public_html.
4. Verify private-file HTTP protection, PHP extensions and staging isolation. Obtain verified encrypted pre-upgrade backup; restore into an isolated database and compare financial/data fingerprints. No new migration is expected in this patch.
5. Use tools/deploy_release.py / existing release runner: lock → verified encrypted backup → pending schema/migration checks → health → code activation → cache purge → served-hash verification. Halt on failure. Keep current site available; do not bypass checks by copying individual files.
6. Staging smoke: canonical/rewrite login routes, known/unknown operator throttle, normal photo, oversized photo rejection, valid multi-chunk video, missing/changed chunk rejection, same-user replay, cross-user/driver/tenant denial. Re-run roles, financial and stock regression evidence.
7. Production activation only after the above pass; verify health, schema, asset hashes and actual role flows. Stop and use existing source rollback/recovery procedure if unhealthy. Never restore an older production DB for this no-schema change without a reviewed recovery reason.

Hostinger deployment tools/credentials are unavailable in this session. Previous connection setup failed because settings are read-only; hPanel restricts cloud-browser sign-in. Do not retry the blocked sign-in, request secrets in chat, use Sites as an alternate production domain/backend, or describe repository publication as deployment.

Changes-only review ZIP is not a public_html upload ZIP. No live mutation, cache purge, migration, user reset, payment or destructive cleanup was performed here.
