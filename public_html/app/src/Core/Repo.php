<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Tenant-scoped lookups. Any id coming from a client is resolved through here (prevents cross-tenant IDOR). */
final class Repo
{
    private const TABLES = ['workers','users','venues','parties','items','events','event_sites','work_tasks','shift_instances','assignments','duty_sessions','attendance','advance_requests','expenses','voice_reports','suggestion_groups','media','vehicles','trips','stock_locations','accounts','journal_entries','earnings','device_bindings','food_entries','worker_meals','labour_disputes','work_updates'];
    public static function find(string $table, string $tenantId, ?string $id, bool $forUpdate = false): ?array
    {
        if (!in_array($table, self::TABLES, true)) throw new \LogicException("table $table not allowed");
        if ($id === null || !Util::isUuid($id)) return null;
        return Db::get()->one("SELECT * FROM $table WHERE id = ? AND tenant_id = ?" . ($forUpdate ? ' FOR UPDATE' : ''), [$id, $tenantId]);
    }
    public static function must(string $table, string $tenantId, ?string $id, bool $forUpdate = false): array
    {
        return self::find($table, $tenantId, $id, $forUpdate) ?? throw HttpError::notFound($table);
    }

    /**
     * Validate an OPTIONAL (or required) reference id from a request body and prove it belongs to this tenant.
     * Every id that is stored as a reference must go through here or must(): a well-formed UUID of another firm → 404.
     * Returns the full row (or null when the optional field is absent).
     */
    public static function ref(string $table, string $tenantId, array $b, string $key, bool $required = false): ?array
    {
        $id = V::uuid($b, $key, $required);
        if ($id === null) return null;
        return self::find($table, $tenantId, $id) ?? throw HttpError::notFound($table);
    }
}
