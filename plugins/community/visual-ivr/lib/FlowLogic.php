<?php

declare(strict_types=1);

/**
 * Pure Visual IVR Flow Logic: Templates, Speech Filters, Conditions, JSONPath,
 * Turkish-aware T9 Directory Matching, and Speech Sentence Chunking.
 *
 * Layer 1 (zero DB / zero Asterisk / zero HTTP dependencies).
 * Shared identically by runtime loopback exec, dry-run simulator, and unit tests.
 */
final class VisualIvrFlowLogic
{
    /** 81 Turkish provinces in license-plate order (1 = Adana … 81 = Düzce). */
    public const TR_PROVINCES = [
        'Adana', 'Adıyaman', 'Afyonkarahisar', 'Ağrı', 'Amasya', 'Ankara', 'Antalya', 'Artvin', 'Aydın',
        'Balıkesir', 'Bilecik', 'Bingöl', 'Bitlis', 'Bolu', 'Burdur', 'Bursa', 'Çanakkale', 'Çankırı',
        'Çorum', 'Denizli', 'Diyarbakır', 'Edirne', 'Elazığ', 'Erzincan', 'Erzurum', 'Eskişehir',
        'Gaziantep', 'Giresun', 'Gümüşhane', 'Hakkari', 'Hatay', 'Isparta', 'Mersin', 'İstanbul', 'İzmir',
        'Kars', 'Kastamonu', 'Kayseri', 'Kırklareli', 'Kırşehir', 'Kocaeli', 'Konya', 'Kütahya', 'Malatya',
        'Manisa', 'Kahramanmaraş', 'Mardin', 'Muğla', 'Muş', 'Nevşehir', 'Niğde', 'Ordu', 'Rize', 'Sakarya',
        'Samsun', 'Siirt', 'Sinop', 'Sivas', 'Tekirdağ', 'Tokat', 'Trabzon', 'Tunceli', 'Şanlıurfa', 'Uşak',
        'Van', 'Yozgat', 'Zonguldak', 'Aksaray', 'Bayburt', 'Karaman', 'Kırıkkale', 'Batman', 'Şırnak',
        'Bartın', 'Ardahan', 'Iğdır', 'Yalova', 'Karabük', 'Kilis', 'Osmaniye', 'Düzce',
    ];

    private const TR_ONES = ['', 'bir', 'iki', 'üç', 'dört', 'beş', 'altı', 'yedi', 'sekiz', 'dokuz'];
    private const TR_TENS = ['', 'on', 'yirmi', 'otuz', 'kırk', 'elli', 'altmış', 'yetmiş', 'seksen', 'doksan'];
    private const TR_SCALES = ['', 'bin', 'milyon', 'milyar', 'trilyon'];

    private const EN_ONES = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
        'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
    private const EN_TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
    private const EN_SCALES = ['', 'thousand', 'million', 'billion', 'trillion'];

    private const KEYPAD = [
        'a' => '2', 'b' => '2', 'c' => '2', 'ç' => '2',
        'd' => '3', 'e' => '3', 'f' => '3',
        'g' => '4', 'ğ' => '4', 'h' => '4', 'i' => '4', 'ı' => '4', 'İ' => '4',
        'j' => '5', 'k' => '5', 'l' => '5',
        'm' => '6', 'n' => '6', 'o' => '6', 'ö' => '6',
        'p' => '7', 'q' => '7', 'r' => '7', 's' => '7', 'ş' => '7',
        't' => '8', 'u' => '8', 'ü' => '8', 'v' => '8',
        'w' => '9', 'x' => '9', 'y' => '9', 'z' => '9',
    ];

    /** Non-negative integer in Turkish words ("yüz", not "bir yüz"; "bin", not "bir bin"). */
    public static function numberToTurkishWords(int $n): string
    {
        if ($n < 0) {
            return 'eksi ' . self::numberToTurkishWords(-$n);
        }
        if ($n === 0) {
            return 'sıfır';
        }
        $words = [];
        $scaleIdx = 0;
        while ($n > 0 && $scaleIdx < count(self::TR_SCALES)) {
            $g = $n % 1000;
            $n = intdiv($n, 1000);
            if ($g > 0) {
                if ($scaleIdx === 1 && $g === 1) {
                    array_unshift($words, 'bin');
                } else {
                    $h = intdiv($g, 100);
                    $t = intdiv($g % 100, 10);
                    $o = $g % 10;
                    $parts = [];
                    if ($h === 1) {
                        $parts[] = 'yüz';
                    } elseif ($h > 1) {
                        $parts[] = self::TR_ONES[$h] . ' yüz';
                    }
                    if ($t > 0) {
                        $parts[] = self::TR_TENS[$t];
                    }
                    if ($o > 0) {
                        $parts[] = self::TR_ONES[$o];
                    }
                    if (self::TR_SCALES[$scaleIdx] !== '') {
                        $parts[] = self::TR_SCALES[$scaleIdx];
                    }
                    array_unshift($words, implode(' ', $parts));
                }
            }
            $scaleIdx++;
        }
        return implode(' ', $words);
    }

    /** Non-negative integer in English words for natural TTS readouts. */
    public static function numberToEnglishWords(int $n): string
    {
        if ($n < 0) {
            return 'minus ' . self::numberToEnglishWords(-$n);
        }
        if ($n === 0) {
            return 'zero';
        }
        $words = [];
        $scaleIdx = 0;
        while ($n > 0 && $scaleIdx < count(self::EN_SCALES)) {
            $g = $n % 1000;
            $n = intdiv($n, 1000);
            if ($g > 0) {
                $parts = [];
                $h = intdiv($g, 100);
                $rem = $g % 100;
                if ($h > 0) {
                    $parts[] = self::EN_ONES[$h] . ' hundred';
                }
                if ($rem > 0) {
                    if ($rem < 20) {
                        $parts[] = self::EN_ONES[$rem];
                    } else {
                        $parts[] = self::EN_TENS[intdiv($rem, 10)];
                        if (($rem % 10) > 0) {
                            $parts[] = self::EN_ONES[$rem % 10];
                        }
                    }
                }
                if (self::EN_SCALES[$scaleIdx] !== '') {
                    $parts[] = self::EN_SCALES[$scaleIdx];
                }
                array_unshift($words, implode(' ', $parts));
            }
            $scaleIdx++;
        }
        return implode(' ', $words);
    }

    /** Apply one speech/text filter to a string value. */
    public static function applyFilter(string $value, string $filter): string
    {
        $f = strtolower(trim($filter));
        switch ($f) {
            case 'il':
            case 'province':
                $trim = trim($value);
                if (!preg_match('/^\d{1,2}$/', $trim)) {
                    return '';
                }
                $idx = (int) ltrim($trim, '0');
                return ($idx >= 1 && $idx <= count(self::TR_PROVINCES))
                    ? self::TR_PROVINCES[$idx - 1]
                    : '';

            case 'rakam':
            case 'digits':
                $digits = preg_replace('/\D+/', '', $value) ?? '';
                return $digits === '' ? '' : implode(' ', str_split($digits));

            case 'ascii':
                $s = str_replace(['İ', 'I'], ['i', 'ı'], $value);
                $s = mb_strtolower($s, 'UTF-8');
                $s = strtr($s, ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'ß' => 'ss', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ñ' => 'n']);
                if (class_exists('Normalizer')) {
                    $norm = Normalizer::normalize($s, Normalizer::FORM_D);
                    if (is_string($norm)) {
                        $s = preg_replace('/\p{Mn}+/u', '', $norm) ?? $s;
                    }
                }
                return preg_replace('/[^\x20-\x7E]/', '', $s) ?? $s;

            case 'tamsayi':
            case 'round':
                $norm = str_replace(',', '.', trim($value));
                return is_numeric($norm) ? (string) (int) round((float) $norm) : $value;

            case 'tl':
            case 'amount':
                $norm = str_replace(',', '.', trim($value));
                if ($norm === '' || !is_numeric($norm)) {
                    return $value;
                }
                $num = (float) $norm;
                $formatted = number_format(abs($num), 2, '.', '');
                [$wholeStr, $fracStr] = explode('.', $formatted);
                $sign = ($num < 0 && ($wholeStr !== '0' || $fracStr !== '00')) ? 'eksi ' : '';
                $wholeWords = self::numberToTurkishWords((int) $wholeStr);
                if ($fracStr === '00') {
                    return $sign . $wholeWords;
                }
                $decWords = $fracStr[0] === '0'
                    ? 'sıfır ' . self::TR_ONES[(int) $fracStr[1]]
                    : self::numberToTurkishWords((int) $fracStr);
                return $sign . $wholeWords . ' virgül ' . $decWords;

            case 'amount_en':
                $norm = str_replace(',', '.', trim($value));
                if ($norm === '' || !is_numeric($norm)) {
                    return $value;
                }
                $num = (float) $norm;
                $formatted = number_format(abs($num), 2, '.', '');
                [$wholeStr, $fracStr] = explode('.', $formatted);
                $sign = ($num < 0 && ($wholeStr !== '0' || $fracStr !== '00')) ? 'minus ' : '';
                $wholeWords = self::numberToEnglishWords((int) $wholeStr);
                if ($fracStr === '00') {
                    return $sign . $wholeWords;
                }
                $decWords = $fracStr[0] === '0'
                    ? 'zero ' . self::EN_ONES[(int) $fracStr[1]]
                    : self::numberToEnglishWords((int) $fracStr);
                return $sign . $wholeWords . ' point ' . $decWords;

            case 'upper':
                return mb_strtoupper($value, 'UTF-8');

            case 'lower':
                return mb_strtolower($value, 'UTF-8');

            case 'trim':
                return trim($value);

            case 'urlencode':
                return rawurlencode($value);

            default:
                return $value;
        }
    }

    /**
     * Expand `{{var}}`, `{{var|filter1|filter2}}` and `$var` placeholders.
     *
     * @param array<string, mixed> $vars
     */
    public static function expandTemplate(string $template, array $vars, bool $urlEncode = false): string
    {
        if ($template === '') {
            return '';
        }
        // 1. {{var}} or {{var|filter|filter2}}
        $out = preg_replace_callback(
            '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)((?:\s*\|\s*[A-Za-z0-9_]+)*)\s*\}\}/',
            static function (array $m) use ($vars, $urlEncode): string {
                $val = isset($vars[$m[1]]) ? (string) $vars[$m[1]] : '';
                $chain = trim($m[2]);
                if ($chain !== '') {
                    foreach (explode('|', ltrim($chain, '|')) as $flt) {
                        $flt = trim($flt);
                        if ($flt !== '') {
                            $val = self::applyFilter($val, $flt);
                        }
                    }
                }
                return $urlEncode ? rawurlencode($val) : $val;
            },
            $template
        ) ?? $template;

        // 2. $var shorthand (avoid matching Asterisk ${...} or $.jsonpath)
        $out = preg_replace_callback(
            '/(?<![A-Za-z0-9_\\\\])\$([A-Za-z_][A-Za-z0-9_]*)/',
            static function (array $m) use ($vars, $urlEncode): string {
                if (!array_key_exists($m[1], $vars)) {
                    return '';
                }
                $val = (string) $vars[$m[1]];
                return $urlEncode ? rawurlencode($val) : $val;
            },
            $out
        ) ?? $out;

        return $out;
    }

    /**
     * Resolve left operand for Condition nodes; area_code / country_code default to caller or did.
     *
     * @param array<string, mixed> $vars
     */
    public static function conditionLeft(array $vars, string $variable, string $op): string
    {
        $left = isset($vars[$variable]) ? (string) $vars[$variable] : '';
        if (($op === 'area_code' || $op === 'country_code') && $left === '') {
            $left = (string) ($vars['caller'] ?? $vars['did'] ?? '');
        }
        return $left;
    }

    /** Evaluate a Condition node comparison across all 13 supported operators. */
    public static function compare(string $left, string $right, string $op): bool
    {
        switch ($op) {
            case '=':
                return $left === $right;
            case '!=':
                return $left !== $right;
            case '>':
                return is_numeric($left) && is_numeric($right) && (float) $left > (float) $right;
            case '<':
                return is_numeric($left) && is_numeric($right) && (float) $left < (float) $right;
            case '>=':
                return is_numeric($left) && is_numeric($right) && (float) $left >= (float) $right;
            case '<=':
                return is_numeric($left) && is_numeric($right) && (float) $left <= (float) $right;
            case 'contains':
                return $right !== '' && mb_stripos($left, $right, 0, 'UTF-8') !== false;
            case 'starts_with':
                return $right !== '' && str_starts_with(mb_strtolower($left, 'UTF-8'), mb_strtolower($right, 'UTF-8'));
            case 'ends_with':
                return $right !== '' && str_ends_with(mb_strtolower($left, 'UTF-8'), mb_strtolower($right, 'UTF-8'));
            case 'empty':
                return trim($left) === '';
            case 'regex':
                if ($right === '' || strlen($right) > 256) {
                    return false;
                }
                return @preg_match('/' . str_replace('/', '\/', $right) . '/u', $left) === 1;
            case 'area_code':
                $digits = preg_replace('/\D+/', '', $left) ?? '';
                if (str_starts_with($digits, '00')) {
                    $digits = substr($digits, 2);
                }
                if (str_starts_with($digits, '90') && strlen($digits) >= 12) {
                    $local = substr($digits, 2);
                } elseif (str_starts_with($digits, '0') && strlen($digits) >= 10) {
                    $local = substr($digits, 1);
                } else {
                    $local = $digits;
                }
                $want = preg_replace('/\D+/', '', $right) ?? '';
                return $want !== '' && str_starts_with($local, $want);
            case 'country_code':
                $digits = preg_replace('/\D+/', '', $left) ?? '';
                if (str_starts_with($digits, '00')) {
                    $digits = substr($digits, 2);
                }
                $label = strtoupper(trim($right));
                $map = [
                    'TR' => '90', 'TURKEY' => '90', 'TURKIYE' => '90',
                    'US' => '1', 'USA' => '1', 'CA' => '1',
                    'UK' => '44', 'GB' => '44',
                    'DE' => '49', 'AT' => '43', 'CH' => '41', 'FR' => '33', 'NL' => '31', 'ES' => '34', 'IT' => '39',
                ];
                $code = $map[$label] ?? (preg_replace('/\D+/', '', $right) ?? '');
                if ($code === '') {
                    return false;
                }
                if (str_starts_with($digits, $code)) {
                    return true;
                }
                if ($code === '90' && str_starts_with($digits, '0') && strlen($digits) >= 11) {
                    return true;
                }
                return false;
            default:
                return false;
        }
    }

    /**
     * Extract a scalar string from decoded JSON via dot/bracket path:
     * e.g. `$.result.0.selling`, `$.data[0].name`, `items.1.price`.
     */
    public static function jsonPath(mixed $data, string $path): string
    {
        $clean = trim($path);
        if ($clean === '' || $clean === '$') {
            return self::stringifyScalar($data);
        }
        $clean = preg_replace('/^\$\.?/', '', $clean) ?? $clean;
        // Convert bracket indices `[0]` or `['key']` into dot segments.
        $clean = preg_replace('/\[[\'"]?([^\]]+?)[\'"]?\]/', '.$1', $clean) ?? $clean;
        $parts = array_values(array_filter(explode('.', $clean), static fn(string $p): bool => $p !== ''));

        $cur = $data;
        foreach ($parts as $part) {
            if (is_array($cur)) {
                if (array_key_exists($part, $cur)) {
                    $cur = $cur[$part];
                } elseif (ctype_digit($part) && array_key_exists((int) $part, $cur)) {
                    $cur = $cur[(int) $part];
                } else {
                    return '';
                }
            } else {
                return '';
            }
        }
        return self::stringifyScalar($cur);
    }

    private static function stringifyScalar(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_scalar($v)) {
            return (string) $v;
        }
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    /** Convert a name to phone-keypad T9 digits with full Turkish character folding. */
    public static function nameToKeypad(string $name): string
    {
        $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($chars as $ch) {
            $lower = ($ch === 'İ') ? 'İ' : mb_strtolower($ch, 'UTF-8');
            if (isset(self::KEYPAD[$lower])) {
                $out .= self::KEYPAD[$lower];
            } elseif (ctype_digit($ch)) {
                $out .= $ch;
            }
        }
        return $out;
    }

    /**
     * Match keypad digits against extensions (exact ext > surname T9 > full name T9 > ext prefix).
     *
     * @param list<array{number: string, name: string}> $extensions
     * @return array{number: string, name: string}|null
     */
    public static function matchDirectoryExtension(array $extensions, string $digits): ?array
    {
        $d = preg_replace('/\D+/', '', $digits) ?? '';
        if ($d === '') {
            return null;
        }
        foreach ($extensions as $e) {
            if ($e['number'] === $d) {
                return $e;
            }
        }
        $best = null;
        $bestScore = 0;
        foreach ($extensions as $e) {
            $name = trim($e['name']);
            $parts = preg_split('/\s+/u', $name) ?: [$name];
            $surname = (string) end($parts);
            $surKey = self::nameToKeypad($surname);
            $fullKey = self::nameToKeypad($name);
            $score = 0;
            if ($surKey !== '' && str_starts_with($surKey, $d)) {
                $score = 100 + (strlen($d) === strlen($surKey) ? 50 : 0);
            } elseif ($fullKey !== '' && str_starts_with($fullKey, $d)) {
                $score = 50;
            } elseif (str_starts_with($e['number'], $d)) {
                $score = 25;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $e;
            }
        }
        return $best;
    }

    /**
     * Find the target node connected from ($nodeId, $handle).
     *
     * @param array<string, mixed> $flow
     * @return array{node: array<string, mixed>, edge: array<string, mixed>}|null
     */
    public static function nextHop(array $flow, string $nodeId, string $handle = 'next', bool $strict = false): ?array
    {
        $edges = is_array($flow['edges'] ?? null) ? $flow['edges'] : [];
        $nodes = is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [];
        $nodeMap = [];
        foreach ($nodes as $n) {
            if (is_array($n) && isset($n['id'])) {
                $nodeMap[(string) $n['id']] = $n;
            }
        }

        $matchedEdge = null;
        foreach ($edges as $e) {
            if (!is_array($e) || (string) ($e['source'] ?? '') !== $nodeId) {
                continue;
            }
            $sh = (string) ($e['sourceHandle'] ?? '');
            $lb = (string) ($e['label'] ?? '');
            if ($sh === $handle || $lb === $handle) {
                $matchedEdge = $e;
                break;
            }
        }
        if ($matchedEdge === null && !$strict) {
            foreach ($edges as $e) {
                if (is_array($e) && (string) ($e['source'] ?? '') === $nodeId) {
                    $sh = (string) ($e['sourceHandle'] ?? '');
                    if ($sh === '' || $sh === 'next') {
                        $matchedEdge = $e;
                        break;
                    }
                }
            }
        }
        if ($matchedEdge === null) {
            return null;
        }
        $target = $nodeMap[(string) ($matchedEdge['target'] ?? '')] ?? null;
        return $target ? ['node' => $target, 'edge' => $matchedEdge] : null;
    }

    /**
     * @param array<string, mixed> $flow
     */
    public static function menuHasExit(array $flow, string $nodeId, string $handle): bool
    {
        return self::nextHop($flow, $nodeId, $handle, true) !== null;
    }

    /**
     * Resolve menu DTMF input with retry/invalid/timeout behavior identical to live runtime.
     *
     * @param array<string, mixed> $flow
     * @param list<string> $digits
     * @return array{handle: string, nextIdx: int}
     */
    public static function resolveMenuDigit(array $flow, string $nodeId, array $digits, int $startIdx, int $retries = 2): array
    {
        $retries = max(0, min(5, $retries));
        $idx = $startIdx;
        $attempt = 0;
        while (true) {
            $raw = $digits[$idx] ?? null;
            $idx++;
            if ($raw === null || $raw === '' || $raw === 'timeout') {
                return ['handle' => 'timeout', 'nextIdx' => $idx];
            }
            if (self::menuHasExit($flow, $nodeId, $raw)) {
                return ['handle' => $raw, 'nextIdx' => $idx];
            }
            $attempt++;
            if ($attempt > $retries) {
                $fallback = self::menuHasExit($flow, $nodeId, 'invalid') ? 'invalid' : 'timeout';
                return ['handle' => $fallback, 'nextIdx' => $idx];
            }
        }
    }

    /**
     * Split long TTS text into fast-starting sentence chunks (decimals & codes stay intact).
     *
     * @return list<string>
     */
    public static function splitSpeech(string $text): array
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($clean === '') {
            return [];
        }
        $sentences = preg_split('/(?<=[.!?…])\s+(?=\S)/u', $clean) ?: [$clean];
        $pieces = [];
        foreach ($sentences as $s) {
            $max = $pieces === [] ? 90 : 180;
            if (mb_strlen($s, 'UTF-8') <= $max) {
                $pieces[] = $s;
                continue;
            }
            $cur = '';
            foreach (preg_split('/(?<=[,;])\s+/u', $s) ?: [$s] as $part) {
                $limit = $pieces === [] ? 90 : 180;
                if ($cur !== '' && mb_strlen($cur . ' ' . $part, 'UTF-8') > $limit) {
                    $pieces[] = $cur;
                    $cur = $part;
                } else {
                    $cur = $cur !== '' ? ($cur . ' ' . $part) : $part;
                }
            }
            if ($cur !== '') {
                $pieces[] = $cur;
            }
        }
        $out = [];
        $carry = '';
        foreach ($pieces as $p) {
            $merged = $carry !== '' ? ($carry . ' ' . $p) : $p;
            if (mb_strlen($merged, 'UTF-8') < 28) {
                $carry = $merged;
            } else {
                $out[] = $merged;
                $carry = '';
            }
        }
        if ($carry !== '') {
            if ($out !== []) {
                $out[count($out) - 1] .= ' ' . $carry;
            } else {
                $out[] = $carry;
            }
        }
        return $out;
    }

    /**
     * Evaluate an inline schedule rule set against a timestamp (`open` | `lunch` | `closed` | `holiday`).
     *
     * @param array<string, mixed> $data
     */
    public static function evaluateInlineSchedule(array $data, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $dateYmd = date('Y-m-d', $ts);
        $dateMd = date('m-d', $ts);
        $hhmm = date('H:i', $ts);
        $dow = (int) date('N', $ts); // 1=Mon .. 7=Sun

        // 1. Holidays (comma or newline separated YYYY-MM-DD or MM-DD)
        $holidaysRaw = (string) ($data['holidays'] ?? '');
        foreach (preg_split('/[\r\n,]+/', $holidaysRaw) ?: [] as $h) {
            $h = trim($h);
            if ($h !== '' && ($h === $dateYmd || $h === $dateMd)) {
                return 'holiday';
            }
        }

        // 2. Working days (default Mon–Fri: 1,2,3,4,5)
        $daysRaw = $data['days'] ?? ['1', '2', '3', '4', '5'];
        if (is_string($daysRaw)) {
            $daysRaw = array_filter(array_map('trim', explode(',', $daysRaw)));
        }
        $days = array_map('intval', is_array($daysRaw) ? $daysRaw : [1, 2, 3, 4, 5]);
        if (!in_array($dow, $days, true)) {
            return 'closed';
        }

        // 3. Lunch break (optional, supports overnight spans)
        $lunchStart = trim((string) ($data['lunchStart'] ?? ''));
        $lunchEnd = trim((string) ($data['lunchEnd'] ?? ''));
        if (preg_match('/^\d{2}:\d{2}$/', $lunchStart) === 1 && preg_match('/^\d{2}:\d{2}$/', $lunchEnd) === 1) {
            $inLunch = $lunchStart <= $lunchEnd
                ? ($hhmm >= $lunchStart && $hhmm < $lunchEnd)
                : ($hhmm >= $lunchStart || $hhmm < $lunchEnd);
            if ($inLunch) {
                return 'lunch';
            }
        }

        // 4. Open hours (supports overnight spans e.g. 22:00-06:00)
        $openStart = trim((string) ($data['openStart'] ?? '09:00'));
        $openEnd = trim((string) ($data['openEnd'] ?? '18:00'));
        if (preg_match('/^\d{2}:\d{2}$/', $openStart) === 1 && preg_match('/^\d{2}:\d{2}$/', $openEnd) === 1) {
            $inOpen = $openStart <= $openEnd
                ? ($hhmm >= $openStart && $hhmm < $openEnd)
                : ($hhmm >= $openStart || $hhmm < $openEnd);
            if ($inOpen) {
                return 'open';
            }
        }

        return 'closed';
    }
}
