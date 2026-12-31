<?php

declare(strict_types=1);

require_once __DIR__ . '/CoreBridge.php';
require_once __DIR__ . '/FlowSchema.php';
require_once __DIR__ . '/FlowLogic.php';
require_once __DIR__ . '/FlowHttpClient.php';
require_once __DIR__ . '/FlowTtsCache.php';

/**
 * Live Asterisk Loopback Runtime Handler (`/api/plugins/visual-ivr/exec`).
 *
 * Layer 3: Executes dynamic node operations during active Asterisk calls and returns
 * a compact pipe-delimited string (`status|KEY=VALUE|...`) consumed by `CUT()`.
 */
final class VisualIvrFlowRuntime
{
    /**
     * Dispatch one live node operation for an active Asterisk channel.
     *
     * @param array<string, mixed> $params POST/GET params from Asterisk CURL
     * @param array<string, mixed> $settings Plugin settings
     */
    public static function handleExec(array $params, array $settings): string
    {
        $flowId = (int) ($params['flow_id'] ?? 0);
        $verNum = (int) ($params['ver'] ?? 0);
        $nodeId = trim((string) ($params['node_id'] ?? ''));
        $op = trim((string) ($params['op'] ?? ''));

        if ($flowId <= 0 || $verNum <= 0 || $nodeId === '' || $op === '') {
            return 'error';
        }

        // Load the exact published version snapshot this call started on!
        $st = getDB()->prepare(
            'SELECT flow_json FROM plg_visual_ivr_versions WHERE flow_id = ? AND version_num = ? LIMIT 1'
        );
        $st->execute([$flowId, $verNum]);
        $rawJson = $st->fetchColumn();
        if (!is_string($rawJson) || $rawJson === '') {
            return 'error';
        }
        $flow = VisualIvrFlowSchema::normalize($rawJson);
        $node = null;
        foreach ($flow['nodes'] as $n) {
            if ((string) $n['id'] === $nodeId) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return 'error';
        }
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];

        // Extract channel flow variables (`v_<name>`).
        $vars = [];
        foreach ($params as $k => $v) {
            if (is_string($k) && str_starts_with($k, 'v_') && is_scalar($v)) {
                $vn = substr($k, 2);
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $vn) === 1) {
                    $vars[$vn] = (string) $v;
                }
            }
        }
        if (empty($vars['time'])) {
            $vars['time'] = date('H:i');
        }
        if (empty($vars['date'])) {
            $vars['date'] = date('Y-m-d');
        }
        if (empty($vars['lang'])) {
            $vars['lang'] = (string) ($settings['default_language'] ?? 'tr');
        }

        $defaultTimeoutMs = max(500, min(10000, (int) ($settings['api_default_timeout_ms'] ?? 3000)));
        $defaultVoice = trim((string) ($settings['default_tts_voice'] ?? ''));

        switch ($op) {
            case 'api':
                $res = VisualIvrHttpClient::execute($data, $vars, $defaultTimeoutMs);
                $kv = ['http_status' => (string) $res['status']];
                if ($res['ok']) {
                    foreach ($res['mapped'] as $mk => $mv) {
                        $kv[$mk] = $mv;
                    }
                    return self::encodeResult('success', $kv);
                }
                return self::encodeResult('error', $kv);

            case 'db_query':
                $qId = (int) ($data['savedQueryId'] ?? 0);
                $res = VisualIvrCoreBridge::runSavedQuery($qId, $vars);
                return self::encodeResult($res['status'], $res['vars']);

            case 'condition':
                $condOp = (string) ($data['op'] ?? '=');
                $varName = (string) ($data['variable'] ?? '');
                $left = VisualIvrFlowLogic::conditionLeft($vars, $varName, $condOp);
                $right = VisualIvrFlowLogic::expandTemplate((string) ($data['value'] ?? ''), $vars);
                $ok = VisualIvrFlowLogic::compare($left, $right, $condOp);
                return self::encodeResult($ok ? 'true' : 'false', []);

            case 'set_var':
                $varName = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($data['name'] ?? 'var')) ?: 'var';
                $val = VisualIvrFlowLogic::expandTemplate((string) ($data['value'] ?? ''), $vars);
                return self::encodeResult('ok', [$varName => $val]);

            case 'caller_id':
                $cidName = VisualIvrFlowLogic::expandTemplate((string) ($data['nameTemplate'] ?? ''), $vars);
                $cdrTag = VisualIvrFlowLogic::expandTemplate((string) ($data['cdrTag'] ?? ''), $vars);
                return self::encodeResult('ok', ['_cid_name' => $cidName, '_cdr_tag' => $cdrTag]);

            case 'tts':
                $rawText = (string) ($data['text'] ?? $data['prompt'] ?? '');
                $spoken = VisualIvrFlowLogic::expandTemplate($rawText, $vars);
                $lang = trim((string) ($data['language'] ?? '')) ?: (string) $vars['lang'];
                $voice = trim((string) ($data['voice'] ?? '')) ?: $defaultVoice;
                $files = VisualIvrTtsCache::synthesizeChunks($spoken, $lang, $voice);
                return self::encodeResult($files !== [] ? 'ok' : 'empty', ['_tts_files' => implode('&', $files)]);

            case 'directory':
                $digits = (string) ($vars['dir_input'] ?? '');
                $exts = self::loadActiveExtensions();
                $matched = VisualIvrFlowLogic::matchDirectoryExtension($exts, $digits);
                if ($matched !== null) {
                    return self::encodeResult('found', [
                        'directory_ext' => $matched['number'],
                        'directory_name' => $matched['name'],
                    ]);
                }
                return self::encodeResult('not_found', []);

            case 'schedule':
                $mode = (string) ($data['mode'] ?? 'pbx');
                if ($mode === 'inline') {
                    return self::encodeResult(VisualIvrFlowLogic::evaluateInlineSchedule($data), []);
                }
                $tcId = (int) ($data['timeConditionId'] ?? 0);
                return self::encodeResult(self::evaluatePbxTimeCondition($tcId) ? 'match' : 'nomatch', []);

            default:
                return 'error';
        }
    }

    /**
     * Encode `status|KEY=VALUE|...` stripping control chars / delimiters that could break Asterisk `CUT()`.
     *
     * @param array<string, string> $kv
     */
    public static function encodeResult(string $status, array $kv): string
    {
        $cleanStatus = preg_replace('/[^a-zA-Z0-9_-]/', '', $status) ?: 'error';
        $parts = [$cleanStatus];
        foreach ($kv as $k => $v) {
            $ck = preg_replace('/[^A-Za-z0-9_]/', '', (string) $k) ?? '';
            if ($ck === '') {
                continue;
            }
            $cv = preg_replace('/[\x00-\x1F\x7F|;]+/', ' ', (string) $v) ?? '';
            $cv = str_replace('"', "'", $cv);
            $parts[] = $ck . '=' . trim(mb_substr($cv, 0, 256, 'UTF-8'));
        }
        return implode('|', $parts);
    }

    /** @return list<array{number: string, name: string}> */
    public static function loadActiveExtensions(): array
    {
        try {
            $rows = getDB()->query(
                "SELECT extension, full_name FROM sys_users
                  WHERE is_active = 1 AND COALESCE(is_device, 0) = 0
                    AND extension IS NOT NULL AND extension <> ''
                    AND COALESCE(extension_type, 'sip') = 'sip'
                  ORDER BY extension ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $out[] = ['number' => (string) $r['extension'], 'name' => (string) $r['full_name']];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Evaluate an existing AiPBX `pbx_time_conditions` record at `$nowTs` (default: now). */
    public static function evaluatePbxTimeCondition(int $tcId, ?int $nowTs = null): bool
    {
        if ($tcId <= 0 || !function_exists('getDB')) {
            return false;
        }
        try {
            $db = getDB();
            $st = $db->prepare('SELECT * FROM pbx_time_conditions WHERE id = ? AND is_active = 1 LIMIT 1');
            $st->execute([$tcId]);
            $tc = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($tc)) {
                return false;
            }
            $tgIds = [];
            $decoded = json_decode((string) ($tc['rules_json'] ?? ''), true);
            if (is_array($decoded)) {
                foreach ($decoded as $er) {
                    if (is_array($er) && !empty($er['time_group_id'])) {
                        $tgIds[(int) $er['time_group_id']] = true;
                    }
                }
            }
            if ($tgIds === [] && (int) ($tc['time_group_id'] ?? 0) > 0) {
                $tgIds[(int) $tc['time_group_id']] = true;
            }

            $timeGroupsById = [];
            $holidayOverridesByGroupId = [];
            if ($tgIds !== []) {
                $idList = array_keys($tgIds);
                $in = implode(',', array_fill(0, count($idList), '?'));
                $tgSt = $db->prepare("SELECT * FROM pbx_time_groups WHERE id IN ({$in}) AND is_active = 1");
                $tgSt->execute($idList);
                foreach ($tgSt->fetchAll(PDO::FETCH_ASSOC) as $tg) {
                    $gid = (int) $tg['id'];
                    $timeGroupsById[$gid] = $tg;
                    if (!empty($tg['holiday_calendar_ids'])) {
                        if (!class_exists('HolidayCalendarService')) {
                            VisualIvrCoreBridge::load('services/HolidayCalendarService.php');
                        }
                        if (class_exists('HolidayCalendarService')) {
                            $holidayOverridesByGroupId[$gid] = HolidayCalendarService::overridesFor((string) $tg['holiday_calendar_ids']);
                        }
                    }
                }
            }
            return self::evaluatePbxTimeConditionRecord($tc, $timeGroupsById, $holidayOverridesByGroupId, $nowTs);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Pure evaluator matching core `SyncTimeConditions` semantics:
     * `override_mode` (`force_open` / `force_closed`) -> `timezone` ->
     * open make-up workdays > closed holidays > `pbx_time_groups` weekday/date/time masks.
     *
     * @param array<string, mixed> $tc
     * @param array<int, array<string, mixed>> $timeGroupsById
     * @param array<int, array{closed?: list<string>, open?: list<string>}> $holidayOverridesByGroupId
     */
    public static function evaluatePbxTimeConditionRecord(
        array $tc,
        array $timeGroupsById,
        array $holidayOverridesByGroupId = [],
        ?int $nowTs = null
    ): bool {
        $override = strtolower(trim((string) ($tc['override_mode'] ?? $tc['manual_override'] ?? 'auto')));
        if ($override === 'force_open' || $override === 'force_match') {
            return true;
        }
        if ($override === 'force_closed' || $override === 'force_nomatch') {
            return false;
        }

        $tz = trim((string) ($tc['timezone'] ?? ''));
        if ($tz === '' || !in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = date_default_timezone_get() ?: 'UTC';
        }
        $dt = (new \DateTimeImmutable('@' . ($nowTs ?? time())))->setTimezone(new \DateTimeZone($tz));
        $today = $dt->format('Y-m-d');
        $hhmm = $dt->format('H:i');
        $dowNum = (int) $dt->format('N'); // 1 (Mon) .. 7 (Sun)
        $dom = (int) $dt->format('j');    // 1 .. 31
        $monNum = (int) $dt->format('n'); // 1 .. 12

        $ruleGroupIds = [];
        $decoded = json_decode((string) ($tc['rules_json'] ?? ''), true);
        if (is_array($decoded)) {
            foreach ($decoded as $er) {
                if (is_array($er) && !empty($er['time_group_id'])) {
                    $ruleGroupIds[] = (int) $er['time_group_id'];
                }
            }
        }
        if ($ruleGroupIds === [] && (int) ($tc['time_group_id'] ?? 0) > 0) {
            $ruleGroupIds[] = (int) $tc['time_group_id'];
        }
        if ($ruleGroupIds === []) {
            return false;
        }

        $resolved = [];
        $globalClosed = [];
        $globalOpen = [];
        foreach ($ruleGroupIds as $gid) {
            $tg = $timeGroupsById[$gid] ?? null;
            if (!is_array($tg)) {
                continue;
            }
            $tStart = substr(trim((string) ($tg['time_start'] ?? '08:30:00')), 0, 5);
            $tEnd = substr(trim((string) ($tg['time_end'] ?? '17:30:00')), 0, 5);
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $tStart) !== 1) {
                $tStart = '08:30';
            }
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $tEnd) !== 1) {
                $tEnd = '17:30';
            }

            $ruleClosed = [];
            $ruleOpen = [];
            foreach ((array) json_decode((string) ($tg['holidays_json'] ?? '[]'), true) as $h) {
                $h = trim((string) $h);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $h) === 1) {
                    $ruleClosed[$h] = true;
                }
            }
            $ov = $holidayOverridesByGroupId[$gid] ?? [];
            foreach ((array) ($ov['closed'] ?? []) as $h) {
                $h = trim((string) $h);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $h) === 1) {
                    $ruleClosed[$h] = true;
                }
            }
            foreach ((array) ($ov['open'] ?? []) as $od) {
                $od = trim((string) $od);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $od) === 1) {
                    $ruleOpen[$od] = true;
                    $globalOpen[$od] = true;
                }
            }
            foreach (array_keys($ruleOpen) as $od) {
                unset($ruleClosed[$od]);
            }
            foreach (array_keys($ruleClosed) as $h) {
                $globalClosed[$h] = true;
            }

            $resolved[] = [
                'start' => $tStart,
                'end' => $tEnd,
                'days_of_week' => (string) ($tg['days_of_week'] ?? '1,2,3,4,5'),
                'days_of_month' => (string) ($tg['days_of_month'] ?? ''),
                'months' => (string) ($tg['months'] ?? ''),
                'closed' => $ruleClosed,
                'open' => $ruleOpen,
            ];
        }
        if ($resolved === []) {
            return false;
        }

        // Priority: open make-up workday > closed holiday > standard weekday/date mask.
        if (isset($globalOpen[$today])) {
            foreach ($resolved as $r) {
                if (isset($r['open'][$today])) {
                    if (self::inTimeRange($hhmm, $r['start'], $r['end'])) {
                        return true;
                    }
                } elseif (!isset($r['closed'][$today])) {
                    if (self::timeGroupMatches($r, $hhmm, $dowNum, $dom, $monNum)) {
                        return true;
                    }
                }
            }
            return false;
        }

        $effectiveHolidays = array_diff_key($globalClosed, $globalOpen);
        if (isset($effectiveHolidays[$today])) {
            return false;
        }

        foreach ($resolved as $r) {
            if (self::timeGroupMatches($r, $hhmm, $dowNum, $dom, $monNum)) {
                return true;
            }
        }
        return false;
    }

    private static function inTimeRange(string $hhmm, string $start, string $end): bool
    {
        return $start <= $end
            ? ($hhmm >= $start && $hhmm <= $end)
            : ($hhmm >= $start || $hhmm <= $end);
    }

    /** @param array{start: string, end: string, days_of_week: string, days_of_month: string, months: string} $r */
    private static function timeGroupMatches(array $r, string $hhmm, int $dowNum, int $dom, int $monNum): bool
    {
        if (!self::inTimeRange($hhmm, $r['start'], $r['end'])) {
            return false;
        }
        $dowMap = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];
        $dowSpec = strtolower(trim($r['days_of_week']));
        if ($dowSpec !== '' && $dowSpec !== '*') {
            $okDow = false;
            foreach (preg_split('/[,&]/', $dowSpec) ?: [] as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                if (str_contains($part, '-')) {
                    [$a, $b] = explode('-', $part, 2);
                    $ai = $dowMap[trim($a)] ?? (int) $a;
                    $bi = $dowMap[trim($b)] ?? (int) $b;
                    if ($ai >= 1 && $bi >= 1 && ($ai <= $bi ? ($dowNum >= $ai && $dowNum <= $bi) : ($dowNum >= $ai || $dowNum <= $bi))) {
                        $okDow = true;
                    }
                } else {
                    $pi = $dowMap[$part] ?? (int) $part;
                    if ($pi === $dowNum) {
                        $okDow = true;
                    }
                }
            }
            if (!$okDow) {
                return false;
            }
        }
        $domSpec = trim($r['days_of_month']);
        if ($domSpec !== '' && $domSpec !== '*') {
            $okDom = false;
            foreach (preg_split('/[,&]/', $domSpec) ?: [] as $part) {
                $part = trim($part);
                if (str_contains($part, '-')) {
                    [$a, $b] = explode('-', $part, 2);
                    if ($dom >= (int) $a && $dom <= (int) $b) {
                        $okDom = true;
                    }
                } elseif ((int) $part === $dom) {
                    $okDom = true;
                }
            }
            if (!$okDom) {
                return false;
            }
        }
        $monMap = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $monSpec = strtolower(trim($r['months']));
        if ($monSpec !== '' && $monSpec !== '*') {
            $okMon = false;
            foreach (preg_split('/[,&]/', $monSpec) ?: [] as $part) {
                $part = trim($part);
                if (str_contains($part, '-')) {
                    [$a, $b] = explode('-', $part, 2);
                    $ai = $monMap[trim($a)] ?? (int) $a;
                    $bi = $monMap[trim($b)] ?? (int) $b;
                    if ($ai >= 1 && $bi >= 1 && ($ai <= $bi ? ($monNum >= $ai && $monNum <= $bi) : ($monNum >= $ai || $monNum <= $bi))) {
                        $okMon = true;
                    }
                } else {
                    $pi = $monMap[$part] ?? (int) $part;
                    if ($pi === $monNum) {
                        $okMon = true;
                    }
                }
            }
            if (!$okMon) {
                return false;
            }
        }
        return true;
    }
}
