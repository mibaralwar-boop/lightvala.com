<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Wages = worker's own per-shift rate snapshot x approved payable fraction (default 1 = one full shift).
 * One wage per (worker, shift instance) — enforced by UNIQUE(attendance_id) on earnings and UNIQUE(worker, shift) on attendance.
 * Site changes inside a shift only split the cost centre allocation; they never create a second wage.
 *
 * Journal patterns (all through Ledger):
 *   EARNING          Dr WAGE_EXP (per site)        Cr WAGES_PAYABLE (worker)
 *   ADVANCE_ISSUED   Dr WORKER_ADV (worker)        Cr CASH/BANK/UPI            <- the only cash out for an advance
 *   ADVANCE_APPLIED  Dr WAGES_PAYABLE (worker)     Cr WORKER_ADV (worker)      <- non-cash offset, no new expense
 *   WAGE_PAYMENT     Dr WAGES_PAYABLE (worker)     Cr CASH/BANK/UPI
 */
final class Payroll
{
    // ---------------------------------------------------------------- shifts
    /** Firm-level shift instance for a local business date; created lazily from firm settings. Night crosses midnight as one row. */
    public static function ensureShift(Ctx|array $tenantOrCtx, string $businessDate, string $kind): array
    {
        $tenant = $tenantOrCtx instanceof Ctx ? $tenantOrCtx->tenant : $tenantOrCtx;
        $db = Db::get();
        $row = $db->one('SELECT * FROM shift_instances WHERE tenant_id = ? AND business_date = ? AND kind = ?', [$tenant['id'], $businessDate, $kind]);
        if ($row) return $row;
        $s = Util::dejson($tenant['settings_json'], []) + Setup::DEFAULT_SETTINGS;
        $tz = new \DateTimeZone($tenant['timezone'] ?: 'Asia/Kolkata');
        [$a, $b] = $kind === 'NIGHT' ? [$s['night_shift_start'], $s['night_shift_end']] : [$s['day_shift_start'], $s['day_shift_end']];
        $start = new \DateTimeImmutable("$businessDate $a", $tz);
        $end = new \DateTimeImmutable("$businessDate $b", $tz);
        if ($end <= $start) $end = $end->modify('+1 day');
        $db->insertOrSkip('shift_instances', ['id' => Util::uuid(), 'tenant_id' => $tenant['id'], 'business_date' => $businessDate, 'kind' => $kind,
            'starts_at' => Clock::sql($start), 'ends_at' => Clock::sql($end), 'created_at' => Clock::nowSql()]);
        return $db->one('SELECT * FROM shift_instances WHERE tenant_id = ? AND business_date = ? AND kind = ?', [$tenant['id'], $businessDate, $kind]);
    }

    /** The shift running at $at (UTC). Night of the previous date counts until it ends (midnight safe). */
    public static function currentShift(array $tenant, ?\DateTimeImmutable $at = null): array
    {
        $at ??= Clock::now();
        $tz = new \DateTimeZone($tenant['timezone'] ?: 'Asia/Kolkata');
        $local = $at->setTimezone($tz);
        $today = $local->format('Y-m-d');
        $yday = $local->modify('-1 day')->format('Y-m-d');
        foreach ([[$yday, 'NIGHT'], [$today, 'DAY'], [$today, 'NIGHT']] as [$d, $k]) {
            $s = self::ensureShift($tenant, $d, $k);
            if (Clock::parse($s['starts_at']) <= $at && $at < Clock::parse($s['ends_at'])) return $s;
        }
        // before day start in the morning: offer today's DAY shift (early arrival is flagged, not paid extra)
        return self::ensureShift($tenant, $today, 'DAY');
    }

    /** General rate only (kept for callers that do not know the shift kind). */
    public static function rateFor(string $tenantId, string $workerId, string $date): int
    {
        return self::rateInfo($tenantId, $workerId, $date, null)['rate_paise'];
    }

    /**
     * Rate rule (owner policy, Labour 360 L05): worker's own Day/Night rate effective on that date (worker_shift_rates)
     * -> worker's general effective-dated rate (worker_rates) -> refuse with `no_rate` (never an invented rate).
     * @return array{rate_paise:int, source:string, effective_from:string}
     */
    public static function rateInfo(string $tenantId, string $workerId, string $date, ?string $shiftKind): array
    {
        $db = Db::get();
        if ($shiftKind !== null) {
            $r = $db->one('SELECT rate_paise, effective_from FROM worker_shift_rates WHERE tenant_id = ? AND worker_id = ? AND shift_kind = ? AND effective_from <= ? ORDER BY effective_from DESC, created_at DESC LIMIT 1', [$tenantId, $workerId, $shiftKind, $date]);
            if ($r) return ['rate_paise' => (int)$r['rate_paise'], 'source' => 'SHIFT_' . $shiftKind, 'effective_from' => (string)$r['effective_from']];
        }
        $r = $db->one('SELECT rate_paise, effective_from FROM worker_rates WHERE tenant_id = ? AND worker_id = ? AND effective_from <= ? ORDER BY effective_from DESC, created_at DESC LIMIT 1', [$tenantId, $workerId, $date]);
        if (!$r) throw HttpError::bad('no_rate', 'इस लेबर की मजदूरी दर तय नहीं है। पहले दिन/रात की दर डालें।', 'Worker has no wage rate for this date', ['worker_id' => $workerId, 'date' => $date, 'shift_kind' => $shiftKind]);
        return ['rate_paise' => (int)$r['rate_paise'], 'source' => 'WORKER', 'effective_from' => (string)$r['effective_from']];
    }

    public static function setRate(Ctx $c, string $workerId, int $ratePaise, string $from, ?string $shiftKind = null, ?string $note = null): array
    {
        Perm::requireAdmin($c);
        $w = Repo::must('workers', $c->tid(), $workerId);
        if ($ratePaise <= 0 || $ratePaise > 10_000_000) V::invalid('rate_paise');
        $id = Util::uuid();
        $db = Db::get();
        return $db->tx(function (Db $db) use ($c, $w, $workerId, $ratePaise, $from, $shiftKind, $note, $id) {
            // effective-dated: a new row never re-prices approved/paid history (earnings keep their rate snapshot)
            if ($shiftKind === null) {
                $db->insert('worker_rates', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'rate_paise' => $ratePaise, 'effective_from' => $from, 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
            } else {
                if ($db->val('SELECT 1 FROM worker_shift_rates WHERE tenant_id = ? AND worker_id = ? AND shift_kind = ? AND effective_from = ?', [$c->tid(), $workerId, $shiftKind, $from])) {
                    throw HttpError::conflict('rate_exists', 'इस तारीख से इस शिफ्ट की दर पहले से है। नई तारीख चुनें।', 'A rate for this shift kind already starts on this date');
                }
                $db->insert('worker_shift_rates', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'shift_kind' => $shiftKind, 'rate_paise' => $ratePaise, 'effective_from' => $from,
                    'note' => $note, 'created_by' => $c->uid(), 'created_at' => Clock::nowSql()]);
            }
            Audit::log($c->tid(), $c->uid(), 'wage_rate.set', 'worker', $workerId, ['rate_paise' => $ratePaise, 'from' => $from, 'shift_kind' => $shiftKind, 'note' => $note], $c->ip);
            return ['id' => $id, 'shift_kind' => $shiftKind, 'rates' => self::rates($c, $workerId)['rates']];
        });
    }

    /** Admin: full rate history + the rate that applies today for DAY and NIGHT. */
    public static function rates(Ctx $c, string $workerId, ?string $onDate = null): array
    {
        Perm::requireAdmin($c);
        Repo::must('workers', $c->tid(), $workerId);
        $db = Db::get();
        $onDate ??= Clock::localDate($c->tz());
        $hist = [];
        foreach ($db->all('SELECT id, rate_paise, effective_from, created_at, created_by FROM worker_rates WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]) as $r) $hist[] = $r + ['shift_kind' => null, 'note' => null];
        foreach ($db->all('SELECT id, rate_paise, effective_from, created_at, created_by, shift_kind, note FROM worker_shift_rates WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]) as $r) $hist[] = $r;
        usort($hist, fn($a, $b) => [$b['effective_from'], $b['created_at']] <=> [$a['effective_from'], $a['created_at']]);
        $cur = [];
        foreach (['DAY', 'NIGHT'] as $k) { try { $cur[$k] = self::rateInfo($c->tid(), $workerId, $onDate, $k); } catch (HttpError) { $cur[$k] = null; } }
        return ['worker_id' => $workerId, 'on_date' => $onDate, 'current' => $cur,
            'rates' => array_map(fn($r) => ['id' => $r['id'], 'shift_kind' => $r['shift_kind'], 'rate_paise' => (int)$r['rate_paise'], 'effective_from' => (string)$r['effective_from'], 'note' => $r['note'], 'created_at' => $r['created_at']], $hist)];
    }

    // ---------------------------------------------------------------- accrual
    /** Called inside the attendance-approval transaction. Returns earning id. */
    public static function accrue(string $tenantId, string $actor, array $att, float $fraction): string
    {
        $db = Db::get();
        $existing = $db->val("SELECT id FROM earnings WHERE tenant_id = ? AND attendance_id = ? AND status = 'POSTED'", [$tenantId, $att['id']]);
        if ($existing) return $existing;
        $shift = $db->one('SELECT * FROM shift_instances WHERE id = ? AND tenant_id = ?', [$att['shift_instance_id'], $tenantId]);
        $ri = self::rateInfo($tenantId, $att['worker_id'], $shift['business_date'], $shift['kind'] === 'DAY' || $shift['kind'] === 'NIGHT' ? $shift['kind'] : null);
        $rate = $ri['rate_paise'];
        if ($fraction <= 0 || $fraction > 1) throw HttpError::bad('bad_fraction', 'शिफ्ट का हिस्सा 0 से 1 के बीच होना चाहिए।', 'payable_fraction must be in (0,1]');
        $amount = (int)round($rate * $fraction);
        $alloc = self::siteAllocation($tenantId, $att, $shift, $amount);
        $lines = [];
        foreach ($alloc as $siteId => $amt) {
            if ($amt > 0) $lines[] = ['account' => 'WAGE_EXP', 'dr' => $amt, 'event_site_id' => $siteId, 'party_type' => 'WORKER', 'party_id' => $att['worker_id']];
        }
        $lines[] = ['account' => 'WAGES_PAYABLE', 'cr' => $amount, 'party_type' => 'WORKER', 'party_id' => $att['worker_id']];
        $entry = Ledger::post($tenantId, $actor, 'EARNING', $shift['business_date'], $lines, 'earn:' . $att['id'] . ':v' . $att['version'], 'attendance', $att['id'], 'Shift wage ' . $shift['kind'] . ' ' . $shift['business_date']);
        $id = Util::uuid();
        $db->insert('earnings', ['id' => $id, 'tenant_id' => $tenantId, 'worker_id' => $att['worker_id'], 'attendance_id' => $att['id'], 'business_date' => $shift['business_date'],
            'rate_paise' => $rate, 'fraction' => number_format($fraction, 3, '.', ''), 'amount_paise' => $amount, 'journal_entry_id' => $entry, 'status' => 'POSTED', 'active_flag' => 1, 'created_at' => Clock::nowSql(),
            'rate_source' => $ri['source']]);
        foreach ($alloc as $siteId => $amt) {
            $db->insert('earning_site_allocations', ['id' => Util::uuid(), 'tenant_id' => $tenantId, 'earning_id' => $id, 'event_site_id' => $siteId, 'amount_paise' => $amt]);
        }
        return $id;
    }

    /**
     * Split ONE shift wage across sites by verified segment time inside the shift window.
     * Shares always sum exactly to $amount (largest-remainder rounding). No segments -> assigned sites equally.
     * @return array<string,int>
     */
    public static function siteAllocation(string $tenantId, array $att, array $shift, int $amount): array
    {
        $db = Db::get();
        $ss = Clock::parse($shift['starts_at'])->getTimestamp();
        $se = Clock::parse($shift['ends_at'])->getTimestamp();
        $weights = [];
        foreach ($db->all('SELECT event_site_id, started_at, ended_at FROM attendance_segments WHERE tenant_id = ? AND attendance_id = ?', [$tenantId, $att['id']]) as $seg) {
            $a = max($ss, Clock::parse($seg['started_at'])->getTimestamp());
            $endRaw = $seg['ended_at'] ?? $att['check_out_at'] ?? $shift['ends_at'];
            $b = min($se, Clock::parse($endRaw)->getTimestamp());
            $weights[$seg['event_site_id']] = ($weights[$seg['event_site_id']] ?? 0) + max(0, $b - $a);
        }
        if (!$weights || array_sum($weights) === 0) {
            $sites = $db->all('SELECT DISTINCT event_site_id FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ?', [$tenantId, $att['worker_id'], $att['shift_instance_id']]);
            if (!$sites) $sites = $db->all('SELECT DISTINCT event_site_id FROM attendance_segments WHERE tenant_id = ? AND attendance_id = ?', [$tenantId, $att['id']]);
            if (!$sites) throw HttpError::bad('no_site', 'हाज़िरी किसी साइट से जुड़ी नहीं है।', 'Attendance has no site to allocate cost to');
            $weights = array_fill_keys(array_column($sites, 'event_site_id'), 1);
        }
        $total = array_sum($weights);
        $out = []; $rema = [];
        foreach ($weights as $site => $w) { $exact = $amount * $w / $total; $out[$site] = (int)floor($exact); $rema[$site] = $exact - floor($exact); }
        $left = $amount - array_sum($out);
        arsort($rema);
        foreach (array_keys($rema) as $site) { if ($left <= 0) break; $out[$site]++; $left--; }
        return $out;
    }

    // ---------------------------------------------------------------- balances (derived from journal, never stored)
    public static function balance(string $tenantId, string $workerId): array
    {
        $gross = Ledger::partyKindTotal($tenantId, 'WAGES_PAYABLE', 'cr', 'WORKER', $workerId, 'EARNING');
        $paid = Ledger::partyKindTotal($tenantId, 'WAGES_PAYABLE', 'dr', 'WORKER', $workerId, 'WAGE_PAYMENT');
        $applied = Ledger::partyKindTotal($tenantId, 'WAGES_PAYABLE', 'dr', 'WORKER', $workerId, 'ADVANCE_APPLIED');
        $adjust = -Ledger::balance($tenantId, 'WAGES_PAYABLE', 'WORKER', $workerId) - ($gross - $paid - $applied); // other approved adjustments
        $pending = -Ledger::balance($tenantId, 'WAGES_PAYABLE', 'WORKER', $workerId);
        $advIssued = Ledger::partyKindTotal($tenantId, 'WORKER_ADV', 'dr', 'WORKER', $workerId, 'ADVANCE_ISSUED');
        $advOutstanding = Ledger::balance($tenantId, 'WORKER_ADV', 'WORKER', $workerId);
        $unpaidDays = 0; $unpaidAmount = 0; $unpaidDates = [];
        foreach (self::earningStatuses($tenantId, $workerId) as $e) {
            if ($e['outstanding_paise'] > 0) { $unpaidAmount += $e['outstanding_paise']; $unpaidDates[$e['business_date']] = true; }
        }
        $unpaidDays = count($unpaidDates);
        return [
            'gross_earned_paise' => $gross, 'wage_paid_paise' => $paid, 'advance_applied_paise' => $applied, 'other_adjustments_paise' => $adjust,
            'pending_wages_paise' => $pending, 'advance_issued_paise' => $advIssued, 'advance_outstanding_paise' => $advOutstanding,
            'net_due_after_advance_paise' => $pending - $advOutstanding,
            'unpaid_workday_count' => $unpaidDays, 'unpaid_dates' => array_keys($unpaidDates), 'unpaid_by_allocation_paise' => $unpaidAmount,
        ];
    }

    /**
     * Batched balances for many workers (2 grouped queries instead of ~9 per worker) — for list screens on shared hosting.
     * Must equal balance() per worker (covered by a test).
     * @return array<string,array>
     */
    public static function balancesFor(string $tenantId, array $workerIds): array
    {
        if (!$workerIds) return [];
        $db = Db::get();
        $in = implode(',', array_fill(0, count($workerIds), '?'));
        $acc = [];
        foreach ($db->all("SELECT l.party_id, a.code, COALESCE(o.kind, e.kind) AS base_kind, CASE WHEN e.reverses_entry_id IS NULL THEN 0 ELSE 1 END AS is_rev,
                SUM(l.debit_paise) AS dr, SUM(l.credit_paise) AS cr
            FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id LEFT JOIN journal_entries o ON o.id = e.reverses_entry_id
            WHERE l.tenant_id = ? AND l.party_type = 'WORKER' AND a.code IN ('WAGES_PAYABLE','WORKER_ADV') AND l.party_id IN ($in)
            GROUP BY l.party_id, a.code, COALESCE(o.kind, e.kind), CASE WHEN e.reverses_entry_id IS NULL THEN 0 ELSE 1 END", array_merge([$tenantId], $workerIds)) as $r) {
            $acc[$r['party_id']][] = $r;
        }
        $unpaid = [];
        foreach ($db->all("SELECT x.worker_id, x.business_date, SUM(x.outstanding) AS o FROM (
                SELECT e.worker_id, e.business_date, e.amount_paise - COALESCE(SUM(s.amount_paise),0) AS outstanding
                FROM earnings e LEFT JOIN earning_settlements s ON s.earning_id = e.id
                WHERE e.tenant_id = ? AND e.status = 'POSTED' AND e.worker_id IN ($in) GROUP BY e.id, e.worker_id, e.business_date, e.amount_paise) x
            WHERE x.outstanding > 0 GROUP BY x.worker_id, x.business_date ORDER BY x.business_date", array_merge([$tenantId], $workerIds)) as $r) {
            $unpaid[$r['worker_id']]['dates'][] = $r['business_date'];
            $unpaid[$r['worker_id']]['amount'] = ($unpaid[$r['worker_id']]['amount'] ?? 0) + (int)$r['o'];
        }
        $out = [];
        foreach ($workerIds as $w) {
            $pick = function (string $code, string $kind, string $side) use ($acc, $w): int {
                $v = 0;
                foreach ($acc[$w] ?? [] as $r) {
                    if ($r['code'] !== $code || $r['base_kind'] !== $kind) continue;
                    $v += (int)$r['is_rev'] === 0 ? (int)$r[$side] : -(int)$r[$side === 'dr' ? 'cr' : 'dr'];
                }
                return $v;
            };
            $net = function (string $code) use ($acc, $w): int { $v = 0; foreach ($acc[$w] ?? [] as $r) if ($r['code'] === $code) $v += (int)$r['dr'] - (int)$r['cr']; return $v; };
            $gross = $pick('WAGES_PAYABLE', 'EARNING', 'cr'); $paid = $pick('WAGES_PAYABLE', 'WAGE_PAYMENT', 'dr'); $applied = $pick('WAGES_PAYABLE', 'ADVANCE_APPLIED', 'dr');
            $pending = -$net('WAGES_PAYABLE'); $advOut = $net('WORKER_ADV');
            $out[$w] = ['gross_earned_paise' => $gross, 'wage_paid_paise' => $paid, 'advance_applied_paise' => $applied, 'other_adjustments_paise' => $pending - ($gross - $paid - $applied),
                'pending_wages_paise' => $pending, 'advance_issued_paise' => $pick('WORKER_ADV', 'ADVANCE_ISSUED', 'dr'), 'advance_outstanding_paise' => $advOut,
                'net_due_after_advance_paise' => $pending - $advOut, 'unpaid_workday_count' => count($unpaid[$w]['dates'] ?? []), 'unpaid_dates' => $unpaid[$w]['dates'] ?? [], 'unpaid_by_allocation_paise' => $unpaid[$w]['amount'] ?? 0];
        }
        return $out;
    }

    /** Per-earning settlement status: FULL (green) / PARTIAL (yellow) / UNPAID (orange). */
    public static function earningStatuses(string $tenantId, string $workerId, ?string $from = null, ?string $to = null): array
    {
        $sql = "SELECT e.id, e.business_date, e.amount_paise, e.rate_paise, e.fraction, e.rate_source, s.kind AS shift_kind, COALESCE((SELECT SUM(x.amount_paise) FROM earning_settlements x WHERE x.earning_id = e.id),0) AS settled
                FROM earnings e JOIN attendance a ON a.id = e.attendance_id JOIN shift_instances s ON s.id = a.shift_instance_id
                WHERE e.tenant_id = ? AND e.worker_id = ? AND e.status = 'POSTED'";
        $p = [$tenantId, $workerId];
        if ($from) { $sql .= ' AND e.business_date >= ?'; $p[] = $from; }
        if ($to) { $sql .= ' AND e.business_date <= ?'; $p[] = $to; }
        $sql .= ' ORDER BY e.business_date, s.starts_at';
        $out = [];
        foreach (Db::get()->all($sql, $p) as $r) {
            $amt = (int)$r['amount_paise']; $set = (int)$r['settled']; $o = max(0, $amt - $set);
            $out[] = ['earning_id' => $r['id'], 'business_date' => $r['business_date'], 'shift' => $r['shift_kind'], 'rate_paise' => (int)$r['rate_paise'], 'fraction' => (float)$r['fraction'], 'rate_source' => $r['rate_source'] ?? 'WORKER', 'amount_paise' => $amt, 'settled_paise' => $set, 'outstanding_paise' => $o,
                'status' => $o === 0 ? 'FULL' : ($set > 0 ? 'PARTIAL' : 'UNPAID')];
        }
        return $out;
    }

    // ---------------------------------------------------------------- advances
    /** Labour asks for an advance (self only). Approval later; approval is NOT payment. */
    public static function requestAdvance(Ctx $c, array $b, string $via = 'TAP'): array
    {
        $workerId = $c->workerId();
        if (!$c->isLabour() || !$workerId) {
            // staff may raise on behalf of a worker only if admin
            Perm::requireAdmin($c);
            $workerId = V::uuid($b, 'worker_id');
            Repo::must('workers', $c->tid(), $workerId);
        }
        $amount = V::int($b, 'amount_paise', 100, 100_000_00);
        $sub = V::str($b, 'client_submission_id', 64);
        $db = Db::get();
        $existing = $db->one('SELECT * FROM advance_requests WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub]);
        if ($existing) return ['advance_request' => self::publicAdvance($existing), '_replayed' => true];
        $id = Util::uuid();
        if (!$db->insertOrSkip('advance_requests', ['id' => $id, 'tenant_id' => $c->tid(), 'worker_id' => $workerId, 'amount_paise' => $amount, 'approved_paise' => null, 'via' => $via,
                'note' => V::str($b, 'note', 255, false), 'status' => 'REQUESTED', 'client_submission_id' => $sub, 'requested_by' => $c->uid(), 'decided_by' => null, 'decided_at' => null,
                'decision_reason' => null, 'payment_entry_id' => null, 'version' => 1, 'created_at' => Clock::nowSql()])) {
            return ['advance_request' => self::publicAdvance($db->one('SELECT * FROM advance_requests WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub])), '_replayed' => true];
        }
        Audit::log($c->tid(), $c->uid(), 'advance.request', 'advance_request', $id, ['amount_paise' => $amount, 'via' => $via], $c->ip);
        Notify::admins($c->tid(), 'ADVANCE_REQUEST', 'adv:' . $id, ['request_id' => $id]);
        return ['advance_request' => self::publicAdvance(Repo::must('advance_requests', $c->tid(), $id))];
    }

    public static function publicAdvance(array $a): array
    {
        return ['id' => $a['id'], 'worker_id' => $a['worker_id'], 'amount_paise' => (int)$a['amount_paise'], 'approved_paise' => $a['approved_paise'] !== null ? (int)$a['approved_paise'] : null,
            'status' => $a['status'], 'via' => $a['via'], 'note' => $a['note'], 'decision_reason' => $a['decision_reason'], 'created_at' => $a['created_at'], 'paid' => $a['payment_entry_id'] !== null];
    }

    /** Admin approves / modifies / rejects. Approval does not move money. */
    public static function decideAdvance(Ctx $c, string $id, array $b): array
    {
        Perm::requireAdmin($c);
        $decision = V::enum($b, 'decision', ['approve', 'reject']);
        return Db::get()->tx(function (Db $db) use ($c, $id, $b, $decision) {
            $a = Repo::must('advance_requests', $c->tid(), $id, true);
            if ($a['status'] !== 'REQUESTED') throw HttpError::conflict('already_decided', 'यह अनुरोध पहले ही तय हो चुका है।', 'Already decided');
            $approved = $decision === 'approve' ? (V::int($b, 'approved_paise', 100, 100_000_00, false) ?? (int)$a['amount_paise']) : null;
            $db->exec('UPDATE advance_requests SET status = ?, approved_paise = ?, decided_by = ?, decided_at = ?, decision_reason = ?, version = version + 1 WHERE id = ?',
                [$decision === 'approve' ? 'APPROVED' : 'REJECTED', $approved, $c->uid(), Clock::nowSql(), V::str($b, 'reason', 255, false), $id]);
            Audit::log($c->tid(), $c->uid(), 'advance.' . $decision, 'advance_request', $id, ['approved_paise' => $approved], $c->ip);
            $u = $db->one('SELECT id FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $a['worker_id']]);
            if ($u) Notify::user($c->tid(), $u['id'], 'ADVANCE_' . strtoupper($decision), 'advdec:' . $id);
            return ['advance_request' => self::publicAdvance(Repo::must('advance_requests', $c->tid(), $id))];
        });
    }

    /** Record the ACTUAL payout of an advance (cash/bank/UPI). One cash movement, worker receivable increases. */
    public static function payAdvance(Ctx $c, array $b, string $idemKey): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'finance.post');
        $workerId = V::uuid($b, 'worker_id');
        Repo::must('workers', $c->tid(), $workerId);
        $amount = V::int($b, 'amount_paise', 100, 100_000_00);
        $acct = V::enum($b, 'pay_account', ['CASH', 'BANK', 'UPI', 'CARD']);
        $reqId = V::uuid($b, 'advance_request_id', false);
        $date = V::date($b, 'date', false) ?? Clock::localDate($c->tz());
        $db = Db::get();
        if ($reqId) {
            $a = Repo::must('advance_requests', $c->tid(), $reqId, true);
            if ($a['worker_id'] !== $workerId) throw HttpError::bad('worker_mismatch', 'अनुरोध दूसरे लेबर का है।', 'Request belongs to another worker');
            if ($a['status'] === 'PAID') throw HttpError::conflict('already_paid', 'इस एडवांस का भुगतान पहले ही दर्ज है।', 'Advance already paid');
            if ($a['status'] !== 'APPROVED') throw HttpError::conflict('not_approved', 'पहले एडवांस मंज़ूर करें।', 'Advance request not approved');
            if ($amount !== (int)$a['approved_paise']) throw HttpError::bad('amount_mismatch', 'राशि मंज़ूर राशि से अलग है।', 'Amount differs from approved amount');
        }
        $entry = Ledger::post($c->tid(), $c->uid(), 'ADVANCE_ISSUED', $date, [
            ['account' => 'WORKER_ADV', 'dr' => $amount, 'party_type' => 'WORKER', 'party_id' => $workerId],
            ['account' => $acct, 'cr' => $amount, 'party_type' => 'WORKER', 'party_id' => $workerId],
        ], 'advpay:' . $idemKey, 'advance_request', $reqId, V::str($b, 'note', 255, false));
        if ($reqId) $db->exec("UPDATE advance_requests SET status = 'PAID', payment_entry_id = ?, version = version + 1 WHERE id = ?", [$entry, $reqId]);
        $u = $db->one('SELECT id FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]);
        if ($u) Notify::user($c->tid(), $u['id'], 'PAYMENT_POSTED', 'pay:' . $entry);
        return ['journal_entry_id' => $entry, 'balance' => self::balance($c->tid(), $workerId)];
    }

    // ---------------------------------------------------------------- settlement
    /** Server-side preview: which dates get settled by an advance offset and/or a payment (oldest first by default). */
    public static function preview(Ctx $c, string $workerId, int $applyAdvance, int $pay): array
    {
        if (!$c->isAdmin() && !Perm::has($c, 'payroll.view')) throw HttpError::forbidden('payroll_view');
        Repo::must('workers', $c->tid(), $workerId);
        $bal = self::balance($c->tid(), $workerId);
        $plan = self::plan($c->tid(), $workerId, $applyAdvance, $pay, null);
        return ['balance' => $bal, 'plan' => $plan];
    }

    /** @return array{allocations:array,errors:array} */
    private static function plan(string $tenantId, string $workerId, int $applyAdvance, int $pay, ?array $manual): array
    {
        $open = array_values(array_filter(self::earningStatuses($tenantId, $workerId), fn($e) => $e['outstanding_paise'] > 0));
        $total = $applyAdvance + $pay;
        $allocs = [];
        if ($manual !== null) {
            $byId = array_column($open, null, 'earning_id');
            $sum = 0;
            foreach ($manual as $m) {
                $eid = $m['earning_id'] ?? null; $amt = (int)($m['amount_paise'] ?? 0);
                if (!isset($byId[$eid]) || $amt <= 0 || $amt > $byId[$eid]['outstanding_paise']) throw HttpError::bad('bad_allocation', 'तारीख का बंटवारा गलत है।', 'Invalid manual allocation');
                $allocs[] = ['earning_id' => $eid, 'business_date' => $byId[$eid]['business_date'], 'amount_paise' => $amt];
                $sum += $amt;
            }
            if ($sum !== $total) throw HttpError::bad('allocation_sum', 'बंटवारे का जोड़ कुल राशि के बराबर नहीं।', 'Allocation sum must equal total');
            return ['allocations' => $allocs];
        }
        $left = $total;
        foreach ($open as $e) {
            if ($left <= 0) break;
            $amt = min($left, $e['outstanding_paise']);
            $allocs[] = ['earning_id' => $e['earning_id'], 'business_date' => $e['business_date'], 'amount_paise' => $amt];
            $left -= $amt;
        }
        if ($left > 0) throw HttpError::bad('exceeds_pending', 'राशि बाकी मजदूरी से ज़्यादा है। ज़्यादा पैसा देना हो तो एडवांस दर्ज करें।', 'Amount exceeds pending wages; record extra as an advance');
        return ['allocations' => $allocs];
    }

    /**
     * Atomic settlement: optional advance offset (non-cash) + optional wage payment (cash/bank/UPI),
     * allocated to specific earning dates. Server recalculates everything; client totals are ignored.
     */
    public static function settle(Ctx $c, array $b, string $idemKey): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'finance.post');
        $workerId = V::uuid($b, 'worker_id');
        $applyAdvance = V::int($b, 'apply_advance_paise', 0, 100_000_00, false) ?? 0;
        $pay = V::int($b, 'pay_paise', 0, 100_000_00, false) ?? 0;
        if ($applyAdvance + $pay <= 0) throw HttpError::bad('nothing_to_settle', 'कोई राशि नहीं दी।', 'Nothing to settle');
        $acct = $pay > 0 ? V::enum($b, 'pay_account', ['CASH', 'BANK', 'UPI', 'CARD']) : null;
        $date = V::date($b, 'date', false) ?? Clock::localDate($c->tz());
        $manual = isset($b['allocations']) && is_array($b['allocations']) ? $b['allocations'] : null;
        $db = Db::get();
        $worker = $db->one('SELECT * FROM workers WHERE id = ? AND tenant_id = ? FOR UPDATE', [$workerId, $c->tid()]) ?? throw HttpError::notFound('worker'); // serialises settlements per worker
        $advOut = Ledger::balance($c->tid(), 'WORKER_ADV', 'WORKER', $workerId);
        if ($applyAdvance > $advOut) throw HttpError::bad('advance_exceeds', 'बचे एडवांस से ज़्यादा समायोजन नहीं हो सकता।', 'Cannot apply more advance than outstanding');
        $plan = self::plan($c->tid(), $workerId, $applyAdvance, $pay, $manual);
        $advEntry = null; $payEntry = null;
        if ($applyAdvance > 0) {
            $advEntry = Ledger::post($c->tid(), $c->uid(), 'ADVANCE_APPLIED', $date, [
                ['account' => 'WAGES_PAYABLE', 'dr' => $applyAdvance, 'party_type' => 'WORKER', 'party_id' => $workerId],
                ['account' => 'WORKER_ADV', 'cr' => $applyAdvance, 'party_type' => 'WORKER', 'party_id' => $workerId],
            ], 'advapply:' . $idemKey, 'worker', $workerId, 'Advance adjusted against wages');
        }
        if ($pay > 0) {
            $payEntry = Ledger::post($c->tid(), $c->uid(), 'WAGE_PAYMENT', $date, [
                ['account' => 'WAGES_PAYABLE', 'dr' => $pay, 'party_type' => 'WORKER', 'party_id' => $workerId],
                ['account' => $acct, 'cr' => $pay, 'party_type' => 'WORKER', 'party_id' => $workerId],
            ], 'wagepay:' . $idemKey, 'worker', $workerId, V::str($b, 'note', 255, false) ?? 'Wage payment');
        }
        // allocate: advance offset first, then cash, across the planned dates
        $advLeft = $applyAdvance;
        foreach ($plan['allocations'] as $a) {
            $amt = $a['amount_paise'];
            $fromAdv = min($advLeft, $amt); $advLeft -= $fromAdv;
            if ($fromAdv > 0) $db->insert('earning_settlements', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'earning_id' => $a['earning_id'], 'kind' => 'ADVANCE_APPLIED', 'amount_paise' => $fromAdv, 'journal_entry_id' => $advEntry, 'created_at' => Clock::nowSql()]);
            if ($amt - $fromAdv > 0) $db->insert('earning_settlements', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'earning_id' => $a['earning_id'], 'kind' => 'PAYMENT', 'amount_paise' => $amt - $fromAdv, 'journal_entry_id' => $payEntry, 'created_at' => Clock::nowSql()]);
        }
        Audit::log($c->tid(), $c->uid(), 'payroll.settle', 'worker', $workerId, ['advance_applied' => $applyAdvance, 'paid' => $pay, 'account' => $acct, 'dates' => array_column($plan['allocations'], 'business_date')], $c->ip);
        $u = $db->one('SELECT id FROM users WHERE tenant_id = ? AND worker_id = ?', [$c->tid(), $workerId]);
        if ($u && $payEntry) Notify::user($c->tid(), $u['id'], 'PAYMENT_POSTED', 'pay:' . $payEntry);
        return ['advance_entry_id' => $advEntry, 'payment_entry_id' => $payEntry, 'allocations' => $plan['allocations'], 'balance' => self::balance($c->tid(), $workerId)];
    }

    /** Attendance correction: reverse the earning (only if nothing is settled against it). */
    public static function reverseEarning(string $tenantId, string $actor, string $attendanceId, string $reason): ?string
    {
        $db = Db::get();
        $e = $db->one("SELECT * FROM earnings WHERE tenant_id = ? AND attendance_id = ? AND status = 'POSTED' FOR UPDATE", [$tenantId, $attendanceId]);
        if (!$e) return null;
        $settled = (int)$db->val('SELECT COALESCE(SUM(amount_paise),0) FROM earning_settlements WHERE earning_id = ?', [$e['id']]);
        if ($settled !== 0) throw HttpError::conflict('earning_settled', 'इस दिन का भुगतान हो चुका है। पहले भुगतान उलटें।', 'Earning has settlements; reverse payments first');
        $rev = Ledger::reverse($tenantId, $actor, $e['journal_entry_id'], $reason);
        $db->exec("UPDATE earnings SET status = 'REVERSED', active_flag = NULL WHERE id = ?", [$e['id']]);
        return $rev;
    }

    /** Reverse a wage payment / advance offset: compensating journal + negative settlement rows; original kept. */
    public static function reverseSettlementEntry(Ctx $c, string $entryId, string $reason): array
    {
        Perm::requireAdmin($c);
        $db = Db::get();
        $e = Repo::must('journal_entries', $c->tid(), $entryId, true);
        if (!in_array($e['kind'], ['WAGE_PAYMENT', 'ADVANCE_APPLIED', 'ADVANCE_ISSUED', 'EXPENSE', 'CLIENT_RECEIPT', 'VENDOR_PAYMENT', 'CLIENT_INVOICE', 'VENDOR_BILL', 'TRANSFER', 'OPENING'], true)) {
            throw HttpError::bad('not_reversible_here', 'इस तरह की एंट्री यहाँ से नहीं उलट सकते।', 'Use attendance correction to reverse earnings');
        }
        if ($e['kind'] === 'ADVANCE_ISSUED') {
            // v0.7.0: an advance that was already adjusted against wages cannot be un-paid first (the worker-advance
            // balance would turn negative = money the firm "owes" for an advance). Reverse the adjustment first.
            $workerId = (string)$db->val("SELECT l.party_id FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.entry_id = ? AND a.code = 'WORKER_ADV' AND l.party_type = 'WORKER'", [$entryId]);
            if ($workerId !== '') {
                $db->one('SELECT id FROM workers WHERE id = ? AND tenant_id = ? FOR UPDATE', [$workerId, $c->tid()]); // serialise with settle()
                $issued = (int)$db->val("SELECT COALESCE(SUM(l.debit_paise),0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.entry_id = ? AND a.code = 'WORKER_ADV' AND l.party_id = ?", [$entryId, $workerId]);
                $outstanding = Ledger::balance($c->tid(), 'WORKER_ADV', 'WORKER', $workerId);
                if ($outstanding - $issued < 0) {
                    throw HttpError::conflict('advance_already_applied', 'यह एडवांस मजदूरी में समायोजित हो चुका है। पहले वह समायोजन उलटें।', 'Advance already adjusted against wages: reverse that adjustment first');
                }
            }
        }
        $rev = Ledger::reverse($c->tid(), $c->uid(), $entryId, $reason);
        foreach ($db->all('SELECT * FROM earning_settlements WHERE tenant_id = ? AND journal_entry_id = ?', [$c->tid(), $entryId]) as $s) {
            $db->insert('earning_settlements', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'earning_id' => $s['earning_id'], 'kind' => 'REVERSAL', 'amount_paise' => -(int)$s['amount_paise'], 'journal_entry_id' => $rev, 'created_at' => Clock::nowSql()]);
        }
        // v0.7.0: keep the business documents consistent with the journal (originals are never edited or deleted).
        if ($e['kind'] === 'ADVANCE_ISSUED' && $e['source_type'] === 'advance_request' && $e['source_id']) {
            // the payout was undone: the approved request can be paid again (previously it stayed PAID for ever)
            $db->exec("UPDATE advance_requests SET status = 'APPROVED', payment_entry_id = NULL, version = version + 1 WHERE id = ? AND tenant_id = ? AND payment_entry_id = ?", [$e['source_id'], $c->tid(), $entryId]);
        }
        if ($e['kind'] === 'EXPENSE' && $e['source_type'] === 'expense' && $e['source_id']) {
            $db->exec("UPDATE expenses SET status = 'REVERSED', version = version + 1 WHERE id = ? AND tenant_id = ? AND posted_entry_id = ?", [$e['source_id'], $c->tid(), $entryId]);
        }
        Audit::log($c->tid(), $c->uid(), 'finance.reverse', 'journal_entry', $entryId, ['kind' => $e['kind'], 'reversal' => $rev], $c->ip);
        return ['reversal_entry_id' => $rev];
    }
}
