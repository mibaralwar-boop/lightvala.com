# Changelog

## Unreleased — 2026-11-08 audit hardening

- Media: exact integer chunk indexes/lengths, atomic checked writes, firm-level lifecycle lock, immutable retry contents and init metadata, contiguous assembly, completion replay, TTL/active quotas and temporary-part cleanup.
- Photos: pre-decode dimensions/pixels/memory checks, checked resampling/storage and failed-write cleanup; validate metadata before creating final files.
- Authorization: driver media site scope and original-uploader replay checks.
- Operator: account+IP throttle, generic credential failures and hashed throttle audit; count concurrent first limiter hits.
- Routing: configured segment boundaries, safe canonical/index.php aliases, ambiguous path rejection.
- Regression: new real-DB tests, full backend/browser CI and source/route inventory tooling; prior web usability improvements retained.

Not deployed. No schema migration, ledger edits or completed signed app release. Product gaps and physical/staging acceptance remain documented.
