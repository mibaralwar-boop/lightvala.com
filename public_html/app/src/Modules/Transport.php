<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/** Driver mode (MANAGER + driver/transport/pickup caps). Pickup/drop is NOT attendance and the driver's GPS is never a worker's GPS. */
final class Transport
{
    public static function startTrip(Ctx $c, array $b): array
    {
        Perm::require($c, 'transport');
        $vehicle = Repo::must('vehicles', $c->tid(), V::uuid($b, 'vehicle_id'));
        $sub = V::str($b, 'client_submission_id', 64);
        $db = Db::get();
        $ex = $db->one('SELECT * FROM trips WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub]);
        if ($ex) return ['trip' => $ex];
        if ($db->val("SELECT 1 FROM trips WHERE tenant_id = ? AND driver_user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()])) throw HttpError::conflict('trip_active', 'पहले चल रही यात्रा खत्म करें।', 'A trip is already active');
        $duty = $db->one("SELECT id FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
        $id = Util::uuid();
        $db->insert('trips', ['id' => $id, 'tenant_id' => $c->tid(), 'vehicle_id' => $vehicle['id'], 'driver_user_id' => $c->uid(), 'duty_session_id' => $duty['id'] ?? null, 'status' => 'ACTIVE',
            'started_at' => Clock::nowSql(), 'ended_at' => null, 'odo_start' => V::int($b, 'odo_start', 0, 10_000_000, false), 'odo_end' => null, 'client_submission_id' => $sub, 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'trip.start', 'trip', $id, ['vehicle' => $vehicle['reg_no']], $c->ip);
        return ['trip' => Repo::must('trips', $c->tid(), $id)];
    }

    public static function endTrip(Ctx $c, string $id, array $b): array
    {
        Perm::require($c, 'transport');
        $t = Repo::must('trips', $c->tid(), $id, false);
        if ($t['driver_user_id'] !== $c->uid() && !$c->isAdmin()) throw HttpError::forbidden('not_your_trip');
        if ($t['status'] !== 'ACTIVE') return ['trip' => $t, '_already_ended' => true];
        $odo = V::int($b, 'odo_end', 0, 10_000_000, false);
        if ($odo !== null && $t['odo_start'] !== null && $odo < (int)$t['odo_start']) V::invalid('odo_end');
        Db::get()->exec("UPDATE trips SET status = 'ENDED', ended_at = ?, odo_end = ? WHERE id = ?", [Clock::nowSql(), $odo, $id]);
        return ['trip' => Repo::must('trips', $c->tid(), $id), 'note_hi' => 'यात्रा खत्म। ड्यूटी अलग से बंद करें।'];
    }

    /** Manifest for driver: names/codes/photo/assigned site only. Never wages or phone numbers. */
    public static function manifest(Ctx $c, string $tripId): array
    {
        Perm::require($c, 'pickup');
        $t = Repo::must('trips', $c->tid(), $tripId);
        if ($t['driver_user_id'] !== $c->uid() && !$c->isAdmin()) throw HttpError::forbidden('not_your_trip');
        $shift = Payroll::currentShift($c->tenant);
        $assigned = Db::get()->all('SELECT w.id AS worker_id, w.code, w.name_hi, w.photo_media_id, w.phone_type, es.code AS site_code, v.name_hi AS venue_hi, a.event_site_id
            FROM assignments a JOIN workers w ON w.id = a.worker_id JOIN event_sites es ON es.id = a.event_site_id JOIN venues v ON v.id = es.venue_id
            WHERE a.tenant_id = ? AND a.shift_instance_id = ? ORDER BY v.name_hi, w.name_hi', [$c->tid(), $shift['id']]);
        $onboard = Db::get()->all('SELECT tp.worker_id, tp.picked_at, tp.dropped_at, tp.drop_event_site_id FROM trip_passengers tp WHERE tp.trip_id = ?', [$tripId]);
        return ['trip_id' => $tripId, 'assigned_today' => $assigned, 'passengers' => $onboard];
    }

    public static function pickup(Ctx $c, string $tripId, array $b): array
    {
        Perm::require($c, 'pickup');
        $t = Repo::must('trips', $c->tid(), $tripId);
        if ($t['driver_user_id'] !== $c->uid() || $t['status'] !== 'ACTIVE') throw HttpError::forbidden('not_your_active_trip');
        $ids = $b['worker_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > 60) V::invalid('worker_ids');
        $db = Db::get(); $added = 0;
        foreach ($ids as $wid) {
            if (!Util::isUuid($wid)) V::invalid('worker_ids');
            Repo::must('workers', $c->tid(), $wid);
            if ($db->insertOrSkip('trip_passengers', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'trip_id' => $tripId, 'worker_id' => $wid, 'picked_at' => Clock::nowSql(), 'dropped_at' => null, 'drop_event_site_id' => null, 'recorded_by' => $c->uid()])) $added++;
        }
        Audit::log($c->tid(), $c->uid(), 'trip.pickup', 'trip', $tripId, ['count' => $added], $c->ip);
        return ['picked' => $added, 'note' => 'PICKUP_IS_NOT_ATTENDANCE'];
    }

    public static function drop(Ctx $c, string $tripId, array $b): array
    {
        Perm::require($c, 'pickup');
        $t = Repo::must('trips', $c->tid(), $tripId);
        if ($t['driver_user_id'] !== $c->uid() || $t['status'] !== 'ACTIVE') throw HttpError::forbidden('not_your_active_trip');
        $siteId = V::uuid($b, 'event_site_id');
        Repo::must('event_sites', $c->tid(), $siteId);
        $ids = $b['worker_ids'] ?? null;
        if (!is_array($ids) || !$ids) V::invalid('worker_ids');
        $n = 0;
        foreach ($ids as $wid) {
            if (!Util::isUuid($wid)) V::invalid('worker_ids');
            $n += Db::get()->exec('UPDATE trip_passengers SET dropped_at = ?, drop_event_site_id = ? WHERE trip_id = ? AND worker_id = ? AND dropped_at IS NULL', [Clock::nowSql(), $siteId, $tripId, $wid]);
        }
        Audit::log($c->tid(), $c->uid(), 'trip.drop', 'trip', $tripId, ['count' => $n, 'site' => $siteId], $c->ip);
        return ['dropped' => $n, 'note' => 'DROP_IS_NOT_ATTENDANCE', 'next_hi' => 'जिनके पास फोन नहीं है, उनकी हाज़िरी "बिना फोन हाज़िरी" से लगाएँ।'];
    }

    /** Geofence arrival prompt returned with a driver's GPS batch (cheap, no push needed). */
    public static function arrivalPrompt(Ctx $c, array $duty, float $lat, float $lng): ?array
    {
        $trip = Db::get()->one("SELECT * FROM trips WHERE tenant_id = ? AND driver_user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
        if (!$trip) return null;
        $onboard = (int)Db::get()->val('SELECT COUNT(*) FROM trip_passengers WHERE trip_id = ? AND dropped_at IS NULL', [$trip['id']]);
        foreach (Prefill::candidateSites($c) as $s) {
            if ($s['lat'] === null) continue;
            if (\Lighthouse\Core\Util::haversineM($lat, $lng, (float)$s['lat'], (float)$s['lng']) <= (int)$s['radius_m']) {
                return ['event_site_id' => $s['event_site_id'], 'question_hi' => sprintf('आप %s पहुँच गए? कितने लेबर उतारे?', $s['name_hi']), 'onboard' => $onboard, 'note' => 'GEOFENCE_IS_NOT_PROOF'];
            }
        }
        return null;
    }
}
