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
                  WHERE is_active = 1 AND extension IS NOT NULL AND extension <> ''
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

    /** Evaluate an existing AiPBX `pbx_time_conditions` record at current wall time. */
    private static function evaluatePbxTimeCondition(int $tcId): bool
    {
        if ($tcId <= 0) {
            return false;
        }
        try {
            $st = getDB()->prepare('SELECT * FROM pbx_time_conditions WHERE id = ? AND is_active = 1 LIMIT 1');
            $st->execute([$tcId]);
            $tc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$tc) {
                return false;
            }
            $override = (string) ($tc['manual_override'] ?? 'auto');
            if ($override === 'force_match') {
                return true;
            }
            if ($override === 'force_nomatch') {
                return false;
            }
            $now = time();
            $hhmm = date('H:i', $now);
            $dow = strtolower(date('D', $now)); // mon..sun
            $dowMap = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];
            $dowNum = $dowMap[$dow] ?? 1;
            $dom = (int) date('j', $now);
            $mon = strtolower(date('M', $now));

            $rules = json_decode((string) ($tc['rules_json'] ?? ''), true);
            if (!is_array($rules) || $rules === []) {
                // Legacy single-rule columns fallback
                $rules = [[
                    'time_start' => $tc['time_start'] ?? '09:00',
                    'time_end' => $tc['time_end'] ?? '18:00',
                    'dow' => $tc['day_of_week'] ?? 'mon-fri',
                ]];
            }
            foreach ($rules as $r) {
                if (!is_array($r)) {
                    continue;
                }
                if (self::ruleMatchesNow($r, $hhmm, $dowNum, $dom, $mon, $dowMap)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }
        return false;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, int> $dowMap
     */
    private static function ruleMatchesNow(array $r, string $hhmm, int $dowNum, int $dom, string $mon, array $dowMap): bool
    {
        $ts = trim((string) ($r['time_start'] ?? '00:00'));
        $te = trim((string) ($r['time_end'] ?? '23:59'));
        if ($ts !== '' && $te !== '') {
            $inTime = $ts <= $te
                ? ($hhmm >= $ts && $hhmm <= $te)
                : ($hhmm >= $ts || $hhmm <= $te);
            if (!$inTime) {
                return false;
            }
        }
        $dowSpec = strtolower(trim((string) ($r['dow'] ?? $r['days'] ?? '*')));
        if ($dowSpec !== '' && $dowSpec !== '*') {
            $okDow = false;
            foreach (explode(',', $dowSpec) as $part) {
                $part = trim($part);
                if (str_contains($part, '-')) {
                    [$a, $b] = explode('-', $part, 2);
                    $ai = $dowMap[trim($a)] ?? (int) $a;
                    $bi = $dowMap[trim($b)] ?? (int) $b;
                    if ($ai <= $bi ? ($dowNum >= $ai && $dowNum <= $bi) : ($dowNum >= $ai || $dowNum <= $bi)) {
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
        $domSpec = trim((string) ($r['dom'] ?? '*'));
        if ($domSpec !== '' && $domSpec !== '*') {
            $okDom = false;
            foreach (explode(',', $domSpec) as $part) {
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
        $monSpec = strtolower(trim((string) ($r['month'] ?? '*')));
        if ($monSpec !== '' && $monSpec !== '*' && !str_contains($monSpec, $mon)) {
            return false;
        }
        return true;
    }
}
