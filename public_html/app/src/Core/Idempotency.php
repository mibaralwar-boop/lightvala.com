<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Request-level idempotency for every mutating endpoint that moves money, stock, attendance or approvals.
 * Same key + same payload -> stored response is replayed. Same key + different payload -> 409.
 * The key row is inserted inside the business transaction, so a crash leaves nothing half-done.
 */
final class Idempotency
{
    public static function run(string $tenantId, string $scope, ?string $key, array $payload, callable $fn): array
    {
        if ($key === null) throw HttpError::bad('idempotency_key_required', 'अनुरोध कुंजी ज़रूरी है।', 'Idempotency-Key header required');
        $db = Db::get();
        $hash = Util::sha($scope . '|' . Util::json($payload));
        $existing = $db->one('SELECT scope, request_hash, response_json FROM idempotency_keys WHERE tenant_id = ? AND idem_key = ?', [$tenantId, $key]);
        if ($existing) return self::replay($existing, $scope, $hash);
        try {
            return $db->tx(function (Db $db) use ($tenantId, $scope, $key, $hash, $fn) {
                $db->insert('idempotency_keys', ['tenant_id' => $tenantId, 'idem_key' => $key, 'scope' => $scope, 'request_hash' => $hash, 'status_code' => null, 'response_json' => null, 'created_at' => Clock::nowSql()]);
                $result = $fn($db);
                $db->exec('UPDATE idempotency_keys SET status_code = 200, response_json = ? WHERE tenant_id = ? AND idem_key = ?', [Util::json($result), $tenantId, $key]);
                return $result;
            });
        } catch (\PDOException $e) {
            if (!Db::isUniqueViolation($e)) throw $e;
            // a concurrent request with the same key committed first
            $existing = $db->one('SELECT scope, request_hash, response_json FROM idempotency_keys WHERE tenant_id = ? AND idem_key = ?', [$tenantId, $key]);
            if ($existing) return self::replay($existing, $scope, $hash);
            throw $e;
        }
    }
    private static function replay(array $row, string $scope, string $hash): array
    {
        if ($row['scope'] !== $scope || $row['request_hash'] !== $hash) {
            throw HttpError::conflict('idempotency_key_reused', 'यह अनुरोध कुंजी पहले किसी दूसरे काम में इस्तेमाल हुई।', 'Idempotency key reused with different payload');
        }
        $r = Util::dejson($row['response_json'], []);
        $r['_replayed'] = true;
        return $r;
    }
}
