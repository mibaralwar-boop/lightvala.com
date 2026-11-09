<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Labour 360 (v0.7.5): per-worker tiffin, correction requests (disputes), work-progress updates, the Admin labour
 * overview + attendance review list, and Admin labour policy / notification rules.
 *
 * Safety rules kept here:
 *  - Worker id for every /me/* call comes from the session; referenced attendance / journal lines / media must be the
 *    worker's own (no cross-worker foreign keys).
 *  - Nothing in this module posts money, stock or attendance approval. Disputes are corrected through the existing
 *    attendance-correction / journal-reversal paths, which keep the original records.
 *  - Every mutation is idempotent through client_submission_id (unique per firm) and versioned for review.
 */
final class Labour
{
    public const MEALS = ['MORNING', 'EVENING'];
    public const DISPUTE_CATEGORIES = ['ATTENDANCE', 'WAGE', 'PAYMENT', 'OTHER'];
    public const DISPUTE_OPEN = ['SUBMITTED', 'UNDER_REVIEW', 'NEEDS_INFO'];
    public const WORK_KINDS = ['WORK_STARTED', 'WORK_DONE', 'MATERIAL_RECEIVED', 'MATERIAL_RETURNED', 'PHOTO', 'NOTE'];

    /** Notification rule groups an Admin may tune. Security / device / login notices are never configurable. */
    public const NOTIFY_GROUPS = [
        'attendance_pending' => ['ATTENDANCE_PENDING'],
        'attendance_decision' => ['ATTENDANCE_APPROVED', 'ATTENDANCE_REJECTED'],
        'advance' => ['ADVANCE_REQUEST', 'ADVANCE_APPROVED', 'ADVANCE_REJECTED', 'ADVANCE_PAID'],
        'payment' => ['PAYMENT_POSTED'],
        'duty_reminder' => ['DUTY_END_REMINDER'],
        'duty_auto_off' => ['DUTY_AUTO_OFF', 'DUTY_ENDED_BY_ADMIN'],
        'dispute' => ['DISPUTE_SUBMITTED', 'DISPUTE_UPDATED'],
        'meal' => ['MEAL_CONFLICT'],
        'work_update' => ['WORK_UPDATE_SUBMITTED', 'WORK_UPDATE_REVIEWED'],
        'expense' => ['EXPENSE_PENDING'],
        'material' => ['MATERIAL_RECEIPT', 'MATERIAL_DISCREPANCY'],
    ];

    /** Safe defaults. Money-affecting policies are fixed (not configurable) until the owner approves a policy. */
    public const DEFAULTS = [
        'manager_can_approve_clean' => true,   // manager with attendance.approve may approve UNFLAGGED attendance in own sites
        'dispute_sla_hours' => 48,             // "overdue" marker only — never auto-approves
        'meal_self_report' => true,            // worker may tap "सुबह/शाम टिफिन मिला"
        'meal_backdate_days' => 1,             // today or yesterday only
        'quiet_enabled' => false,
        'quiet_start' => '22:00',
        'quiet_end' => '06:00',
        'notify' => [],                        // group => ['enabled' => bool, 'cooldown_min' => int]
    ];
    /** Shown to Admin as decided-by-code; not editable here. */
    public const FIXED_POLICIES = ['overtime' => 'DISABLED_PENDING_OWNER_POLICY', 'meal_wage_deduction' => 'DISABLED', 'gps_off_duty' => 'ALWAYS_OFF', 'half_shift' => 'ADMIN_APPROVES_FRACTION'];

    private static array $cache = [];

    // ================================================================ settings + notification rules
    public static function settingsFor(string $tenantId): array
    {
        if (isset(self::$cache[$tenantId])) return self::$cache[$tenantId];
        $row = null;
        try { $row = Db::get()->one('SELECT settings_json, version, updated_at, updated_by FROM labour_settings WHERE tenant_id = ?', [$tenantId]); } catch (\PDOException) { /* pre-006 schema */ }
        $s = ($row ? Util::dejson($row['settings_json'], []) : []) + self::DEFAULTS;
        $s['_version'] = $row ? (int)$row['version'] : 0;
        $s['_updated_at'] = $row['updated_at'] ?? null;
        return self::$cache[$tenantId] = $s;
    }

    public static function resetCache(): void { self::$cache = []; }

    /** @return array{enabled:bool,cooldown_min:int,quiet:bool} */
    public static function ruleFor(string $tenantId, string $kind): array
    {
        $s = self::settingsFor($tenantId);
        $group = null;
        foreach (self::NOTIFY_GROUPS as $g => $kinds) if (in_array($kind, $kinds, true)) { $group = $g; break; }
        $rule = $group ? ($s['notify'][$group] ?? []) : [];
        $quiet = false;
        if ($group && !empty($s['quiet_enabled'])) {
            $tz = (string)(Db::get()->val('SELECT timezone FROM tenants WHERE id = ?', [$tenantId]) ?: 'Asia/Kolkata');
            $hm = Clock::now()->setTimezone(new \DateTimeZone($tz))->format('H:i');
            $a = (string)$s['quiet_start']; $b = (string)$s['quiet_end'];
            $quiet = $a <= $b ? ($hm >= $a && $hm < $b) : ($hm >= $a || $hm < $b);
        }
        return ['enabled' => $group === null || ($rule['enabled'] ?? true), 'cooldown_min' => $group ? (int)($rule['cooldown_min'] ?? 0) : 0, 'quiet' => $quiet];
    }

    public static function settingsView(Ctx $c): array
    {
        Perm::requireAdmin($c);
        $s = self::settingsFor($c->tid());
        $history = Db::get()->all("SELECT actor_user_id, detail_json, created_at FROM audit_log WHERE tenant_id = ? AND action = 'labour.settings' ORDER BY id DESC LIMIT 20", [$c->tid()]);
        return ['settings' => array_diff_key($s, ['_version' => 1, '_updated_at' => 1]), 'version' => $s['_version'], 'updated_at' => $s['_updated_at'],
            'groups' => array_keys(self::NOTIFY_GROUPS), 'fixed_policies' => self::FIXED_POLICIES,
            'history' => array_map(fn($h) => ['by' => $h['actor_user_id'], 'at' => $h['created_at'], 'detail' => Util::dejson($h['detail_json'], [])], $history)];
    }

    public static function saveSettings(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $version = V::int($b, 'version', 0, PHP_INT_MAX);
        $in = is_array($b['settings'] ?? null) ? $b['settings'] : V::invalid('settings');
        $new = self::DEFAULTS;
        foreach (['manager_can_approve_clean', 'meal_self_report', 'quiet_enabled'] as $k) if (array_key_exists($k, $in)) $new[$k] = (bool)$in[$k];
        $new['dispute_sla_hours'] = V::int($in, 'dispute_sla_hours', 1, 720, false) ?? self::DEFAULTS['dispute_sla_hours'];
        $new['meal_backdate_days'] = V::int($in, 'meal_backdate_days', 0, 7, false) ?? self::DEFAULTS['meal_backdate_days'];
        foreach (['quiet_start', 'quiet_end'] as $k) {
            $v = (string)($in[$k] ?? self::DEFAULTS[$k]);
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) V::invalid($k);
            $new[$k] = $v;
        }
        $notify = [];
        foreach ((array)($in['notify'] ?? []) as $g => $r) {
            if (!isset(self::NOTIFY_GROUPS[$g]) || !is_array($r)) V::invalid('notify');
            $notify[$g] = ['enabled' => (bool)($r['enabled'] ?? true), 'cooldown_min' => V::int($r, 'cooldown_min', 0, 1440, false) ?? 0];
        }
        $new['notify'] = $notify;
        return Db::get()->tx(function (Db $db) use ($c, $version, $new) {
            $row = $db->one('SELECT settings_json, version FROM labour_settings WHERE tenant_id = ? FOR UPDATE', [$c->tid()]);
            $cur = $row ? (int)$row['version'] : 0;
            if ($cur !== $version) throw HttpError::conflict('stale_version', 'किसी दूसरे एडमिन ने ये सेटिंग अभी बदली है। पेज फिर से खोलें।', 'Settings were changed by someone else; reload', ['version' => $cur]);
            $old = $row ? Util::dejson($row['settings_json'], []) : [];
            if ($row) {
                $n = $db->exec('UPDATE labour_settings SET settings_json = ?, version = ?, updated_by = ?, updated_at = ? WHERE tenant_id = ? AND version = ?', [Util::json($new), $cur + 1, $c->uid(), Clock::nowSql(), $c->tid(), $cur]);
                if ($n !== 1) throw HttpError::conflict('stale_version', 'सेटिंग बदल चुकी है।', 'Concurrent change');
            } else {
                $db->insert('labour_settings', ['tenant_id' => $c->tid(), 'settings_json' => Util::json($new), 'version' => 1, 'updated_by' => $c->uid(), 'updated_at' => Clock::nowSql()]);
            }
            Audit::log($c->tid(), $c->uid(), 'labour.settings', 'tenant', $c->tid(), ['before' => $old, 'after' => $new, 'version' => $cur + 1], $c->ip);
            self::resetCache();
            return self::settingsView($c);
        });
    }

    // ================================================================ tiffin (per worker)
    private static function wid(Ctx $c): string
    {
        return $c->workerId() ?? throw HttpError::bad('no_worker_profile', 'इस खाते से लेबर प्रोफ़ाइल जुड़ी नहीं है।', 'No worker profile on this account');
    }

    /** Site + shift for a worker on a business date, from attendance first, then assignment. Never guessed from GPS. */
    private static function siteFor(string $tenantId, string $workerId, string $date): array
    {
        $db = Db::get();
        $r = $db->one('SELECT a.shift_instance_id, (SELECT g.event_site_id FROM attendance_segments g WHERE g.attendance_id = a.id ORDER BY g.started_at DESC LIMIT 1) AS event_site_id
            FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND s.business_date = ? AND a.status <> ? ORDER BY s.starts_at DESC LIMIT 1',
            [$tenantId, $workerId, $date, 'REJECTED']);
        if ($r && $r['event_site_id']) return ['event_site_id' => $r['event_site_id'], 'shift_instance_id' => $r['shift_instance_id']];
        $a = $db->one('SELECT a.event_site_id, a.shift_instance_id FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND s.business_date = ? ORDER BY s.starts_at LIMIT 1', [$tenantId, $workerId, $date]);
        return $a ?: ['event_site_id' => null, 'shift_instance_id' => null];
    }

    public static function mySubmitMeal(Ctx $c, array $b): array
    {
        $w = self::wid($c);
        $s = self::settingsFor($c->tid());
        if (empty($s['meal_self_report'])) throw new HttpError(403, 'meal_self_report_off', 'टिफिन की जानकारी सुपरवाइज़र दर्ज करेंगे।', 'Self meal reporting is turned off by Admin');
        $date = self::mealDate($c, $b, (int)$s['meal_backdate_days']);
        $where = self::siteFor($c->tid(), $w, $date);
        return self::upsertMeal($c, $w, $date, V::enum($b, 'meal', self::MEALS), !array_key_exists('received', $b) || (bool)$b['received'], 'SELF', $where['event_site_id'], $where['shift_instance_id'], V::str($b, 'client_submission_id', 64));
    }

    /** Driver / site manager records tiffin for a crew member without a phone. Same one-row-per-meal rule. */
    public static function assistedMeal(Ctx $c, array $b): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'food.confirm') && !Perm::has($c, 'attendance.assist')) throw HttpError::forbidden('missing_capability:food.confirm');
        $workerId = V::uuid($b, 'worker_id');
        $siteId = V::uuid($b, 'event_site_id');
        $w = Repo::must('workers', $c->tid(), $workerId);
        Repo::must('event_sites', $c->tid(), $siteId);
        $date = self::mealDate($c, $b, 2);
        if (!$c->isAdmin() && !Perm::canSite($c, $siteId)) {
            $dropped = Perm::has($c, 'driver') && Db::get()->val('SELECT 1 FROM trip_passengers tp JOIN trips t ON t.id = tp.trip_id WHERE tp.tenant_id = ? AND tp.worker_id = ? AND tp.drop_event_site_id = ? AND t.driver_user_id = ?',
                [$c->tid(), $workerId, $siteId, $c->uid()]);
            if (!$dropped) throw HttpError::forbidden('site_out_of_scope');
        }
        $shift = self::siteFor($c->tid(), $w['id'], $date)['shift_instance_id'];
        return self::upsertMeal($c, $w['id'], $date, V::enum($b, 'meal', self::MEALS), !array_key_exists('received', $b) || (bool)$b['received'], $c->isAdmin() ? 'SUPERVISOR' : 'ASSISTED', $siteId, $shift, V::str($b, 'client_submission_id', 64));
    }

    private static function mealDate(Ctx $c, array $b, int $backDays): string
    {
        $today = Clock::localDate($c->tz());
        $date = V::date($b, 'business_date', false) ?? $today;
        $min = (new \DateTimeImmutable($today))->modify("-$backDays day")->format('Y-m-d');
        if ($date > $today || $date < $min) throw HttpError::bad('meal_date_out_of_range', 'टिफिन सिर्फ़ आज या कल का दर्ज हो सकता है।', 'Meal date must be today or within the allowed back-dating window');
        return $date;
    }

    private static function upsertMeal(Ctx $c, string $workerId, string $date, string $meal, bool $received, string $source, ?string $siteId, ?string $shiftId, string $clientId): array
    {
        return Db::get()->tx(function (Db $db) use ($c, $workerId, $date, $meal, $received, $source, $siteId, $shiftId, $clientId) {
            if ($ex = $db->one('SELECT * FROM worker_meals WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $clientId])) {
                if ($ex['worker_id'] !== $workerId) throw HttpError::conflict('client_id_reused', 'यह एंट्री किसी और की है।', 'client_submission_id already used');
                return ['meal' => self::pubMeal($ex), '_replayed' => true];
            }
            $cur = $db->one('SELECT * FROM worker_meals WHERE tenant_id = ? AND worker_id = ? AND business_date = ? AND meal = ? FOR UPDATE', [$c->tid(), $workerId, $date, $meal]);
            if (!$cur) {
                $id = Util::uuid();
                $ins = $db->insertOrSkip('worker_meals', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'event_site_id' => $siteId, 'shift_instance_id' => $shiftId, 'business_date' => $date,
                    'meal' => $meal, 'qty' => $received ? 1 : 0, 'received' => $received ? 1 : 0, 'source' => $source, 'submitted_by' => $c->uid(), 'status' => 'RECORDED', 'conflict_json' => null,
                    'verified_by' => null, 'verified_at' => null, 'review_note' => null, 'client_submission_id' => $clientId, 'version' => 1, 'created_at' => Clock::nowSql(), 'updated_at' => null]);
                if ($ins) {
                    Audit::log($c->tid(), $c->uid(), 'meal.record', 'worker_meal', $id, ['meal' => $meal, 'received' => $received, 'source' => $source], $c->ip);
                    return ['meal' => self::pubMeal(Repo::must('worker_meals', $c->tid(), $id))];
                }
                $cur = $db->one('SELECT * FROM worker_meals WHERE tenant_id = ? AND worker_id = ? AND business_date = ? AND meal = ? FOR UPDATE', [$c->tid(), $workerId, $date, $meal]);
            }
            if (in_array($cur['status'], ['VERIFIED', 'REJECTED'], true)) {
                throw HttpError::conflict('meal_already_reviewed', 'यह टिफिन पहले ही जाँच हो चुका है। गलत हो तो शिकायत भेजें।', 'Meal already reviewed; raise a correction request', ['meal_id' => $cur['id']]);
            }
            if ($cur['submitted_by'] === $c->uid()) {
                // same person changing their own answer (हाँ -> नहीं): one row, new version
                $db->exec('UPDATE worker_meals SET received = ?, qty = ?, updated_at = ?, version = version + 1 WHERE id = ?', [$received ? 1 : 0, $received ? 1 : 0, Clock::nowSql(), $cur['id']]);
                return ['meal' => self::pubMeal(Repo::must('worker_meals', $c->tid(), $cur['id'])), 'updated' => true];
            }
            // a second reporter (self + driver): never two meals. Same answer = corroborated; different answer = Admin review.
            $reports = Util::dejson($cur['conflict_json'], []);
            $reports[] = ['by' => $c->uid(), 'source' => $source, 'received' => $received, 'site' => $siteId, 'at' => Clock::nowSql()];
            $differs = ((int)$cur['received'] === 1) !== $received || ($siteId && $cur['event_site_id'] && $siteId !== $cur['event_site_id']);
            $status = $differs ? 'CONFLICT' : $cur['status'];
            $db->exec('UPDATE worker_meals SET conflict_json = ?, status = ?, updated_at = ?, version = version + 1 WHERE id = ?', [Util::json($reports), $status, Clock::nowSql(), $cur['id']]);
            if ($differs) Notify::admins($c->tid(), 'MEAL_CONFLICT', 'meal:' . $cur['id'], []);
            Audit::log($c->tid(), $c->uid(), 'meal.second_report', 'worker_meal', $cur['id'], ['source' => $source, 'received' => $received, 'conflict' => $differs], $c->ip);
            return ['meal' => self::pubMeal(Repo::must('worker_meals', $c->tid(), $cur['id'])), 'duplicate' => true, 'conflict' => $differs];
        });
    }

    public static function myMeals(Ctx $c, array $q): array
    {
        $w = self::wid($c);
        $from = V::date($q, 'from', false) ?? Clock::now()->modify('-30 days')->format('Y-m-d');
        $rows = Db::get()->all('SELECT * FROM worker_meals WHERE tenant_id = ? AND worker_id = ? AND business_date >= ? ORDER BY business_date DESC, meal LIMIT 200', [$c->tid(), $w, $from]);
        $today = Clock::localDate($c->tz());
        $todayRows = array_values(array_filter($rows, fn($r) => $r['business_date'] === $today));
        return ['today' => $today, 'today_meals' => array_map([self::class, 'pubMeal'], $todayRows), 'meals' => array_map([self::class, 'pubMeal'], $rows),
            'self_report_enabled' => (bool)self::settingsFor($c->tid())['meal_self_report'], 'wage_deduction' => self::FIXED_POLICIES['meal_wage_deduction']];
    }

    /** Admin/manager: per-worker meals for a date, with the site aggregate (food_entries RECEIVED) for reconciliation. */
    public static function meals(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'food.confirm')) throw HttpError::forbidden('missing_capability:food.confirm');
        $date = V::date($q, 'date', false) ?? Clock::localDate($c->tz());
        $db = Db::get();
        $rows = $db->all('SELECT m.*, w.name_hi, w.code FROM worker_meals m JOIN workers w ON w.id = m.worker_id WHERE m.tenant_id = ? AND m.business_date = ? ORDER BY w.name_hi, m.meal LIMIT 2000', [$c->tid(), $date]);
        $rows = array_values(array_filter($rows, fn($r) => $c->isAdmin() || Perm::has($c, 'sites.all') || ($r['event_site_id'] && Perm::canSite($c, $r['event_site_id']))));
        $bySite = [];
        foreach ($rows as $r) {
            $k = $r['event_site_id'] ?? 'NONE';
            $bySite[$k][$r['meal']] = ($bySite[$k][$r['meal']] ?? 0) + ((int)$r['received'] === 1 && $r['status'] !== 'REJECTED' ? 1 : 0);
        }
        $recon = [];
        foreach ($bySite as $site => $m) {
            $agg = $site === 'NONE' ? [] : $db->all("SELECT meal, SUM(count_n) AS n FROM food_entries WHERE tenant_id = ? AND event_site_id = ? AND business_date = ? AND kind = 'RECEIVED' AND status = 'CONFIRMED' GROUP BY meal", [$c->tid(), $site, $date]);
            $recon[] = ['event_site_id' => $site === 'NONE' ? null : $site, 'site_code' => $site === 'NONE' ? null : $db->val('SELECT code FROM event_sites WHERE id = ?', [$site]),
                'workers_morning' => $m['MORNING'] ?? 0, 'workers_evening' => $m['EVENING'] ?? 0, 'site_received_batches' => array_column($agg, 'n', 'meal')];
        }
        return ['date' => $date, 'meals' => array_map(fn($r) => self::pubMeal($r) + ['worker_name' => $r['name_hi'], 'worker_code' => $r['code']], $rows), 'by_site' => $recon,
            'conflicts' => count(array_filter($rows, fn($r) => $r['status'] === 'CONFLICT'))];
    }

    public static function verifyMeal(Ctx $c, string $id, array $b): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'food.confirm')) throw HttpError::forbidden('missing_capability:food.confirm');
        $decision = V::enum($b, 'decision', ['verify', 'reject']);
        $version = V::int($b, 'version', 1);
        $note = V::str($b, 'note', 255, false);
        if ($decision === 'reject' && !$note) throw HttpError::bad('reason_required', 'अस्वीकार करने का कारण लिखें।', 'A reason is required');
        return Db::get()->tx(function (Db $db) use ($c, $id, $decision, $version, $note, $b) {
            $m = Repo::must('worker_meals', $c->tid(), $id, true);
            if (!$c->isAdmin() && !($m['event_site_id'] && Perm::canSite($c, $m['event_site_id']))) throw HttpError::forbidden('site_out_of_scope');
            if (!$c->isAdmin() && $m['status'] === 'CONFLICT') throw new HttpError(403, 'admin_decision_required', 'दो अलग जानकारी आई है — एडमिन तय करेंगे।', 'Conflicting reports need Admin');
            if ((int)$m['version'] !== $version) throw HttpError::conflict('stale_version', 'यह रिकॉर्ड बदल चुका है। फिर से खोलें।', 'Record changed; reload', ['version' => (int)$m['version']]);
            if (in_array($m['status'], ['VERIFIED', 'REJECTED'], true)) throw HttpError::conflict('already_decided', 'यह पहले ही तय हो चुका है।', 'Already decided');
            $received = array_key_exists('received', $b) ? (bool)$b['received'] : (int)$m['received'] === 1;
            $db->exec('UPDATE worker_meals SET status = ?, received = ?, qty = ?, verified_by = ?, verified_at = ?, review_note = ?, version = version + 1, updated_at = ? WHERE id = ? AND version = ?',
                [$decision === 'verify' ? 'VERIFIED' : 'REJECTED', $received ? 1 : 0, $received ? 1 : 0, $c->uid(), Clock::nowSql(), $note, Clock::nowSql(), $id, $version]);
            Audit::log($c->tid(), $c->uid(), 'meal.' . $decision, 'worker_meal', $id, ['before' => ['status' => $m['status'], 'received' => (int)$m['received']], 'received' => $received, 'note' => $note], $c->ip);
            return ['meal' => self::pubMeal(Repo::must('worker_meals', $c->tid(), $id))];
        });
    }

    public static function pubMeal(array $m): array
    {
        return ['id' => $m['id'], 'worker_id' => $m['worker_id'], 'business_date' => (string)$m['business_date'], 'meal' => $m['meal'], 'received' => (int)$m['received'] === 1,
            'source' => $m['source'], 'status' => $m['status'], 'event_site_id' => $m['event_site_id'], 'reports' => Util::dejson($m['conflict_json'], []), 'review_note' => $m['review_note'],
            'version' => (int)$m['version'], 'created_at' => $m['created_at']];
    }

    // ================================================================ disputes / correction requests
    public static function mySubmitDispute(Ctx $c, array $b): array
    {
        $w = self::wid($c);
        $db = Db::get();
        $clientId = V::str($b, 'client_submission_id', 64);
        if ($ex = $db->one('SELECT * FROM labour_disputes WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $clientId])) {
            if ($ex['worker_id'] !== $w) throw HttpError::conflict('client_id_reused', 'यह एंट्री किसी और की है।', 'client_submission_id already used');
            return ['dispute' => self::pubDispute($ex), '_replayed' => true];
        }
        $cat = V::enum($b, 'category', self::DISPUTE_CATEGORIES);
        $msg = V::str($b, 'message', 1000);
        if (mb_strlen(trim($msg)) < 3) V::invalid('message');
        $attId = V::uuid($b, 'attendance_id', false);
        if ($attId && !$db->val('SELECT 1 FROM attendance WHERE id = ? AND tenant_id = ? AND worker_id = ?', [$attId, $c->tid(), $w])) throw HttpError::notFound('attendance');
        $entryId = V::uuid($b, 'journal_entry_id', false);
        if ($entryId && !$db->val("SELECT 1 FROM journal_lines WHERE entry_id = ? AND tenant_id = ? AND party_type = 'WORKER' AND party_id = ?", [$entryId, $c->tid(), $w])) throw HttpError::notFound('entry');
        $mediaId = V::uuid($b, 'media_id', false);
        if ($mediaId && !$db->val('SELECT 1 FROM media WHERE id = ? AND tenant_id = ? AND uploaded_by = ?', [$mediaId, $c->tid(), $c->uid()])) throw HttpError::notFound('media');
        $id = Util::uuid();
        return $db->tx(function (Db $db) use ($c, $b, $w, $cat, $msg, $attId, $entryId, $mediaId, $clientId, $id) {
            $ok = $db->insertOrSkip('labour_disputes', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $w, 'category' => $cat, 'attendance_id' => $attId, 'journal_entry_id' => $entryId,
                'business_date' => V::date($b, 'business_date', false), 'shift_kind' => V::enum($b, 'shift_kind', ['DAY', 'NIGHT'], false), 'message' => $msg,
                'requested_change' => V::str($b, 'requested_change', 500, false), 'media_id' => $mediaId, 'status' => 'SUBMITTED', 'submitted_by' => $c->uid(), 'reviewer_id' => null,
                'decision_reason' => null, 'client_submission_id' => $clientId, 'version' => 1, 'created_at' => Clock::nowSql(), 'updated_at' => null]);
            if (!$ok) return ['dispute' => self::pubDispute($db->one('SELECT * FROM labour_disputes WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $clientId])), '_replayed' => true];
            self::disputeEvent($c, $id, 'SUBMIT', null, 'SUBMITTED', null);
            Audit::log($c->tid(), $c->uid(), 'dispute.submit', 'labour_dispute', $id, ['category' => $cat], $c->ip);
            Notify::admins($c->tid(), 'DISPUTE_SUBMITTED', 'disp:' . $id, ['category' => $cat]);
            return ['dispute' => self::pubDispute(Repo::must('labour_disputes', $c->tid(), $id))];
        });
    }

    public static function myReplyDispute(Ctx $c, string $id, array $b): array
    {
        $w = self::wid($c);
        $note = V::str($b, 'message', 500);
        return Db::get()->tx(function (Db $db) use ($c, $w, $id, $note) {
            $d = Repo::must('labour_disputes', $c->tid(), $id, true);
            if ($d['worker_id'] !== $w) throw HttpError::notFound('dispute'); // never reveal another worker's case
            if ($d['status'] !== 'NEEDS_INFO') throw HttpError::conflict('not_waiting_for_you', 'इस शिकायत पर अभी आपसे जानकारी नहीं माँगी गई है।', 'Dispute is not waiting for information');
            $db->exec("UPDATE labour_disputes SET status = 'UNDER_REVIEW', version = version + 1, updated_at = ? WHERE id = ?", [Clock::nowSql(), $id]);
            self::disputeEvent($c, $id, 'WORKER_REPLY', 'NEEDS_INFO', 'UNDER_REVIEW', $note);
            Notify::admins($c->tid(), 'DISPUTE_UPDATED', 'disp:' . $id . ':v' . ((int)$d['version'] + 1), []);
            return ['dispute' => self::pubDispute(Repo::must('labour_disputes', $c->tid(), $id))];
        });
    }

    public static function myDisputes(Ctx $c): array
    {
        $w = self::wid($c);
        $rows = Db::get()->all('SELECT * FROM labour_disputes WHERE tenant_id = ? AND worker_id = ? ORDER BY created_at DESC LIMIT 100', [$c->tid(), $w]);
        return ['disputes' => array_map(fn($d) => self::pubDispute($d, true), $rows)];
    }

    public static function disputes(Ctx $c, array $q): array
    {
        Perm::requireAdmin($c);
        $status = V::enum($q, 'status', array_merge(['OPEN', 'ALL', 'APPROVED', 'REJECTED', 'CLOSED'], self::DISPUTE_OPEN), false) ?? 'OPEN';
        $sql = 'SELECT d.*, w.name_hi, w.code FROM labour_disputes d JOIN workers w ON w.id = d.worker_id WHERE d.tenant_id = ?'; $p = [$c->tid()];
        if ($status === 'OPEN') { $sql .= " AND d.status IN ('SUBMITTED','UNDER_REVIEW','NEEDS_INFO')"; }
        elseif ($status !== 'ALL') { $sql .= ' AND d.status = ?'; $p[] = $status; }
        $sla = (int)self::settingsFor($c->tid())['dispute_sla_hours'];
        $cut = Clock::now()->modify("-$sla hours")->format('Y-m-d H:i:s');
        $rows = Db::get()->all($sql . ' ORDER BY d.created_at LIMIT 300', $p);
        return ['sla_hours' => $sla, 'disputes' => array_map(fn($d) => self::pubDispute($d, true) + ['worker_name' => $d['name_hi'], 'worker_code' => $d['code'],
            'overdue' => in_array($d['status'], self::DISPUTE_OPEN, true) && $d['created_at'] < $cut], $rows)];
    }

    /** Admin review. Approving records the decision; the actual fix uses attendance "correct" or a journal reversal. */
    public static function decideDispute(Ctx $c, string $id, array $b): array
    {
        Perm::requireAdmin($c);
        $action = V::enum($b, 'action', ['review', 'need_info', 'approve', 'reject', 'close']);
        $version = V::int($b, 'version', 1);
        $reason = V::str($b, 'reason', 500, false);
        if ($action !== 'review' && (!$reason || mb_strlen(trim($reason)) < 3)) throw HttpError::bad('reason_required', 'फ़ैसले का कारण लिखें — लेबर को यही दिखेगा।', 'A reason is required; the worker sees it');
        $to = ['review' => 'UNDER_REVIEW', 'need_info' => 'NEEDS_INFO', 'approve' => 'APPROVED', 'reject' => 'REJECTED', 'close' => 'CLOSED'][$action];
        return Db::get()->tx(function (Db $db) use ($c, $id, $action, $version, $reason, $to) {
            $d = Repo::must('labour_disputes', $c->tid(), $id, true);
            if ((int)$d['version'] !== $version) throw HttpError::conflict('stale_version', 'यह शिकायत बदल चुकी है। फिर से खोलें।', 'Record changed; reload', ['version' => (int)$d['version']]);
            $allowed = ['SUBMITTED' => ['review', 'need_info', 'approve', 'reject'], 'UNDER_REVIEW' => ['need_info', 'approve', 'reject'], 'NEEDS_INFO' => ['review', 'approve', 'reject', 'close'],
                'APPROVED' => ['close'], 'REJECTED' => ['close'], 'CLOSED' => []][$d['status']] ?? [];
            if (!in_array($action, $allowed, true)) throw HttpError::conflict('bad_transition', 'इस स्थिति में यह कदम नहीं हो सकता।', "Cannot $action a {$d['status']} dispute");
            $db->exec('UPDATE labour_disputes SET status = ?, reviewer_id = ?, decision_reason = COALESCE(?, decision_reason), version = version + 1, updated_at = ? WHERE id = ? AND version = ?',
                [$to, $c->uid(), $reason, Clock::nowSql(), $id, $version]);
            self::disputeEvent($c, $id, strtoupper($action), $d['status'], $to, $reason);
            Audit::log($c->tid(), $c->uid(), 'dispute.' . $action, 'labour_dispute', $id, ['from' => $d['status'], 'to' => $to, 'reason' => $reason], $c->ip);
            $u = $db->val('SELECT id FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $d['worker_id']]);
            if ($u) Notify::user($c->tid(), $u, 'DISPUTE_UPDATED', 'disp:' . $id . ':' . $to . ':' . ((int)$d['version'] + 1), ['status' => $to]);
            return ['dispute' => self::pubDispute(Repo::must('labour_disputes', $c->tid(), $id), true)];
        });
    }

    private static function disputeEvent(Ctx $c, string $disputeId, string $action, ?string $from, string $to, ?string $note): void
    {
        Db::get()->insert('labour_dispute_events', ['tenant_id' => $c->tid(), 'dispute_id' => $disputeId, 'actor_user_id' => $c->uid(), 'action' => $action,
            'from_status' => $from, 'to_status' => $to, 'note' => $note, 'created_at' => Clock::nowSql()]);
    }

    public static function pubDispute(array $d, bool $withEvents = false): array
    {
        $out = ['id' => $d['id'], 'worker_id' => $d['worker_id'], 'category' => $d['category'], 'attendance_id' => $d['attendance_id'], 'journal_entry_id' => $d['journal_entry_id'],
            'business_date' => $d['business_date'] !== null ? (string)$d['business_date'] : null, 'shift_kind' => $d['shift_kind'], 'message' => $d['message'], 'requested_change' => $d['requested_change'],
            'media_id' => $d['media_id'], 'status' => $d['status'], 'decision_reason' => $d['decision_reason'], 'version' => (int)$d['version'], 'created_at' => $d['created_at'], 'updated_at' => $d['updated_at']];
        if ($withEvents) $out['events'] = Db::get()->all('SELECT action, from_status, to_status, note, created_at FROM labour_dispute_events WHERE tenant_id = ? AND dispute_id = ? ORDER BY id', [$d['tenant_id'], $d['id']]);
        return $out;
    }

    // ================================================================ work updates (review only)
    public static function mySubmitWork(Ctx $c, array $b): array
    {
        $w = self::wid($c);
        $db = Db::get();
        $clientId = V::str($b, 'client_submission_id', 64);
        if ($ex = $db->one('SELECT * FROM work_updates WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $clientId])) {
            if ($ex['worker_id'] !== $w) throw HttpError::conflict('client_id_reused', 'यह एंट्री किसी और की है।', 'client_submission_id already used');
            return ['work_update' => self::pubWork($ex), '_replayed' => true];
        }
        $kind = V::enum($b, 'kind', self::WORK_KINDS);
        $siteId = V::uuid($b, 'event_site_id', false);
        $today = Clock::localDate($c->tz());
        if ($siteId) {
            Repo::must('event_sites', $c->tid(), $siteId);
            $from = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
            $mine = $db->val('SELECT 1 FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND a.event_site_id = ? AND s.business_date BETWEEN ? AND ?', [$c->tid(), $w, $siteId, $from, $today])
                || $db->val('SELECT 1 FROM attendance a JOIN attendance_segments g ON g.attendance_id = a.id JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND g.event_site_id = ? AND s.business_date BETWEEN ? AND ?', [$c->tid(), $w, $siteId, $from, $today]);
            if (!$mine) throw new HttpError(403, 'site_not_assigned', 'इस जगह पर आपका काम नहीं लगा है।', 'You are not assigned to this site');
        } else {
            $siteId = self::siteFor($c->tid(), $w, $today)['event_site_id'];
        }
        $task = Repo::ref('work_tasks', $c->tid(), $b, 'work_task_id');
        if ($task && $siteId && $task['event_site_id'] !== $siteId) V::invalid('work_task_id');
        $mediaId = V::uuid($b, 'media_id', false);
        if ($mediaId && !$db->val('SELECT 1 FROM media WHERE id = ? AND tenant_id = ? AND uploaded_by = ?', [$mediaId, $c->tid(), $c->uid()])) throw HttpError::notFound('media');
        if ($kind === 'PHOTO' && !$mediaId) V::missing('media_id');
        $note = V::str($b, 'note', 500, false);
        $id = Util::uuid();
        $ok = $db->insertOrSkip('work_updates', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $w, 'user_id' => $c->uid(), 'event_site_id' => $siteId, 'work_task_id' => $task['id'] ?? null,
            'kind' => $kind, 'note' => $note, 'media_id' => $mediaId, 'status' => 'SUBMITTED', 'reviewer_id' => null, 'review_note' => null, 'reviewed_at' => null,
            'client_submission_id' => $clientId, 'version' => 1, 'created_at' => Clock::nowSql()]);
        if (!$ok) return ['work_update' => self::pubWork($db->one('SELECT * FROM work_updates WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $clientId])), '_replayed' => true];
        Audit::log($c->tid(), $c->uid(), 'work_update.submit', 'work_update', $id, ['kind' => $kind, 'site' => $siteId], $c->ip);
        if ($siteId) Notify::staffForSite($c->tid(), $siteId, 'work.verify', 'WORK_UPDATE_SUBMITTED', 'wupd:' . $siteId . ':' . $today, []);
        return ['work_update' => self::pubWork(Repo::must('work_updates', $c->tid(), $id))];
    }

    public static function myWork(Ctx $c): array
    {
        $w = self::wid($c);
        $rows = Db::get()->all('SELECT u.*, es.code AS site_code FROM work_updates u LEFT JOIN event_sites es ON es.id = u.event_site_id WHERE u.tenant_id = ? AND u.worker_id = ? ORDER BY u.created_at DESC LIMIT 100', [$c->tid(), $w]);
        return ['work_updates' => array_map(fn($r) => self::pubWork($r) + ['site_code' => $r['site_code']], $rows)];
    }

    public static function workUpdates(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'work.verify')) throw HttpError::forbidden('missing_capability:work.verify');
        $status = V::enum($q, 'status', ['SUBMITTED', 'APPROVED', 'NEEDS_CORRECTION', 'ALL'], false) ?? 'SUBMITTED';
        $sql = 'SELECT u.*, w.name_hi, w.code, es.code AS site_code FROM work_updates u JOIN workers w ON w.id = u.worker_id LEFT JOIN event_sites es ON es.id = u.event_site_id WHERE u.tenant_id = ?'; $p = [$c->tid()];
        if ($status !== 'ALL') { $sql .= ' AND u.status = ?'; $p[] = $status; }
        $rows = Db::get()->all($sql . ' ORDER BY u.created_at DESC LIMIT 300', $p);
        $rows = array_values(array_filter($rows, fn($r) => $c->isAdmin() || Perm::has($c, 'sites.all') || ($r['event_site_id'] && Perm::canSite($c, $r['event_site_id']))));
        return ['work_updates' => array_map(fn($r) => self::pubWork($r) + ['worker_name' => $r['name_hi'], 'worker_code' => $r['code'], 'site_code' => $r['site_code']], $rows)];
    }

    public static function decideWork(Ctx $c, string $id, array $b): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'work.verify')) throw HttpError::forbidden('missing_capability:work.verify');
        $decision = V::enum($b, 'decision', ['approve', 'needs_correction']);
        $version = V::int($b, 'version', 1);
        $note = V::str($b, 'note', 255, false);
        if ($decision === 'needs_correction' && !$note) throw HttpError::bad('reason_required', 'क्या सुधारना है, लिखें।', 'Say what needs correction');
        return Db::get()->tx(function (Db $db) use ($c, $id, $decision, $version, $note) {
            $u = Repo::must('work_updates', $c->tid(), $id, true);
            if (!$c->isAdmin() && !Perm::has($c, 'sites.all') && !($u['event_site_id'] && Perm::canSite($c, $u['event_site_id']))) throw HttpError::forbidden('site_out_of_scope');
            if ($u['user_id'] === $c->uid()) throw new HttpError(403, 'second_approver_required', 'अपना ही काम खुद मंज़ूर नहीं कर सकते।', 'Cannot review own update');
            if ((int)$u['version'] !== $version) throw HttpError::conflict('stale_version', 'यह रिकॉर्ड बदल चुका है। फिर से खोलें।', 'Record changed; reload', ['version' => (int)$u['version']]);
            if ($u['status'] !== 'SUBMITTED') throw HttpError::conflict('already_decided', 'यह पहले ही तय हो चुका है।', 'Already decided');
            $to = $decision === 'approve' ? 'APPROVED' : 'NEEDS_CORRECTION';
            $db->exec('UPDATE work_updates SET status = ?, reviewer_id = ?, review_note = ?, reviewed_at = ?, version = version + 1 WHERE id = ? AND version = ?', [$to, $c->uid(), $note, Clock::nowSql(), $id, $version]);
            Audit::log($c->tid(), $c->uid(), 'work_update.' . $decision, 'work_update', $id, ['note' => $note], $c->ip);
            Notify::user($c->tid(), $u['user_id'], 'WORK_UPDATE_REVIEWED', 'wupd:' . $id . ':' . $to, ['status' => $to]);
            return ['work_update' => self::pubWork(Repo::must('work_updates', $c->tid(), $id))];
        });
    }

    public static function pubWork(array $u): array
    {
        return ['id' => $u['id'], 'worker_id' => $u['worker_id'], 'kind' => $u['kind'], 'event_site_id' => $u['event_site_id'], 'work_task_id' => $u['work_task_id'], 'note' => $u['note'],
            'media_id' => $u['media_id'], 'status' => $u['status'], 'review_note' => $u['review_note'], 'reviewed_at' => $u['reviewed_at'], 'version' => (int)$u['version'], 'created_at' => $u['created_at']];
    }

    // ================================================================ Admin labour overview + attendance review
    /** Site ids a manager may see; null = all sites of the firm. */
    private static function scopeSites(Ctx $c): ?array
    {
        if ($c->isAdmin() || Perm::has($c, 'sites.all')) return null;
        return array_column(Db::get()->all('SELECT event_site_id FROM manager_sites WHERE tenant_id = ? AND user_id = ?', [$c->tid(), $c->uid()]), 'event_site_id');
    }

    private static function inList(array $ids): string { return $ids ? implode(',', array_fill(0, count($ids), '?')) : "'__none__'"; }

    public static function overview(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'attendance.approve')) throw HttpError::forbidden('missing_capability:attendance.approve');
        $db = Db::get();
        $tid = $c->tid();
        $date = V::date($q, 'date', false) ?? Clock::localDate($c->tz());
        $scope = self::scopeSites($c);
        $siteSql = $scope === null ? '' : ' AND %s IN (' . self::inList($scope) . ')';
        $sp = $scope ?? [];
        $sched = [];
        foreach (['DAY', 'NIGHT'] as $k) {
            $sched[$k] = (int)$db->val('SELECT COUNT(DISTINCT a.worker_id) FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND s.business_date = ? AND s.kind = ?' . sprintf($siteSql, 'a.event_site_id'), array_merge([$tid, $date, $k], $sp));
        }
        $attSite = $scope === null ? '' : ' AND EXISTS (SELECT 1 FROM attendance_segments g WHERE g.attendance_id = a.id AND g.event_site_id IN (' . self::inList($scope) . '))';
        $pendingAtt = (int)$db->val("SELECT COUNT(*) FROM attendance a WHERE a.tenant_id = ? AND a.status = 'PENDING_VERIFICATION'" . $attSite, array_merge([$tid], $sp));
        $onDuty = $db->all("SELECT d.id, d.last_fix_at, d.confirmed_event_site_id FROM duty_sessions d WHERE d.tenant_id = ? AND d.status = 'ACTIVE'", [$tid]);
        if ($scope !== null) $onDuty = array_values(array_filter($onDuty, fn($d) => $d['confirmed_event_site_id'] && in_array($d['confirmed_event_site_id'], $scope, true)));
        $staleCut = Clock::now()->modify('-15 minutes')->getTimestamp();
        $stale = count(array_filter($onDuty, fn($d) => $d['last_fix_at'] === null || Clock::parse($d['last_fix_at'])->getTimestamp() < $staleCut));
        $out = ['date' => $date, 'scope' => $scope === null ? 'FIRM' : 'ASSIGNED_SITES',
            'active_workers' => (int)$db->val("SELECT COUNT(*) FROM workers WHERE tenant_id = ? AND status = 'ACTIVE'", [$tid]),
            'scheduled_day' => $sched['DAY'], 'scheduled_night' => $sched['NIGHT'], 'on_duty_now' => count($onDuty), 'location_stale' => $stale,
            'attendance_pending' => $pendingAtt,
            'attendance_today' => (int)$db->val('SELECT COUNT(*) FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND s.business_date = ?' . $attSite, array_merge([$tid, $date], $sp)),
            'meal_conflicts' => (int)$db->val("SELECT COUNT(*) FROM worker_meals WHERE tenant_id = ? AND status = 'CONFLICT'", [$tid]),
            'work_updates_pending' => (int)$db->val("SELECT COUNT(*) FROM work_updates WHERE tenant_id = ? AND status = 'SUBMITTED'" . sprintf($siteSql, 'event_site_id'), array_merge([$tid], $sp)),
        ];
        if ($c->isAdmin() || Perm::has($c, 'payroll.view')) {
            $out['advance_requests_pending'] = (int)$db->val("SELECT COUNT(*) FROM advance_requests WHERE tenant_id = ? AND status = 'REQUESTED'", [$tid]);
            $bal = Payroll::balancesFor($tid, array_column($db->all("SELECT id FROM workers WHERE tenant_id = ?", [$tid]), 'id'));
            $out['wages_outstanding_paise'] = array_sum(array_map(fn($b) => (int)($b['pending_wages_paise'] ?? 0), $bal));
            $out['unpaid_workers'] = count(array_filter($bal, fn($b) => (int)($b['pending_wages_paise'] ?? 0) > 0));
        }
        if ($c->isAdmin()) $out['disputes_open'] = (int)$db->val("SELECT COUNT(*) FROM labour_disputes WHERE tenant_id = ? AND status IN ('SUBMITTED','UNDER_REVIEW','NEEDS_INFO')", [$tid]);
        return $out;
    }

    /** Filterable, paginated, scope-checked attendance list for the review screen and CSV export. */
    public static function attendanceReview(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        if (!Perm::has($c, 'attendance.approve')) throw HttpError::forbidden('missing_capability:attendance.approve');
        $db = Db::get();
        $p = [$c->tid()];
        $sql = 'SELECT a.*, w.name_hi, w.code, s.kind AS shift_kind, s.business_date FROM attendance a JOIN workers w ON w.id = a.worker_id JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ?';
        $status = V::enum($q, 'status', ['PENDING_VERIFICATION', 'APPROVED', 'REJECTED', 'ALL'], false) ?? 'PENDING_VERIFICATION';
        if ($status !== 'ALL') { $sql .= ' AND a.status = ?'; $p[] = $status; }
        if ($d = V::date($q, 'from', false)) { $sql .= ' AND s.business_date >= ?'; $p[] = $d; }
        if ($d = V::date($q, 'to', false)) { $sql .= ' AND s.business_date <= ?'; $p[] = $d; }
        if ($k = V::enum($q, 'shift', ['DAY', 'NIGHT'], false)) { $sql .= ' AND s.kind = ?'; $p[] = $k; }
        if ($site = V::uuid($q, 'site', false)) { $sql .= ' AND EXISTS (SELECT 1 FROM attendance_segments g WHERE g.attendance_id = a.id AND g.event_site_id = ?)'; $p[] = $site; }
        $scope = self::scopeSites($c);
        if ($scope !== null) { $sql .= ' AND EXISTS (SELECT 1 FROM attendance_segments g WHERE g.attendance_id = a.id AND g.event_site_id IN (' . self::inList($scope) . '))'; $p = array_merge($p, $scope); }
        if (($term = trim((string)($q['q'] ?? ''))) !== '') { $sql .= ' AND (w.name_hi LIKE ? OR w.name_en LIKE ? OR w.code LIKE ?)'; $like = '%' . mb_substr($term, 0, 60) . '%'; array_push($p, $like, $like, $like); }
        $flag = isset($q['flag']) && $q['flag'] !== '' ? V::enum($q, 'flag', ['LATE', 'EARLY_LEAVE', 'UNASSIGNED_SITE', 'MOCK_GPS', 'NO_GPS', 'GPS_FAR', 'ASSISTED', 'AUTO_OFF', 'NO_MANAGER_ON_SITE', 'MULTI_SITE']) : null;
        $limit = V::int($q, 'limit', 1, 500, false) ?? 100;
        $page = V::int($q, 'page', 1, 10000, false) ?? 1;
        $rows = $db->all($sql . ' ORDER BY s.business_date DESC, s.starts_at DESC, w.name_hi LIMIT ' . ($limit + 1) . ' OFFSET ' . (($page - 1) * $limit), $p);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $out = [];
        foreach ($rows as $r) {
            $pub = Attendance::publicAttendance($r);
            $flags = $pub['flags'];
            if (count(array_unique(array_column($pub['segments'], 'event_site_id'))) > 1) $flags[] = 'MULTI_SITE';
            if ($flag && !in_array($flag, $flags, true)) continue;
            $earn = $db->one("SELECT amount_paise, rate_paise, fraction, rate_source FROM earnings WHERE tenant_id = ? AND attendance_id = ? AND status = 'POSTED'", [$c->tid(), $r['id']]);
            $out[] = $pub + ['all_flags' => array_values(array_unique($flags)), 'worker_name' => $r['name_hi'], 'worker_code' => $r['code'], 'shift_kind' => $r['shift_kind'], 'business_date' => (string)$r['business_date'],
                'needs_admin' => (bool)array_intersect($flags, Attendance::ADMIN_FLAGS), 'decision_reason' => $r['decision_reason'],
                'earning' => $earn ? ['amount_paise' => (int)$earn['amount_paise'], 'rate_paise' => (int)$earn['rate_paise'], 'fraction' => (float)$earn['fraction'], 'rate_source' => $earn['rate_source'] ?? 'WORKER'] : null];
        }
        return ['attendance' => $out, 'page' => $page, 'has_more' => $more];
    }
}
