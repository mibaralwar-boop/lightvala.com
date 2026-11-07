<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/** Food/tiffin: ORDERED, RECEIVED, CONSUMED kept separately per site + date + meal + batch. Never inferred from attendance. */
final class Food
{
    public static function record(Ctx $c, array $b, string $idemKey): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'food.confirm');
        $siteId = V::uuid($b, 'event_site_id');
        Repo::must('event_sites', $c->tid(), $siteId);
        Perm::requireSite($c, $siteId);
        $date = V::date($b, 'business_date', false) ?? Clock::localDate($c->tz());
        $meal = V::enum($b, 'meal', ['BREAKFAST', 'LUNCH', 'DINNER', 'OTHER']);
        $kind = V::enum($b, 'kind', ['ORDERED', 'RECEIVED', 'CONSUMED']);
        $count = V::int($b, 'count', 0, 5000);
        $batch = V::int($b, 'batch_no', 1, 50, false);
        $shift = Repo::ref('shift_instances', $c->tid(), $b, 'shift_instance_id');
        $vendor = Repo::ref('parties', $c->tid(), $b, 'vendor_party_id');
        if ($vendor && $vendor['kind'] !== 'VENDOR') V::invalid('vendor_party_id');
        $db = Db::get();
        if ($ex = $db->one('SELECT * FROM food_entries WHERE tenant_id = ? AND idempotency_key = ?', [$c->tid(), $idemKey])) return ['entry' => $ex, '_replayed' => true];
        $batch ??= (int)$db->val('SELECT COALESCE(MAX(batch_no),0) FROM food_entries WHERE tenant_id = ? AND event_site_id = ? AND business_date = ? AND meal = ? AND kind = ?', [$c->tid(), $siteId, $date, $meal, $kind]) + 1;
        $id = Util::uuid();
        try {
            $db->insert('food_entries', ['id' => $id, 'tenant_id' => $c->tid(), 'event_site_id' => $siteId, 'shift_instance_id' => $shift['id'] ?? null, 'business_date' => $date, 'meal' => $meal, 'kind' => $kind,
                'batch_no' => $batch, 'count_n' => $count, 'charge_paise' => V::int($b, 'charge_paise', 0, 10_000_000, false), 'vendor_party_id' => $vendor['id'] ?? null, 'status' => 'CONFIRMED',
                'source_group_id' => null, 'submitted_by' => $c->uid(), 'confirmed_by' => $c->uid(), 'idempotency_key' => $idemKey, 'created_at' => Clock::nowSql()]);
        } catch (\PDOException $e) {
            if (!Db::isUniqueViolation($e)) throw $e;
            throw HttpError::conflict('batch_exists', 'यह खाने का बैच पहले से दर्ज है। नया बैच हो तो batch नंबर बदलें।', 'Food batch already recorded');
        }
        Audit::log($c->tid(), $c->uid(), 'food.record', 'food_entry', $id, ['kind' => $kind, 'count' => $count, 'meal' => $meal], $c->ip);
        return ['entry' => Repo::must('food_entries', $c->tid(), $id), 'summary' => self::summary($c, $siteId, $date)];
    }

    public static function summary(Ctx $c, string $siteId, string $date): array
    {
        $rows = Db::get()->all("SELECT meal, kind, SUM(count_n) AS n, COUNT(*) AS batches, COALESCE(SUM(charge_paise),0) AS charge FROM food_entries
            WHERE tenant_id = ? AND event_site_id = ? AND business_date = ? AND status = 'CONFIRMED' GROUP BY meal, kind", [$c->tid(), $siteId, $date]);
        $out = [];
        foreach ($rows as $r) $out[$r['meal']][$r['kind']] = ['count' => (int)$r['n'], 'batches' => (int)$r['batches'], 'charge_paise' => (int)$r['charge']];
        $warnings = [];
        foreach ($out as $meal => $k) {
            $recv = $k['RECEIVED']['count'] ?? null; $ord = $k['ORDERED']['count'] ?? null; $cons = $k['CONSUMED']['count'] ?? null;
            if ($recv !== null && $cons !== null && $cons > $recv) $warnings[] = ['meal' => $meal, 'type' => 'CONSUMED_GT_RECEIVED'];
            if ($ord !== null && $recv !== null && $recv !== $ord) $warnings[] = ['meal' => $meal, 'type' => 'RECEIVED_NE_ORDERED'];
        }
        return ['by_meal' => $out, 'warnings' => $warnings];
    }
}
