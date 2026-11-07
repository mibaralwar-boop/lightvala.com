<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Clock, Ctx, Db, Util};

/**
 * Venue / site / shift suggestion for On Duty and voice reports.
 * Evidence order (spec): 1 today's assignment, 2 schedule, 3 nearby known venue (+accuracy), 4 recent work at same venue,
 * 5 manager/driver dispatch (trip drop), 6 voice description. GPS alone never creates a verified job.
 * Output is always a suggestion with at most ONE short question.
 */
final class Prefill
{
    public static function candidateSites(Ctx $c, ?string $shiftId = null): array
    {
        $now = Clock::nowSql();
        return Db::get()->all("SELECT es.id AS event_site_id, es.code, es.starts_at, es.ends_at, es.status, v.id AS venue_id, v.name_hi, v.name_en, v.aliases_json, v.lat, v.lng, v.radius_m,
                e.title AS event_title, cp.name AS client_name, vp.name AS vendor_name
            FROM event_sites es JOIN venues v ON v.id = es.venue_id JOIN events e ON e.id = es.event_id
            LEFT JOIN parties cp ON cp.id = e.client_party_id LEFT JOIN parties vp ON vp.id = es.vendor_party_id
            WHERE es.tenant_id = ? AND es.status NOT IN ('CLOSED','CANCELLED') AND es.starts_at <= ? AND es.ends_at >= ?",
            [$c->tid(), Clock::sql(Clock::now()->modify('+12 hours')), Clock::sql(Clock::now()->modify('-12 hours'))]);
    }

    public static function forDuty(Ctx $c, array $duty, ?array $fix): array
    {
        $db = Db::get();
        $shift = Payroll::currentShift($c->tenant);
        $sites = self::candidateSites($c);
        $byId = array_column($sites, null, 'event_site_id');
        $reasons = [];
        $assigned = [];
        if ($duty['worker_id']) {
            foreach ($db->all('SELECT event_site_id FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ?', [$c->tid(), $duty['worker_id'], $shift['id']]) as $a) {
                if (isset($byId[$a['event_site_id']])) $assigned[] = $a['event_site_id'];
            }
        }
        $nearby = [];
        $gpsUsable = $fix && !$fix['is_mock'] && ($fix['accuracy_m'] === null || $fix['accuracy_m'] <= 1000);
        if ($fix && $fix['is_mock']) $reasons[] = 'MOCK_GPS_IGNORED';
        if ($fix && !$fix['is_mock'] && !$gpsUsable) $reasons[] = 'GPS_TOO_INACCURATE';
        if ($gpsUsable) {
            foreach ($sites as $s) {
                if ($s['lat'] === null) continue;
                $d = Util::haversineM((float)$fix['lat'], (float)$fix['lng'], (float)$s['lat'], (float)$s['lng']);
                $limit = (int)$s['radius_m'] + min(300, (int)($fix['accuracy_m'] ?? 50));
                if ($d <= $limit) $nearby[$s['event_site_id']] = (int)round($d);
            }
            asort($nearby);
        }
        $recent = null;
        if ($duty['worker_id']) {
            $r = $db->one("SELECT s.event_site_id FROM attendance_segments s JOIN attendance a ON a.id = s.attendance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND s.started_at >= ? ORDER BY s.started_at DESC LIMIT 1",
                [$c->tid(), $duty['worker_id'], Clock::sql(Clock::now()->modify('-3 days'))]);
            if ($r && isset($byId[$r['event_site_id']])) $recent = $r['event_site_id'];
        }
        $dispatch = null;
        if ($duty['worker_id']) {
            $r = $db->one("SELECT tp.drop_event_site_id FROM trip_passengers tp WHERE tp.tenant_id = ? AND tp.worker_id = ? AND tp.drop_event_site_id IS NOT NULL AND tp.dropped_at >= ? ORDER BY tp.dropped_at DESC LIMIT 1",
                [$c->tid(), $duty['worker_id'], Clock::sql(Clock::now()->modify('-12 hours'))]);
            if ($r && isset($byId[$r['drop_event_site_id']])) $dispatch = $r['drop_event_site_id'];
        }

        $opt = fn(string $id, string $why, string $conf) => self::option($byId[$id], $why, $conf, $nearby[$id] ?? null);
        $shiftHi = $shift['kind'] === 'NIGHT' ? 'रात की शिफ्ट' : 'दिन की शिफ्ट';
        $options = [];
        $question = null;
        $confidence = 'NONE';

        if (count($assigned) === 1) {
            $a = $assigned[0];
            $options[] = $opt($a, 'ASSIGNED_TODAY', 'HIGH');
            $confidence = 'HIGH';
            if ($nearby && !isset($nearby[$a])) {
                // GPS points to a different venue than the assignment: prefer assignment, but ask once.
                $reasons[] = 'GPS_DIFFERS_FROM_ASSIGNMENT';
                $other = array_key_first($nearby);
                $options[] = $opt($other, 'NEARBY_GPS', 'MEDIUM');
                $confidence = 'MEDIUM';
                $question = sprintf('आप %s में हैं या %s में?', $byId[$a]['name_hi'], $byId[$other]['name_hi']);
            } else {
                $question = sprintf('आप आज %s, %s में हैं?', $byId[$a]['name_hi'], $shiftHi);
            }
        } elseif (count($assigned) > 1) {
            $inBoth = array_values(array_filter($assigned, fn($id) => isset($nearby[$id])));
            if (count($inBoth) === 1) {
                $options[] = $opt($inBoth[0], 'ASSIGNED_AND_NEARBY', 'HIGH');
                foreach ($assigned as $id) if ($id !== $inBoth[0]) $options[] = $opt($id, 'ASSIGNED_TODAY', 'MEDIUM');
                $confidence = 'HIGH';
                $question = sprintf('आप आज %s, %s में हैं?', $byId[$inBoth[0]]['name_hi'], $shiftHi);
            } else {
                foreach (array_slice($assigned, 0, 3) as $id) $options[] = $opt($id, 'ASSIGNED_TODAY', 'MEDIUM');
                $confidence = 'MEDIUM';
                $question = 'आज किस साइट पर हैं? ' . implode(' या ', array_map(fn($o) => $o['venue_hi'], $options)) . '?';
                $reasons[] = 'MULTIPLE_ASSIGNMENTS';
            }
        } else {
            $seen = [];
            foreach ([[$dispatch, 'DRIVER_DROP'], [array_key_first($nearby) ?? null, 'NEARBY_GPS'], [$recent, 'RECENT_WORK']] as [$id, $why]) {
                if ($id && !isset($seen[$id])) { $options[] = $opt($id, $why, 'LOW'); $seen[$id] = true; }
            }
            foreach (array_keys($nearby) as $id) if (!isset($seen[$id]) && count($options) < 3) { $options[] = $opt($id, 'NEARBY_GPS', 'LOW'); $seen[$id] = true; }
            if (count($nearby) > 1) $reasons[] = 'OVERLAPPING_GEOFENCES';
            if ($options) {
                $confidence = 'LOW';
                $reasons[] = 'NOT_ASSIGNED_TODAY';
                $question = count($options) === 1 ? sprintf('क्या आप %s में हैं?', $options[0]['venue_hi']) : implode(' या ', array_map(fn($o) => $o['venue_hi'], $options)) . '?';
            } else {
                $question = 'आप किस जगह पर हैं? बोलकर बताइए।';
                $reasons[] = 'NO_CANDIDATE';
            }
        }
        return ['shift' => ['id' => $shift['id'], 'kind' => $shift['kind'], 'business_date' => $shift['business_date']], 'top' => $options[0] ?? null, 'options' => $options,
            'question_hi' => $question, 'confidence' => $confidence, 'reasons' => $reasons, 'requires_confirmation' => true];
    }

    private static function option(array $s, string $why, string $conf, ?int $distance): array
    {
        return ['event_site_id' => $s['event_site_id'], 'site_code' => $s['code'], 'venue_id' => $s['venue_id'], 'venue_hi' => $s['name_hi'], 'venue_en' => $s['name_en'],
            'event_title' => $s['event_title'], 'client' => $s['client_name'], 'vendor' => $s['vendor_name'], 'reason' => $why, 'confidence' => $conf, 'distance_m' => $distance];
    }
}
