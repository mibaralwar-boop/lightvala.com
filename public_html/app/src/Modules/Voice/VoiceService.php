<?php
declare(strict_types=1);
namespace Lighthouse\Modules\Voice;

use Lighthouse\Auth\Perm;
use Lighthouse\Core\{Audit, Clock, Ctx, Db, HttpError, Repo, Util, V};
use Lighthouse\Modules\{Duty, Expenses, Payroll, Prefill, Suggestions};

/**
 * Voice pipeline: transcript (device ASR or server AI ASR) -> RuleParser (-> optional LLM fallback) -> grounding against
 * the caller's authorised context -> deterministic validation -> suggestion / draft / answer -> one short Hindi reply.
 * Labour reports are suggestions. Money for other people is never posted from voice.
 */
final class VoiceService
{
    public static function dictionary(Ctx $c, array $siteRows): array
    {
        $db = Db::get();
        // every firm venue is recognisable (so "राज पैलेस में…" is never silently filed under the current site);
        // scope is enforced afterwards against the caller's allowed sites
        $venues = [];
        $aliases = [];
        foreach ($db->all("SELECT target_id, alias FROM voice_aliases WHERE tenant_id = ? AND kind = 'VENUE' AND approved = 1", [$c->tid()]) as $a) $aliases[$a['target_id']][] = $a['alias'];
        foreach ($db->all('SELECT id, name_hi, name_en, aliases_json FROM venues WHERE tenant_id = ?', [$c->tid()]) as $v) {
            $names = array_merge([$v['name_hi'], $v['name_en']], Util::dejson($v['aliases_json'] ?? null, []), $aliases[$v['id']] ?? []);
            $venues[$v['id']] = ['id' => $v['id'], 'names' => $names];
        }
        $items = [];
        foreach ($db->all('SELECT id, name_hi, name_en, category, aliases_json FROM items WHERE tenant_id = ?', [$c->tid()]) as $i) {
            $names = array_merge([$i['name_hi'], $i['name_en']], Util::dejson($i['aliases_json'], []));
            $items[] = ['id' => $i['id'], 'names' => $names, 'category' => $i['category']];
        }
        $workers = [];
        if ($c->isAdmin()) { // only Admin may voice-draft money for a named worker
            foreach ($db->all("SELECT id, name_hi, name_en FROM workers WHERE tenant_id = ? AND status = 'ACTIVE'", [$c->tid()]) as $w) $workers[] = ['id' => $w['id'], 'names' => array_filter([$w['name_hi'], $w['name_en']])];
        }
        return ['venues' => array_values($venues), 'items' => $items, 'workers' => $workers];
    }

    /** Sites the caller may report against: labour = today's assignments + current duty site; staff = scope. */
    private static function allowedSites(Ctx $c, array $candidates, array $shift, ?array $duty): array
    {
        if (!$c->isLabour()) return array_values(array_filter($candidates, fn($s) => Perm::canSite($c, $s['event_site_id'])));
        $ids = array_column(Db::get()->all('SELECT event_site_id FROM assignments WHERE tenant_id = ? AND worker_id = ? AND shift_instance_id = ?', [$c->tid(), $c->workerId(), $shift['id']]), 'event_site_id');
        if ($duty && $duty['confirmed_event_site_id']) $ids[] = $duty['confirmed_event_site_id'];
        return array_values(array_filter($candidates, fn($s) => in_array($s['event_site_id'], $ids, true)));
    }

    public static function submit(Ctx $c, array $b): array
    {
        $sub = V::str($b, 'client_submission_id', 60);
        $transcript = V::str($b, 'transcript', 1000);
        $captured = V::datetime($b, 'captured_at', false) ?? Clock::nowSql();
        $asr = V::enum($b, 'asr_provider', ['device', 'openai', 'gemini', 'manual_tap'], false) ?? 'device';
        $db = Db::get();
        $prior = $db->all('SELECT * FROM voice_reports WHERE tenant_id = ? AND (client_submission_id = ? OR client_submission_id LIKE ?) ORDER BY client_submission_id', [$c->tid(), $sub, $sub . ':%']);
        if ($prior) {
            if ($prior[0]['user_id'] !== $c->uid()) throw HttpError::conflict('submission_id_taken', 'यह आईडी पहले इस्तेमाल हो चुकी है।', 'Submission id already used');
            return ['replayed' => true, 'results' => array_map(fn($r) => Util::dejson($r['clarification_json'], []) + ['report_id' => $r['id'], 'intent' => $r['intent'], 'status' => $r['status']], $prior),
                'speak_hi' => 'यह जानकारी पहले ही मिल चुकी है।'];
        }
        return $db->tx(function (Db $db) use ($c, $sub, $transcript, $captured, $asr) {
            $duty = $db->one("SELECT * FROM duty_sessions WHERE tenant_id = ? AND user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
            $shift = Payroll::currentShift($c->tenant);
            $candidates = Prefill::candidateSites($c);
            $allowed = self::allowedSites($c, $candidates, $shift, $duty);
            $dict = self::dictionary($c, $candidates); // recognise any known venue name, then enforce scope
            $parsed = RuleParser::parse($transcript, $dict);
            $extractor = 'rules';
            if (count($parsed) === 1 && $parsed[0]['intent'] === 'UNKNOWN') {
                $llm = AiGateway::extract($c->tid(), $transcript, $dict);
                if ($llm) { $parsed = $llm; $extractor = 'llm'; }
            }
            $results = [];
            foreach ($parsed as $i => $p) {
                $reportId = Util::uuid();
                $res = self::route($c, $p, $reportId, $shift, $duty, $allowed);
                $db->insert('voice_reports', ['id' => $reportId, 'tenant_id' => $c->tid(), 'user_id' => $c->uid(), 'worker_id' => $c->workerId(), 'duty_session_id' => $duty['id'] ?? null,
                    'client_submission_id' => count($parsed) > 1 ? $sub . ':' . $i : $sub, 'transcript' => $transcript, 'normalized' => HindiText::fold($p['clause'] ?? $transcript), 'asr_provider' => $asr, 'extractor' => $extractor,
                    'intent' => $p['intent'], 'entities_json' => Util::json(array_diff_key($p, ['clause' => 1])), 'event_site_id' => $res['event_site_id'] ?? null, 'item_id' => $res['item_id'] ?? null,
                    'task_id' => $res['task_id'] ?? null, 'shift_instance_id' => $shift['id'], 'quantity' => $res['quantity'] ?? null, 'confidence' => $p['confidence'] ?? 'LOW', 'status' => $res['status'],
                    'clarification_json' => Util::json(array_intersect_key($res, array_flip(['speak_hi', 'question_hi', 'options', 'action', 'needs_photo', 'answer', 'warnings', 'draft']))), 'group_id' => null,
                    'captured_at' => $captured, 'created_at' => Clock::nowSql()]);
                if (isset($res['_group'])) {
                    $g = Suggestions::attach($c, $reportId, $res['_group']['kind'], $res['_group']);
                    $res['group_id'] = $g['group_id']; $res['group_report_count'] = $g['report_count']; $res['group_has_conflict'] = $g['has_conflict'];
                    unset($res['_group']);
                }
                $results[] = ['report_id' => $reportId, 'intent' => $p['intent']] + $res;
            }
            Audit::log($c->tid(), $c->uid(), 'voice.submit', 'voice_report', $sub, ['intents' => array_column($parsed, 'intent'), 'extractor' => $extractor]);
            $speak = implode(' ', array_filter(array_map(fn($r) => $r['speak_hi'] ?? $r['question_hi'] ?? null, $results)));
            return ['results' => $results, 'speak_hi' => $speak, 'extractor' => $extractor];
        });
    }

    /** Resolve one parsed intent into an action. Never posts money/stock. */
    private static function route(Ctx $c, array $p, string $reportId, array $shift, ?array $duty, array $allowed): array
    {
        $db = Db::get();
        $allowedByVenue = [];
        foreach ($allowed as $s) $allowedByVenue[$s['venue_id']][] = $s;
        $resolveSite = function () use ($p, $duty, $allowed, $allowedByVenue): array {
            if (!empty($p['venue_ambiguous'])) {
                $opts = [];
                foreach ($p['venue_ambiguous'] as $vid) foreach ($allowedByVenue[$vid] ?? [] as $s) $opts[] = ['event_site_id' => $s['event_site_id'], 'venue_hi' => $s['name_hi']];
                return ['ambiguous' => $opts];
            }
            if (!empty($p['venue_id'])) {
                $m = $allowedByVenue[$p['venue_id']] ?? [];
                if (count($m) === 1) return ['site' => $m[0], 'how' => 'SPOKEN'];
                if (count($m) > 1) return ['ambiguous' => array_map(fn($s) => ['event_site_id' => $s['event_site_id'], 'venue_hi' => $s['name_hi'] . ' (' . $s['code'] . ')'], $m)];
                return ['not_allowed' => true];
            }
            if ($duty && $duty['confirmed_event_site_id']) foreach ($allowed as $s) if ($s['event_site_id'] === $duty['confirmed_event_site_id']) return ['site' => $s, 'how' => 'CURRENT_DUTY'];
            if (count($allowed) === 1) return ['site' => $allowed[0], 'how' => 'ONLY_ASSIGNMENT'];
            if (count($allowed) > 1) return ['ambiguous' => array_map(fn($s) => ['event_site_id' => $s['event_site_id'], 'venue_hi' => $s['name_hi']], array_slice($allowed, 0, 3))];
            return ['none' => true];
        };
        $askSite = function (array $r): array {
            if (!empty($r['ambiguous'])) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => implode(' या ', array_column($r['ambiguous'], 'venue_hi')) . '?', 'options' => $r['ambiguous']];
            if (!empty($r['not_allowed'])) return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'यह साइट आपके आज के काम में नहीं है।'];
            return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'किस साइट की बात है? बोलकर बताइए।', 'options' => []];
        };

        switch ($p['intent']) {
            case 'UNTRUSTED_INPUT':
                return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'माफ़ कीजिए, यह काम आवाज़ से नहीं हो सकता।'];
            case 'UNKNOWN':
                return ['status' => 'NEEDS_RETRY', 'speak_hi' => 'समझ नहीं आया। फिर से बोलें या बटन दबाएँ।', 'action' => 'RETRY'];
            case 'STOP_DUTY':
                return ['status' => 'NEEDS_CONFIRMATION', 'question_hi' => 'ड्यूटी बंद करें? लोकेशन लेना बंद हो जाएगा।', 'action' => 'CONFIRM_STOP_DUTY'];
            case 'START_DUTY':
                return ['status' => 'ACTION_HINT', 'speak_hi' => 'ड्यूटी चालू करने के लिए हरा बटन दबाएँ।', 'action' => 'OPEN_START_DUTY'];
            case 'SITE_CLARIFICATION':
                $opts = [];
                foreach ($p['venue_ids'] as $vid) foreach ($allowedByVenue[$vid] ?? [] as $s) $opts[] = ['event_site_id' => $s['event_site_id'], 'venue_hi' => $s['name_hi']];
                return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => $opts ? implode(' या ', array_column($opts, 'venue_hi')) . '?' : 'आज आपकी साइट तय नहीं है। मैनेजर से पूछें।', 'options' => $opts];
            case 'SELF_BALANCE_QUERY':
            case 'SELF_DATEWISE_PAYMENT_QUERY':
                if (!$c->workerId()) return ['status' => 'ANSWERED', 'speak_hi' => 'इस खाते से कोई लेबर हिसाब जुड़ा नहीं है।'];
                $bal = Payroll::balance($c->tid(), $c->workerId());
                $speak = sprintf('आपकी बाकी मजदूरी %s है। एडवांस बाकी %s है।', Util::inr($bal['pending_wages_paise']), Util::inr($bal['advance_outstanding_paise']));
                if ($p['intent'] === 'SELF_DATEWISE_PAYMENT_QUERY') {
                    $days = max(1, min(31, (int)($p['days'] ?? 5)));
                    $from = Clock::now()->modify("-$days days")->format('Y-m-d');
                    $st = Payroll::earningStatuses($c->tid(), $c->workerId(), $from);
                    $unpaid = array_filter($st, fn($e) => $e['outstanding_paise'] > 0);
                    $speak = sprintf('पिछले %d दिन में %d शिफ्ट का पूरा पैसा मिला, %d का बाकी है। ', $days, count($st) - count($unpaid), count($unpaid)) . $speak;
                    return ['status' => 'ANSWERED', 'speak_hi' => $speak, 'answer' => ['balance' => $bal, 'days' => $st]];
                }
                return ['status' => 'ANSWERED', 'speak_hi' => $speak, 'answer' => ['balance' => $bal]];
            case 'ADVANCE_REQUEST':
                if (!$c->isLabour()) return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'एडवांस अनुरोध लेबर अपने खाते से करता है।'];
                $amt = (int)($p['amount_inr'] ?? 0);
                if ($amt <= 0) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'कितने रुपये का एडवांस चाहिए?', 'action' => 'ASK_AMOUNT'];
                return ['status' => 'NEEDS_CONFIRMATION', 'question_hi' => sprintf('%s एडवांस का अनुरोध भेजें?', Util::inr($amt * 100)), 'action' => 'CONFIRM_ADVANCE_REQUEST', 'draft' => ['amount_paise' => $amt * 100]];
            case 'PAYMENT_TO_OTHER':
                if (!$c->isAdmin()) return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'आप किसी और का भुगतान दर्ज नहीं कर सकते।'];
                $w = $p['worker_ids'] ?? [];
                return ['status' => 'DRAFT_UNPOSTED', 'speak_hi' => 'भुगतान का ड्राफ्ट बना। असली भुगतान होने पर ही एडमिन पुष्टि करके दर्ज करें।',
                    'draft' => ['type' => !empty($p['is_advance']) ? 'ADVANCE_PAYOUT' : 'PAYMENT_CANDIDATE', 'amount_paise' => isset($p['amount_inr']) ? (int)$p['amount_inr'] * 100 : null,
                        'worker_candidates' => $w, 'person_text' => $p['person_text'] ?? null, 'requires' => ['identity', 'account', 'date', 'actual_payout_confirmation']]];
            case 'FUEL_EXPENSE_DRAFT':
                if (!Perm::has($c, 'expense.submit')) return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'खर्च दर्ज करने की अनुमति नहीं है।'];
                $amt = (int)($p['amount_inr'] ?? 0);
                if ($amt <= 0) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'डीज़ल में कितने रुपये लगे?'];
                $trip = $db->one("SELECT id FROM trips WHERE tenant_id = ? AND driver_user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
                $exp = Expenses::createDraft($c, ['category' => 'FUEL', 'amount_paise' => $amt * 100, 'trip_id' => $trip['id'] ?? null, 'client_submission_id' => 'voice:' . $reportId, 'note' => $p['clause'] ?? null], $reportId);
                return ['status' => 'DRAFT_CREATED', 'speak_hi' => sprintf('डीज़ल %s का ड्राफ्ट बना। रसीद की फोटो लें।', Util::inr($amt * 100)), 'draft' => ['expense_id' => $exp['id']], 'needs_photo' => true];
            case 'DRIVER_PICKUP_SUGGESTION':
            case 'DRIVER_DROP_SUGGESTION':
                if (!Perm::has($c, 'pickup')) return ['status' => 'REJECTED_POLICY', 'speak_hi' => 'यह ड्राइवर का काम है।'];
                $trip = $db->one("SELECT * FROM trips WHERE tenant_id = ? AND driver_user_id = ? AND status = 'ACTIVE'", [$c->tid(), $c->uid()]);
                if (!$trip) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'पहले यात्रा शुरू करें।', 'action' => 'OPEN_START_TRIP'];
                $names = $p['intent'] === 'DRIVER_PICKUP_SUGGESTION'
                    ? $db->all('SELECT DISTINCT w.id AS worker_id, w.code, w.name_hi FROM assignments a JOIN workers w ON w.id = a.worker_id WHERE a.tenant_id = ? AND a.shift_instance_id = ? ORDER BY w.name_hi LIMIT 40', [$c->tid(), $shift['id']])
                    : $db->all('SELECT w.id AS worker_id, w.code, w.name_hi FROM trip_passengers tp JOIN workers w ON w.id = tp.worker_id WHERE tp.trip_id = ? AND tp.dropped_at IS NULL', [$trip['id']]);
                $site = $p['intent'] === 'DRIVER_DROP_SUGGESTION' ? $resolveSite() : [];
                return ['status' => 'NEEDS_CONFIRMATION', 'question_hi' => sprintf('%s लोग — नाम पर टिक करके पक्का करें।', $p['count'] ?? 'कितने'),
                    'action' => $p['intent'] === 'DRIVER_PICKUP_SUGGESTION' ? 'CONFIRM_PICKUP_LIST' : 'CONFIRM_DROP_LIST', 'options' => $names,
                    'draft' => ['trip_id' => $trip['id'], 'count' => $p['count'] ?? null, 'event_site_id' => $site['site']['event_site_id'] ?? null], 'warnings' => ['DROP_IS_NOT_ATTENDANCE']];
            case 'ATTENDANCE_REQUEST':
            case 'SITE_CHANGE':
                if (!$c->isLabour()) return ['status' => 'ACTION_HINT', 'speak_hi' => 'लेबर की हाज़िरी "बिना फोन हाज़िरी" स्क्रीन से लगाएँ।', 'action' => 'OPEN_ASSISTED_ATTENDANCE'];
                if (!$duty) return ['status' => 'ACTION_HINT', 'speak_hi' => 'पहले ड्यूटी चालू करें, फिर हाज़िरी अपने आप जाएगी।', 'action' => 'OPEN_START_DUTY'];
                $r = $resolveSite();
                if (empty($r['site'])) return $askSite($r);
                $siteId = $r['site']['event_site_id'];
                $fakeCtxBody = ['event_site_id' => $siteId];
                if ($p['intent'] === 'SITE_CHANGE' && $duty['confirmed_event_site_id'] && $duty['confirmed_event_site_id'] !== $siteId) {
                    Duty::changeSite($c, $fakeCtxBody);
                    return ['status' => 'APPLIED_SUGGESTION', 'event_site_id' => $siteId, 'speak_hi' => sprintf('ठीक है, अब %s। शिफ्ट वही रहेगी।', $r['site']['name_hi'])];
                }
                Duty::confirmSite($c, $fakeCtxBody);
                return ['status' => 'APPLIED_SUGGESTION', 'event_site_id' => $siteId, 'speak_hi' => sprintf('%s की हाज़िरी जाँच के लिए भेज दी।', $r['site']['name_hi'])];
            case 'WORK_PROGRESS_SUGGESTION':
            case 'MATERIAL_RECEIPT_REPORT':
            case 'WORK_COMPLETION_SUGGESTION':
                $r = $resolveSite();
                if (empty($r['site'])) return $askSite($r);
                $site = $r['site'];
                $itemId = $p['item_id'] ?? null;
                if ($p['intent'] !== 'WORK_COMPLETION_SUGGESTION' && !$itemId) {
                    $taskItems = $db->all('SELECT t.id, t.item_id, i.name_hi FROM work_tasks t JOIN items i ON i.id = t.item_id WHERE t.tenant_id = ? AND t.event_site_id = ?', [$c->tid(), $site['event_site_id']]);
                    if (count($taskItems) === 1) $itemId = $taskItems[0]['item_id'];
                    else return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'कौन सा सामान? ' . implode(' या ', array_slice(array_column($taskItems, 'name_hi'), 0, 3)) . '?', 'options' => $taskItems, 'event_site_id' => $site['event_site_id']];
                }
                $task = $itemId ? $db->one('SELECT * FROM work_tasks WHERE tenant_id = ? AND event_site_id = ? AND item_id = ? ORDER BY created_at LIMIT 1', [$c->tid(), $site['event_site_id'], $itemId]) : null;
                $qty = $p['quantity'] ?? null;
                $warnings = [];
                if ($qty !== null && ($qty <= 0 || $qty > 5000)) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'संख्या सही नहीं लगी। फिर से बताइए।'];
                if ($qty !== null && $task && $task['planned_qty'] !== null && $qty > (int)$task['planned_qty']) $warnings[] = 'MORE_THAN_PLANNED';
                $item = $itemId ? $db->one('SELECT name_hi FROM items WHERE id = ?', [$itemId]) : null;
                $kind = ['WORK_PROGRESS_SUGGESTION' => 'WORK_PROGRESS', 'MATERIAL_RECEIPT_REPORT' => 'MATERIAL_RECEIPT', 'WORK_COMPLETION_SUGGESTION' => 'WORK_COMPLETION'][$p['intent']];
                $action = ['WORK_PROGRESS' => 'INSTALLED', 'MATERIAL_RECEIPT' => 'RECEIVED_AT_SITE', 'WORK_COMPLETION' => 'COMPLETED'][$kind];
                $speak = match ($kind) {
                    'WORK_PROGRESS' => sprintf('%s — %s %d लगना बताया। फोटो लेंगे?', $site['name_hi'], $item['name_hi'] ?? 'सामान', $qty),
                    'MATERIAL_RECEIPT' => sprintf('%s — %s %d पहुँचना बताया। स्टॉक मैनेजर की पुष्टि से ही बदलेगा।', $site['name_hi'], $item['name_hi'] ?? 'सामान', $qty),
                    default => sprintf('%s — काम पूरा बताया। पक्का करने के लिए फोटो ज़रूरी है।', $site['name_hi']),
                };
                return ['status' => 'SUGGESTED', 'event_site_id' => $site['event_site_id'], 'item_id' => $itemId, 'task_id' => $task['id'] ?? null, 'quantity' => $qty, 'speak_hi' => $speak,
                    'needs_photo' => $kind !== 'MATERIAL_RECEIPT', 'warnings' => $warnings, 'site_resolved_by' => $r['how'],
                    '_group' => ['kind' => $kind, 'event_site_id' => $site['event_site_id'], 'task_id' => $task['id'] ?? null, 'item_id' => $itemId, 'action' => $action, 'shift_instance_id' => $shift['id']]];
            case 'FOOD_REPORT':
                $r = $resolveSite();
                if (empty($r['site'])) return $askSite($r);
                $site = $r['site'];
                $count = $p['count'] ?? null;
                if (!$count) return ['status' => 'NEEDS_CLARIFICATION', 'question_hi' => 'कितने टिफिन/लोग?', 'event_site_id' => $site['event_site_id']];
                $meal = $p['meal'] ?? self::mealByClock($c);
                $kind = $p['food_kind'] ?? 'RECEIVED';
                $maxBatch = (int)$db->val("SELECT COALESCE(MAX(batch_no),0) FROM suggestion_groups WHERE tenant_id = ? AND kind = 'FOOD' AND event_site_id = ? AND shift_instance_id = ? AND meal = ? AND action = ?",
                    [$c->tid(), $site['event_site_id'], $shift['id'], $meal, 'FOOD_' . $kind]);
                $batch = !empty($p['additional_batch']) && $maxBatch > 0 ? $maxBatch + 1 : max(1, $maxBatch);
                $warnings = [];
                if ($kind === 'CONSUMED') {
                    $recv = (int)$db->val("SELECT COALESCE(SUM(count_n),0) FROM food_entries WHERE tenant_id = ? AND event_site_id = ? AND shift_instance_id = ? AND meal = ? AND kind = 'RECEIVED' AND status = 'CONFIRMED'", [$c->tid(), $site['event_site_id'], $shift['id'], $meal]);
                    $reported = (int)$db->val("SELECT COALESCE(MAX(r.quantity),0) FROM voice_reports r JOIN suggestion_groups g ON g.id = r.group_id WHERE g.tenant_id = ? AND g.kind = 'FOOD' AND g.event_site_id = ? AND g.shift_instance_id = ? AND g.meal = ? AND g.action = 'FOOD_RECEIVED'", [$c->tid(), $site['event_site_id'], $shift['id'], $meal]);
                    if ($count > max($recv, $reported)) $warnings[] = 'CONSUMED_MORE_THAN_RECEIVED';
                }
                $mealHi = ['BREAKFAST' => 'सुबह', 'LUNCH' => 'दोपहर', 'DINNER' => 'शाम'][$meal] ?? '';
                $kindHi = ['ORDERED' => 'ऑर्डर', 'RECEIVED' => 'आए', 'CONSUMED' => 'खाया'][$kind];
                return ['status' => 'SUGGESTED', 'event_site_id' => $site['event_site_id'], 'quantity' => $count, 'warnings' => $warnings,
                    'speak_hi' => sprintf('%s — %s %d टिफिन %s।', $site['name_hi'], $mealHi, $count, $kindHi) . ($warnings ? ' खाने वालों की संख्या आए टिफिन से ज़्यादा है, मैनेजर देखेंगे।' : ''),
                    '_group' => ['kind' => 'FOOD', 'event_site_id' => $site['event_site_id'], 'action' => 'FOOD_' . $kind, 'shift_instance_id' => $shift['id'], 'meal' => $meal, 'batch_no' => $batch]];
        }
        return ['status' => 'NEEDS_RETRY', 'speak_hi' => 'फिर से बोलें।'];
    }

    private static function mealByClock(Ctx $c): string
    {
        $h = (int)Clock::now()->setTimezone(new \DateTimeZone($c->tz()))->format('G');
        return $h < 11 ? 'BREAKFAST' : ($h < 16 ? 'LUNCH' : 'DINNER');
    }

    /** One-tap / spoken "हाँ" confirmation for actions that need it (advance request, stop duty). */
    public static function confirm(Ctx $c, array $b): array
    {
        $id = V::uuid($b, 'report_id');
        $answer = V::enum($b, 'answer', ['yes', 'no']);
        $r = Repo::must('voice_reports', $c->tid(), $id, false);
        if ($r['user_id'] !== $c->uid()) throw HttpError::forbidden('not_your_report');
        $clar = Util::dejson($r['clarification_json'], []);
        if ($answer === 'no') { Db::get()->exec("UPDATE voice_reports SET status = 'CANCELLED' WHERE id = ?", [$id]); return ['status' => 'CANCELLED', 'speak_hi' => 'ठीक है, रद्द किया।']; }
        if ($r['status'] !== 'NEEDS_CONFIRMATION') throw HttpError::conflict('nothing_to_confirm', 'पुष्टि के लिए कुछ बाकी नहीं।', 'Nothing to confirm');
        switch ($clar['action'] ?? '') {
            case 'CONFIRM_ADVANCE_REQUEST':
                $res = Payroll::requestAdvance($c, ['amount_paise' => (int)$clar['draft']['amount_paise'], 'client_submission_id' => 'voice:' . $id], 'VOICE');
                Db::get()->exec("UPDATE voice_reports SET status = 'CONFIRMED' WHERE id = ?", [$id]);
                return ['status' => 'CONFIRMED', 'advance_request' => $res['advance_request'], 'speak_hi' => 'एडवांस का अनुरोध एडमिन को भेज दिया। मंज़ूरी के बाद ही पैसा मिलेगा।'];
            case 'CONFIRM_STOP_DUTY':
                Db::get()->exec("UPDATE voice_reports SET status = 'CONFIRMED' WHERE id = ?", [$id]);
                return Duty::stop($c, 'VOICE') + ['speak_hi' => 'ड्यूटी बंद। लोकेशन लेना बंद हो गया।'];
        }
        throw HttpError::conflict('nothing_to_confirm', 'पुष्टि के लिए कुछ बाकी नहीं।', 'Nothing to confirm');
    }
}
