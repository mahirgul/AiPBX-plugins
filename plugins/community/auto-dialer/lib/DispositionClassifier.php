<?php

declare(strict_types=1);

/**
 * Pure, stateless Asterisk Q.850 HANGUPCAUSE & SIP cause classifier and
 * outcome-category mapper for Auto Dialer v1.6.0+.
 *
 * Kept decoupled from PDO and Asterisk runtime so every telecom mapping rule
 * is deterministic and unit-testable.
 */
final class AutoDialerDisposition
{
    /** Q.850 causes indicating a permanently invalid/unallocated destination (no wasted retries). */
    private const PERMANENT_INVALID_Q850 = [1, 22, 28];

    /** SIP response codes indicating a permanently invalid/unallocated destination. */
    private const PERMANENT_INVALID_SIP = [404, 410, 484, 604];

    /**
     * Sanitize raw Asterisk `HANGUPCAUSE(<chan>,tech)` string into a clean bounded SIP status
     * (e.g. "SIP 603 Decline" -> "603 Decline").
     */
    public static function parseSipCause(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9 ._-]/', ' ', trim($raw)) ?? '';
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? '';
        if ($clean === '') {
            return '';
        }
        if (preg_match('/^SIP\s+([1-6][0-9]{2}(?:\s+.+)?)$/i', $clean, $m) === 1) {
            $clean = trim($m[1]);
        } elseif (preg_match('/\b([1-6][0-9]{2}(?:\s+[A-Za-z][A-Za-z0-9 ._-]*)?)/', $clean, $m) === 1) {
            $clean = trim($m[1]);
        } else {
            return '';
        }
        return substr($clean, 0, 40);
    }

    /**
     * Extract numeric 3-digit SIP status code (e.g. 603, 486, 404), or 0 if absent.
     */
    public static function extractSipCodeNumber(string $sipCause): int
    {
        if (preg_match('/\b([1-6][0-9]{2})\b/', $sipCause, $m) === 1) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * RFC 3398 fallback SIP status string when Asterisk provides Q.850 HANGUPCAUSE
     * across a Local/ channel without a raw tech cause string.
     */
    public static function defaultSipForQ850(int $hangupCause, string $dialStatus = ''): string
    {
        $mapped = match ($hangupCause) {
            1 => '404 Not Found',
            2, 3 => '404 Not Found',
            16 => '200 OK',
            17 => '486 Busy Here',
            18 => '408 Request Timeout',
            19 => '480 Temporarily Unavailable',
            20 => '480 Temporarily Unavailable',
            21 => '603 Decline',
            22 => '410 Gone',
            27 => '502 Bad Gateway',
            28 => '484 Address Incomplete',
            34, 38, 41, 42 => '503 Service Unavailable',
            102 => '504 Server Time-out',
            default => '',
        };
        if ($mapped !== '') {
            return $mapped;
        }
        return match (strtoupper(trim($dialStatus))) {
            'ANSWER' => '200 OK',
            'BUSY' => '486 Busy Here',
            'NOANSWER', 'CANCEL' => '480 Temporarily Unavailable',
            'CONGESTION' => '503 Service Unavailable',
            'CHANUNAVAIL' => '503 Service Unavailable',
            default => '',
        };
    }

    /**
     * Human-readable ITU-T Q.850 hangup cause label.
     */
    public static function q850Label(int $cause, bool $isTr = false): string
    {
        if ($cause <= 0) {
            return '';
        }
        $map = $isTr ? [
            1 => 'Geçersiz / Tahsis Edilmemiş Numara',
            2 => 'Ağ Yönlendirmesi Yok',
            3 => 'Hedefe Yönlendirme Yok',
            16 => 'Normal Kapanma',
            17 => 'Hat Meşgul',
            18 => 'Yanıt Vermiyor',
            19 => 'Cevap Yok',
            20 => 'Abone Ulaşılamıyor / Kapalı',
            21 => 'Meşgule Atıldı (Red)',
            22 => 'Numara Değişmiş',
            27 => 'Hedef Hizmet Dışı',
            28 => 'Hatalı Numara Formatı',
            31 => 'Normal',
            34 => 'Hat / Trunk Yoğun',
            38 => 'Şebeke Hizmet Dışı',
            41 => 'Geçici Hata',
            42 => 'Santral Yoğun',
            102 => 'Zaman Aşımı',
        ] : [
            1 => 'Unallocated Number',
            2 => 'No Route to Network',
            3 => 'No Route to Destination',
            16 => 'Normal Clearing',
            17 => 'User Busy',
            18 => 'No User Responding',
            19 => 'No Answer',
            20 => 'Subscriber Absent',
            21 => 'Call Rejected',
            22 => 'Number Changed',
            27 => 'Destination Out of Order',
            28 => 'Invalid Number Format',
            31 => 'Normal Unspecified',
            34 => 'Circuit Congestion',
            38 => 'Network Out of Order',
            41 => 'Temporary Failure',
            42 => 'Switching Congestion',
            102 => 'Timer Expiry',
        ];
        return isset($map[$cause]) ? ($cause . ' (' . $map[$cause] . ')') : (string) $cause;
    }

    /**
     * Classify an outbound dial failure using DIALSTATUS, Q.850 HANGUPCAUSE, and SIP tech cause.
     *
     * Distinguishes:
     *  - REJECTED (SIP 603/607/608 or Q.850 21) vs BUSY (SIP 486/600 or Q.850 17)
     *  - INVALID_NUMBER (SIP 404/410/484/604 or Q.850 1/22/28) -> permanent=true (skip retries)
     *  - NOANSWER (SIP 408/480/487 or Q.850 18/19/20/102)
     *  - CONGESTION / CHANUNAVAIL
     *
     * @return array{result: string, permanent: bool, category: string, sip_code: string, hangup_cause: int}
     */
    public static function classifyDialFailure(string $dialStatus, int $hangupCause = 0, string $rawSipCause = ''): array
    {
        $ds = strtoupper(trim($dialStatus));
        $hc = max(0, min(255, $hangupCause));
        $sipClean = self::parseSipCause($rawSipCause);
        if ($sipClean === '') {
            $sipClean = self::defaultSipForQ850($hc, $ds);
        }
        $sipNum = self::extractSipCodeNumber($sipClean);

        // 1. Permanently invalid / unallocated / changed number -> never burn retries
        if (in_array($sipNum, self::PERMANENT_INVALID_SIP, true) || in_array($hc, self::PERMANENT_INVALID_Q850, true)) {
            return [
                'result' => 'INVALID_NUMBER',
                'permanent' => true,
                'category' => 'invalid',
                'sip_code' => $sipClean !== '' ? $sipClean : '404 Not Found',
                'hangup_cause' => $hc > 0 ? $hc : 1,
            ];
        }

        // 2. Actively rejected by callee (603 Decline / Q.850 21) — distinct from line busy (486 / 17)
        if (in_array($sipNum, [603, 607, 608], true) || $hc === 21) {
            return [
                'result' => 'REJECTED',
                'permanent' => false,
                'category' => 'rejected',
                'sip_code' => $sipClean !== '' ? $sipClean : '603 Decline',
                'hangup_cause' => $hc > 0 ? $hc : 21,
            ];
        }

        // 3. Line busy (486 Busy Here / 600 Busy Everywhere / Q.850 17 / DIALSTATUS=BUSY)
        if (in_array($sipNum, [486, 600], true) || $hc === 17 || $ds === 'BUSY') {
            return [
                'result' => 'BUSY',
                'permanent' => false,
                'category' => 'busy',
                'sip_code' => $sipClean !== '' ? $sipClean : '486 Busy Here',
                'hangup_cause' => $hc > 0 ? $hc : 17,
            ];
        }

        // 4. No answer / timeout / subscriber temporarily absent
        if (in_array($sipNum, [408, 480, 487], true) || in_array($hc, [18, 19, 20, 102], true) || in_array($ds, ['NOANSWER', 'CANCEL'], true)) {
            return [
                'result' => 'NOANSWER',
                'permanent' => false,
                'category' => 'noanswer',
                'sip_code' => $sipClean !== '' ? $sipClean : '480 Temporarily Unavailable',
                'hangup_cause' => $hc > 0 ? $hc : 19,
            ];
        }

        // 5. Trunk / circuit congestion
        if (in_array($sipNum, [500, 502, 503, 504], true) || in_array($hc, [27, 34, 38, 41, 42], true) || $ds === 'CONGESTION') {
            return [
                'result' => 'CONGESTION',
                'permanent' => false,
                'category' => 'invalid',
                'sip_code' => $sipClean !== '' ? $sipClean : '503 Service Unavailable',
                'hangup_cause' => $hc > 0 ? $hc : 34,
            ];
        }

        // 6. Channel unavailable or other unknown failure
        $fallbackResult = $ds !== '' ? substr($ds, 0, 32) : 'NOANSWER';
        return [
            'result' => $fallbackResult,
            'permanent' => false,
            'category' => $fallbackResult === 'NOANSWER' ? 'noanswer' : 'invalid',
            'sip_code' => $sipClean,
            'hangup_cause' => $hc,
        ];
    }

    /**
     * Map any `plg_autodial_numbers` row into exactly one UI/CSV filter category.
     *
     * Categories: answered, machine, noanswer, rejected, busy, invalid, dnc, dialing, review, pending
     *
     * @param array<string, mixed> $row
     */
    public static function outcomeCategory(array $row): string
    {
        $st = strtolower(trim((string) ($row['status'] ?? 'pending')));
        $res = strtoupper(trim((string) ($row['call_result'] ?? '')));
        $amd = strtoupper(trim((string) ($row['amd_status'] ?? '')));
        $hc = (int) ($row['hangup_cause'] ?? 0);
        $sipNum = self::extractSipCodeNumber((string) ($row['sip_code'] ?? ''));

        if ($st === 'dnc' || in_array($res, ['DNC', 'DNC_OPTOUT'], true)) {
            return 'dnc';
        }
        if ($st === 'dialing') {
            return 'dialing';
        }
        if ($st === 'review' || $st === 'reviewed') {
            return 'review';
        }
        if ($amd === 'MACHINE' || in_array($res, ['MACHINE_HANGUP', 'MACHINE_MSG'], true)) {
            return 'machine';
        }
        if ($st === 'completed' || $st === 'answered') {
            return 'answered';
        }
        if ($res === 'REJECTED' || $hc === 21 || in_array($sipNum, [603, 607, 608], true)) {
            return 'rejected';
        }
        if ($res === 'BUSY' || $hc === 17 || in_array($sipNum, [486, 600], true)) {
            return 'busy';
        }
        if ($res === 'NOANSWER' || $res === 'CANCEL' || in_array($hc, [18, 19, 20, 102], true)) {
            return 'noanswer';
        }
        if ($res === 'INVALID_NUMBER'
            || in_array($hc, self::PERMANENT_INVALID_Q850, true)
            || in_array($sipNum, self::PERMANENT_INVALID_SIP, true)
            || in_array($res, ['CHANUNAVAIL', 'CONGESTION', 'ORIGINATE_FAILED', 'AMI_UNAVAILABLE', 'FAILED'], true)
            || $st === 'failed') {
            return 'invalid';
        }
        return 'pending';
    }
}
