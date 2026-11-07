<?php
declare(strict_types=1);
namespace Lighthouse\Core;

final class Audit
{
    /** Append-only audit trail. Never logs secrets, passwords, PINs, tokens or raw audio. */
    public static function log(?string $tenantId, ?string $actor, string $action, string $entityType, ?string $entityId, array $detail = [], ?string $ip = null): void
    {
        Db::get()->insert('audit_log', [
            'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'action' => $action,
            'entity_type' => $entityType, 'entity_id' => $entityId,
            'detail_json' => $detail ? Util::json($detail) : null, 'ip' => $ip, 'created_at' => Clock::nowSql(),
        ]);
    }
}
