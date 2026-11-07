<?php
declare(strict_types=1);
namespace Lighthouse\Modules\Voice;

/** Hindi / Hinglish / Alwar-Rajasthani text normalisation and number-word parsing. Pure functions, no I/O. */
final class HindiText
{
    private const UNITS = [
        'शून्य' => 0, 'एक' => 1, 'दो' => 2, 'तीन' => 3, 'चार' => 4, 'पांच' => 5, 'छह' => 6, 'छः' => 6, 'छे' => 6, 'छै' => 6, 'सात' => 7, 'आठ' => 8, 'नौ' => 9, 'दस' => 10,
        'ग्यारह' => 11, 'बारह' => 12, 'तेरह' => 13, 'चौदह' => 14, 'पंद्रह' => 15, 'पन्द्रह' => 15, 'सोलह' => 16, 'सत्रह' => 17, 'अठारह' => 18, 'उन्नीस' => 19, 'बीस' => 20,
        'इक्कीस' => 21, 'बाईस' => 22, 'तेईस' => 23, 'चौबीस' => 24, 'पच्चीस' => 25, 'छब्बीस' => 26, 'सत्ताईस' => 27, 'अट्ठाईस' => 28, 'अठाईस' => 28, 'उनतीस' => 29, 'तीस' => 30,
        'इकतीस' => 31, 'बत्तीस' => 32, 'तैंतीस' => 33, 'चौंतीस' => 34, 'पैंतीस' => 35, 'छत्तीस' => 36, 'सैंतीस' => 37, 'अडतीस' => 38, 'उनतालीस' => 39, 'चालीस' => 40,
        'इकतालीस' => 41, 'बयालीस' => 42, 'तैंतालीस' => 43, 'चवालीस' => 44, 'पैंतालीस' => 45, 'छियालीस' => 46, 'सैंतालीस' => 47, 'अडतालीस' => 48, 'उनचास' => 49, 'पचास' => 50,
        'इक्यावन' => 51, 'बावन' => 52, 'तिरेपन' => 53, 'चौवन' => 54, 'पचपन' => 55, 'छप्पन' => 56, 'सत्तावन' => 57, 'अट्ठावन' => 58, 'उनसठ' => 59, 'साठ' => 60,
        'इकसठ' => 61, 'बासठ' => 62, 'तिरेसठ' => 63, 'चौंसठ' => 64, 'पैंसठ' => 65, 'छियासठ' => 66, 'सडसठ' => 67, 'अडसठ' => 68, 'उनहत्तर' => 69, 'सत्तर' => 70,
        'इकहत्तर' => 71, 'बहत्तर' => 72, 'तिहत्तर' => 73, 'चौहत्तर' => 74, 'पचहत्तर' => 75, 'छिहत्तर' => 76, 'सतहत्तर' => 77, 'अठहत्तर' => 78, 'उन्यासी' => 79, 'अस्सी' => 80,
        'इक्यासी' => 81, 'बयासी' => 82, 'तिरासी' => 83, 'चौरासी' => 84, 'पचासी' => 85, 'छियासी' => 86, 'सत्तासी' => 87, 'अट्ठासी' => 88, 'नवासी' => 89, 'नब्बे' => 90,
        'इक्यानवे' => 91, 'बानवे' => 92, 'तिरानवे' => 93, 'चौरानवे' => 94, 'पचानवे' => 95, 'छियानवे' => 96, 'सत्तानवे' => 97, 'अट्ठानवे' => 98, 'निन्यानवे' => 99,
        // a few spoken English numbers common in Hinglish
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'ten' => 10, 'twenty' => 20, 'fifty' => 50, 'hundred' => 100,
    ];
    private const MULT = ['सौ' => 100, 'सो' => 100, 'हजार' => 1000, 'हज़ार' => 1000, 'thousand' => 1000, 'लाख' => 100000];
    private const FRACT = ['डेढ' => 1.5, 'ढाई' => 2.5, 'सवा' => 1.25, 'पौने' => -0.25];

    /** Fold spelling variants so matching is robust: nukta, chandrabindu, ॉ/ऑ, case, Devanagari digits, punctuation. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s);
        $s = strtr($s, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        $s = str_replace(['़', 'ँ', 'ॉ', 'ऑ', 'ॅ', '‍', '‌'], ['', 'ं', 'ा', 'आ', 'े', '', ''], $s);
        $s = preg_replace('/(\d),(\d)/u', '$1$2', $s);          // 5,000 -> 5000
        $s = str_replace(['₹', 'rs.', 'rs '], [' ₹ ', ' ₹ ', ' ₹ '], $s);
        $s = preg_replace('/[^\p{L}\p{M}\p{N}₹\s]/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** Split an utterance into clauses ("पचास PAR पहुँची, चालीस लगा दी" -> 2 clauses). */
    public static function clauses(string $raw): array
    {
        $raw = preg_replace('/(\d),(\d)/u', '$1$2', $raw);
        $parts = preg_split('/[,।;.!?]+|\s+फिर\s+|\s+then\s+/u', $raw) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn($p) => $p !== ''));
    }

    /**
     * Extract numbers from folded text. Returns list of [value(int), startTokenIndex, endTokenIndex].
     * Handles: 20, बीस, पंद्रह सौ (1500), दो हजार पाँच सौ (2500), डेढ़ हजार (1500), साढ़े तीन सौ (350).
     */
    public static function numbers(string $folded): array
    {
        $tokens = explode(' ', $folded);
        $units = [];
        foreach (self::UNITS as $k => $v) $units[self::fold($k)] = $v;
        $mult = []; foreach (self::MULT as $k => $v) $mult[self::fold($k)] = $v;
        $fract = []; foreach (self::FRACT as $k => $v) $fract[self::fold($k)] = $v;
        $out = [];
        $total = 0.0; $cur = null; $start = null; $sadhe = false; $lastWasMult = false;
        $flush = function (int $end) use (&$out, &$total, &$cur, &$start, &$sadhe) {
            if ($start === null) return;
            $v = $total + ($cur ?? 0);
            $out[] = [(int)round($v), $start, $end];
            $total = 0.0; $cur = null; $start = null; $sadhe = false;
        };
        foreach ($tokens as $i => $t) {
            $isDigit = preg_match('/^\d+$/', $t) === 1;
            if ($t === 'साढे' || $t === 'साढ़े') { $flush($i - 1); $start = $i; $sadhe = true; $lastWasMult = false; continue; }
            if (isset($fract[$t]) && $t !== 'पौने') { $flush($i - 1); $start = $i; $cur = $fract[$t]; $lastWasMult = false; continue; }
            if ($isDigit || isset($units[$t])) {
                $n = $isDigit ? (int)$t : $units[$t];
                if ($start !== null && $cur !== null && !$lastWasMult && !$sadhe) $flush($i - 1); // "बीस अठारह" -> two numbers
                if ($start === null) $start = $i;
                $cur = ($cur ?? 0) + $n + ($sadhe ? 0.5 : 0);
                $sadhe = false; $lastWasMult = false;
                continue;
            }
            if (isset($mult[$t]) && $start !== null) {
                $m = $mult[$t];
                if ($m === 100) { $cur = ($cur ?? 1) * 100; }
                else { $total += ($cur ?? 1) * $m; $cur = null; }
                $lastWasMult = true;
                continue;
            }
            if ($start !== null) $flush($i - 1);
            $lastWasMult = false;
        }
        $flush(count($tokens) - 1);
        return $out;
    }

    public static function containsAny(string $folded, array $needles): bool
    {
        foreach ($needles as $n) if (mb_strpos($folded, self::fold($n)) !== false) return true;
        return false;
    }
}
