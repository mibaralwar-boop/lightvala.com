<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/** Venues, parties, items, vehicles, events, event sites, work tasks, shifts, assignments, manager scope. */
final class Masters
{
    private static function canManageEvents(Ctx $c): void { if (!$c->isAdmin()) Perm::require($c, 'events.manage'); }

    public static function createVenue(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $id = Util::uuid();
        $aliases = isset($b['aliases']) && is_array($b['aliases']) ? array_values(array_filter(array_map(fn($a) => is_string($a) ? mb_substr(trim($a), 0, 80) : null, $b['aliases']))) : [];
        Db::get()->insert('venues', ['id' => $id, 'tenant_id' => $c->tid(), 'name_hi' => V::str($b, 'name_hi', 160), 'name_en' => V::str($b, 'name_en', 160), 'aliases_json' => Util::json($aliases),
            'lat' => V::float($b, 'lat', -90, 90, false), 'lng' => V::float($b, 'lng', -180, 180, false), 'radius_m' => V::int($b, 'radius_m', 30, 5000, false) ?? (int)$c->setting('geofence_default_m', 150),
            'address' => V::str($b, 'address', 255, false), 'contact' => V::str($b, 'contact', 120, false), 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'venue.create', 'venue', $id, [], $c->ip);
        return ['venue' => Repo::must('venues', $c->tid(), $id)];
    }

    public static function createParty(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $id = Util::uuid();
        Db::get()->insert('parties', ['id' => $id, 'tenant_id' => $c->tid(), 'kind' => V::enum($b, 'kind', ['CLIENT', 'VENDOR']), 'name' => V::str($b, 'name', 160), 'phone' => V::str($b, 'phone', 20, false), 'created_at' => Clock::nowSql()]);
        return ['party' => Repo::must('parties', $c->tid(), $id)];
    }

    public static function createItem(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $id = Util::uuid();
        $aliases = isset($b['aliases']) && is_array($b['aliases']) ? array_values(array_filter($b['aliases'], 'is_string')) : [];
        Db::get()->insert('items', ['id' => $id, 'tenant_id' => $c->tid(), 'sku' => V::str($b, 'sku', 40), 'name_hi' => V::str($b, 'name_hi', 120), 'name_en' => V::str($b, 'name_en', 120),
            'category' => V::enum($b, 'category', ['PAR', 'MOVING_HEAD', 'LED', 'TRUSS', 'RIGGING', 'CABLE', 'POWER', 'CONTROLLER', 'DMX', 'JHALAR', 'DECOR', 'ACCESSORY']),
            'unit' => V::str($b, 'unit', 12, false) ?? 'pcs', 'aliases_json' => Util::json($aliases), 'ownership' => V::enum($b, 'ownership', ['OWNED', 'RENTED'], false) ?? 'OWNED',
            'serial_tracked' => !empty($b['serial_tracked']) ? 1 : 0, 'replacement_cost_paise' => V::int($b, 'replacement_cost_paise', 0, 100_000_000_00, false), 'created_at' => Clock::nowSql()]);
        return ['item' => Repo::must('items', $c->tid(), $id)];
    }

    public static function createVehicle(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $id = Util::uuid();
        Db::get()->insert('vehicles', ['id' => $id, 'tenant_id' => $c->tid(), 'reg_no' => strtoupper(V::str($b, 'reg_no', 20)), 'label' => V::str($b, 'label', 80, false), 'ownership' => V::enum($b, 'ownership', ['OWNED', 'HIRED'], false) ?? 'OWNED', 'created_at' => Clock::nowSql()]);
        return ['vehicle' => Repo::must('vehicles', $c->tid(), $id)];
    }

    public static function createEvent(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $start = V::date($b, 'start_date'); $end = V::date($b, 'end_date');
        if ($end < $start) V::invalid('end_date');
        $client = V::uuid($b, 'client_party_id', false);
        if ($client && Repo::must('parties', $c->tid(), $client)['kind'] !== 'CLIENT') V::invalid('client_party_id');
        $id = Util::uuid();
        $code = V::str($b, 'code', 30, false) ?? 'EV-' . strtoupper(substr(str_replace('-', '', $id), 0, 6));
        Db::get()->insert('events', ['id' => $id, 'tenant_id' => $c->tid(), 'code' => $code, 'title' => V::str($b, 'title', 200), 'client_party_id' => $client, 'start_date' => $start, 'end_date' => $end,
            'status' => 'PLANNED', 'quoted_paise' => V::int($b, 'quoted_paise', 0, 100_000_000_00, false), 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'event.create', 'event', $id, ['code' => $code], $c->ip);
        return ['event' => Repo::must('events', $c->tid(), $id)];
    }

    public static function createSite(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $event = Repo::must('events', $c->tid(), V::uuid($b, 'event_id'));
        $venue = Repo::must('venues', $c->tid(), V::uuid($b, 'venue_id'));
        $vendor = V::uuid($b, 'vendor_party_id', false);
        if ($vendor && Repo::must('parties', $c->tid(), $vendor)['kind'] !== 'VENDOR') V::invalid('vendor_party_id');
        $starts = V::datetime($b, 'starts_at'); $ends = V::datetime($b, 'ends_at');
        if ($ends <= $starts) V::invalid('ends_at');
        $id = Util::uuid();
        $code = V::str($b, 'code', 30, false) ?? 'JOB-' . strtoupper(substr(str_replace('-', '', $id), 0, 6));
        Db::get()->insert('event_sites', ['id' => $id, 'tenant_id' => $c->tid(), 'event_id' => $event['id'], 'venue_id' => $venue['id'], 'code' => $code, 'vendor_party_id' => $vendor,
            'starts_at' => $starts, 'ends_at' => $ends, 'status' => 'PLANNED', 'version' => 1, 'created_at' => Clock::nowSql()]);
        Stock::location($c->tid(), 'SITE', $id, $code);
        if ($c->isManager()) Db::get()->insert('manager_sites', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'user_id' => $c->uid(), 'event_site_id' => $id, 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'site.create', 'event_site', $id, ['code' => $code, 'venue' => $venue['name_en']], $c->ip);
        return ['site' => Repo::must('event_sites', $c->tid(), $id)];
    }

    public const SITE_FLOW = ['PLANNED', 'STAFFED', 'EQUIPMENT_ALLOCATED', 'DISPATCHED', 'AT_SITE', 'SETUP_IN_PROGRESS', 'SETUP_COMPLETED', 'LIVE_EVENT', 'DISMANTLING', 'RETURN_IN_TRANSIT', 'RETURNS_RECONCILED', 'CLOSED'];

    public static function setSiteStatus(Ctx $c, string $id, array $b): array
    {
        self::canManageEvents($c); // authorize before validating input (CLOSED/CANCELLED additionally Admin-only below)
        $to = V::enum($b, 'status', array_merge(self::SITE_FLOW, ['CANCELLED']));
        $site = Repo::must('event_sites', $c->tid(), $id, true);
        if ($to === 'CLOSED' || $to === 'CANCELLED') Perm::requireAdmin($c); else { self::canManageEvents($c); Perm::requireSite($c, $id); }
        if ($to === 'CLOSED') {
            $check = self::closeChecklist($c, $id);
            if (!$check['can_close']) throw HttpError::conflict('close_blocked', 'साइट बंद नहीं हो सकती — कुछ जाँच बाकी है।', 'Closure checks failed', ['checks' => $check]);
        }
        Db::get()->exec('UPDATE event_sites SET status = ?, version = version + 1 WHERE id = ?', [$to, $id]);
        Audit::log($c->tid(), $c->uid(), 'site.status', 'event_site', $id, ['from' => $site['status'], 'to' => $to], $c->ip);
        return ['site' => Repo::must('event_sites', $c->tid(), $id)];
    }

    /** Event-site final closure gate: verified tasks with photos, stock reconciled, no open suggestions/attendance/expenses. */
    public static function closeChecklist(Ctx $c, string $siteId): array
    {
        $db = Db::get();
        $tasks = $db->all('SELECT id, title, status, photo_required FROM work_tasks WHERE tenant_id = ? AND event_site_id = ?', [$c->tid(), $siteId]);
        $unverified = array_values(array_filter($tasks, fn($t) => $t['status'] !== 'VERIFIED'));
        $photos = (int)$db->val("SELECT COUNT(*) FROM media WHERE tenant_id = ? AND event_site_id = ? AND kind = 'PHOTO' AND purpose = 'COMPLETION'", [$c->tid(), $siteId]);
        $rec = Stock::reconcile($c, $siteId);
        $openGroups = (int)$db->val("SELECT COUNT(*) FROM suggestion_groups WHERE tenant_id = ? AND event_site_id = ? AND status = 'OPEN'", [$c->tid(), $siteId]);
        $pendingAtt = (int)$db->val("SELECT COUNT(DISTINCT a.id) FROM attendance a JOIN attendance_segments g ON g.attendance_id = a.id WHERE a.tenant_id = ? AND g.event_site_id = ? AND a.status = 'PENDING_VERIFICATION'", [$c->tid(), $siteId]);
        $pendingExp = (int)$db->val("SELECT COUNT(*) FROM expenses WHERE tenant_id = ? AND event_site_id = ? AND status = 'SUBMITTED'", [$c->tid(), $siteId]);
        $checks = ['tasks_verified' => !$unverified, 'completion_photo_present' => $photos > 0, 'stock_reconciled' => $rec['balanced'], 'no_open_suggestions' => $openGroups === 0,
            'no_pending_attendance' => $pendingAtt === 0, 'no_pending_expenses' => $pendingExp === 0];
        return ['checks' => $checks, 'can_close' => !in_array(false, $checks, true), 'unverified_tasks' => $unverified, 'stock_exceptions' => $rec['exceptions']];
    }

    public static function createTask(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $siteId = V::uuid($b, 'event_site_id');
        Repo::must('event_sites', $c->tid(), $siteId); Perm::requireSite($c, $siteId);
        $item = V::uuid($b, 'item_id', false);
        if ($item) Repo::must('items', $c->tid(), $item);
        $id = Util::uuid();
        Db::get()->insert('work_tasks', ['id' => $id, 'tenant_id' => $c->tid(), 'event_site_id' => $siteId, 'item_id' => $item, 'title' => V::str($b, 'title', 160), 'planned_qty' => V::int($b, 'planned_qty', 0, 100000, false),
            'verified_qty' => null, 'photo_required' => 1, 'status' => 'PLANNED', 'verified_by' => null, 'verified_at' => null, 'version' => 1, 'created_at' => Clock::nowSql()]);
        return ['task' => Repo::must('work_tasks', $c->tid(), $id)];
    }

    /** Assign a worker to a site for a shift. Two sites in one shift is allowed (still one wage). Warns on clash with another shift window. */
    public static function assign(Ctx $c, array $b): array
    {
        self::canManageEvents($c);
        $worker = Repo::must('workers', $c->tid(), V::uuid($b, 'worker_id'));
        $siteId = V::uuid($b, 'event_site_id');
        Repo::must('event_sites', $c->tid(), $siteId); Perm::requireSite($c, $siteId);
        $shift = Payroll::ensureShift($c->tenant, V::date($b, 'business_date'), V::enum($b, 'shift_kind', ['DAY', 'NIGHT']));
        $db = Db::get();
        $warnings = [];
        $others = $db->all('SELECT es.code FROM assignments a JOIN event_sites es ON es.id = a.event_site_id WHERE a.tenant_id = ? AND a.worker_id = ? AND a.shift_instance_id = ? AND a.event_site_id <> ?', [$c->tid(), $worker['id'], $shift['id'], $siteId]);
        if ($others) $warnings[] = ['type' => 'MULTI_SITE_SAME_SHIFT', 'sites' => array_column($others, 'code'), 'note' => 'One shift wage only; cost split by time'];
        if (!$db->insertOrSkip('assignments', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'worker_id' => $worker['id'], 'shift_instance_id' => $shift['id'], 'event_site_id' => $siteId, 'note' => V::str($b, 'note', 255, false), 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()])) {
            $warnings[] = ['type' => 'ALREADY_ASSIGNED'];
        }
        return ['shift_instance_id' => $shift['id'], 'warnings' => $warnings];
    }

    public static function grantManagerSite(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $u = Repo::must('users', $c->tid(), V::uuid($b, 'user_id'));
        if ($u['role'] !== 'MANAGER') throw HttpError::bad('not_manager', 'यह यूज़र मैनेजर नहीं है।', 'User is not a manager');
        $siteId = V::uuid($b, 'event_site_id'); Repo::must('event_sites', $c->tid(), $siteId);
        Db::get()->insertOrSkip('manager_sites', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'user_id' => $u['id'], 'event_site_id' => $siteId, 'created_at' => Clock::nowSql()]);
        Audit::log($c->tid(), $c->uid(), 'manager.site_grant', 'user', $u['id'], ['site' => $siteId], $c->ip);
        return ['ok' => true];
    }

    /** Calendar for Admin/Manager (scope-filtered). Multi-day events + many sites per date. */
    public static function calendar(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $from = V::date($q, 'from'); $to = V::date($q, 'to');
        $rows = Db::get()->all("SELECT es.id, es.code, es.status, es.starts_at, es.ends_at, v.name_hi, v.name_en, e.title, e.code AS event_code, e.start_date, e.end_date, cp.name AS client, vp.name AS vendor,
                (SELECT COUNT(DISTINCT a.worker_id) FROM assignments a WHERE a.event_site_id = es.id) AS workers_assigned
            FROM event_sites es JOIN venues v ON v.id = es.venue_id JOIN events e ON e.id = es.event_id LEFT JOIN parties cp ON cp.id = e.client_party_id LEFT JOIN parties vp ON vp.id = es.vendor_party_id
            WHERE es.tenant_id = ? AND e.end_date >= ? AND e.start_date <= ? ORDER BY es.starts_at", [$c->tid(), $from, $to]);
        return ['sites' => array_values(array_filter($rows, fn($r) => Perm::canSite($c, $r['id'])))];
    }
}
