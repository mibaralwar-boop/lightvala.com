<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/** Expense lifecycle DRAFT -> SUBMITTED -> APPROVED -> POSTED (| REJECTED). Only POSTED touches the journal. */
final class Expenses
{
    public const CATEGORY_ACCOUNT = ['FUEL' => 'FUEL_EXP', 'FOOD' => 'FOOD_EXP', 'TOLL' => 'TRANSPORT_EXP', 'VEHICLE_HIRE' => 'TRANSPORT_EXP', 'RENTAL' => 'RENTAL_EXP', 'REPAIR' => 'REPAIR_EXP', 'PURCHASE' => 'PURCHASE_EXP', 'MISC' => 'MISC_EXP'];

    public static function createDraft(Ctx $c, array $b, ?string $voiceReportId = null): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'expense.submit');
        $cat = V::enum($b, 'category', array_keys(self::CATEGORY_ACCOUNT));
        $amount = V::int($b, 'amount_paise', 100, 50_000_000);
        $sub = V::str($b, 'client_submission_id', 64);
        $siteId = V::uuid($b, 'event_site_id', false);
        $tripId = V::uuid($b, 'trip_id', false);
        $t = null;
        if ($tripId) { $t = Repo::must('trips', $c->tid(), $tripId); if (!$c->isAdmin() && $t['driver_user_id'] !== $c->uid()) throw HttpError::forbidden('not_your_trip'); }
        if ($siteId) { Repo::must('event_sites', $c->tid(), $siteId); Perm::requireSiteOrOwnTrip($c, $siteId, $t); }
        $vendor = V::uuid($b, 'vendor_party_id', false);
        if ($vendor && Repo::must('parties', $c->tid(), $vendor)['kind'] !== 'VENDOR') V::invalid('vendor_party_id');
        $receipt = Repo::ref('media', $c->tid(), $b, 'receipt_media_id');
        $db = Db::get();
        $ex = $db->one('SELECT * FROM expenses WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub]);
        if ($ex) return self::pub($ex);
        $id = Util::uuid();
        if (!$db->insertOrSkip('expenses', ['id' => $id, 'tenant_id' => $c->tid(), 'category' => $cat, 'amount_paise' => $amount, 'occurred_on' => V::date($b, 'date', false) ?? Clock::localDate($c->tz()),
                'event_site_id' => $siteId, 'trip_id' => $tripId, 'vendor_party_id' => $vendor, 'pay_account_code' => V::enum($b, 'pay_account', ['CASH', 'BANK', 'UPI', 'CARD', 'VENDOR_CREDIT'], false),
                'note' => V::str($b, 'note', 255, false), 'status' => 'SUBMITTED', 'client_submission_id' => $sub, 'submitted_by' => $c->uid(), 'decided_by' => null, 'decided_at' => null,
                'posted_entry_id' => null, 'receipt_media_id' => $receipt['id'] ?? null, 'source_voice_report_id' => $voiceReportId, 'version' => 1, 'created_at' => Clock::nowSql()])) {
            return self::pub($db->one('SELECT * FROM expenses WHERE tenant_id = ? AND client_submission_id = ?', [$c->tid(), $sub]));
        }
        Audit::log($c->tid(), $c->uid(), 'expense.submit', 'expense', $id, ['category' => $cat, 'amount_paise' => $amount], $c->ip);
        Notify::admins($c->tid(), 'EXPENSE_PENDING', 'exp:' . $id);
        return self::pub(Repo::must('expenses', $c->tid(), $id));
    }

    /** Approve + post in one authorised step (Admin, or manager with delegated finance.post who did not submit it). */
    public static function decide(Ctx $c, string $id, array $b, string $idemKey): array
    {
        if (!$c->isAdmin()) Perm::require($c, 'finance.post');
        $decision = V::enum($b, 'decision', ['approve_post', 'reject']);
        $db = Db::get();
        $e = Repo::must('expenses', $c->tid(), $id, true);
        if ($e['status'] !== 'SUBMITTED') throw HttpError::conflict('already_decided', 'यह खर्च पहले ही तय हो चुका है।', 'Already decided');
        if (!$c->isAdmin() && $e['submitted_by'] === $c->uid()) throw new HttpError(403, 'self_approval', 'अपना खर्च खुद मंज़ूर नहीं कर सकते।', 'Cannot approve own expense');
        if ($decision === 'reject') {
            $db->exec("UPDATE expenses SET status = 'REJECTED', decided_by = ?, decided_at = ?, note = COALESCE(?, note), version = version + 1 WHERE id = ?", [$c->uid(), Clock::nowSql(), V::str($b, 'reason', 255, false), $id]);
            Audit::log($c->tid(), $c->uid(), 'expense.reject', 'expense', $id, [], $c->ip);
            return self::pub(Repo::must('expenses', $c->tid(), $id));
        }
        $acct = V::enum($b, 'pay_account', ['CASH', 'BANK', 'UPI', 'CARD', 'VENDOR_CREDIT'], false) ?? $e['pay_account_code'] ?? 'CASH';
        $amount = (int)$e['amount_paise'];
        $credit = $acct === 'VENDOR_CREDIT'
            ? ['account' => 'VENDOR_AP', 'cr' => $amount, 'party_type' => 'VENDOR', 'party_id' => $e['vendor_party_id'] ?? throw HttpError::bad('vendor_required', 'उधार के लिए वेंडर चुनें।', 'Vendor required for credit')]
            : ['account' => $acct, 'cr' => $amount];
        $site = $e['event_site_id'];
        if (!$site && $e['trip_id']) $site = $db->val('SELECT tp.drop_event_site_id FROM trip_passengers tp WHERE tp.trip_id = ? AND tp.drop_event_site_id IS NOT NULL LIMIT 1', [$e['trip_id']]);
        $entry = Ledger::post($c->tid(), $c->uid(), 'EXPENSE', $e['occurred_on'], [
            ['account' => self::CATEGORY_ACCOUNT[$e['category']], 'dr' => $amount, 'event_site_id' => $site, 'party_type' => $e['vendor_party_id'] ? 'VENDOR' : null, 'party_id' => $e['vendor_party_id']],
            $credit,
        ], 'exp:' . $id, 'expense', $id, $e['note']);
        $db->exec("UPDATE expenses SET status = 'POSTED', decided_by = ?, decided_at = ?, posted_entry_id = ?, pay_account_code = ?, version = version + 1 WHERE id = ?", [$c->uid(), Clock::nowSql(), $entry, $acct, $id]);
        return self::pub(Repo::must('expenses', $c->tid(), $id));
    }

    public static function listFor(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $status = $q['status'] ?? null;
        $sql = 'SELECT * FROM expenses WHERE tenant_id = ?'; $p = [$c->tid()];
        if (!$c->isAdmin() && !Perm::has($c, 'finance.post')) { $sql .= ' AND submitted_by = ?'; $p[] = $c->uid(); }
        if ($status) { $sql .= ' AND status = ?'; $p[] = $status; }
        return ['expenses' => array_map([self::class, 'pub'], Db::get()->all($sql . ' ORDER BY created_at DESC LIMIT 200', $p))];
    }

    public static function pub(array $e): array
    {
        return ['id' => $e['id'], 'category' => $e['category'], 'amount_paise' => (int)$e['amount_paise'], 'occurred_on' => $e['occurred_on'], 'event_site_id' => $e['event_site_id'], 'trip_id' => $e['trip_id'],
            'status' => $e['status'], 'pay_account' => $e['pay_account_code'], 'note' => $e['note'], 'posted_entry_id' => $e['posted_entry_id'], 'receipt_media_id' => $e['receipt_media_id'], 'submitted_by' => $e['submitted_by']];
    }
}
