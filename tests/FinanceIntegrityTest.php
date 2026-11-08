<?php
declare(strict_types=1);


/**
 * v0.7.0 finance integrity regressions (audit findings FIN-01 … FIN-04).
 * Every money change goes through the journal; reversals append compensating entries and must keep the business
 * documents (advance requests, expenses) consistent with the journal. Nothing is ever deleted.
 */
final class FinanceIntegrityTest extends TestCase
{
    private function earnDays(array $f, string $w, string $siteId, int $days): void
    {
        for ($d = 10; $d < 10 + $days; $d++) {
            $this->assign($f, $w, $siteId, 'DAY', "2026-11-$d");
            $a = $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $siteId, 'verified_by' => 'KNOWN_PERSONALLY', 'shift_kind' => 'DAY', 'business_date' => "2026-11-$d"], $f['admin'])['attendance'];
            $v = (int)$this->db()->val('SELECT version FROM attendance WHERE id = ?', [$a['id']]);
            $this->ok('POST', "/attendance/{$a['id']}/decide", ['decision' => 'approve', 'version' => $v, 'payable_fraction' => 1.0], $f['admin']);
        }
    }

    /** FIN-01: undoing an advance payout makes the approved request payable again (it used to stay PAID for ever). */
    public function testReversedAdvancePayoutCanBePaidAgainExactlyOnce(): void
    {
        $f = $this->firm();
        $l = $this->labour($f, 80000);
        $w = $l['worker_id'];
        $req = $this->ok('POST', '/me/advances', ['amount_paise' => 30000, 'client_submission_id' => 'fin01'], $l)['advance_request'];
        $this->ok('POST', "/advances/{$req['id']}/decide", ['decision' => 'approve'], $f['admin']);
        $pay = $this->ok('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 30000, 'pay_account' => 'CASH', 'advance_request_id' => $req['id']], $f['admin']);
        $this->assertSame('PAID', $this->db()->val('SELECT status FROM advance_requests WHERE id = ?', [$req['id']]));

        $rev = $this->ok('POST', "/finance/entries/{$pay['journal_entry_id']}/reverse", ['reason' => 'wrong worker paid'], $f['admin']);
        $this->assertTrue(isset($rev['reversal_entry_id']));
        $row = $this->db()->one('SELECT status, payment_entry_id FROM advance_requests WHERE id = ?', [$req['id']]);
        $this->assertSame('APPROVED', $row['status'], 'reversed payout re-opens the approved request');
        $this->assertSame(null, $row['payment_entry_id']);
        $this->assertSame(2, (int)$this->db()->val("SELECT COUNT(*) FROM journal_entries WHERE tenant_id = ? AND (id = ? OR reverses_entry_id = ?)", [$f['tid'], $pay['journal_entry_id'], $pay['journal_entry_id']]), 'original kept + one reversal');
        $this->assertSame(0, $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance']['advance_outstanding_paise']);

        $this->ok('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 30000, 'pay_account' => 'UPI', 'advance_request_id' => $req['id']], $f['admin']);
        $this->assertSame(30000, $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance']['advance_outstanding_paise'], 'paid exactly once net');
        $this->assertError('already_paid', $this->api('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 30000, 'pay_account' => 'UPI', 'advance_request_id' => $req['id']], $f['admin']));
        $this->assertError('already_reversed', $this->api('POST', "/finance/entries/{$pay['journal_entry_id']}/reverse", ['reason' => 'again'], $f['admin']));
        $this->assertTrue($this->ok('GET', '/finance/trial-balance', [], $f['admin'])['balanced']);
    }

    /** FIN-02: an advance already adjusted against wages cannot be un-paid first (no negative advance balance). */
    public function testAppliedAdvanceCannotBeReversedBeforeItsAdjustment(): void
    {
        $f = $this->firm();
        $s = $this->site($f);
        $l = $this->labour($f, 80000);
        $w = $l['worker_id'];
        $this->earnDays($f, $w, $s['site_id'], 2);
        $pay = $this->ok('POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 50000, 'pay_account' => 'CASH'], $f['admin']);
        $set = $this->ok('POST', '/payroll/settle', ['worker_id' => $w, 'apply_advance_paise' => 50000], $f['admin']);

        $r = $this->api('POST', "/finance/entries/{$pay['journal_entry_id']}/reverse", ['reason' => 'test'], $f['admin']);
        $this->assertError('advance_already_applied', $r);
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM journal_entries WHERE reverses_entry_id = ?', [$pay['journal_entry_id']]), 'refused reversal posts nothing');

        // correct order: undo the adjustment, then the payout
        $this->ok('POST', "/finance/entries/{$set['advance_entry_id']}/reverse", ['reason' => 'undo adjustment'], $f['admin']);
        $this->ok('POST', "/finance/entries/{$pay['journal_entry_id']}/reverse", ['reason' => 'undo payout'], $f['admin']);
        $bal = $this->ok('GET', "/workers/$w/ledger", [], $f['admin'])['balance'];
        $this->assertSame(0, $bal['advance_outstanding_paise']);
        $this->assertSame(160000, $bal['pending_wages_paise'], 'both days unpaid again');
        foreach ($bal as $k => $v) if (str_ends_with($k, '_paise') && $k !== 'other_adjustments_paise' && $k !== 'net_due_after_advance_paise') $this->assertTrue($v >= 0, "$k never negative");
        $this->assertTrue($this->ok('GET', '/finance/trial-balance', [], $f['admin'])['balanced']);
    }

    /** FIN-03: reversing a posted expense marks the expense REVERSED; it is not silently still "POSTED". */
    public function testReversedExpenseIsMarkedReversedAndKept(): void
    {
        $f = $this->firm();
        $s = $this->site($f);
        $e = $this->ok('POST', '/expenses', ['category' => 'FUEL', 'amount_paise' => 120000, 'client_submission_id' => 'fin03', 'event_site_id' => $s['site_id'], 'pay_account' => 'CASH'], $f['admin']);
        $posted = $this->ok('POST', "/expenses/{$e['id']}/decide", ['decision' => 'approve_post'], $f['admin']);
        $this->assertSame('POSTED', $posted['status']);
        $pnl = $this->ok('GET', '/finance/pnl', [], $f['admin'], [], ['month' => substr((string)$this->db()->val('SELECT occurred_on FROM expenses WHERE id = ?', [$e['id']]), 0, 7)]);
        $this->assertSame(120000, $pnl['expenses_paise']['FUEL_EXP'] ?? 0);

        $this->ok('POST', "/finance/entries/{$posted['posted_entry_id']}/reverse", ['reason' => 'duplicate bill'], $f['admin']);
        $row = $this->db()->one('SELECT status, posted_entry_id FROM expenses WHERE id = ?', [$e['id']]);
        $this->assertSame('REVERSED', $row['status']);
        $this->assertSame($posted['posted_entry_id'], $row['posted_entry_id'], 'link to the original entry is kept');
        $site = $this->ok('GET', "/finance/sites/{$s['site_id']}/pnl", [], $f['admin']);
        $this->assertSame(0, $site['total_cost_paise'], 'site cost nets to zero after the reversal');
        $this->assertTrue($this->ok('GET', '/finance/trial-balance', [], $f['admin'])['balanced']);
    }

    /** FIN-04: invalid month is a validation error, not a 1970 report; manager without finance.post cannot reverse. */
    public function testMonthValidationAndReversalAuthority(): void
    {
        $f = $this->firm();
        foreach (['2026-13', '2026-00', '26-11', '2026-1'] as $bad) $this->assertSame(422, $this->api('GET', '/finance/pnl', [], $f['admin'], [], ['month' => $bad])['status'], "month $bad");
        $this->assertSame(200, $this->api('GET', '/finance/pnl', [], $f['admin'], [], ['month' => '2026-12'])['status']);
        $client = $this->party($f, 'CLIENT', 'Sharma Wedding');
        $inv = $this->ok('POST', '/finance/client-invoice', ['party_id' => $client, 'amount_paise' => 5000000], $f['admin']);
        $m = $this->manager($f, 'site_manager', ['finance.post']);
        $this->assertDenied($this->api('POST', "/finance/entries/{$inv['journal_entry_id']}/reverse", ['reason' => 'x'], $m), 'reversal is Admin-only even with finance.post');
        $other = $this->firm('firm-b');
        $this->assertSame(404, $this->api('POST', "/finance/entries/{$inv['journal_entry_id']}/reverse", ['reason' => 'x'], $other['admin'])['status'], 'foreign firm entry id is not found');
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM journal_entries WHERE reverses_entry_id = ?', [$inv['journal_entry_id']]));
    }
}
