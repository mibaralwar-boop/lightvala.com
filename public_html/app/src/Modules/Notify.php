<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Clock, Db, Util};

/**
 * In-app notifications with de-duplication (one row per user + dedupe_key), so repeated reports never flood.
 * Payloads carry no wages/PII for lock-screen safety; the app fetches details after unlock.
 */
final class Notify
{
    public static function user(string $tenantId, string $userId, string $kind, string $dedupeKey, array $payload = []): void
    {
        // v0.7.5 Admin rules (Labour::NOTIFY_GROUPS): a disabled group is not sent; cooldown skips a repeat of the same kind
        // for the same person; quiet hours keep it in the app list only (push_status QUIET). Security notices are never filtered.
        $rule = Labour::ruleFor($tenantId, $kind);
        if (!$rule['enabled']) return;
        $db = Db::get();
        if ($rule['cooldown_min'] > 0 && $db->val('SELECT 1 FROM notifications WHERE tenant_id = ? AND user_id = ? AND kind = ? AND created_at >= ?',
                [$tenantId, $userId, $kind, Clock::now()->modify('-' . $rule['cooldown_min'] . ' minutes')->format('Y-m-d H:i:s')])) return;
        // already notified for this key -> skip (no spam)
        $db->insertOrSkip('notifications', ['id' => Util::uuid(), 'tenant_id' => $tenantId, 'user_id' => $userId, 'kind' => $kind, 'dedupe_key' => substr($dedupeKey, 0, 190),
            'payload_json' => Util::json($payload), 'push_status' => $rule['quiet'] ? 'QUIET' : 'PENDING', 'read_at' => null, 'created_at' => Clock::nowSql()]);
    }
    public static function admins(string $tenantId, string $kind, string $dedupeKey, array $payload = []): void
    {
        foreach (Db::get()->all("SELECT id FROM users WHERE tenant_id = ? AND role = 'ADMIN' AND status = 'ACTIVE'", [$tenantId]) as $u) {
            self::user($tenantId, $u['id'], $kind, $dedupeKey, $payload);
        }
    }
    public static function staffForSite(string $tenantId, string $eventSiteId, string $cap, string $kind, string $dedupeKey, array $payload = []): void
    {
        self::admins($tenantId, $kind, $dedupeKey, $payload);
        $rows = Db::get()->all("SELECT u.id, u.capabilities_json FROM users u LEFT JOIN manager_sites m ON m.user_id = u.id AND m.event_site_id = ?
            WHERE u.tenant_id = ? AND u.role = 'MANAGER' AND u.status = 'ACTIVE'", [$eventSiteId, $tenantId]);
        foreach ($rows as $u) {
            $caps = Util::dejson($u['capabilities_json'], []);
            $inScope = in_array('sites.all', $caps, true) || Db::get()->val('SELECT 1 FROM manager_sites WHERE user_id = ? AND event_site_id = ?', [$u['id'], $eventSiteId]);
            if ($inScope && in_array($cap, $caps, true)) self::user($tenantId, $u['id'], $kind, $dedupeKey, $payload);
        }
    }
}
