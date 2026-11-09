<?php
declare(strict_types=1);

use Lighthouse\Core\Clock;

/**
 * v0.7.5 Labour 360 — backend acceptance for the P0/P1 labour workflows (synthetic data only).
 * Owner examples A–D of the master prompt §L05 are asserted with exact paise.
 */
final class Labour360Test extends TestCase
{
    private function approve(array $f, string $attId, float $fraction = 1.0, ?string $reason = null): array
    {
        $v = (int)$this->db()->val('SELECT version FROM attendance WHERE id = ?', [$attId]);
        return $this->ok('POST', "/attendance/$attId/decide", ['decision' => 'approve', 'version' => $v, 'payable_fraction' => $fraction] + ($reason ? ['reason' => $reason] : []), $f['admin']);
    }

    private function assisted(array $f, string $w, string $siteId, string $kind, string $date, ?array $by = null): array
    {
        return $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $siteId, 'verified_by' => 'KNOWN_PERSONALLY', 'shift_kind' => $kind, 'business_date' => $date], $by ?? $f['admin'])['attendance'];
    }

    /** Example A + no retro-pricing: Day ₹800 + Night ₹600 = ₹1,400; a later rate change never re-prices approved shifts. */
    public function testDayAndNightRatesDifferAndApprovedHistoryIsNeverRepriced(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $w = $this->worker($f, 70000);
        $this->ok('POST', "/workers/$w/rate", ['rate_paise' => 80000, 'effective_from' => '2026-11-01', 'shift_kind' => 'DAY'], $f['admin']);
        $r = $this->ok('POST', "/workers/$w/rate", ['rate_paise' => 60000, 'effective_from' => '2026-11-01', 'shift_kind' => 'NIGHT', 'note' => 'रात कम'], $f['admin']);
        $this->assertSame(3, count($r['rates']), 'general + day + night in history');
        $this->assertError('rate_exists', $this->api('POST', "/workers/$w/rate", ['rate_paise' => 65000, 'effective_from' => '2026-11-01', 'shift_kind' => 'NIGHT'], $f['admin']));
        foreach (['DAY', 'NIGHT'] as $k) { $this->assign($f, $w, $s['site_id'], $k); $this->approve($f, $this->assisted($f, $w, $s['site_id'], $k, '2026-11-10')['id']); }
        $earn = $this->db()->all('SELECT amount_paise, rate_source FROM earnings WHERE worker_id = ? ORDER BY amount_paise DESC', [$w]);
        $this->assertSame([80000, 60000], array_map('intval', array_column($earn, 'amount_paise')));
        $this->assertSame(['SHIFT_DAY', 'SHIFT_NIGHT'], array_column($earn, 'rate_source'));
        $this->assertSame(140000, $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance']['gross_earned_paise'], 'Example A: ₹1,400');

        $this->ok('POST', "/workers/$w/rate", ['rate_paise' => 70000, 'effective_from' => '2026-11-05', 'shift_kind' => 'NIGHT'], $f['admin']);
        $this->assertSame(140000, $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance']['gross_earned_paise'], 'no retroactive repricing');
        $this->assign($f, $w, $s['site_id'], 'NIGHT', '2026-11-11');
        $this->approve($f, $this->assisted($f, $w, $s['site_id'], 'NIGHT', '2026-11-11')['id']);
        $this->assertSame(70000, (int)$this->db()->val("SELECT amount_paise FROM earnings e JOIN attendance a ON a.id = e.attendance_id JOIN shift_instances s ON s.id = a.shift_instance_id WHERE e.worker_id = ? AND s.business_date = '2026-11-11'", [$w]));
        $cur = $this->ok('GET', "/workers/$w/rates", [], $f['admin'], [], ['date' => '2026-11-11'])['current'];
        $this->assertSame(80000, $cur['DAY']['rate_paise']); $this->assertSame(70000, $cur['NIGHT']['rate_paise']);
        // only Admin sets or reads rates
        $m = $this->manager($f);
        $this->assertDenied($this->api('GET', "/workers/$w/rates", [], $m));
        $this->assertDenied($this->api('POST', "/workers/$w/rate", ['rate_paise' => 1000, 'effective_from' => '2026-11-01', 'shift_kind' => 'DAY'], $m));
        $this->assertDenied($this->api('GET', "/workers/$w/rates", [], $this->labour($f)));
        $g = $this->firm('firm-b');
        $this->assertSame(404, $this->api('GET', "/workers/$w/rates", [], $g['admin'])['status'], 'other firm cannot see');
    }

    /** No rate at all = clear Hindi error, never an invented rate; Day-only rate falls back to the general rate at night. */
    public function testMissingRateRefusesAndNightFallsBackToGeneralRate(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $w = $this->ok('POST', '/workers', ['name_hi' => 'बिना दर', 'phone_type' => 'NONE'], $f['admin'])['worker']['id'];
        $this->assign($f, $w, $s['site_id']);
        $att = $this->assisted($f, $w, $s['site_id'], 'DAY', '2026-11-10');
        $r = $this->api('POST', "/attendance/{$att['id']}/decide", ['decision' => 'approve', 'version' => 1, 'payable_fraction' => 1.0], $f['admin']);
        $this->assertError('no_rate', $r);
        $this->assertSame('PENDING_VERIFICATION', $this->db()->val('SELECT status FROM attendance WHERE id = ?', [$att['id']]), 'nothing half-approved');
        $w2 = $this->worker($f, 50000);
        $this->ok('POST', "/workers/$w2/rate", ['rate_paise' => 90000, 'effective_from' => '2026-11-01', 'shift_kind' => 'DAY'], $f['admin']);
        $this->assign($f, $w2, $s['site_id'], 'NIGHT');
        $this->approve($f, $this->assisted($f, $w2, $s['site_id'], 'NIGHT', '2026-11-10')['id']);
        $e = $this->db()->one('SELECT amount_paise, rate_source FROM earnings WHERE worker_id = ?', [$w2]);
        $this->assertSame([50000, 'WORKER'], [(int)$e['amount_paise'], $e['rate_source']]);
    }

    /** Example B + C: two sites in one shift = one ₹800 wage split exactly; half shift needs a reason and pays ₹400. */
    public function testMultiSiteOneWageAndHalfShiftNeedsReason(): void
    {
        $f = $this->firm(); $a = $this->site($f, 'Garden A'); $b = $this->site($f, 'Garden B', null, 27.60, 76.60);
        $w = $this->worker($f, 80000);
        $this->assign($f, $w, $a['site_id']); $this->assign($f, $w, $b['site_id']);
        $att = $this->assisted($f, $w, $a['site_id'], 'DAY', '2026-11-10');
        Clock::freeze('2026-11-10T09:00:00Z');
        $again = $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $b['site_id'], 'verified_by' => 'KNOWN_PERSONALLY', 'shift_kind' => 'DAY', 'business_date' => '2026-11-10'], $f['admin']);
        $this->assertTrue($again['existing'] ?? false, 'second site = same attendance');
        $this->approve($f, $att['id']);
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM earnings WHERE worker_id = ?', [$w]));
        $alloc = $this->db()->all('SELECT ea.amount_paise FROM earning_site_allocations ea JOIN earnings e ON e.id = ea.earning_id WHERE e.worker_id = ?', [$w]);
        $this->assertSame(2, count($alloc));
        $this->assertSame(80000, array_sum(array_map('intval', array_column($alloc, 'amount_paise'))), 'Example B: ₹800 total, not ₹1,600');
        $rev = $this->ok('GET', '/labour/attendance-review', [], $f['admin'], [], ['status' => 'APPROVED', 'flag' => 'MULTI_SITE'])['attendance'];
        $this->assertSame(1, count($rev)); $this->assertSame('WORKER', $rev[0]['earning']['rate_source']);

        $w2 = $this->worker($f, 80000, 'आधा');
        $this->assign($f, $w2, $a['site_id']);
        $att2 = $this->assisted($f, $w2, $a['site_id'], 'DAY', '2026-11-10');
        $this->assertError('reason_required', $this->api('POST', "/attendance/{$att2['id']}/decide", ['decision' => 'approve', 'version' => 1, 'payable_fraction' => 0.5], $f['admin']));
        $this->assertError('reason_required', $this->api('POST', "/attendance/{$att2['id']}/decide", ['decision' => 'reject', 'version' => 1], $f['admin']));
        $this->approve($f, $att2['id'], 0.5, 'दोपहर बाद आया');
        $this->assertSame(40000, (int)$this->db()->val('SELECT amount_paise FROM earnings WHERE worker_id = ?', [$w2]), 'Example C: ₹400');
    }

    /** Example D: ₹4,000 earned, ₹1,000 advance (₹500 applied), ₹1,500 paid → ₹2,000 wage due and ₹500 advance still open. */
    public function testWageStatementExampleDNeverDoubleSubtractsAdvance(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $w = $this->worker($f, 80000);
        for ($d = 10; $d < 15; $d++) { $this->assign($f, $w, $s['site_id'], 'DAY', "2026-11-$d"); $this->approve($f, $this->assisted($f, $w, $s['site_id'], 'DAY', "2026-11-$d")['id']); }
        $this->ok('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 100000, 'pay_account' => 'CASH'], $f['admin']);
        $this->ok('POST', '/payroll/settle', ['worker_id' => $w, 'apply_advance_paise' => 50000], $f['admin']);
        $this->ok('POST', '/payroll/settle', ['worker_id' => $w, 'pay_paise' => 150000, 'pay_account' => 'UPI'], $f['admin']);
        $b = $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance'];
        $this->assertSame(400000, $b['gross_earned_paise']);
        $this->assertSame(200000, $b['pending_wages_paise'], 'salary outstanding ₹2,000');
        $this->assertSame(50000, $b['advance_outstanding_paise'], 'unapplied advance ₹500 tracked separately');
        $this->assertTrue($this->ok('GET', '/finance/trial-balance', [], $f['admin'])['balanced']);
    }

    /** Tiffin: one row per worker+date+meal; self + driver never make two meals; disagreement goes to Admin. */
    public function testWorkerTiffinIsIdempotentAndSecondReporterNeverDoubleCounts(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $l = $this->labour($f); $w = $l['worker_id'];
        $this->assign($f, $w, $s['site_id']);
        $m1 = $this->ok('POST', '/me/meals', ['meal' => 'MORNING', 'client_submission_id' => 'meal-1'], $l)['meal'];
        $this->assertSame([true, 'SELF', 'RECORDED', $s['site_id']], [$m1['received'], $m1['source'], $m1['status'], $m1['event_site_id']]);
        $this->assertTrue($this->ok('POST', '/me/meals', ['meal' => 'MORNING', 'client_submission_id' => 'meal-1'], $l)['_replayed'] ?? false, 'offline retry = same entry');
        $this->assertTrue($this->ok('POST', '/me/meals', ['meal' => 'MORNING', 'received' => false, 'client_submission_id' => 'meal-2'], $l)['updated'] ?? false);
        $this->ok('POST', '/me/meals', ['meal' => 'MORNING', 'received' => true, 'client_submission_id' => 'meal-3'], $l);
        $mgr = $this->manager($f);
        $this->ok('POST', '/manager-sites', ['user_id' => $mgr['user_id'], 'event_site_id' => $s['site_id']], $f['admin']);
        $same = $this->ok('POST', '/labour/meals/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'meal' => 'MORNING', 'received' => true, 'client_submission_id' => 'meal-m1'], $mgr);
        $this->assertTrue($same['duplicate']); $this->assertFalse($same['conflict']);
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM worker_meals WHERE worker_id = ?', [$w]), 'one meal, not two');
        $diff = $this->ok('POST', '/labour/meals/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'meal' => 'MORNING', 'received' => false, 'client_submission_id' => 'meal-m2'], $mgr);
        $this->assertTrue($diff['conflict']);
        $this->assertSame('CONFLICT', $diff['meal']['status']);
        $this->assertError('admin_decision_required', $this->api('POST', "/labour/meals/{$diff['meal']['id']}/verify", ['decision' => 'verify', 'version' => $diff['meal']['version']], $mgr));
        $list = $this->ok('GET', '/labour/meals', [], $f['admin']);
        $this->assertSame(1, $list['conflicts']);
        $this->assertSame(1, $list['by_site'][0]['workers_morning']);
        $this->assertError('reason_required', $this->api('POST', "/labour/meals/{$diff['meal']['id']}/verify", ['decision' => 'reject', 'version' => $diff['meal']['version']], $f['admin']));
        $v = $this->ok('POST', "/labour/meals/{$diff['meal']['id']}/verify", ['decision' => 'verify', 'received' => true, 'version' => $diff['meal']['version']], $f['admin'])['meal'];
        $this->assertSame('VERIFIED', $v['status']);
        $this->assertError('meal_already_reviewed', $this->api('POST', '/me/meals', ['meal' => 'MORNING', 'received' => false, 'client_submission_id' => 'meal-4'], $l));
        $this->assertError('meal_date_out_of_range', $this->api('POST', '/me/meals', ['meal' => 'EVENING', 'business_date' => '2026-11-01', 'client_submission_id' => 'meal-5'], $l));
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM journal_entries WHERE tenant_id = ? AND kind NOT IN ('EARNING')", [$f['tid']]), 'tiffin never posts money');
        // privacy + scope
        $l2 = $this->labour($f, 80000, 'दूसरा');
        $this->assertSame([], $this->ok('GET', '/me/meals', [], $l2)['meals']);
        $this->assertDenied($this->api('GET', '/labour/meals', [], $l));
        $this->assertDenied($this->api('POST', '/labour/meals/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'meal' => 'EVENING', 'client_submission_id' => 'x'], $l));
        $other = $this->site($f, 'Other Venue', null, 27.7, 76.7);
        $this->assertDenied($this->api('POST', '/labour/meals/assisted', ['worker_id' => $w, 'event_site_id' => $other['site_id'], 'meal' => 'EVENING', 'client_submission_id' => 'meal-m3'], $mgr), 'manager outside own site');
        // Admin can turn self-reporting off
        $st = $this->ok('GET', '/admin/labour-settings', [], $f['admin']);
        $this->ok('POST', '/admin/labour-settings', ['version' => $st['version'], 'settings' => ['meal_self_report' => false]], $f['admin']);
        $this->assertError('meal_self_report_off', $this->api('POST', '/me/meals', ['meal' => 'EVENING', 'client_submission_id' => 'meal-6'], $l));
    }

    /** Disputes: own records only, reasons required, immutable event trail; never visible to another worker. */
    public function testDisputeLifecycleIsPrivateAndAudited(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $a = $this->labour($f); $b = $this->labour($f, 80000, 'मोहन');
        $this->assign($f, $a['worker_id'], $s['site_id']); $this->assign($f, $b['worker_id'], $s['site_id']);
        $attA = $this->assisted($f, $a['worker_id'], $s['site_id'], 'DAY', '2026-11-10');
        $attB = $this->assisted($f, $b['worker_id'], $s['site_id'], 'DAY', '2026-11-10');
        $this->assertSame(404, $this->api('POST', '/me/disputes', ['category' => 'ATTENDANCE', 'attendance_id' => $attB['id'], 'message' => 'मेरी हाज़िरी', 'client_submission_id' => 'd-x'], $a)['status'], 'cannot reference another worker');
        $d = $this->ok('POST', '/me/disputes', ['category' => 'ATTENDANCE', 'attendance_id' => $attA['id'], 'business_date' => '2026-11-10', 'shift_kind' => 'DAY', 'message' => 'मैं पूरा दिन था', 'requested_change' => 'पूरी शिफ्ट', 'client_submission_id' => 'd-1'], $a)['dispute'];
        $this->assertSame('SUBMITTED', $d['status']);
        $this->assertTrue($this->ok('POST', '/me/disputes', ['category' => 'ATTENDANCE', 'message' => 'मैं पूरा दिन था', 'client_submission_id' => 'd-1'], $a)['_replayed'] ?? false);
        $this->assertSame([], $this->ok('GET', '/me/disputes', [], $b)['disputes']);
        $this->assertSame(404, $this->api('POST', "/me/disputes/{$d['id']}/reply", ['message' => 'hack'], $b)['status']);
        $this->assertDenied($this->api('GET', '/labour/disputes', [], $this->manager($f)));
        $this->assertDenied($this->api('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'approve', 'version' => 1, 'reason' => 'ok ok'], $a));
        $this->assertError('reason_required', $this->api('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'need_info', 'version' => 1], $f['admin']));
        $this->ok('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'need_info', 'version' => 1, 'reason' => 'साइट पर कौन था?'], $f['admin']);
        $this->assertError('stale_version', $this->api('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'approve', 'version' => 1, 'reason' => 'ठीक है'], $f['admin']));
        $this->ok('POST', "/me/disputes/{$d['id']}/reply", ['message' => 'सुपरवाइज़र रमेश'], $a);
        $done = $this->ok('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'approve', 'version' => 3, 'reason' => 'हाज़िरी मंज़ूर करेंगे'], $f['admin'])['dispute'];
        $this->assertSame('APPROVED', $done['status']);
        $this->assertSame(['SUBMIT', 'NEED_INFO', 'WORKER_REPLY', 'APPROVE'], array_column($done['events'], 'action'));
        $this->assertError('bad_transition', $this->api('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'reject', 'version' => 4, 'reason' => 'नहीं'], $f['admin']));
        $mine = $this->ok('GET', '/me/disputes', [], $a)['disputes'][0];
        $this->assertSame('हाज़िरी मंज़ूर करेंगे', $mine['decision_reason']);
        $this->assertSame('PENDING_VERIFICATION', $this->db()->val('SELECT status FROM attendance WHERE id = ?', [$attA['id']]), 'dispute approval never changes attendance by itself');
        $this->assertTrue((int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'DISPUTE_UPDATED'", [$a['user_id']]) >= 2);
        $this->assertFalse($this->ok('GET', '/labour/disputes', [], $f['admin'], [], ['status' => 'ALL'])['disputes'][0]['overdue']);
    }

    /** Work updates: own assigned site only, review by a scoped verifier, never stock or money. */
    public function testWorkUpdatesAreScopedReviewOnly(): void
    {
        $f = $this->firm(); $s = $this->site($f); $o = $this->site($f, 'Not mine', null, 27.7, 76.7);
        $l = $this->labour($f);
        $this->assign($f, $l['worker_id'], $s['site_id']);
        $this->assertError('site_not_assigned', $this->api('POST', '/me/work-updates', ['kind' => 'WORK_DONE', 'event_site_id' => $o['site_id'], 'client_submission_id' => 'w-0'], $l));
        $this->assertError('missing_field', $this->api('POST', '/me/work-updates', ['kind' => 'PHOTO', 'client_submission_id' => 'w-p'], $l));
        $u = $this->ok('POST', '/me/work-updates', ['kind' => 'WORK_DONE', 'event_site_id' => $s['site_id'], 'note' => 'ट्रस फिट हो गया', 'client_submission_id' => 'w-1'], $l)['work_update'];
        $this->assertTrue($this->ok('POST', '/me/work-updates', ['kind' => 'WORK_DONE', 'client_submission_id' => 'w-1'], $l)['_replayed'] ?? false);
        $auto = $this->ok('POST', '/me/work-updates', ['kind' => 'WORK_STARTED', 'client_submission_id' => 'w-2'], $l)['work_update'];
        $this->assertSame($s['site_id'], $auto['event_site_id'], 'site taken from today\'s assignment');
        $mgr = $this->manager($f);
        $this->assertSame([], $this->ok('GET', '/labour/work-updates', [], $mgr)['work_updates'], 'no site granted yet');
        $this->assertDenied($this->api('POST', "/labour/work-updates/{$u['id']}/decide", ['decision' => 'approve', 'version' => 1], $mgr));
        $this->ok('POST', '/manager-sites', ['user_id' => $mgr['user_id'], 'event_site_id' => $s['site_id']], $f['admin']);
        $this->assertSame(2, count($this->ok('GET', '/labour/work-updates', [], $mgr)['work_updates']));
        $this->assertError('reason_required', $this->api('POST', "/labour/work-updates/{$u['id']}/decide", ['decision' => 'needs_correction', 'version' => 1], $mgr));
        $r = $this->ok('POST', "/labour/work-updates/{$u['id']}/decide", ['decision' => 'approve', 'version' => 1, 'note' => 'ठीक'], $mgr)['work_update'];
        $this->assertSame('APPROVED', $r['status']);
        $mine = array_column($this->ok('GET', '/me/work-updates', [], $l)['work_updates'], 'status', 'id');
        $this->assertSame('APPROVED', $mine[$u['id']]);
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM stock_movements WHERE tenant_id = ?', [$f['tid']]));
        $this->assertDenied($this->api('GET', '/labour/work-updates', [], $l));
        $this->assertSame([], $this->ok('GET', '/me/work-updates', [], $this->labour($f, 80000, 'और'))['work_updates']);
    }

    /** Overview + review list: firm-wide for Admin, own sites for a manager, denied to labour; settings versioned. */
    public function testOverviewReviewScopeAndSettingsConcurrency(): void
    {
        $f = $this->firm(); $a = $this->site($f, 'A'); $b = $this->site($f, 'B', null, 27.6, 76.6);
        $w1 = $this->worker($f); $w2 = $this->worker($f, 80000, 'मोहन');
        $this->assign($f, $w1, $a['site_id']); $this->assign($f, $w2, $b['site_id'], 'NIGHT');
        $this->assisted($f, $w1, $a['site_id'], 'DAY', '2026-11-10');
        $this->assisted($f, $w2, $b['site_id'], 'NIGHT', '2026-11-10');
        $ov = $this->ok('GET', '/labour/overview', [], $f['admin'], [], ['date' => '2026-11-10']);
        $this->assertSame([1, 1, 2, 'FIRM'], [$ov['scheduled_day'], $ov['scheduled_night'], $ov['attendance_pending'], $ov['scope']]);
        $this->assertTrue(isset($ov['wages_outstanding_paise'], $ov['disputes_open']));
        $m = $this->manager($f);
        $this->ok('POST', '/manager-sites', ['user_id' => $m['user_id'], 'event_site_id' => $a['site_id']], $f['admin']);
        $mo = $this->ok('GET', '/labour/overview', [], $m, [], ['date' => '2026-11-10']);
        $this->assertSame([1, 0, 1, 'ASSIGNED_SITES'], [$mo['scheduled_day'], $mo['scheduled_night'], $mo['attendance_pending'], $mo['scope']]);
        $this->assertFalse(isset($mo['wages_outstanding_paise']), 'no pay totals without payroll.view');
        $this->assertSame(1, count($this->ok('GET', '/labour/attendance-review', [], $m)['attendance']));
        $this->assertSame(1, count($this->ok('GET', '/labour/attendance-review', [], $f['admin'], [], ['shift' => 'NIGHT'])['attendance']));
        $this->assertSame(1, count($this->ok('GET', '/labour/attendance-review', [], $f['admin'], [], ['q' => 'मोहन'])['attendance']));
        $this->assertDenied($this->api('GET', '/labour/overview', [], $this->labour($f)));
        $this->assertDenied($this->api('GET', '/admin/labour-settings', [], $m));
        // settings: optimistic version, range-checked, audited; manager approval switch is enforced server-side
        $st = $this->ok('GET', '/admin/labour-settings', [], $f['admin']);
        $this->assertSame(0, $st['version']);
        $this->assertSame('DISABLED_PENDING_OWNER_POLICY', $st['fixed_policies']['overtime']);
        $this->assertSame(422, $this->api('POST', '/admin/labour-settings', ['version' => 0, 'settings' => ['dispute_sla_hours' => 9999]], $f['admin'])['status']);
        $this->assertSame(422, $this->api('POST', '/admin/labour-settings', ['version' => 0, 'settings' => ['quiet_start' => '25:00']], $f['admin'])['status']);
        $this->ok('POST', '/admin/labour-settings', ['version' => 0, 'settings' => ['manager_can_approve_clean' => false]], $f['admin']);
        $this->assertError('stale_version', $this->api('POST', '/admin/labour-settings', ['version' => 0, 'settings' => []], $f['admin']), 'second Admin with an old page');
        $att = $this->db()->val('SELECT id FROM attendance WHERE worker_id = ?', [$w1]);
        $this->assertError('admin_decision_required', $this->api('POST', "/attendance/$att/decide", ['decision' => 'approve', 'version' => 1, 'payable_fraction' => 1.0], $m));
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM audit_log WHERE tenant_id = ? AND action = 'labour.settings'", [$f['tid']]));
        $this->assertSame(1, count($this->ok('GET', '/admin/labour-settings', [], $f['admin'])['history']));
    }

    /** Notification rules: disabled group is not sent, cooldown suppresses repeats, quiet hours keep it in-app only. */
    public function testNotificationRulesDisableCooldownAndQuietHours(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $l = $this->labour($f);
        $this->ok('POST', '/admin/labour-settings', ['version' => 0, 'settings' => ['notify' => ['attendance_decision' => ['enabled' => false], 'dispute' => ['cooldown_min' => 60]],
            'quiet_enabled' => true, 'quiet_start' => '10:00', 'quiet_end' => '11:00']], $f['admin']);
        $this->assign($f, $l['worker_id'], $s['site_id']);
        $this->approve($f, $this->assisted($f, $l['worker_id'], $s['site_id'], 'DAY', '2026-11-10')['id']);
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind LIKE 'ATTENDANCE_%'", [$l['user_id']]), 'disabled by Admin');
        $d = $this->ok('POST', '/me/disputes', ['category' => 'WAGE', 'message' => 'पैसे कम', 'client_submission_id' => 'n-1'], $l)['dispute'];
        $this->ok('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'review', 'version' => 1], $f['admin']);
        $this->ok('POST', "/labour/disputes/{$d['id']}/decide", ['action' => 'need_info', 'version' => 2, 'reason' => 'किस दिन?'], $f['admin']);
        $rows = $this->db()->all("SELECT push_status FROM notifications WHERE user_id = ? AND kind = 'DISPUTE_UPDATED'", [$l['user_id']]);
        $this->assertSame(1, count($rows), 'second update inside the 60-minute cooldown is suppressed');
        $this->assertSame('QUIET', $rows[0]['push_status'], '10:30 IST is inside quiet hours → in-app only');
        // own notifications only
        $nid = $this->db()->val('SELECT id FROM notifications WHERE user_id = ?', [$l['user_id']]);
        $l2 = $this->labour($f, 80000, 'दूसरा');
        $this->assertSame(404, $this->api('POST', "/me/notifications/$nid/read", [], $l2)['status']);
        $this->assertSame(1, $this->ok('POST', "/me/notifications/$nid/read", [], $l)['marked']);
        $this->assertSame(0, $this->ok('GET', '/me/notifications', [], $l)['unread']);
    }

    /** L01/L03: duplicate phone asks first; inactive worker keeps the ledger but cannot start duty; Admin can end a duty remotely. */
    public function testOnboardingDuplicatesDeactivationAndRemoteDutyEnd(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $l = $this->labour($f);
        $dup = $this->api('POST', '/workers', ['name_hi' => 'राम दूसरा', 'phone' => $l['phone']], $f['admin']);
        $this->assertError('duplicate_worker', $dup);
        $this->assertSame($l['worker_id'], $dup['body']['error']['matches'][0]['id']);
        $this->ok('POST', '/workers', ['name_hi' => 'राम दूसरा', 'phone' => $l['phone'], 'confirm_new' => 1], $f['admin']);

        $this->assign($f, $l['worker_id'], $s['site_id']);
        $duty = $this->onDuty($l)['duty'];
        $this->ok('POST', '/duty/confirm-site', ['event_site_id' => $s['site_id']], $l);
        $this->assertDenied($this->api('POST', "/duty/{$duty['id']}/end", ['reason' => 'phone lost'], $this->manager($f)));
        $this->assertSame(422, $this->api('POST', "/duty/{$duty['id']}/end", [], $f['admin'])['status'], 'reason required');
        $this->ok('POST', "/duty/{$duty['id']}/end", ['reason' => 'फोन खो गया'], $f['admin']);
        $ing = $this->ok('POST', '/duty/locations', ['duty_session_id' => $duty['id'], 'samples' => [['t' => '2026-11-10T05:01:00Z', 'lat' => 27.5531, 'lng' => 76.6347, 'id' => 'a1']]], $l);
        $this->assertSame(['STOP', 0], [$ing['tracking'], $ing['accepted']], 'phone told to stop; no sample stored');
        $this->assertTrue($this->db()->val('SELECT check_out_at FROM attendance WHERE worker_id = ?', [$l['worker_id']]) !== null, 'attendance checked out');
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'DUTY_ENDED_BY_ADMIN'", [$l['user_id']]));

        // deactivate via staff management: login suspended, duty refused, ledger kept
        $this->approve($f, $this->db()->val('SELECT id FROM attendance WHERE worker_id = ?', [$l['worker_id']]));
        $this->ok('POST', "/staff/workers/{$l['worker_id']}/status", ['status' => 'INACTIVE', 'reason' => 'काम छोड़ दिया'], $f['admin']);
        $this->assertSame(401, $this->api('POST', '/duty/start', ['consent' => \Lighthouse\Modules\Duty::CONSENT_VERSION], $l)['status'], 'sessions revoked');
        $this->assertSame(80000, $this->ok('GET', "/workers/{$l['worker_id']}/ledger", [], $f['admin'])['balance']['pending_wages_paise'], 'unpaid wage still visible to Admin');
    }

    /** Defence in depth: a worker made INACTIVE while a session survives still cannot start duty. */
    public function testInactiveWorkerCannotStartDuty(): void
    {
        $f = $this->firm(); $l = $this->labour($f);
        $this->db()->exec("UPDATE workers SET status = 'INACTIVE' WHERE id = ?", [$l['worker_id']]);
        $this->assertError('worker_inactive', $this->api('POST', '/duty/start', ['consent' => \Lighthouse\Modules\Duty::CONSENT_VERSION], $l));
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM duty_sessions WHERE user_id = ?', [$l['user_id']]));
    }

    /** OPS-001: with a migration pending, Admin can still log in and see it; business routes answer 503; login never migrates. */
    public function testPendingUpgradeAdminCanLoginAndSeeStatusButNothingElseRuns(): void
    {
        $f = $this->firm();
        $db = $this->db();
        $db->exec("DELETE FROM schema_migrations WHERE version = '006_labour_360'");
        \Lighthouse\Core\SchemaState::refresh($db);
        try {
            $this->assertTrue($this->ok('GET', '/health')['upgrade_pending']);
            $phone = $f['admin']['phone'];
            $l = $this->ok('POST', '/auth/login', ['firm' => $f['slug'], 'phone' => $phone, 'secret' => 'AdminPass123', 'client' => 'web']);
            $who = ['token' => $l['token']];
            $this->assertTrue($l['db_upgrade']['check_on_login'] ?? false);
            $this->assertSame('ADMIN', $this->ok('GET', '/me', [], $who)['user']['role']);
            $sys = $this->ok('GET', '/admin/system', [], $who);
            $this->assertContains('006_labour_360', $sys['pending']);
            $this->assertError('upgrade_pending', $this->api('GET', '/admin/overview', [], $who));
            $this->assertError('upgrade_pending', $this->api('GET', '/labour/overview', [], $who));
            $this->assertSame(0, (int)$db->val("SELECT COUNT(*) FROM schema_migrations WHERE version = '006_labour_360'"), 'login/me/system never apply a migration');
        } finally {
            $db->insert('schema_migrations', ['version' => '006_labour_360', 'applied_at' => Clock::nowSql()]);
            \Lighthouse\Core\SchemaState::refresh($db);
        }
        $this->ok('GET', '/labour/overview', [], $f['admin']);
    }

    /** LAB-014 + LAB-011: a one-day worker who earned without a phone later gets a login — same worker id, same ledger;
     *  a driver may record only workers he dropped and can never approve. */
    public function testOneDayWorkerLinkedLaterKeepsLedgerAndDriverAssistIsScoped(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $q = $this->ok('POST', '/workers/quick-one-day', ['name_hi' => 'एक दिन', 'phone_type' => 'NONE', 'rate_paise' => 60000, 'rate_from' => '2026-01-01', 'event_site_id' => $s['site_id'], 'business_date' => '2026-11-10'], $f['admin']);
        $w = $q['worker']['id'];
        $this->approve($f, $this->assisted($f, $w, $s['site_id'], 'DAY', '2026-11-10')['id']);
        $phone = self::phone();
        $this->ok('POST', "/workers/$w/link-login", ['phone' => $phone, 'pin' => '583920'], $f['admin']);
        $who = $this->loginMobile($f['slug'], $phone, '583920');
        $this->assertSame($w, $who['user']['worker_id'], 'same worker id');
        $me = $this->ok('GET', '/me/ledger', [], $who);
        $this->assertSame(60000, $me['balance']['gross_earned_paise'], 'earlier wage visible to the worker after linking');
        $this->assertError('login_exists', $this->api('POST', "/workers/$w/link-login", ['phone' => self::phone(), 'pin' => '583921'], $f['admin']), 'linked only once');

        $d = $this->manager($f, 'driver');
        $other = $this->worker($f, 70000, 'दूसरा');
        $this->assign($f, $other, $s['site_id']);
        $this->assertDenied($this->api('POST', '/attendance/assisted', ['worker_id' => $other, 'event_site_id' => $s['site_id'], 'verified_by' => 'KNOWN_PERSONALLY'], $d), 'not dropped by this driver');
        $this->assertDenied($this->api('POST', '/attendance/' . $this->db()->val('SELECT id FROM attendance WHERE worker_id = ?', [$w]) . '/decide', ['decision' => 'approve', 'version' => 2], $d));
        $this->assertDenied($this->api('GET', '/labour/attendance-review', [], $d));
    }
}
