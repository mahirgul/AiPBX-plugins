<?php

declare(strict_types=1);

/**
 * Pure, stateless campaign scheduling, pacing, Caller ID rotation, DTMF validation,
 * disposition retry, and unreachable fallback policy helpers for Auto Dialer.
 *
 * Kept decoupled from PDO and Asterisk so all rules are deterministic and unit-testable.
 */
final class AutoDialerCampaignPolicy
{
    public const FALLBACK_CHANNELS = ['', 'webhook', 'sms', 'whatsapp'];

    /**
     * Normalize ISO-8601 weekday numbers (1=Mon .. 7=Sun) from an array or CSV string.
     *
     * @param mixed $raw
     */
    public static function normalizeDays(mixed $raw): string
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $valid = [];
        foreach ($items as $item) {
            $d = (int) trim((string) $item);
            if ($d >= 1 && $d <= 7) {
                $valid[$d] = $d;
            }
        }
        ksort($valid);
        return implode(',', $valid);
    }

    /**
     * Normalize 24-hour HH:MM time string or return empty string when unset/invalid.
     */
    public static function normalizeTime(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $raw) !== 1) {
            return '';
        }
        return $raw;
    }

    /**
     * Normalize YYYY-MM-DD calendar date or return empty string when unset/invalid.
     */
    public static function normalizeDate(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $raw, $m) !== 1) {
            return '';
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $raw;
    }

    /**
     * Evaluate whether the campaign is allowed to originate calls at `$now`.
     *
     * @param array<string, mixed> $ext
     */
    public static function isWithinSchedule(array $ext, ?\DateTimeInterface $now = null): bool
    {
        $now = $now ?? new \DateTimeImmutable('now');

        $startDate = self::normalizeDate((string) ($ext['schedule_start_date'] ?? ''));
        $endDate = self::normalizeDate((string) ($ext['schedule_end_date'] ?? ''));
        $today = $now->format('Y-m-d');
        if ($startDate !== '' && $today < $startDate) {
            return false;
        }
        if ($endDate !== '' && $today > $endDate) {
            return false;
        }

        $daysStr = self::normalizeDays($ext['schedule_days'] ?? '');
        if ($daysStr !== '') {
            $allowedDays = explode(',', $daysStr);
            if (!in_array($now->format('N'), $allowedDays, true)) {
                return false;
            }
        }

        $startTime = self::normalizeTime((string) ($ext['schedule_start_time'] ?? ''));
        $endTime = self::normalizeTime((string) ($ext['schedule_end_time'] ?? ''));
        if ($startTime !== '' || $endTime !== '') {
            $cur = $now->format('H:i');
            if ($startTime !== '' && $endTime !== '') {
                if ($startTime <= $endTime) {
                    if ($cur < $startTime || $cur > $endTime) {
                        return false;
                    }
                } else {
                    // Overnight window (e.g. 22:00 .. 06:00)
                    if ($cur < $startTime && $cur > $endTime) {
                        return false;
                    }
                }
            } elseif ($startTime !== '' && $cur < $startTime) {
                return false;
            } elseif ($endTime !== '' && $cur > $endTime) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a campaign defines any schedule restriction at all.
     *
     * @param array<string, mixed> $ext
     */
    public static function hasSchedule(array $ext): bool
    {
        return self::normalizeDays($ext['schedule_days'] ?? '') !== ''
            || self::normalizeTime((string) ($ext['schedule_start_time'] ?? '')) !== ''
            || self::normalizeTime((string) ($ext['schedule_end_time'] ?? '')) !== ''
            || self::normalizeDate((string) ($ext['schedule_start_date'] ?? '')) !== ''
            || self::normalizeDate((string) ($ext['schedule_end_date'] ?? '')) !== '';
    }

    /**
     * Compact human-readable schedule summary for campaign tables.
     *
     * @param array<string, mixed> $ext
     */
    public static function scheduleSummary(array $ext, bool $isTr = false): string
    {
        if (!self::hasSchedule($ext)) {
            return $isTr ? '7/24' : '24/7';
        }
        $dayNames = $isTr
            ? ['1' => 'Pzt', '2' => 'Sal', '3' => 'Çar', '4' => 'Per', '5' => 'Cum', '6' => 'Cmt', '7' => 'Paz']
            : ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];
        $parts = [];
        $daysStr = self::normalizeDays($ext['schedule_days'] ?? '');
        if ($daysStr !== '') {
            $labels = [];
            foreach (explode(',', $daysStr) as $d) {
                if (isset($dayNames[$d])) {
                    $labels[] = $dayNames[$d];
                }
            }
            $parts[] = implode(',', $labels);
        }
        $st = self::normalizeTime((string) ($ext['schedule_start_time'] ?? ''));
        $et = self::normalizeTime((string) ($ext['schedule_end_time'] ?? ''));
        if ($st !== '' || $et !== '') {
            $parts[] = ($st !== '' ? $st : '00:00') . '–' . ($et !== '' ? $et : '23:59');
        }
        $sd = self::normalizeDate((string) ($ext['schedule_start_date'] ?? ''));
        $ed = self::normalizeDate((string) ($ext['schedule_end_date'] ?? ''));
        if ($sd !== '' || $ed !== '') {
            $parts[] = ($sd !== '' ? $sd : '…') . '→' . ($ed !== '' ? $ed : '…');
        }
        return implode(' ', $parts);
    }

    /**
     * Parse a comma/semicolon/newline-separated Caller ID pool into sanitized unique numbers.
     *
     * @return list<string>
     */
    public static function parseCallerIdPool(string $raw): array
    {
        $tokens = preg_split('/[,;\r\n]+/', trim($raw)) ?: [];
        $out = [];
        foreach ($tokens as $tok) {
            $clean = preg_replace('/[^0-9+]/', '', $tok) ?? '';
            if (preg_match('/^\+?[0-9]{3,20}$/D', $clean) === 1 && !in_array($clean, $out, true)) {
                $out[] = $clean;
                if (count($out) >= 100) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Pick the outbound Caller ID for an attempt via round-robin over the pool,
     * falling back to campaign Caller ID and then global default Caller ID.
     *
     * @param list<string> $pool
     */
    public static function pickCallerId(array $pool, int $rotationIndex, string $campaignCid = '', string $defaultCid = ''): string
    {
        if ($pool !== []) {
            $idx = $rotationIndex >= 0 ? ($rotationIndex % count($pool)) : 0;
            return $pool[$idx];
        }
        $camp = preg_replace('/[^0-9+]/', '', trim($campaignCid)) ?? '';
        if (preg_match('/^\+?[0-9]{3,20}$/D', $camp) === 1) {
            return $camp;
        }
        $def = preg_replace('/[^0-9+]/', '', trim($defaultCid)) ?? '';
        if (preg_match('/^\+?[0-9]{3,20}$/D', $def) === 1) {
            return $def;
        }
        return '';
    }

    /**
     * Validate a single DTMF key (`0`-`9`, `*`, `#`) or empty string.
     */
    public static function normalizeDigit(string $raw): string
    {
        $raw = trim($raw);
        return preg_match('/^[0-9*#]$/D', $raw) === 1 ? $raw : '';
    }

    /**
     * Compute retry delay in seconds based on the dial disposition.
     *
     * @param array<string, mixed> $ext
     */
    public static function resolveRetryInterval(string $dialStatus, int $defaultSec, array $ext): int
    {
        $status = strtoupper(trim($dialStatus));
        $override = 0;
        if ($status === 'BUSY' || $status === 'REJECTED') {
            $override = (int) ($ext['retry_busy_sec'] ?? 0);
        } elseif ($status === 'NOANSWER') {
            $override = (int) ($ext['retry_noanswer_sec'] ?? 0);
        }
        $sec = $override > 0 ? $override : $defaultSec;
        return max(30, min(86400, $sec));
    }

    /**
     * Determine whether a finished call outcome counts as unreachable for fallback delivery.
     */
    public static function isUnreachableResult(string $callResult, string $status): bool
    {
        $res = strtoupper(trim($callResult));
        if (in_array($res, ['DNC', 'DNC_OPTOUT'], true) || strtolower(trim($status)) === 'dnc') {
            return false;
        }
        if (strtolower(trim($status)) === 'failed') {
            return true;
        }
        return in_array($res, ['NOANSWER', 'BUSY', 'REJECTED', 'INVALID_NUMBER', 'FAILED', 'CONGESTION', 'CHANUNAVAIL', 'MACHINE_HANGUP', 'ORIGINATE_FAILED'], true);
    }

    /**
     * Render a fallback message template replacing `{key}` tokens with plain values.
     *
     * @param array<string, string> $values
     */
    public static function renderFallbackTemplate(string $template, array $values): string
    {
        $tpl = trim($template);
        if ($tpl === '') {
            return '';
        }
        $replace = [];
        foreach ($values as $k => $v) {
            $replace['{' . $k . '}'] = $v;
        }
        return mb_substr(strtr($tpl, $replace), 0, 1000);
    }

    /**
     * Sanitize contact metadata before passing as an Asterisk AMI channel Variable.
     * Strips all CR/LF, quotes, dialplan metacharacters and expressions.
     */
    public static function sanitizeDialplanVar(string $raw, int $maxLen = 60): string
    {
        $clean = preg_replace('/[^A-Za-z0-9 ._+-]/', ' ', $raw) ?? '';
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? '';
        return substr($clean, 0, max(1, $maxLen));
    }
}
