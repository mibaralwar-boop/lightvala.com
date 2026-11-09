<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Clock, Ctx, Db, HttpError, Util, V};

/**
 * Self-service views. Worker id ALWAYS comes from the session, never from the request,
 * so Labour A can never fetch Labour B's data by changing a URL/parameter.
 */
final class Me
{
    private static function wid(Ctx $c): string
    {
        return $c->workerId() ?? throw HttpError::bad('no_worker_profile', 'इस खाते से लेबर प्रोफ़ाइल जुड़ी नहीं है।', 'No worker profile on this account');
    }

    public static function dashboard(Ctx $c): array
    {
        $w = self::wid($c);
        $db = Db::get();
        $duty = Duty::state($c);
        $today = Clock::localDate($c->tz());
        $shift = Payroll::currentShift($c->tenant);
        $todayJobs = self::jobs($c, $today, $today)['jobs'];
        $next = $db->one("SELECT s.business_date, s.kind, es.code, v.name_hi, v.name_en, es.starts_at FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id JOIN event_sites es ON es.id = a.event_site_id JOIN venues v ON v.id = es.venue_id
            WHERE a.tenant_id = ? AND a.worker_id = ? AND s.starts_at > ? ORDER BY s.starts_at LIMIT 1", [$c->tid(), $w, Clock::nowSql()]);
        $monthStart = substr($today, 0, 8) . '01';
        $daysThisMonth = (int)$db->val("SELECT COUNT(DISTINCT s.business_date) FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND a.status = 'APPROVED' AND s.business_date >= ?", [$c->tid(), $w, $monthStart]);
        $pendingVerification = (int)$db->val("SELECT COUNT(*) FROM attendance WHERE tenant_id = ? AND worker_id = ? AND status = 'PENDING_VERIFICATION'", [$c->tid(), $w]);
        return ['today' => $today, 'shift' => ['kind' => $shift['kind'], 'business_date' => $shift['business_date']], 'duty' => $duty['duty'], 'today_jobs' => $todayJobs, 'next_job' => $next,
            'balance' => Payroll::balance($c->tid(), $w), 'approved_days_this_month' => $daysThisMonth, 'attendance_pending_verification' => $pendingVerification,
            'server_time' => Clock::nowSql(), 'data_freshness' => 'LIVE_FROM_SERVER'];
    }

    /** Month calendar. Dates with no work are simply absent (client renders them blank). */
    public static function calendar(Ctx $c, array $q): array
    {
        $w = self::wid($c);
        $month = V::str($q, 'month', 7, false) ?? substr(Clock::localDate($c->tz()), 0, 7);
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) V::invalid('month');
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from));
        $db = Db::get();
        $days = [];
        foreach ($db->all('SELECT s.business_date, s.kind, es.code, v.name_hi FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id JOIN event_sites es ON es.id = a.event_site_id JOIN venues v ON v.id = es.venue_id
            WHERE a.tenant_id = ? AND a.worker_id = ? AND s.business_date BETWEEN ? AND ?', [$c->tid(), $w, $from, $to]) as $r) {
            $days[$r['business_date']]['scheduled'][] = ['shift' => $r['kind'], 'site_code' => $r['code'], 'venue_hi' => $r['name_hi']];
        }
        foreach ($db->all('SELECT a.id, a.status, s.business_date, s.kind FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? AND s.business_date BETWEEN ? AND ?', [$c->tid(), $w, $from, $to]) as $r) {
            $days[$r['business_date']]['attendance'][] = ['shift' => $r['kind'], 'status' => $r['status'], 'sites' => array_column($db->all('SELECT DISTINCT es.code FROM attendance_segments g JOIN event_sites es ON es.id = g.event_site_id WHERE g.attendance_id = ?', [$r['id']]), 'code')];
        }
        foreach (Payroll::earningStatuses($c->tid(), $w, $from, $to) as $e) $days[$e['business_date']]['earnings'][] = $e;
        $today = Clock::localDate($c->tz());
        foreach ($days as $d => &$info) {
            $earn = $info['earnings'] ?? [];
            $att = $info['attendance'] ?? [];
            if ($earn) {
                $out = array_sum(array_column($earn, 'outstanding_paise')); $set = array_sum(array_column($earn, 'settled_paise'));
                $info['state'] = $out === 0 ? 'PAID_FULL' : ($set > 0 ? 'PAID_PARTIAL' : 'UNPAID');
                $info['amount_paise'] = array_sum(array_column($earn, 'amount_paise')); $info['outstanding_paise'] = $out;
            } elseif (array_filter($att, fn($a) => $a['status'] === 'PENDING_VERIFICATION')) $info['state'] = 'PENDING_VERIFICATION';
            elseif ($att && !array_filter($att, fn($a) => $a['status'] !== 'REJECTED')) $info['state'] = 'REJECTED';
            else $info['state'] = $d >= $today ? 'SCHEDULED' : 'SCHEDULED_PAST';
        }
        unset($info);
        ksort($days);
        return ['month' => $month, 'days' => $days, 'legend' => ['PAID_FULL' => 'green', 'PAID_PARTIAL' => 'yellow', 'UNPAID' => 'orange', 'PENDING_VERIFICATION' => 'outline', 'SCHEDULED' => 'purple', 'NO_WORK' => 'blank']];
    }

    public static function jobs(Ctx $c, ?string $from = null, ?string $to = null): array
    {
        $w = self::wid($c);
        $from ??= Clock::now()->modify('-30 days')->format('Y-m-d'); $to ??= Clock::now()->modify('+30 days')->format('Y-m-d');
        $rows = Db::get()->all('SELECT s.business_date, s.kind, s.starts_at, s.ends_at, es.id AS event_site_id, es.code, es.status, v.name_hi, v.name_en, v.address, e.title, a.note
            FROM assignments a JOIN shift_instances s ON s.id = a.shift_instance_id JOIN event_sites es ON es.id = a.event_site_id JOIN venues v ON v.id = es.venue_id JOIN events e ON e.id = es.event_id
            WHERE a.tenant_id = ? AND a.worker_id = ? AND s.business_date BETWEEN ? AND ? ORDER BY s.starts_at', [$c->tid(), $w, $from, $to]);
        return ['jobs' => $rows]; // no coworker names, no pay of others
    }

    public static function attendance(Ctx $c): array
    {
        $w = self::wid($c);
        $rows = Db::get()->all('SELECT a.*, s.business_date, s.kind FROM attendance a JOIN shift_instances s ON s.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.worker_id = ? ORDER BY s.starts_at DESC LIMIT 120', [$c->tid(), $w]);
        return ['attendance' => array_map(fn($r) => Attendance::publicAttendance($r) + ['business_date' => $r['business_date'], 'shift' => $r['kind']], $rows)];
    }

    public static function ledger(Ctx $c): array
    {
        $w = self::wid($c);
        $db = Db::get();
        $lines = $db->all("SELECT e.id, e.kind, e.occurred_on, e.memo, e.created_at, a.code AS account, l.debit_paise, l.credit_paise FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id
            WHERE l.tenant_id = ? AND l.party_type = 'WORKER' AND l.party_id = ? AND a.code IN ('WAGES_PAYABLE','WORKER_ADV') ORDER BY e.occurred_on, e.created_at LIMIT 1000", [$c->tid(), $w]);
        $rows = [];
        foreach ($lines as $l) {
            $rows[] = ['entry_id' => $l['id'], 'date' => $l['occurred_on'], 'kind' => $l['kind'], 'account' => $l['account'], 'memo' => $l['memo'],
                'effect_on_pending_wages_paise' => $l['account'] === 'WAGES_PAYABLE' ? (int)$l['credit_paise'] - (int)$l['debit_paise'] : 0,
                'effect_on_advance_paise' => $l['account'] === 'WORKER_ADV' ? (int)$l['debit_paise'] - (int)$l['credit_paise'] : 0];
        }
        return ['balance' => Payroll::balance($c->tid(), $w), 'days' => Payroll::earningStatuses($c->tid(), $w), 'transactions' => $rows];
    }

    public static function advances(Ctx $c): array
    {
        $w = self::wid($c);
        return ['advance_requests' => array_map([Payroll::class, 'publicAdvance'], Db::get()->all('SELECT * FROM advance_requests WHERE tenant_id = ? AND worker_id = ? ORDER BY created_at DESC LIMIT 100', [$c->tid(), $w]))];
    }

    public static function media(Ctx $c): array
    {
        return ['media' => array_map([Media::class, 'pub'], Db::get()->all('SELECT * FROM media WHERE tenant_id = ? AND uploaded_by = ? ORDER BY created_at DESC LIMIT 100', [$c->tid(), $c->uid()]))];
    }

    public static function notifications(Ctx $c): array
    {
        return ['notifications' => Db::get()->all('SELECT id, kind, payload_json, read_at, created_at FROM notifications WHERE tenant_id = ? AND user_id = ? ORDER BY created_at DESC LIMIT 100', [$c->tid(), $c->uid()]),
            'unread' => (int)Db::get()->val('SELECT COUNT(*) FROM notifications WHERE tenant_id = ? AND user_id = ? AND read_at IS NULL', [$c->tid(), $c->uid()])];
    }

    /** Mark one (or all) of the caller's OWN notifications read. Another user's id is simply "not found". */
    public static function markRead(Ctx $c, ?string $id): array
    {
        $db = Db::get();
        if ($id === null) return ['marked' => $db->exec('UPDATE notifications SET read_at = ? WHERE tenant_id = ? AND user_id = ? AND read_at IS NULL', [Clock::nowSql(), $c->tid(), $c->uid()])];
        if (!preg_match('/^[0-9a-f-]{36}$/', $id) || !$db->val('SELECT 1 FROM notifications WHERE id = ? AND tenant_id = ? AND user_id = ?', [$id, $c->tid(), $c->uid()])) throw HttpError::notFound('notification');
        $db->exec('UPDATE notifications SET read_at = COALESCE(read_at, ?) WHERE id = ?', [Clock::nowSql(), $id]);
        return ['marked' => 1];
    }

    public static function setLang(Ctx $c, array $b): array
    {
        $lang = V::enum($b, 'lang', ['hi', 'en']);
        Db::get()->exec('UPDATE users SET lang = ? WHERE id = ?', [$lang, $c->uid()]);
        return ['lang' => $lang];
    }
}
