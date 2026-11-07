<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};

/**
 * Groups matching labour reports into ONE review card per (tenant, kind, site, task/item, action, shift, meal, batch).
 * Every original report stays linked (evidence preserved, nothing deleted). Disagreeing quantities -> has_conflict.
 * Majority is shown as a suggestion only; approval of a conflict requires an explicit quantity.
 * Lifecycle: OPEN -> MANAGER_REVIEWED | ADMIN_APPROVED | REJECTED. After a decision, new reports open a new generation.
 */
final class Suggestions
{
    public const KINDS = ['WORK_PROGRESS', 'WORK_COMPLETION', 'MATERIAL_RECEIPT', 'FOOD'];

    public static function attach(Ctx $c, string $reportId, string $kind, array $a): array
    {
        $db = Db::get();
        $parts = [$kind, $a['event_site_id'], $a['task_id'] ?? '-', $a['item_id'] ?? '-', $a['action'], $a['shift_instance_id'] ?? '-', $a['meal'] ?? '-', (string)($a['batch_no'] ?? '-')];
        $base = implode('|', $parts);
        for ($try = 0; $try < 3; $try++) {
            $gen = (int)$db->val("SELECT COUNT(*) FROM suggestion_groups WHERE tenant_id = ? AND group_key LIKE ? AND status <> 'OPEN'", [$c->tid(), $base . '|g%']);
            $key = $base . '|g' . $gen;
            $g = $db->one('SELECT * FROM suggestion_groups WHERE tenant_id = ? AND group_key = ? FOR UPDATE', [$c->tid(), $key]);
            if (!$g) {
                $id = Util::uuid();
                if (!$db->insertOrSkip('suggestion_groups', ['id' => $id, 'tenant_id' => $c->tid(), 'group_key' => $key, 'kind' => $kind, 'event_site_id' => $a['event_site_id'], 'item_id' => $a['item_id'] ?? null,
                        'task_id' => $a['task_id'] ?? null, 'shift_instance_id' => $a['shift_instance_id'] ?? null, 'action' => $a['action'], 'meal' => $a['meal'] ?? null, 'batch_no' => $a['batch_no'] ?? null,
                        'window_start' => Clock::nowSql(), 'report_count' => 0, 'has_conflict' => 0, 'status' => 'OPEN', 'canonical_qty' => null, 'manager_reviewed_by' => null, 'manager_reviewed_at' => null,
                        'decided_by' => null, 'decided_at' => null, 'decision_reason' => null, 'version' => 1, 'created_at' => Clock::nowSql(), 'updated_at' => Clock::nowSql()])) {
                    continue; // concurrent creator won; retry joining it
                }
                $g = $db->one('SELECT * FROM suggestion_groups WHERE id = ? FOR UPDATE', [$id]);
            }
            if ($g['status'] !== 'OPEN') continue;
            $db->exec('UPDATE voice_reports SET group_id = ? WHERE id = ? AND tenant_id = ?', [$g['id'], $reportId, $c->tid()]);
            $qtys = array_map('intval', array_column($db->all('SELECT DISTINCT quantity FROM voice_reports WHERE group_id = ? AND quantity IS NOT NULL', [$g['id']]), 'quantity'));
            $count = (int)$db->val('SELECT COUNT(*) FROM voice_reports WHERE group_id = ?', [$g['id']]);
            $db->exec('UPDATE suggestion_groups SET report_count = ?, has_conflict = ?, updated_at = ? WHERE id = ?', [$count, count($qtys) > 1 ? 1 : 0, Clock::nowSql(), $g['id']]);
            Notify::staffForSite($c->tid(), $a['event_site_id'], $kind === 'FOOD' ? 'food.confirm' : ($kind === 'MATERIAL_RECEIPT' ? 'stock.handoff' : 'work.verify'),
                'SUGGESTION_GROUP', 'grp:' . $g['id'], ['kind' => $kind]); // one notification per group, not per report
            return ['group_id' => $g['id'], 'report_count' => $count, 'has_conflict' => count($qtys) > 1];
        }
        throw new \RuntimeException('Could not attach suggestion to a group');
    }

    public static function summary(string $groupId, bool $withMembers): array
    {
        $db = Db::get();
        $g = $db->one("SELECT g.*, es.code AS site_code, v.name_hi AS venue_hi, i.name_hi AS item_hi, t.title AS task_title, s.kind AS shift_kind, s.business_date
            FROM suggestion_groups g LEFT JOIN event_sites es ON es.id = g.event_site_id LEFT JOIN venues v ON v.id = es.venue_id LEFT JOIN items i ON i.id = g.item_id
            LEFT JOIN work_tasks t ON t.id = g.task_id LEFT JOIN shift_instances s ON s.id = g.shift_instance_id WHERE g.id = ?", [$groupId]);
        $dist = [];
        foreach ($db->all('SELECT quantity, COUNT(*) AS n FROM voice_reports WHERE group_id = ? AND quantity IS NOT NULL GROUP BY quantity ORDER BY COUNT(*) DESC, quantity DESC', [$groupId]) as $r) {
            $dist[] = ['quantity' => (int)$r['quantity'], 'reports' => (int)$r['n']];
        }
        $out = ['id' => $g['id'], 'kind' => $g['kind'], 'action' => $g['action'], 'status' => $g['status'], 'version' => (int)$g['version'], 'event_site_id' => $g['event_site_id'], 'site_code' => $g['site_code'],
            'venue_hi' => $g['venue_hi'], 'item_hi' => $g['item_hi'], 'task_title' => $g['task_title'], 'task_id' => $g['task_id'], 'shift_kind' => $g['shift_kind'], 'business_date' => $g['business_date'],
            'meal' => $g['meal'], 'batch_no' => $g['batch_no'] !== null ? (int)$g['batch_no'] : null, 'report_count' => (int)$g['report_count'], 'has_conflict' => (bool)$g['has_conflict'],
            'quantity_distribution' => $dist, 'majority_suggestion' => $dist[0]['quantity'] ?? null, 'majority_is_not_truth' => true,
            'canonical_qty' => $g['canonical_qty'] !== null ? (int)$g['canonical_qty'] : null, 'decided_at' => $g['decided_at'], 'decision_reason' => $g['decision_reason'],
            'photo_count' => self::photoCount($g['tenant_id'], $g['event_site_id'], $g['task_id'], false),
            'updated_at' => $g['updated_at']];
        if ($withMembers) {
            $out['reports'] = $db->all('SELECT r.id, r.quantity, r.transcript, r.confidence, r.extractor, r.captured_at, r.created_at, w.code AS worker_code, w.name_hi AS worker_name
                FROM voice_reports r LEFT JOIN workers w ON w.id = r.worker_id WHERE r.group_id = ? ORDER BY r.created_at', [$groupId]);
        }
        return $out;
    }

    private static function photoCount(string $tenantId, ?string $siteId, ?string $taskId, bool $photosOnly): int
    {
        $sql = 'SELECT COUNT(*) FROM media WHERE tenant_id = ? AND event_site_id = ?'; $p = [$tenantId, $siteId];
        if ($taskId !== null) { $sql .= ' AND task_id = ?'; $p[] = $taskId; }
        if ($photosOnly) $sql .= " AND kind = 'PHOTO' AND purpose IN ('COMPLETION','PROGRESS')";
        return (int)Db::get()->val($sql, $p);
    }

    /** Single consolidated inbox for staff (scope-filtered). */
    public static function inbox(Ctx $c, array $q): array
    {
        Perm::requireStaff($c);
        $status = in_array($q['status'] ?? 'OPEN', ['OPEN', 'MANAGER_REVIEWED', 'ADMIN_APPROVED', 'REJECTED'], true) ? ($q['status'] ?? 'OPEN') : 'OPEN';
        $rows = Db::get()->all('SELECT id, event_site_id FROM suggestion_groups WHERE tenant_id = ? AND status = ? ORDER BY has_conflict DESC, updated_at DESC LIMIT 200', [$c->tid(), $status]);
        $groups = [];
        foreach ($rows as $r) if (Perm::canSite($c, $r['event_site_id'])) $groups[] = self::summary($r['id'], true);
        return ['groups' => $groups];
    }

    public static function decide(Ctx $c, string $id, array $b, string $idemKey): array
    {
        Perm::requireStaff($c);
        $decision = V::enum($b, 'decision', ['approve', 'reject']);
        $version = V::int($b, 'version', 1);
        $qty = V::int($b, 'quantity', 0, 100000, false);
        $reason = V::str($b, 'reason', 255, false);
        $db = Db::get();
        $g = Repo::must('suggestion_groups', $c->tid(), $id, true);
        $cap = match ($g['kind']) { 'FOOD' => 'food.confirm', 'MATERIAL_RECEIPT' => 'stock.handoff', default => 'work.verify' };
        if (!$c->isAdmin()) { Perm::require($c, $cap); Perm::requireSite($c, $g['event_site_id']); }
        if ($g['status'] !== 'OPEN') throw HttpError::conflict('already_decided', 'इस रिपोर्ट पर फ़ैसला हो चुका है।', 'Group already decided', ['status' => $g['status']]);
        if ((int)$g['version'] !== $version) throw HttpError::conflict('stale_version', 'नई रिपोर्ट जुड़ी है। फिर से देखें।', 'Group changed; reload', ['version' => (int)$g['version']]);
        $sum = self::summary($id, false);
        if ($decision === 'approve') {
            if ($g['has_conflict'] && $qty === null) throw HttpError::bad('conflict_requires_quantity', 'संख्या अलग-अलग है। गिनकर सही संख्या डालें।', 'Conflicting reports: confirm an explicit quantity', ['distribution' => $sum['quantity_distribution']]);
            $qty ??= $sum['majority_suggestion'];
            if ($g['kind'] === 'WORK_COMPLETION') {
                $photos = self::photoCount($c->tid(), $g['event_site_id'], $g['task_id'], true);
                if ($photos === 0) throw HttpError::bad('photo_required', 'काम पूरा मानने के लिए फोटो ज़रूरी है।', 'Completion requires at least one photo');
            }
        }
        $newStatus = $decision === 'reject' ? 'REJECTED' : ($c->isAdmin() ? 'ADMIN_APPROVED' : 'MANAGER_REVIEWED');
        $n = $db->exec("UPDATE suggestion_groups SET status = ?, canonical_qty = ?, decided_by = ?, decided_at = ?, decision_reason = ?, manager_reviewed_by = ?, manager_reviewed_at = ?, version = version + 1, updated_at = ?
            WHERE id = ? AND tenant_id = ? AND version = ? AND status = 'OPEN'",
            [$newStatus, $decision === 'approve' ? $qty : null, $c->uid(), Clock::nowSql(), $reason, $c->isManager() ? $c->uid() : null, $c->isManager() ? Clock::nowSql() : null, Clock::nowSql(), $id, $c->tid(), $version]);
        if ($n !== 1) throw HttpError::conflict('already_decided', 'किसी और ने पहले फ़ैसला कर दिया।', 'Concurrent decision');
        $db->insert('approval_decisions', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'group_id' => $id, 'decision' => $decision, 'decided_by' => $c->uid(), 'role' => $c->role(), 'qty' => $qty, 'reason' => $reason, 'idempotency_key' => 'grp:' . $idemKey, 'created_at' => Clock::nowSql()]);
        $effects = [];
        if ($decision === 'approve') {
            switch ($g['kind']) {
                case 'WORK_PROGRESS':
                    if ($g['task_id']) { $db->exec("UPDATE work_tasks SET verified_qty = ?, status = CASE WHEN status = 'VERIFIED' THEN status ELSE 'IN_PROGRESS' END, version = version + 1 WHERE id = ?", [$qty, $g['task_id']]); $effects[] = 'task_progress_verified'; }
                    break;
                case 'WORK_COMPLETION':
                    if ($g['task_id']) { $db->exec("UPDATE work_tasks SET status = 'VERIFIED', verified_by = ?, verified_at = ?, version = version + 1 WHERE id = ?", [$c->uid(), Clock::nowSql(), $g['task_id']]); $effects[] = 'task_completed'; }
                    else $effects[] = 'site_completion_noted';
                    break;
                case 'FOOD':
                    $kind = substr($g['action'], strlen('FOOD_'));
                    $date = $db->val('SELECT business_date FROM shift_instances WHERE id = ?', [$g['shift_instance_id']]) ?? Clock::localDate($c->tz());
                    $db->insert('food_entries', ['id' => Util::uuid(), 'tenant_id' => $c->tid(), 'event_site_id' => $g['event_site_id'], 'shift_instance_id' => $g['shift_instance_id'], 'business_date' => $date,
                        'meal' => $g['meal'] ?? 'OTHER', 'kind' => $kind, 'batch_no' => (int)($g['batch_no'] ?? 1), 'count_n' => (int)$qty, 'charge_paise' => null, 'vendor_party_id' => null, 'status' => 'CONFIRMED',
                        'source_group_id' => $id, 'submitted_by' => $c->uid(), 'confirmed_by' => $c->uid(), 'idempotency_key' => 'grp:' . $id, 'created_at' => Clock::nowSql()]);
                    $effects[] = 'food_entry_confirmed';
                    break;
                case 'MATERIAL_RECEIPT':
                    // evidence only: physical stock changes only through /stock receipt confirmation
                    $effects[] = 'receipt_report_acknowledged_no_stock_change';
                    break;
            }
        }
        Audit::log($c->tid(), $c->uid(), 'suggestion.' . $decision, 'suggestion_group', $id, ['qty' => $qty, 'kind' => $g['kind'], 'effects' => $effects, 'reports' => (int)$g['report_count']], $c->ip);
        return ['group' => self::summary($id, true), 'effects' => $effects];
    }
}
