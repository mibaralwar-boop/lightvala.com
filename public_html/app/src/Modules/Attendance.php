<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Attendance is distinct from duty and GPS. Lifecycle: PENDING_VERIFICATION -> APPROVED | REJECTED (| CORRECTED by Admin).
 * UNIQUE(worker, shift instance) prevents double attendance; overlapping custom shifts are refused.
 * Only APPROVED attendance creates a wage earning.
 */
final class Attendance
{
    /** Flags that a manager may not clear: Admin decides (partial-shift policy is ADMIN_DECIDES by default). */
    public const ADMIN_FLAGS = ['LATE', 'EARLY_LEAVE', 'UNASSIGNED_SITE', 'MOCK_GPS', 'NO_MANAGER_ON_SITE', 'AUTO_OFF', 'GPS_FAR'];

    public static function selfCheckIn(Ctx $c, array $duty, array $site, array $b): array
    {
        $db = Db::get();
        $workerId = $c->workerId();
        $shift = Payroll::currentShift($c->tenant);
        self::assertNoOverlap($c->tid(), $workerId, $shift);
        $flags = [];
        $assigned = (bool)$db->val('SELECT 1 FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ? AND event_site_id = ?', [$c->tid(), $workerId, $shift['id'], $site['id']]);
        if (!$assigned) $flags[] = 'UNASSIGNED_SITE';
        $venue = $db->one('SELECT * FROM venues WHERE id = ? AND tenant_id = ?', [$site['venue_id'], $c->tid()]);
        $evidence = ['location_kind' => 'worker_device'];
        $source = 'SELF_NO_GPS';
        if ($duty['last_lat'] !== null && $duty['last_fix_at'] !== null) {
            $evidence += ['lat' => (float)$duty['last_lat'], 'lng' => (float)$duty['last_lng'], 'accuracy_m' => $duty['last_accuracy_m'] !== null ? (int)$duty['last_accuracy_m'] : null, 'fix_at' => $duty['last_fix_at'], 'mock' => (int)$duty['last_is_mock'] === 1];
            if ((int)$duty['last_is_mock'] === 1) $flags[] = 'MOCK_GPS';
            if ($venue && $venue['lat'] !== null) {
                $dist = Util::haversineM((float)$duty['last_lat'], (float)$duty['last_lng'], (float)$venue['lat'], (float)$venue['lng']);
                $evidence['distance_to_venue_m'] = (int)round($dist);
                if ($dist > (int)$venue['radius_m'] + min(300, (int)($duty['last_accuracy_m'] ?? 50))) $flags[] = 'GPS_FAR';
            }
            $source = 'SELF_GPS';
        } else {
            $flags[] = 'NO_GPS';
        }
        $lateGrace = (int)$c->setting('late_grace_min', 30);
        if (Clock::now()->getTimestamp() > Clock::parse($shift['starts_at'])->getTimestamp() + $lateGrace * 60) $flags[] = 'LATE';
        $existing = $db->one('SELECT * FROM attendance WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ? FOR UPDATE', [$c->tid(), $workerId, $shift['id']]);
        if ($existing) {
            // re-check-in in the same shift (app restart / back from break): just make sure a segment for this site is open
            if (!in_array($existing['status'], ['PENDING_VERIFICATION', 'APPROVED'], true)) throw HttpError::conflict('attendance_closed', 'इस शिफ्ट की हाज़िरी पहले ही तय हो चुकी है।', 'Attendance for this shift already decided');
            self::openSegment($c->tid(), $existing['id'], $site['id'], $source);
            return self::publicAttendance(Repo::must('attendance', $c->tid(), $existing['id']));
        }
        $id = Util::uuid();
        try {
            $db->insert('attendance', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'shift_instance_id' => $shift['id'], 'status' => 'PENDING_VERIFICATION', 'source' => $source,
                'submitted_by' => $c->uid(), 'submitted_device_binding_id' => $c->deviceBindingId, 'duty_session_id' => $duty['id'], 'evidence_json' => Util::json($evidence),
                'flags_json' => Util::json(array_values(array_unique($flags))), 'check_in_at' => Clock::nowSql(), 'check_out_at' => null, 'payable_fraction' => null,
                'decided_by' => null, 'decided_at' => null, 'decision_reason' => null, 'version' => 1, 'created_at' => Clock::nowSql()]);
        } catch (\PDOException $e) {
            if (!Db::isUniqueViolation($e)) throw $e;
            throw HttpError::conflict('duplicate_attendance', 'इस शिफ्ट की हाज़िरी पहले से दर्ज है।', 'Attendance already exists for this shift');
        }
        self::openSegment($c->tid(), $id, $site['id'], $source);
        Audit::log($c->tid(), $c->uid(), 'attendance.self', 'attendance', $id, ['source' => $source, 'flags' => $flags], $c->ip);
        Notify::staffForSite($c->tid(), $site['id'], 'attendance.approve', 'ATTENDANCE_PENDING', 'attpend:' . $site['id'] . ':' . $shift['id'], ['site' => $site['code']]);
        return self::publicAttendance(Repo::must('attendance', $c->tid(), $id));
    }

    private static function assertNoOverlap(string $tenantId, string $workerId, array $shift): void
    {
        $clash = Db::get()->one("SELECT a.id, s.kind, s.business_date FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id
            WHERE a.tenant_id = ? AND a.worker_id = ? AND a.status NOT IN ('REJECTED') AND a.shift_instance_id <> ? AND s.starts_at < ? AND s.ends_at > ?",
            [$tenantId, $workerId, $shift['id'], $shift['ends_at'], $shift['starts_at']]);
        if ($clash) throw HttpError::conflict('overlapping_shift', 'इसी समय की दूसरी शिफ्ट की हाज़िरी पहले से है।', 'Overlapping shift attendance exists', ['attendance_id' => $clash['id']]);
    }

    private static function openSegment(string $tenantId, string $attendanceId, string $siteId, string $source): void
    {
        $db = Db::get();
        $open = $db->one('SELECT * FROM attendance_segments WHERE tenant_id = ? AND attendance_id = ? AND ended_at IS NULL', [$tenantId, $attendanceId]);
        if ($open && $open['event_site_id'] === $siteId) return;
        if ($open) $db->exec('UPDATE attendance_segments SET ended_at = ? WHERE id = ?', [Clock::nowSql(), $open['id']]);
        $db->insert('attendance_segments', ['id' => Util::uuid(), 'tenant_id' => $tenantId, 'attendance_id' => $attendanceId, 'event_site_id' => $siteId, 'started_at' => Clock::nowSql(), 'ended_at' => null, 'source' => $source, 'created_at' => Clock::nowSql()]);
    }

    public static function switchSite(Ctx $c, array $duty, string $siteId): array
    {
        $db = Db::get();
        $att = $db->one("SELECT * FROM attendance WHERE tenant_id = ? AND worker_id = ? AND duty_session_id = ? AND status IN ('PENDING_VERIFICATION','APPROVED') FOR UPDATE", [$c->tid(), $c->workerId(), $duty['id']]);
        if (!$att) return self::selfCheckIn($c, $duty, Repo::must('event_sites', $c->tid(), $siteId), []);
        self::openSegment($c->tid(), $att['id'], $siteId, 'SELF_SITE_CHANGE');
        if (!$db->val('SELECT 1 FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ? AND event_site_id = ?', [$c->tid(), $c->workerId(), $att['shift_instance_id'], $siteId])) {
            $flags = Util::dejson($att['flags_json'], []);
            if (!in_array('UNASSIGNED_SITE', $flags, true)) { $flags[] = 'UNASSIGNED_SITE'; $db->exec('UPDATE attendance SET flags_json = ? WHERE id = ?', [Util::json($flags), $att['id']]); }
        }
        return self::publicAttendance(Repo::must('attendance', $c->tid(), $att['id']));
    }

    public static function closeOnDutyEnd(string $tenantId, array $duty, bool $auto): void
    {
        $db = Db::get();
        $att = $db->one('SELECT a.*, s.ends_at AS shift_ends FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.duty_session_id = ? AND a.check_out_at IS NULL', [$tenantId, $duty['id']]);
        if (!$att) return;
        $flags = Util::dejson($att['flags_json'], []);
        $now = Clock::now();
        if ($now->getTimestamp() < Clock::parse($att['shift_ends'])->getTimestamp() - 30 * 60 && !$auto) $flags[] = 'EARLY_LEAVE';
        if ($auto) $flags[] = 'AUTO_OFF';
        $db->exec('UPDATE attendance SET check_out_at = ?, flags_json = ? WHERE id = ?', [Clock::nowSql(), Util::json(array_values(array_unique($flags))), $att['id']]);
        $db->exec('UPDATE attendance_segments SET ended_at = ? WHERE attendance_id = ? AND ended_at IS NULL', [Clock::nowSql(), $att['id']]);
    }

    /**
     * Manager/driver-assisted attendance for no-phone / feature-phone / forgot-phone labour.
     * Location evidence is labelled as the ASSISTANT's device; it is never stored as the worker's own position.
     */
    public static function assisted(Ctx $c, array $b): array
    {
        Perm::require($c, 'attendance.assist');
        $workerId = V::uuid($b, 'worker_id');
        $siteId = V::uuid($b, 'event_site_id');
        $method = V::enum($b, 'verified_by', ['PHOTO_MATCH', 'ID_CARD', 'QR_BADGE', 'KNOWN_PERSONALLY']);
        $kind = V::enum($b, 'shift_kind', ['DAY', 'NIGHT'], false);
        $date = V::date($b, 'business_date', false);
        $noManager = !empty($b['no_manager_on_site']);
        $db = Db::get();
        return $db->tx(function (Db $db) use ($c, $b, $workerId, $siteId, $method, $kind, $date, $noManager) {
            $worker = Repo::must('workers', $c->tid(), $workerId);
            if ($worker['status'] !== 'ACTIVE') throw HttpError::bad('worker_inactive', 'यह लेबर सक्रिय नहीं है।', 'Worker not active');
            $site = Repo::must('event_sites', $c->tid(), $siteId);
            $shift = ($kind && $date) ? Payroll::ensureShift($c->tenant, $date, $kind) : Payroll::currentShift($c->tenant);
            $isDriver = Perm::has($c, 'driver') && !$c->isAdmin();
            if (!$c->isAdmin() && !Perm::canSite($c, $siteId)) {
                // a driver may assist only workers he actually dropped at this site in this shift
                $dropped = $isDriver && $db->val('SELECT 1 FROM trip_passengers tp JOIN trips t ON t.id = tp.trip_id WHERE tp.tenant_id = ? AND tp.worker_id = ? AND tp.drop_event_site_id = ? AND t.driver_user_id = ? AND tp.dropped_at >= ?',
                    [$c->tid(), $workerId, $siteId, $c->uid(), $shift['starts_at']]);
                if (!$dropped) throw HttpError::forbidden('site_out_of_scope');
            }
            self::assertNoOverlap($c->tid(), $workerId, $shift);
            $assistantDuty = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
            $evidence = ['location_kind' => 'assistant_device', 'assistant_user_id' => $c->uid(), 'verified_by' => $method, 'note' => V::str($b, 'note', 255, false)];
            if ($assistantDuty && $assistantDuty['last_lat'] !== null) $evidence += ['assistant_lat' => (float)$assistantDuty['last_lat'], 'assistant_lng' => (float)$assistantDuty['last_lng'], 'assistant_fix_at' => $assistantDuty['last_fix_at']];
            $flags = ['ASSISTED'];
            if ($noManager) $flags[] = 'NO_MANAGER_ON_SITE';
            if (!$db->val('SELECT 1 FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ? AND event_site_id = ?', [$c->tid(), $workerId, $shift['id'], $siteId])) $flags[] = 'UNASSIGNED_SITE';
            $source = $c->isAdmin() ? 'ADMIN_ENTRY' : ($isDriver && !Perm::has($c, 'attendance.approve') ? 'DRIVER_ASSISTED' : 'MANAGER_ASSISTED');
            $existing = $db->one('SELECT * FROM attendance WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ?', [$c->tid(), $workerId, $shift['id']]);
            if ($existing) {
                if ($existing['status'] === 'REJECTED') throw HttpError::conflict('attendance_closed', 'इस शिफ्ट की हाज़िरी अस्वीकार हो चुकी है। एडमिन सुधार करेगा।', 'Rejected; Admin correction needed');
                self::openSegment($c->tid(), $existing['id'], $siteId, $source);
                return ['attendance' => self::publicAttendance(Repo::must('attendance', $c->tid(), $existing['id'])), 'existing' => true];
            }
            $id = Util::uuid();
            try {
                $db->insert('attendance', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'shift_instance_id' => $shift['id'], 'status' => 'PENDING_VERIFICATION', 'source' => $source,
                    'submitted_by' => $c->uid(), 'submitted_device_binding_id' => $c->deviceBindingId, 'duty_session_id' => null, 'evidence_json' => Util::json($evidence),
                    'flags_json' => Util::json($flags), 'check_in_at' => Clock::nowSql(), 'check_out_at' => null, 'payable_fraction' => null, 'decided_by' => null, 'decided_at' => null,
                    'decision_reason' => null, 'version' => 1, 'created_at' => Clock::nowSql()]);
            } catch (\PDOException $e) {
                if (!Db::isUniqueViolation($e)) throw $e;
                throw HttpError::conflict('duplicate_attendance', 'इस शिफ्ट की हाज़िरी पहले से दर्ज है।', 'Attendance already exists');
            }
            self::openSegment($c->tid(), $id, $siteId, $source);
            Audit::log($c->tid(), $c->uid(), 'attendance.assisted', 'attendance', $id, ['worker_id' => $workerId, 'site' => $siteId, 'verified_by' => $method, 'source' => $source], $c->ip);
            return ['attendance' => self::publicAttendance(Repo::must('attendance', $c->tid(), $id))];
        });
    }

    /** Approve / reject (manager in scope or admin) and Admin correction. Optimistic lock via version. */
    public static function decide(Ctx $c, string $id, array $b): array
    {
        Perm::requireStaff($c);
        $decision = V::enum($b, 'decision', ['approve', 'reject', 'correct']);
        $version = V::int($b, 'version', 1);
        $fraction = isset($b['payable_fraction']) ? V::float($b, 'payable_fraction', 0.001, 1.0) : null;
        $reason = V::str($b, 'reason', 255, false);
        // v0.7.5 (L04): rejecting, correcting or paying part of a shift always needs a reason the worker can see
        if (($decision !== 'approve' || ($fraction !== null && $fraction < 1.0)) && ($reason === null || mb_strlen(trim($reason)) < 3)) {
            throw HttpError::bad('reason_required', 'अस्वीकार / सुधार / आधी शिफ्ट का कारण लिखना ज़रूरी है।', 'A reason is required to reject, correct or pay part of a shift');
        }
        return Db::get()->tx(function (Db $db) use ($c, $id, $decision, $version, $fraction, $reason) {
            $att = Repo::must('attendance', $c->tid(), $id, true);
            if ((int)$att['version'] !== $version) throw HttpError::conflict('stale_version', 'यह रिकॉर्ड बदल चुका है। फिर से खोलें।', 'Record changed; reload', ['version' => (int)$att['version']]);
            $flags = Util::dejson($att['flags_json'], []);
            $needsAdmin = array_intersect($flags, self::ADMIN_FLAGS) || ($fraction !== null && $fraction < 1.0) || $decision === 'correct';
            if (!$c->isAdmin()) {
                Perm::require($c, 'attendance.approve');
                foreach ($db->all('SELECT DISTINCT event_site_id FROM attendance_segments WHERE attendance_id = ?', [$id]) as $s) Perm::requireSite($c, $s['event_site_id']);
                if (!Labour::settingsFor($c->tid())['manager_can_approve_clean']) throw new HttpError(403, 'admin_decision_required', 'इस फर्म में हाज़िरी सिर्फ़ एडमिन मंज़ूर करते हैं।', 'Firm policy: only Admin decides attendance');
                if ($needsAdmin) throw new HttpError(403, 'admin_decision_required', 'इस हाज़िरी पर एडमिन फ़ैसला करेगा (देर/जल्दी/बिना असाइन/GPS समस्या)।', 'Flags require Admin decision', ['flags' => array_values(array_intersect($flags, self::ADMIN_FLAGS))]);
                if ($att['submitted_by'] === $c->uid() && in_array($att['source'], ['MANAGER_ASSISTED', 'DRIVER_ASSISTED'], true)) {
                    throw new HttpError(403, 'second_approver_required', 'जिसने हाज़िरी लगाई, वही मंज़ूर नहीं कर सकता।', 'Assistant cannot approve own assisted entry');
                }
            }
            if ($decision === 'correct') {
                Payroll::reverseEarning($c->tid(), $c->uid(), $id, $reason ?? 'attendance correction');
                $newStatus = $fraction !== null ? 'APPROVED' : 'REJECTED';
            } else {
                if ($att['status'] !== 'PENDING_VERIFICATION') throw HttpError::conflict('already_decided', 'यह हाज़िरी पहले ही तय हो चुकी है।', 'Already decided');
                $newStatus = $decision === 'approve' ? 'APPROVED' : 'REJECTED';
                if ($newStatus === 'APPROVED' && array_intersect($flags, self::ADMIN_FLAGS) && $fraction === null && $c->setting('partial_shift_policy', 'ADMIN_DECIDES') === 'ADMIN_DECIDES') {
                    throw HttpError::bad('fraction_required', 'देर/जल्दी वाली हाज़िरी पर शिफ्ट का हिस्सा (पूरा = 1) बताना ज़रूरी है।', 'payable_fraction required for flagged attendance');
                }
            }
            $newVersion = $version + 1;
            $n = $db->exec('UPDATE attendance SET status = ?, payable_fraction = ?, decided_by = ?, decided_at = ?, decision_reason = ?, version = ? WHERE id = ? AND version = ?',
                [$newStatus, $newStatus === 'APPROVED' ? number_format($fraction ?? 1.0, 3, '.', '') : null, $c->uid(), Clock::nowSql(), $reason, $newVersion, $id, $version]);
            if ($n !== 1) throw HttpError::conflict('stale_version', 'यह रिकॉर्ड बदल चुका है।', 'Concurrent change');
            $earning = null;
            if ($newStatus === 'APPROVED') {
                $att = Repo::must('attendance', $c->tid(), $id);
                $earning = Payroll::accrue($c->tid(), $c->uid(), $att, $fraction ?? 1.0);
            }
            Audit::log($c->tid(), $c->uid(), 'attendance.' . $decision, 'attendance', $id, ['status' => $newStatus, 'fraction' => $fraction, 'reason' => $reason, 'flags' => $flags], $c->ip);
            $u = $db->one('SELECT id FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $att['worker_id']]);
            if ($u) Notify::user($c->tid(), $u['id'], 'ATTENDANCE_' . $newStatus, 'att:' . $id . ':' . $newVersion);
            return ['attendance' => self::publicAttendance(Repo::must('attendance', $c->tid(), $id)), 'earning_id' => $earning];
        });
    }

    public static function pending(Ctx $c): array
    {
        Perm::requireStaff($c);
        if (!$c->isAdmin()) Perm::require($c, 'attendance.approve');
        $rows = Db::get()->all("SELECT a.*, w.name_hi, w.code, w.photo_media_id, s.kind AS shift_kind, s.business_date,
                (SELECT es.code FROM attendance_segments g JOIN event_sites es ON es.id = g.event_site_id WHERE g.attendance_id = a.id ORDER BY g.started_at LIMIT 1) AS first_site_code
            FROM attendance a JOIN workers w ON w.id = a.worker_id JOIN shift_instances s ON s.id = a.shift_instance_id
            WHERE a.tenant_id = ? AND a.status = 'PENDING_VERIFICATION' ORDER BY s.business_date, w.name_hi LIMIT 300", [$c->tid()]);
        $out = [];
        foreach ($rows as $r) {
            if (!$c->isAdmin() && !Perm::has($c, 'sites.all')) {
                $ok = false;
                foreach (Db::get()->all('SELECT DISTINCT event_site_id FROM attendance_segments WHERE attendance_id = ?', [$r['id']]) as $s) if (Perm::canSite($c, $s['event_site_id'])) $ok = true;
                if (!$ok) continue;
            }
            $out[] = self::publicAttendance($r) + ['worker_name' => $r['name_hi'], 'worker_code' => $r['code'], 'shift_kind' => $r['shift_kind'], 'business_date' => $r['business_date'], 'site_code' => $r['first_site_code']];
        }
        return ['pending' => $out];
    }

    public static function publicAttendance(array $a): array
    {
        $segs = Db::get()->all('SELECT g.event_site_id, es.code, g.started_at, g.ended_at, g.source FROM attendance_segments g JOIN event_sites es ON es.id = g.event_site_id WHERE g.attendance_id = ? ORDER BY g.started_at', [$a['id']]);
        return ['id' => $a['id'], 'worker_id' => $a['worker_id'], 'shift_instance_id' => $a['shift_instance_id'], 'status' => $a['status'], 'source' => $a['source'],
            'evidence' => Util::dejson($a['evidence_json'], []), 'flags' => Util::dejson($a['flags_json'], []), 'check_in_at' => $a['check_in_at'], 'check_out_at' => $a['check_out_at'],
            'payable_fraction' => $a['payable_fraction'] !== null ? (float)$a['payable_fraction'] : null, 'version' => (int)$a['version'], 'segments' => $segs];
    }
}
