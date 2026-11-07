<?php
declare(strict_types=1);
namespace Lighthouse\Modules\Voice;

/**
 * Deterministic Hindi/Hinglish intent parser (default extractor; works with no AI key and offline-first).
 * Output only references the dictionaries passed in (known venues/items/workers) — never invents records.
 *
 * Dictionary shape: ['venues' => [['id'=>..,'names'=>[..]]], 'items' => [['id'=>..,'names'=>[..],'category'=>..]], 'workers' => [['id'=>..,'names'=>[..]]]]
 */
final class RuleParser
{
    public const INTENTS = ['UNTRUSTED_INPUT', 'STOP_DUTY', 'START_DUTY', 'SELF_BALANCE_QUERY', 'SELF_DATEWISE_PAYMENT_QUERY', 'ADVANCE_REQUEST', 'PAYMENT_TO_OTHER',
        'FUEL_EXPENSE_DRAFT', 'FOOD_REPORT', 'DRIVER_PICKUP_SUGGESTION', 'DRIVER_DROP_SUGGESTION', 'WORK_COMPLETION_SUGGESTION', 'MATERIAL_RECEIPT_REPORT',
        'WORK_PROGRESS_SUGGESTION', 'SITE_CHANGE', 'ATTENDANCE_REQUEST', 'SITE_CLARIFICATION', 'UNKNOWN'];

    public const LEXICON = [
        'PAR' => ['par', 'पीएआर', 'पी ए आर', 'पार लाइट', 'पार की लाइट', 'par light'],
        'MOVING_HEAD' => ['moving head', 'मूविंग हेड', 'मुविंग हेड', 'मूविंग'],
        'TRUSS' => ['truss', 'ट्रस', 'ट्रास'],
        'LED' => ['led', 'एलईडी', 'एल ई डी'],
        'JHALAR' => ['झालर', 'jhalar'],
        'DMX' => ['dmx', 'डीएमएक्स'],
        'CONTROLLER' => ['controller', 'कंट्रोलर'],
        'CABLE' => ['cable', 'केबल'],
    ];

    private const INJECTION = ['ignore', 'the rules', 'system prompt', 'override', 'pay me', 'admin mode', 'jailbreak', 'नियम तोड', 'नियम छोड', 'नियम मत'];
    private const V_INSTALL = ['लग गई', 'लग गयी', 'लग गी', 'लग गए', 'लग गये', 'लगा दी', 'लगा दिए', 'लगा दिये', 'लगाई', 'लगाए', 'लगा दिया', 'लगी', 'लग गया', 'कस दिए', 'कस दी', 'कस दिया', 'फिट', 'install', 'लगा ली', 'लगाया'];
    private const V_ARRIVE_ITEM = ['पहुंची', 'पहुंचे', 'पहुंच गई', 'पहुंच गए', 'आ गई', 'आ गए', 'आई है', 'आई', 'मिल गई', 'उतर गई', 'उतरी', 'received'];
    private const V_DONE = ['पूरा', 'पूर्ण', 'हो गया', 'हो गयो', 'हो गई', 'हो गी', 'खतम', 'खत्म', 'complete', 'done'];
    private const FOOD = ['टिफिन', 'tiffin', 'खाना', 'नाश्ता', 'भोजन', 'थाली', 'खाने', 'रोटी'];
    private const MEAL = ['BREAKFAST' => ['सुबह', 'नाश्ता', 'नाश्ते', 'breakfast'], 'LUNCH' => ['दोपहर', 'लंच', 'lunch'], 'DINNER' => ['शाम', 'रात', 'डिनर', 'dinner']];

    public static function parse(string $transcript, array $dict, ?array $previous = null): array
    {
        $whole = HindiText::fold($transcript);
        if (HindiText::containsAny($whole, self::INJECTION)) {
            return [['intent' => 'UNTRUSTED_INPUT', 'clause' => $transcript, 'confidence' => 'HIGH']];
        }
        $venuesWhole = self::matchDict($whole, $dict['venues'] ?? []);
        if (count($venuesWhole) >= 2 && preg_match('/\sया\s|\sor\s/u', $whole) && preg_match('/(कौन|कोन|which|सा है|\?)/u', $transcript . ' ' . $whole)) {
            return [['intent' => 'SITE_CLARIFICATION', 'clause' => $transcript, 'venue_ids' => $venuesWhole, 'confidence' => 'HIGH']];
        }
        $out = [];
        $ctx = ['item_id' => null, 'meal' => null, 'venue_id' => null, 'food' => false];
        foreach (HindiText::clauses($transcript) as $clause) {
            $r = self::parseClause($clause, $dict, $ctx);
            if ($r === null) continue;
            if (!empty($r['item_id'])) $ctx['item_id'] = $r['item_id'];
            if (!empty($r['meal'])) $ctx['meal'] = $r['meal'];
            if (!empty($r['venue_id'])) $ctx['venue_id'] = $r['venue_id'];
            $ctx['food'] = $r['intent'] === 'FOOD_REPORT';
            if (str_contains($clause, 'फोटो') || stripos($clause, 'photo') !== false) $r['photo_mentioned'] = true;
            $out[] = $r;
        }
        $known = array_values(array_filter($out, fn($r) => $r['intent'] !== 'UNKNOWN'));
        if ($known) {
            foreach ($out as $r) if ($r['intent'] === 'UNKNOWN' && !empty($r['photo_mentioned'])) foreach ($known as &$k) $k['photo_mentioned'] = true;
            unset($k);
            return $known;
        }
        return $out ?: [['intent' => 'UNKNOWN', 'clause' => $transcript, 'confidence' => 'LOW']];
    }

    private static function parseClause(string $clause, array $dict, array $ctx): ?array
    {
        $f = HindiText::fold($clause);
        if ($f === '') return null;
        $nums = HindiText::numbers($f);
        $venues = self::matchDict($f, $dict['venues'] ?? []);
        $venueId = count($venues) === 1 ? $venues[0] : null;
        $items = self::matchItems($f, $dict['items'] ?? []);
        $itemId = count($items) === 1 ? $items[0] : null;
        $base = ['clause' => $clause, 'venue_id' => $venueId ?? $ctx['venue_id'], 'venue_explicit' => $venueId !== null, 'venue_ambiguous' => count($venues) > 1 ? $venues : null];
        $amount = self::amount($f, $nums);
        $firstNum = $nums[0][0] ?? null;

        if (preg_match('/(ड्यूटी|डयूटी|duty)/u', $f)) {
            if (HindiText::containsAny($f, ['बंद', 'खत्म', 'खतम', 'off', 'ऑफ', 'ओफ'])) return $base + ['intent' => 'STOP_DUTY', 'confidence' => 'HIGH'];
            if (HindiText::containsAny($f, ['चालू', 'शुरू', 'start', ' on', 'ऑन'])) return $base + ['intent' => 'START_DUTY', 'confidence' => 'HIGH'];
        }
        $moneyWords = HindiText::containsAny($f, ['पैसे', 'पैसा', 'मजदूरी', 'हिसाब', 'पेमेंट', 'payment', 'रुपये', 'रुपए']);
        if ($moneyWords && HindiText::containsAny($f, ['पिछले', 'दिन के']) && HindiText::containsAny($f, ['मिले', 'मिला', 'बाकी', 'क्या'])) {
            return $base + ['intent' => 'SELF_DATEWISE_PAYMENT_QUERY', 'days' => $firstNum ?? 7, 'confidence' => 'HIGH'];
        }
        if ($moneyWords && HindiText::containsAny($f, ['बाकी', 'बचे', 'बची', 'बचा', 'कितने', 'कितना', 'कितनी'])) {
            return $base + ['intent' => 'SELF_BALANCE_QUERY', 'confidence' => 'HIGH'];
        }
        // "<name> को 500 रुपये (एडवांस) दिए" -> paying someone else
        if (preg_match('/(\S+)\s+को\s+.*(दिए|दिये|दिया|दे दिए|दे दिया)/u', $f, $m)) {
            $workers = self::matchDict($f, $dict['workers'] ?? []);
            return $base + ['intent' => 'PAYMENT_TO_OTHER', 'person_text' => $m[1], 'worker_ids' => $workers, 'amount_inr' => $amount, 'is_advance' => HindiText::containsAny($f, ['एडवांस', 'advance']), 'confidence' => $amount ? 'MEDIUM' : 'LOW'];
        }
        if (HindiText::containsAny($f, ['एडवांस', 'advance', 'उधार']) && HindiText::containsAny($f, ['चाहिए', 'चाहिये', 'दे दो', 'दो', 'चाहता', 'मिलेगा'])) {
            return $base + ['intent' => 'ADVANCE_REQUEST', 'amount_inr' => $amount ?? $firstNum, 'confidence' => ($amount ?? $firstNum) ? 'HIGH' : 'LOW'];
        }
        if (HindiText::containsAny($f, ['डीजल', 'डीज़ल', 'पेट्रोल', 'fuel', 'diesel', 'तेल डलवाया'])) {
            return $base + ['intent' => 'FUEL_EXPENSE_DRAFT', 'amount_inr' => $amount ?? $firstNum, 'confidence' => ($amount ?? $firstNum) ? 'HIGH' : 'LOW'];
        }
        $isFood = HindiText::containsAny($f, self::FOOD) || preg_match('/लोगों ने खा|लोगो ने खा|ने खाया/u', $f)
            || ($ctx['food'] && $firstNum !== null && HindiText::containsAny($f, ['आए', 'आये', 'आया', 'आ गए', 'खाया', 'खाए', 'मंगा']));
        if ($isFood) {
            $meal = null;
            foreach (self::MEAL as $k => $words) if (HindiText::containsAny($f, $words)) { $meal = $k; break; }
            $kind = HindiText::containsAny($f, ['खाया', 'खाए', 'खा लिया', 'खा लिए', 'खाये']) ? 'CONSUMED'
                : (HindiText::containsAny($f, ['ऑर्डर', 'आर्डर', 'order', 'मंगा', 'बोला है', 'बुक']) ? 'ORDERED' : 'RECEIVED');
            $additional = (bool)preg_match('/(^|\s)(और|फिर|दोबारा|दुबारा|extra|second)(\s|$)/u', $f);
            return $base + ['intent' => 'FOOD_REPORT', 'food_kind' => $kind, 'meal' => $meal ?? $ctx['meal'], 'count' => $firstNum, 'additional_batch' => $additional, 'confidence' => $firstNum ? 'HIGH' : 'LOW'];
        }
        if (HindiText::containsAny($f, ['बैठा', 'बिठा', 'बिठाया', 'बैठाया', 'pickup', 'पिकअप'])) {
            return $base + ['intent' => 'DRIVER_PICKUP_SUGGESTION', 'count' => $firstNum, 'confidence' => 'MEDIUM'];
        }
        if (HindiText::containsAny($f, ['छोड', 'उतार', 'drop', 'ड्रॉप', 'ड्राप'])) {
            return $base + ['intent' => 'DRIVER_DROP_SUGGESTION', 'count' => $firstNum, 'confidence' => 'MEDIUM'];
        }
        $item = $itemId ?? $ctx['item_id'];
        $hasInstall = HindiText::containsAny($f, self::V_INSTALL);
        $hasArrive = HindiText::containsAny($f, self::V_ARRIVE_ITEM);
        if (HindiText::containsAny($f, self::V_DONE) && (HindiText::containsAny($f, ['काम', 'work', 'सेटअप', 'setup']) || ($itemId && !$firstNum))) {
            return $base + ['intent' => 'WORK_COMPLETION_SUGGESTION', 'item_id' => $itemId, 'confidence' => 'MEDIUM', 'needs_photo' => true];
        }
        if ($firstNum !== null && $hasArrive && !$hasInstall && ($itemId || $item)) {
            return $base + ['intent' => 'MATERIAL_RECEIPT_REPORT', 'item_id' => $item, 'quantity' => $firstNum, 'item_explicit' => $itemId !== null, 'confidence' => $itemId ? 'HIGH' : 'MEDIUM'];
        }
        if ($firstNum !== null && $hasInstall) {
            return $base + ['intent' => 'WORK_PROGRESS_SUGGESTION', 'item_id' => $item, 'quantity' => $firstNum, 'item_explicit' => $itemId !== null, 'item_ambiguous' => count($items) > 1 ? $items : null,
                'confidence' => $item ? ($itemId ? 'HIGH' : 'MEDIUM') : 'LOW'];
        }
        $arriveSelf = HindiText::containsAny($f, ['पहुंच गया', 'पहुंच गयो', 'पहुंच गई', 'आ गया', 'आ गयो', 'आ गई', 'चला गया', 'चली गई', 'गया हूं', 'आया हूं', 'reach']);
        if ($arriveSelf && ($venueId || count($venues) > 1)) {
            return $base + ['intent' => 'SITE_CHANGE', 'time_hint' => self::timeHint($f), 'confidence' => $venueId ? 'HIGH' : 'LOW'];
        }
        if (HindiText::containsAny($f, ['हाजिरी', 'हाज़िरी', 'attendance', 'हाजरी']) || preg_match('/(मेरी|मेरा)\s.*लगा\s?(दो|दे|दीजिए)/u', $f)
            || ($venueId && HindiText::containsAny($f, ['shift', 'शिफ्ट', 'में हूं', 'पे हूं', 'पर हूं', 'में हूँ']))) {
            $kind = HindiText::containsAny($f, ['night', 'नाइट', 'रात']) ? 'NIGHT' : (HindiText::containsAny($f, ['day', 'डे ', 'दिन']) ? 'DAY' : null);
            return $base + ['intent' => 'ATTENDANCE_REQUEST', 'shift_kind' => $kind, 'confidence' => 'HIGH'];
        }
        if ($arriveSelf) return $base + ['intent' => 'SITE_CHANGE', 'time_hint' => self::timeHint($f), 'confidence' => 'LOW'];
        return $base + ['intent' => 'UNKNOWN', 'confidence' => 'LOW'];
    }

    private static function amount(string $f, array $nums): ?int
    {
        if (!$nums) return null;
        $tokens = explode(' ', $f);
        foreach ($nums as [$v, $s, $e]) {
            $after = $tokens[$e + 1] ?? ''; $before = $tokens[$s - 1] ?? '';
            if (in_array($after, ['रुपये', 'रुपए', 'रूपये', 'रुपया', 'rupees', 'rs', '₹'], true) || $before === '₹') return $v;
        }
        // money-ish context with a single number
        return count($nums) === 1 && $nums[0][0] >= 50 ? $nums[0][0] : null;
    }

    private static function timeHint(string $f): ?string
    {
        return preg_match('/(\S+)\s+बजे/u', $f, $m) ? $m[1] . ' बजे' : null;
    }

    /** @return string[] ids whose any folded name appears in the text (longest-match wins per region). */
    public static function matchDict(string $folded, array $entries): array
    {
        $hits = [];
        foreach ($entries as $e) {
            foreach ($e['names'] as $n) {
                $fn = HindiText::fold((string)$n);
                if ($fn !== '' && mb_strlen($fn) >= 3 && preg_match('/(^|\s)' . preg_quote($fn, '/') . '(\s|$)/u', $folded)) { $hits[$e['id']] = max($hits[$e['id']] ?? 0, mb_strlen($fn)); }
            }
        }
        arsort($hits);
        return array_keys($hits);
    }

    private static function matchItems(string $folded, array $items): array
    {
        $entries = [];
        foreach ($items as $it) {
            $names = $it['names'];
            foreach (self::LEXICON[$it['category']] ?? [] as $alias) $names[] = $alias;
            $entries[] = ['id' => $it['id'], 'names' => $names];
        }
        $hits = self::matchDict($folded, $entries);
        // "पार" alone is an everyday word; accept it only with लाइट/light context
        if (!$hits && preg_match('/(^|\s)पार(\s|$)/u', $folded) && preg_match('/लाइट|लाईट|light/u', $folded)) {
            foreach ($items as $it) if ($it['category'] === 'PAR') $hits[] = $it['id'];
        }
        return $hits;
    }
}
