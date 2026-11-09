<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * On Duty / Off Duty with duty-scoped GPS.
 * Invariants:
 *  - location samples are accepted ONLY for an ACTIVE duty session owned by the caller, and only with timestamps
 *    inside [started_at, ended_at|now]; anything else is discarded server-side.
 *  - Off Duty ends the session immediately; the live map never returns coordinates for non-active sessions.
 *  - GPS is evidence for suggestions, never proof of attendance on its own.
 */
final class Duty
{
    public const CONSENT_VERSION = 'gps-v1';

    public static function start(Ctx $c, array $b): array
    {
        $mode = V::enum($b, 'mode', ['WORKER', 'DRIVER'], false) ?? ($c->isLabour() ? 'WORKER' : 'DRIVER');
        if ($mode === 'DRIVER') Perm::require($c, 'driver');
        if ($mode === 'WORKER' && !$c->workerId()) throw HttpError::bad('no_worker_profile', 'इस खाते से लेबर प्रोफ़ाइल जुड़ी नहीं है।', 'Account has no worker profile');
        if ($mode === 'WORKER' && Db::get()->val('SELECT status FROM workers WHERE id = ? AND tenant_id = ?', [$c->workerId(), $c->tid()]) !== 'ACTIVE') {
            throw new HttpError(403, 'worker_inactive', 'आपकी प्रोफ़ाइल बंद है। एडमिन से बात करें। पुराना हिसाब सुरक्षित है।', 'Worker profile is inactive; history is kept');
        }
        if (($b['consent'] ?? null) !== self::CONSENT_VERSION) {
            throw HttpError::bad('consent_required', 'ड्यूटी के समय लोकेशन लेने की अनुमति ज़रूरी है।', 'Duty GPS consent required', ['consent_version' => self::CONSENT_VERSION]);
        }
        $vehicleId = V::uuid($b, 'vehicle_id', false);
        if ($vehicleId) Repo::must('vehicles', $c->tid(), $vehicleId);
        $db = Db::get();
        $active = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
        if ($active) {
            return ['duty' => self::publicDuty($active, $c), 'prefill' => Prefill::forDuty($c, $active, self::fixFrom($b)), '_already_on_duty' => true];
        }
        $id = Util::uuid();
        $fix = self::fixFrom($b);
        try {
            $db->insert('duty_sessions', ['id' => $id, 'tenant_id' => $c->tid(), 'user_id' => $c->uid(), 'worker_id' => $c->workerId(), 'mode' => $mode, 'status' => 'ACTIVE', 'active_flag' => 1,
                'consent_version' => self::CONSENT_VERSION, 'started_at' => Clock::nowSql(), 'ended_at' => null, 'end_reason' => null, 'suggested_event_site_id' => null, 'confirmed_event_site_id' => null,
                'vehicle_id' => $vehicleId, 'last_fix_at' => $fix ? Clock::nowSql() : null, 'last_lat' => $fix['lat'] ?? null, 'last_lng' => $fix['lng'] ?? null,
                'last_accuracy_m' => $fix['accuracy_m'] ?? null, 'last_is_mock' => $fix ? (int)$fix['is_mock'] : null, 'last_reminder_at' => null]);
        } catch (\PDOException $e) {
            if (!Db::isUniqueViolation($e)) throw $e;
            $active = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
            return ['duty' => self::publicDuty($active, $c), 'prefill' => Prefill::forDuty($c, $active, $fix), '_already_on_duty' => true];
        }
        Audit::log($c->tid(), $c->uid(), 'duty.start', 'duty_session', $id, ['mode' => $mode, 'has_fix' => (bool)$fix], $c->ip);
        $duty = Repo::must('duty_sessions', $c->tid(), $id);
        $prefill = Prefill::forDuty($c, $duty, $fix);
        if (!empty($prefill['top']['event_site_id'])) $db->exec('UPDATE duty_sessions SET suggested_event_site_id = ? WHERE id = ?', [$prefill['top']['event_site_id'], $id]);
        return ['duty' => self::publicDuty(Repo::must('duty_sessions', $c->tid(), $id), $c), 'prefill' => $prefill];
    }

    private static function fixFrom(array $b): ?array
    {
        if (!isset($b['lat'], $b['lng'])) return null;
        return ['lat' => V::float($b, 'lat', -90, 90), 'lng' => V::float($b, 'lng', -180, 180), 'accuracy_m' => V::int($b, 'accuracy_m', 0, 100000, false), 'is_mock' => !empty($b['is_mock'])];
    }

    /** Worker confirms the suggested site (one tap / "हाँ"). Creates or extends the attendance suggestion. */
    public static function confirmSite(Ctx $c, array $b): array
    {
        $siteId = V::uuid($b, 'event_site_id');
        $db = Db::get();
        return $db->tx(function (Db $db) use ($c, $siteId, $b) {
            $duty = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$c->tid(), $c->uid()]) ?? throw HttpError::conflict('not_on_duty', 'पहले ड्यूटी चालू करें।', 'Not on duty');
            $site = Repo::must('event_sites', $c->tid(), $siteId);
            if ($duty['mode'] === 'WORKER') {
                $att = Attendance::selfCheckIn($c, $duty, $site, $b);
                $db->exec('UPDATE duty_sessions SET confirmed_event_site_id = ? WHERE id = ?', [$siteId, $duty['id']]);
                return ['duty' => self::publicDuty(Repo::must('duty_sessions', $c->tid(), $duty['id']), $c), 'attendance' => $att];
            }
            $db->exec('UPDATE duty_sessions SET confirmed_event_site_id = ? WHERE id = ?', [$siteId, $duty['id']]);
            return ['duty' => self::publicDuty(Repo::must('duty_sessions', $c->tid(), $duty['id']), $c)];
        });
    }

    /** "अब मैं Krishna Resort आ गया हूँ" -> close previous site segment, open the new one. Same shift, same wage. */
    public static function changeSite(Ctx $c, array $b): array
    {
        $siteId = V::uuid($b, 'event_site_id');
        return Db::get()->tx(function (Db $db) use ($c, $siteId) {
            $duty = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$c->tid(), $c->uid()]) ?? throw HttpError::conflict('not_on_duty', 'पहले ड्यूटी चालू करें।', 'Not on duty');
            Repo::must('event_sites', $c->tid(), $siteId);
            if ($duty['confirmed_event_site_id'] === $siteId) return ['duty' => self::publicDuty($duty, $c), 'unchanged' => true];
            $result = ['duty' => null];
            if ($duty['mode'] === 'WORKER') $result['attendance'] = Attendance::switchSite($c, $duty, $siteId);
            $db->exec('UPDATE duty_sessions SET confirmed_event_site_id = ? WHERE id = ?', [$siteId, $duty['id']]);
            Audit::log($c->tid(), $c->uid(), 'duty.site_change', 'duty_session', $duty['id'], ['from' => $duty['confirmed_event_site_id'], 'to' => $siteId], $c->ip);
            $result['duty'] = self::publicDuty(Repo::must('duty_sessions', $c->tid(), $duty['id']), $c);
            return $result;
        });
    }

    public static function stop(Ctx $c, string $reason = 'USER'): array
    {
        return Db::get()->tx(function (Db $db) use ($c, $reason) {
            $duty = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE", [$c->tid(), $c->uid()]);
            if (!$duty) return ['duty' => ['status' => 'OFF_DUTY'], 'tracking' => 'STOPPED', '_already_off' => true];
            self::end($c->tid(), $duty, 'ENDED', $reason);
            Audit::log($c->tid(), $c->uid(), 'duty.stop', 'duty_session', $duty['id'], ['reason' => $reason], $c->ip);
            return ['duty' => ['status' => 'OFF_DUTY', 'ended_at' => Clock::nowSql()], 'tracking' => 'STOPPED',
                'receipt' => ['started_at' => $duty['started_at'], 'ended_at' => Clock::nowSql()]];
        });
    }

    /** Admin ends someone's duty remotely (phone lost, forgot Off Duty). The phone stops at its next upload ("tracking: STOP"). */
    public static function adminEnd(Ctx $c, string $id, array $b): array
    {
        Perm::requireAdmin($c);
        $reason = V::str($b, 'reason', 255);
        if (mb_strlen(trim($reason)) < 3) V::invalid('reason');
        return Db::get()->tx(function (Db $db) use ($c, $id, $reason) {
            $duty = Repo::must('duty_sessions', $c->tid(), $id, true);
            if ($duty['status'] !== 'ACTIVE') return ['duty' => self::publicDuty($duty, $c), '_already_off' => true];
            self::end($c->tid(), $duty, 'ENDED', 'ADMIN_ENDED');
            Audit::log($c->tid(), $c->uid(), 'duty.admin_end', 'duty_session', $id, ['user_id' => $duty['user_id'], 'reason' => $reason], $c->ip);
            Notify::user($c->tid(), $duty['user_id'], 'DUTY_ENDED_BY_ADMIN', 'dutyend:' . $id, []);
            return ['duty' => self::publicDuty(Repo::must('duty_sessions', $c->tid(), $id), $c)];
        });
    }

    /** Shared by stop() and the cron auto-off. */
    public static function end(string $tenantId, array $duty, string $status, string $reason): void
    {
        $db = Db::get();
        $db->exec('UPDATE duty_sessions SET status = ?, active_flag = NULL, ended_at = ?, end_reason = ? WHERE id = ? AND tenant_id = ?', [$status, Clock::nowSql(), $reason, $duty['id'], $tenantId]);
        if ($duty['mode'] === 'WORKER') Attendance::closeOnDutyEnd($tenantId, $duty, $status === 'AUTO_ENDED');
    }

    /**
     * Batched location upload. Returns accepted/rejected counts and the adaptive interval the client should use next.
     * Late offline samples from after Off Duty are rejected, never stored.
     */
    public static function ingest(Ctx $c, array $b): array
    {
        $dutyId = V::uuid($b, 'duty_session_id');
        $samples = $b['samples'] ?? null;
        $max = (int)$c->setting('gps_batch_max', 20);
        if (!is_array($samples) || count($samples) === 0 || count($samples) > max(1, $max)) V::invalid('samples');
        $db = Db::get();
        $duty = $db->one('SELECT * FROM duty_sessions WHERE id = ? AND tenant_id = ? AND user_id = ?', [$dutyId, $c->tid(), $c->uid()]);
        if (!$duty || $duty['status'] !== 'ACTIVE') {
            return ['accepted' => 0, 'rejected' => count($samples), 'tracking' => 'STOP', 'reason' => 'NOT_ON_DUTY'];
        }
        $start = Clock::parse($duty['started_at'])->getTimestamp() - 60;
        $nowTs = Clock::now()->getTimestamp() + 120; // small device-clock skew allowance
        $accepted = 0; $rejected = 0; $latest = null;
        foreach ($samples as $s) {
            if (!is_array($s)) { $rejected++; continue; }
            try {
                $ts = Clock::parse((string)($s['t'] ?? ''))->getTimestamp();
                $lat = V::float($s, 'lat', -90, 90); $lng = V::float($s, 'lng', -180, 180);
                $sid = V::str($s, 'id', 64);
            } catch (\Throwable) { $rejected++; continue; }
            if ($ts < $start || $ts > $nowTs) { $rejected++; continue; }
            if ($db->insertOrSkip('location_samples', ['tenant_id' => $c->tid(), 'duty_session_id' => $dutyId, 'user_id' => $c->uid(), 'recorded_at' => gmdate('Y-m-d H:i:s', $ts), 'received_at' => Clock::nowSql(),
                    'lat' => $lat, 'lng' => $lng, 'accuracy_m' => isset($s['acc']) ? (int)$s['acc'] : null, 'is_mock' => !empty($s['mock']) ? 1 : 0,
                    'battery_pct' => isset($s['batt']) ? max(0, min(100, (int)$s['batt'])) : null, 'client_sample_id' => $sid])) {
                $accepted++;
                if ($latest === null || $ts > $latest['ts']) $latest = ['ts' => $ts, 'lat' => $lat, 'lng' => $lng, 'acc' => isset($s['acc']) ? (int)$s['acc'] : null, 'mock' => !empty($s['mock']), 'batt' => $s['batt'] ?? null, 'speed' => $s['speed'] ?? null];
            } // else: duplicate retry of the same sample -> ignored
        }
        // re-check session is still active (Off Duty may have raced this request): never update live position after end
        if ($latest) {
            $db->exec("UPDATE duty_sessions SET last_fix_at = ?, last_lat = ?, last_lng = ?, last_accuracy_m = ?, last_is_mock = ? WHERE id = ? AND status = 'ACTIVE' AND (last_fix_at IS NULL OR last_fix_at <= ?)",
                [gmdate('Y-m-d H:i:s', $latest['ts']), $latest['lat'], $latest['lng'], $latest['acc'], $latest['mock'] ? 1 : 0, $dutyId, gmdate('Y-m-d H:i:s', $latest['ts'])]);
        }
        $out = ['accepted' => $accepted, 'rejected' => $rejected, 'tracking' => 'CONTINUE', 'next_interval_sec' => self::nextInterval($c, $latest)];
        if ($latest && $duty['mode'] === 'DRIVER') $out['prompt'] = Transport::arrivalPrompt($c, $duty, $latest['lat'], $latest['lng']);
        return $out;
    }

    /** Adaptive interval: moving -> frequent; stationary -> sparse; low battery -> sparse. Saves shared-hosting requests. */
    public static function nextInterval(Ctx $c, ?array $latest): int
    {
        $moving = (int)$c->setting('gps_interval_moving_sec', 30);
        $still = (int)$c->setting('gps_interval_still_sec', 120);
        $low = (int)$c->setting('gps_interval_low_battery_sec', 300);
        if ($latest && isset($latest['batt']) && (int)$latest['batt'] <= 15) return $low;
        if ($latest && isset($latest['speed']) && (float)$latest['speed'] >= 1.5) return $moving;
        return $still;
    }

    public static function state(Ctx $c): array
    {
        $duty = Db::get()->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
        $trip = Perm::has($c, 'transport') ? Db::get()->one("SELECT id, vehicle_id, status, started_at FROM trips WHERE tenant_id = ? AND driver_user_id = ? AND status = 'ACTIVE' ORDER BY started_at DESC LIMIT 1", [$c->tid(), $c->uid()]) : null;
        return ['trip' => $trip, 'duty' => $duty ? self::publicDuty($duty, $c) : ['status' => 'OFF_DUTY'], 'consent_version' => self::CONSENT_VERSION,
            'gps' => ['batch_max' => (int)$c->setting('gps_batch_max', 20), 'interval_moving_sec' => (int)$c->setting('gps_interval_moving_sec', 30), 'interval_still_sec' => (int)$c->setting('gps_interval_still_sec', 120)]];
    }

    public static function publicDuty(array $d, Ctx $c): array
    {
        $staleAfter = (int)$c->setting('gps_stale_after_sec', 300);
        $fixAge = $d['last_fix_at'] ? Clock::now()->getTimestamp() - Clock::parse($d['last_fix_at'])->getTimestamp() : null;
        return ['id' => $d['id'], 'status' => $d['status'] === 'ACTIVE' ? 'ON_DUTY' : 'OFF_DUTY', 'mode' => $d['mode'], 'started_at' => $d['started_at'], 'ended_at' => $d['ended_at'],
            'confirmed_event_site_id' => $d['confirmed_event_site_id'], 'suggested_event_site_id' => $d['suggested_event_site_id'], 'vehicle_id' => $d['vehicle_id'],
            'last_fix_at' => $d['last_fix_at'], 'fix_age_sec' => $fixAge, 'location_state' => self::locationState($d, $staleAfter)];
    }

    public static function locationState(array $d, int $staleAfter): string
    {
        if ($d['status'] !== 'ACTIVE') return 'OFF_DUTY';
        if (!$d['last_fix_at']) return 'NO_FIX';
        if ((int)$d['last_is_mock'] === 1) return 'MOCK_SUSPECTED';
        $age = Clock::now()->getTimestamp() - Clock::parse($d['last_fix_at'])->getTimestamp();
        return $age > $staleAfter ? 'STALE' : 'LIVE';
    }

    /**
     * Admin/Manager live map (poll every map_poll_sec). Coordinates ONLY for ACTIVE sessions.
     * Off-duty people appear by status only. Managers see only their site scope unless sites.all.
     */
    public static function map(Ctx $c): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'map.view');
        $db = Db::get();
        $staleAfter = (int)$c->setting('gps_stale_after_sec', 300);
        $rows = $db->all("SELECT d.*, u.name, u.role, w.code AS worker_code, es.code AS site_code, v.name_hi AS venue_hi, vh.reg_no
            FROM duty_sessions d JOIN users u ON u.id = d.user_id LEFT JOIN workers w ON w.id = d.worker_id
            LEFT JOIN event_sites es ON es.id = d.confirmed_event_site_id LEFT JOIN venues v ON v.id = es.venue_id LEFT JOIN vehicles vh ON vh.id = d.vehicle_id
            WHERE d.tenant_id = ? AND d.status = 'ACTIVE' ORDER BY u.name", [$c->tid()]);
        $active = [];
        foreach ($rows as $r) {
            if (!$c->isAdmin() && !Perm::has($c, 'sites.all') && (!$r['confirmed_event_site_id'] || !Perm::canSite($c, $r['confirmed_event_site_id']))) continue;
            $state = self::locationState($r, $staleAfter);
            $active[] = ['duty_id' => $c->isAdmin() ? $r['id'] : null, 'user_id' => $r['user_id'], 'name' => $r['name'], 'worker_code' => $r['worker_code'], 'mode' => $r['mode'], 'site_code' => $r['site_code'], 'venue_hi' => $r['venue_hi'], 'vehicle' => $r['reg_no'],
                'location_state' => $state, 'last_seen_at' => $r['last_fix_at'], 'accuracy_m' => $r['last_accuracy_m'] !== null ? (int)$r['last_accuracy_m'] : null,
                'lat' => $r['last_lat'] !== null ? (float)$r['last_lat'] : null, 'lng' => $r['last_lng'] !== null ? (float)$r['last_lng'] : null, 'on_duty_since' => $r['started_at']];
        }
        $off = [];
        if ($c->isAdmin()) {
            foreach ($db->all("SELECT u.id, u.name, u.role FROM users u WHERE u.tenant_id = ? AND u.status = 'ACTIVE' AND u.role <> 'ADMIN'
                AND NOT EXISTS (SELECT 1 FROM duty_sessions d WHERE d.user_id = u.id AND d.status = 'ACTIVE') ORDER BY u.name", [$c->tid()]) as $u) {
                $off[] = ['user_id' => $u['id'], 'name' => $u['name'], 'status' => 'OFF_DUTY']; // no coordinates, ever
            }
        }
        return ['generated_at' => Clock::nowSql(), 'poll_sec' => (int)$c->setting('map_poll_sec', 20), 'stale_after_sec' => $staleAfter, 'on_duty' => $active, 'off_duty' => $off];
    }
}
