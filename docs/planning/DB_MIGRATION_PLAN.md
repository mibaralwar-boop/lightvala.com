# Migration plan for this hardening increment

No SQL migration is required. Existing migrations 001–005, tenant identity, worker balances, journal, stock and historical records are preserved. Rate-limit buckets use the existing rate_limits table; upload metadata is private filesystem JSON.

Legacy upload metadata remains readable using its file modification time when created_at is absent. New uploads receive immutable created_at, 24-hour TTL and exact 1 MiB chunks (last chunk is remainder). Re-initialization preserves metadata; expired uploads require a new submission ID. Previously short chunks must be resent correctly. Completed video metadata is retained until expiry for idempotent retries; canonical media files are not TTL-deleted. Cleanup touches this firm's temporary parts only during a later init.

Rollback is a source-file rollback through the existing release system. Do not import SQL, restore an older full production database or delete pending mobile queues for this no-schema patch. Existing encrypted backups still precede activation under the normal approved release runner.

Future serialized assets, reservation locks, quotation revisions, privacy retention and payroll policies need separately reviewed additive migrations/backfills, tenant-qualified constraints, concurrency tests and compatibility/rollback plans. No speculative migration SQL is supplied.
