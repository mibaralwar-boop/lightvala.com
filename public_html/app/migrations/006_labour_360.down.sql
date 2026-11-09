-- Rollback for 006 (MANUAL ONLY, never run by the migrator). Prefer a code-only rollback: v0.7.4 code runs on a
-- 006 database unchanged because everything here is additive. Run this only after exporting the new tables you need
-- (worker meals, disputes, work updates, labour settings) — it removes them permanently.
-- Note: after a code-only rollback, old code prices NEW approvals with the general worker rate only (Day/Night
-- rates in worker_shift_rates are ignored, never mis-read). Already posted earnings are never re-priced.
DROP TABLE IF EXISTS labour_settings;
DROP TABLE IF EXISTS work_updates;
DROP TABLE IF EXISTS labour_dispute_events;
DROP TABLE IF EXISTS labour_disputes;
DROP TABLE IF EXISTS worker_meals;
ALTER TABLE earnings DROP COLUMN rate_source;
DROP TABLE IF EXISTS worker_shift_rates;
DELETE FROM schema_migrations WHERE version = '006_labour_360';
