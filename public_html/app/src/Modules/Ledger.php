<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Audit, Clock, Db, HttpError, Util};

/**
 * Double-entry journal = the single financial source of truth.
 * Posted entries are immutable; corrections are reversing entries (one reversal per entry, DB-enforced).
 * Amounts are integer paise.
 */
final class Ledger
{
    public static function accountId(string $tenantId, string $code): string
    {
        $id = Db::get()->val('SELECT id FROM accounts WHERE tenant_id = ? AND code = ?', [$tenantId, $code]);
        if (!$id) throw HttpError::bad('bad_account', 'खाता नहीं मिला।', "Unknown account $code");
        return $id;
    }
    public static function moneyAccount(string $tenantId, string $code): string
    {
        if (!in_array($code, ['CASH', 'BANK', 'UPI', 'CARD'], true)) throw HttpError::bad('bad_pay_account', 'भुगतान खाता चुनें: नकद / बैंक / UPI।', 'Pay account must be CASH, BANK, UPI or CARD');
        return self::accountId($tenantId, $code);
    }

    /**
     * @param array<int,array{account:string,dr?:int,cr?:int,party_type?:string,party_id?:string,event_site_id?:string,memo?:string}> $lines
     * Returns entry id. Same idempotency key -> returns the existing entry id (no double post).
     */
    public static function post(string $tenantId, string $actor, string $kind, string $date, array $lines, string $idemKey, ?string $sourceType = null, ?string $sourceId = null, ?string $memo = null, ?string $reverses = null): string
    {
        $db = Db::get();
        if (!$db->inTx()) throw new \LogicException('Ledger::post must run inside a transaction');
        $existing = $db->val('SELECT id FROM journal_entries WHERE tenant_id = ? AND idempotency_key = ?', [$tenantId, $idemKey]);
        if ($existing) return $existing;
        $dr = 0; $cr = 0;
        foreach ($lines as $l) {
            $d = (int)($l['dr'] ?? 0); $c = (int)($l['cr'] ?? 0);
            if (($d > 0) === ($c > 0) || $d < 0 || $c < 0) throw new \LogicException('Each journal line needs exactly one positive side');
            $dr += $d; $cr += $c;
        }
        if ($dr !== $cr || $dr <= 0) throw new \LogicException("Unbalanced journal entry dr=$dr cr=$cr");
        $id = Util::uuid();
        $db->insert('journal_entries', ['id' => $id, 'tenant_id' => $tenantId, 'kind' => $kind, 'occurred_on' => $date, 'memo' => $memo, 'source_type' => $sourceType, 'source_id' => $sourceId,
            'idempotency_key' => $idemKey, 'reverses_entry_id' => $reverses, 'created_by' => $actor, 'approved_by' => $actor, 'created_at' => Clock::nowSql()]);
        foreach ($lines as $l) {
            $db->insert('journal_lines', ['id' => Util::uuid(), 'tenant_id' => $tenantId, 'entry_id' => $id, 'account_id' => self::accountId($tenantId, $l['account']),
                'debit_paise' => (int)($l['dr'] ?? 0), 'credit_paise' => (int)($l['cr'] ?? 0), 'party_type' => $l['party_type'] ?? null, 'party_id' => $l['party_id'] ?? null,
                'event_site_id' => $l['event_site_id'] ?? null, 'memo' => $l['memo'] ?? null]);
        }
        Audit::log($tenantId, $actor, 'journal.post', 'journal_entry', $id, ['kind' => $kind, 'amount_paise' => $dr, 'source' => $sourceType]);
        return $id;
    }

    /** Reverse a posted entry with a mirrored entry. Never edits the original. */
    public static function reverse(string $tenantId, string $actor, string $entryId, string $reason): string
    {
        $db = Db::get();
        $e = $db->one('SELECT * FROM journal_entries WHERE id = ? AND tenant_id = ? FOR UPDATE', [$entryId, $tenantId]) ?? throw HttpError::notFound('journal entry');
        if ($e['reverses_entry_id'] !== null) throw HttpError::conflict('cannot_reverse_reversal', 'उलटी एंट्री को फिर नहीं उलट सकते।', 'Cannot reverse a reversal');
        if ($db->val('SELECT id FROM journal_entries WHERE tenant_id = ? AND reverses_entry_id = ?', [$tenantId, $entryId])) {
            throw HttpError::conflict('already_reversed', 'यह एंट्री पहले ही उलटी जा चुकी है।', 'Entry already reversed');
        }
        $lines = [];
        foreach ($db->all('SELECT l.*, a.code FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.entry_id = ?', [$entryId]) as $l) {
            $lines[] = ['account' => $l['code'], 'dr' => (int)$l['credit_paise'], 'cr' => (int)$l['debit_paise'], 'party_type' => $l['party_type'], 'party_id' => $l['party_id'], 'event_site_id' => $l['event_site_id']];
        }
        $tz = (string)($db->val('SELECT timezone FROM tenants WHERE id = ?', [$tenantId]) ?: 'Asia/Kolkata'); // firm's own business date
        $id = self::post($tenantId, $actor, 'REVERSAL', Clock::localDate($tz), $lines, 'rev:' . $entryId, 'journal_entry', $entryId, mb_substr('Reversal: ' . $reason, 0, 255), $entryId);
        Audit::log($tenantId, $actor, 'journal.reverse', 'journal_entry', $entryId, ['reason' => $reason, 'reversal' => $id]);
        return $id;
    }

    /** Signed balance of an account (debit-positive), optionally per party / site / date range. */
    public static function balance(string $tenantId, string $code, ?string $partyType = null, ?string $partyId = null, ?string $siteId = null, ?string $from = null, ?string $to = null): int
    {
        $sql = 'SELECT COALESCE(SUM(l.debit_paise),0) - COALESCE(SUM(l.credit_paise),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                WHERE l.tenant_id = ? AND l.account_id = ?';
        $p = [$tenantId, self::accountId($tenantId, $code)];
        if ($partyType !== null) { $sql .= ' AND l.party_type = ? AND l.party_id = ?'; $p[] = $partyType; $p[] = $partyId; }
        if ($siteId !== null) { $sql .= ' AND l.event_site_id = ?'; $p[] = $siteId; }
        if ($from !== null) { $sql .= ' AND e.occurred_on >= ?'; $p[] = $from; }
        if ($to !== null) { $sql .= ' AND e.occurred_on <= ?'; $p[] = $to; }
        return (int)Db::get()->val($sql, $p);
    }

    /** Sum of the debit (or credit) side for entries of a kind for one party, net of reversals of those entries. */
    public static function partyKindTotal(string $tenantId, string $code, string $side, string $partyType, string $partyId, string $kind): int
    {
        $col = $side === 'dr' ? 'debit_paise' : 'credit_paise';
        $opp = $side === 'dr' ? 'credit_paise' : 'debit_paise';
        $acc = self::accountId($tenantId, $code);
        $gross = (int)Db::get()->val("SELECT COALESCE(SUM(l.$col),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
            WHERE l.tenant_id = ? AND l.account_id = ? AND l.party_type = ? AND l.party_id = ? AND e.kind = ?", [$tenantId, $acc, $partyType, $partyId, $kind]);
        $rev = (int)Db::get()->val("SELECT COALESCE(SUM(l.$opp),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN journal_entries o ON o.id = e.reverses_entry_id
            WHERE l.tenant_id = ? AND l.account_id = ? AND l.party_type = ? AND l.party_id = ? AND o.kind = ?", [$tenantId, $acc, $partyType, $partyId, $kind]);
        return $gross - $rev;
    }
}
