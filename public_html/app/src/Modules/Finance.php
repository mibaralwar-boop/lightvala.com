<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Clock, Ctx, Db, HttpError, Repo, V};

/** Client/vendor ledgers, transfers, opening balances, cashbook, trial balance, event P&L. All through the one journal. */
final class Finance
{
    private static function poster(Ctx $c): void { if (!$c->isAdmin()) Perm::require($c, 'finance.post'); }

    public static function post(Ctx $c, string $type, array $b, string $idemKey): array
    {
        self::poster($c);
        $amount = V::int($b, 'amount_paise', 1, 100_000_000_00);
        $date = V::date($b, 'date', false) ?? Clock::localDate($c->tz());
        $site = V::uuid($b, 'event_site_id', false);
        if ($site) Repo::must('event_sites', $c->tid(), $site);
        $memo = V::str($b, 'memo', 255, false);
        $party = function (string $kind) use ($c, $b) { $p = Repo::must('parties', $c->tid(), V::uuid($b, 'party_id')); if ($p['kind'] !== $kind) V::invalid('party_id'); return $p['id']; };
        switch ($type) {
            case 'client-invoice':
                $pid = $party('CLIENT');
                $lines = [['account' => 'CLIENT_AR', 'dr' => $amount, 'party_type' => 'CLIENT', 'party_id' => $pid, 'event_site_id' => $site], ['account' => 'REVENUE', 'cr' => $amount, 'event_site_id' => $site, 'party_type' => 'CLIENT', 'party_id' => $pid]];
                $kind = 'CLIENT_INVOICE'; break;
            case 'client-receipt':
                $pid = $party('CLIENT'); $acct = V::enum($b, 'account', ['CASH', 'BANK', 'UPI', 'CARD']);
                $lines = [['account' => $acct, 'dr' => $amount, 'party_type' => 'CLIENT', 'party_id' => $pid], ['account' => 'CLIENT_AR', 'cr' => $amount, 'party_type' => 'CLIENT', 'party_id' => $pid, 'event_site_id' => $site]];
                $kind = 'CLIENT_RECEIPT'; break;
            case 'vendor-bill':
                $pid = $party('VENDOR'); $cat = V::enum($b, 'category', array_keys(Expenses::CATEGORY_ACCOUNT));
                $lines = [['account' => Expenses::CATEGORY_ACCOUNT[$cat], 'dr' => $amount, 'event_site_id' => $site, 'party_type' => 'VENDOR', 'party_id' => $pid], ['account' => 'VENDOR_AP', 'cr' => $amount, 'party_type' => 'VENDOR', 'party_id' => $pid]];
                $kind = 'VENDOR_BILL'; break;
            case 'vendor-payment':
                $pid = $party('VENDOR'); $acct = V::enum($b, 'account', ['CASH', 'BANK', 'UPI', 'CARD']);
                $lines = [['account' => 'VENDOR_AP', 'dr' => $amount, 'party_type' => 'VENDOR', 'party_id' => $pid], ['account' => $acct, 'cr' => $amount, 'party_type' => 'VENDOR', 'party_id' => $pid]];
                $kind = 'VENDOR_PAYMENT'; break;
            case 'transfer':
                $from = V::enum($b, 'from', ['CASH', 'BANK', 'UPI', 'CARD']); $to = V::enum($b, 'to', ['CASH', 'BANK', 'UPI', 'CARD']);
                if ($from === $to) V::invalid('to');
                $lines = [['account' => $to, 'dr' => $amount], ['account' => $from, 'cr' => $amount]];
                $kind = 'TRANSFER'; break;
            case 'opening':
                Perm::requireAdmin($c);
                $acct = V::enum($b, 'account', ['CASH', 'BANK', 'UPI', 'CARD']);
                $lines = [['account' => $acct, 'dr' => $amount], ['account' => 'OWNER_EQUITY', 'cr' => $amount]];
                $kind = 'OPENING'; break;
            default: throw HttpError::notFound('finance action');
        }
        $id = Ledger::post($c->tid(), $c->uid(), $kind, $date, $lines, 'fin:' . $idemKey, 'finance', null, $memo);
        return ['journal_entry_id' => $id];
    }

    public static function reverse(Ctx $c, string $entryId, array $b): array
    {
        Perm::requireAdmin($c); // authorize before validating input
        return Payroll::reverseSettlementEntry($c, $entryId, V::str($b, 'reason', 255));
    }

    /** Day-wise cashbook for one money account with running balance. */
    public static function cashbook(Ctx $c, array $q): array
    {
        if (!$c->isAdmin() && !Perm::has($c, 'finance.post')) throw HttpError::forbidden('finance_view');
        $acct = V::enum($q, 'account', ['CASH', 'BANK', 'UPI', 'CARD']);
        $from = V::date($q, 'from'); $to = V::date($q, 'to');
        $aid = Ledger::accountId($c->tid(), $acct);
        $opening = (int)Db::get()->val('SELECT COALESCE(SUM(l.debit_paise - l.credit_paise),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE l.tenant_id = ? AND l.account_id = ? AND e.occurred_on < ?', [$c->tid(), $aid, $from]);
        $run = $opening; $rows = [];
        foreach (Db::get()->all('SELECT e.id, e.occurred_on, e.kind, e.memo, e.created_at, l.debit_paise, l.credit_paise, l.party_type, l.party_id FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
            WHERE l.tenant_id = ? AND l.account_id = ? AND e.occurred_on BETWEEN ? AND ? ORDER BY e.occurred_on, e.created_at, e.id', [$c->tid(), $aid, $from, $to]) as $r) {
            $run += (int)$r['debit_paise'] - (int)$r['credit_paise'];
            $rows[] = ['entry_id' => $r['id'], 'date' => $r['occurred_on'], 'kind' => $r['kind'], 'memo' => $r['memo'], 'in_paise' => (int)$r['debit_paise'], 'out_paise' => (int)$r['credit_paise'], 'party_type' => $r['party_type'], 'balance_paise' => $run];
        }
        return ['account' => $acct, 'opening_paise' => $opening, 'closing_paise' => $run, 'rows' => $rows];
    }

    public static function trialBalance(Ctx $c): array
    {
        Perm::requireAdmin($c);
        $rows = Db::get()->all('SELECT a.code, a.name_hi, a.type, COALESCE(SUM(l.debit_paise),0) AS dr, COALESCE(SUM(l.credit_paise),0) AS cr FROM accounts a LEFT JOIN journal_lines l ON l.account_id = a.id
            WHERE a.tenant_id = ? GROUP BY a.code, a.name_hi, a.type ORDER BY a.code', [$c->tid()]);
        $tdr = 0; $tcr = 0;
        foreach ($rows as &$r) { $r['dr'] = (int)$r['dr']; $r['cr'] = (int)$r['cr']; $tdr += $r['dr']; $tcr += $r['cr']; }
        return ['accounts' => $rows, 'total_dr' => $tdr, 'total_cr' => $tcr, 'balanced' => $tdr === $tcr];
    }

    public static function partyLedger(Ctx $c, string $type, string $id): array
    {
        if (!$c->isAdmin() && !Perm::has($c, 'finance.post')) throw HttpError::forbidden('finance_view');
        if ($type === 'WORKER') Repo::must('workers', $c->tid(), $id); else Repo::must('parties', $c->tid(), $id);
        $code = ['CLIENT' => 'CLIENT_AR', 'VENDOR' => 'VENDOR_AP', 'WORKER' => 'WAGES_PAYABLE'][$type] ?? V::invalid('type');
        return ['type' => $type, 'balance_paise' => Ledger::balance($c->tid(), $code, $type, $id),
            'entries' => Db::get()->all('SELECT e.id, e.occurred_on, e.kind, e.memo, l.debit_paise, l.credit_paise, a.code AS account FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id
                WHERE l.tenant_id = ? AND l.party_type = ? AND l.party_id = ? ORDER BY e.occurred_on, e.created_at', [$c->tid(), $type, $id]) ];
    }

    /** Event-site P&L from journal lines tagged with the site (accrual basis) + cash collected; provisional until reconciled & closed. */
    public static function siteProfit(Ctx $c, string $siteId): array
    {
        Perm::requireAdmin($c);
        $site = Repo::must('event_sites', $c->tid(), $siteId);
        $rows = Db::get()->all('SELECT a.code, a.type, COALESCE(SUM(l.debit_paise),0) AS dr, COALESCE(SUM(l.credit_paise),0) AS cr FROM journal_lines l JOIN accounts a ON a.id = l.account_id
            WHERE l.tenant_id = ? AND l.event_site_id = ? AND a.type IN (\'INCOME\',\'EXPENSE\') GROUP BY a.code, a.type', [$c->tid(), $siteId]);
        $rev = 0; $costs = [];
        foreach ($rows as $r) {
            if ($r['type'] === 'INCOME') $rev += (int)$r['cr'] - (int)$r['dr'];
            else $costs[$r['code']] = (int)$r['dr'] - (int)$r['cr'];
        }
        $totalCost = array_sum($costs);
        $collected = (int)Db::get()->val("SELECT COALESCE(SUM(l.credit_paise),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id
            WHERE l.tenant_id = ? AND l.event_site_id = ? AND a.code = 'CLIENT_AR' AND e.kind = 'CLIENT_RECEIPT'", [$c->tid(), $siteId]);
        $wagesUnpaidNote = 'Labour cost is accrued at approval; payment timing does not change P&L.';
        return ['event_site_id' => $siteId, 'status' => $site['status'], 'revenue_paise' => $rev, 'costs_paise' => $costs, 'total_cost_paise' => $totalCost, 'profit_paise' => $rev - $totalCost,
            'cash_collected_paise' => $collected, 'receivable_paise' => $rev - $collected, 'provisional' => $site['status'] !== 'CLOSED', 'note' => $wagesUnpaidNote];
    }

    public static function monthPnl(Ctx $c, array $q): array
    {
        Perm::requireAdmin($c);
        $month = V::str($q, 'month', 7);
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)) V::invalid('month'); // v0.7.0: "2026-13" used to become 1970
        $from = "$month-01"; $to = date('Y-m-t', strtotime($from));
        $rows = Db::get()->all('SELECT a.code, a.type, COALESCE(SUM(l.debit_paise),0) AS dr, COALESCE(SUM(l.credit_paise),0) AS cr FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id
            WHERE l.tenant_id = ? AND e.occurred_on BETWEEN ? AND ? AND a.type IN (\'INCOME\',\'EXPENSE\') GROUP BY a.code, a.type', [$c->tid(), $from, $to]);
        $inc = 0; $exp = [];
        foreach ($rows as $r) { if ($r['type'] === 'INCOME') $inc += (int)$r['cr'] - (int)$r['dr']; else $exp[$r['code']] = (int)$r['dr'] - (int)$r['cr']; }
        return ['month' => $month, 'income_paise' => $inc, 'expenses_paise' => $exp, 'profit_paise' => $inc - array_sum($exp)];
    }
}
