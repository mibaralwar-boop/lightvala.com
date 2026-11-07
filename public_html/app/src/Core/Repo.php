<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Tenant-scoped lookups. Any id coming from a client is resolved through here (prevents cross-tenant IDOR). */
final class Repo
{
    private const TABLES = ['workers','users','venues','parties','items','events','event_sites','work_tasks','shift_instances','assignments','duty_sessions','attendance','advance_requests','expenses','voice_reports','suggestion_groups','media','vehicles','trips','stock_locations','accounts','journal_entries','earnings','device_bindings','food_entries'];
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
}
