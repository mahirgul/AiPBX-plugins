<?php

declare(strict_types=1);

require_once __DIR__ . '/FlowSchema.php';
require_once __DIR__ . '/FlowLogic.php';
require_once __DIR__ . '/FlowHttpClient.php';

/**
 * Step-by-Step Visual IVR Call Simulator (Dry-Run Engine).
 *
 * Layer 3: Runs a draft or published FlowJson with caller, DID, custom date/time,
 * DTMF sequence, and optional mock API/DB JSON (or executes real HTTP requests
 * using encrypted Secrets) and returns a visual playback trace for the canvas.
 */
final class VisualIvrFlowSimulator
{
    public const DEFAULT_MAX_STEPS = 300;

    /**
     * @param array<string, mixed> $flow
     * @param array{
     *   caller?: string,
     *   did?: string,
     *   time?: string,
     *   language?: string,
     *   scheduleOverride?: string,
     *   dtmfSequence?: list<string>,
     *   mockApiResponses?: array<string, mixed>,
     *   subflowLoader?: callable(int): ?array<string, mixed>,
     *   directoryExtensions?: list<array{number: string, name: string}>,
     *   maxSteps?: int,
     *   defaultTimeoutMs?: int
     * } $input
     * @return array{
     *   ok: bool,
     *   steps: list<array{step: int, nodeId: string, type: string, label: string, handle: string, edgeId: string, message: string, variables: array<string, mixed>}>,
     *   visitedNodes: list<string>,
     *   visitedEdges: list<string>,
     *   finalVariables: array<string, mixed>,
     *   terminatedReason: string
     * }
     */
    public static function simulate(array $flow, array $input = []): array
    {
        $norm = VisualIvrFlowSchema::normalize($flow);
        $nodes = $norm['nodes'];
        $start = null;
        foreach ($nodes as $n) {
            if ($n['type'] === 'start') {
                $start = $n;
                break;
            }
        }
        if ($start === null) {
            return [
                'ok' => false,
                'steps' => [],
                'visitedNodes' => [],
                'visitedEdges' => [],
                'finalVariables' => [],
                'terminatedReason' => 'Missing start node',
            ];
        }

        $simTs = time();
        $customTime = trim((string) ($input['time'] ?? ''));
        if ($customTime !== '') {
            $parsed = strtotime($customTime);
            if ($parsed !== false) {
                $simTs = $parsed;
            }
        }

        $vars = is_array($input['_initialVars'] ?? null) ? $input['_initialVars'] : [
            'caller' => (string) ($input['caller'] ?? '05551234567'),
            'did'    => (string) ($input['did'] ?? '8501234567'),
            'time'   => date('H:i', $simTs),
            'date'   => date('Y-m-d', $simTs),
            'lang'   => (string) ($input['language'] ?? 'tr'),
        ];

        $dtmfSeq = array_values(array_map('strval', is_array($input['dtmfSequence'] ?? null) ? $input['dtmfSequence'] : []));
        $mockApi = is_array($input['mockApiResponses'] ?? null) ? $input['mockApiResponses'] : [];
        $maxSteps = max(20, min(1000, (int) ($input['maxSteps'] ?? self::DEFAULT_MAX_STEPS)));
        $defaultTimeoutMs = (int) ($input['defaultTimeoutMs'] ?? 3000);
        $scheduleOverride = strtolower(trim((string) ($input['scheduleOverride'] ?? 'auto')));
        $dtmfIdx = 0;

        $steps = [];
        $visitedNodes = [];
        $visitedEdges = [];
        $terminatedReason = 'completed';

        $node = $start;
        $stepNum = 0;

        while ($node !== null) {
            $stepNum++;
            if ($stepNum > $maxSteps) {
                $terminatedReason = "Max step limit ({$maxSteps}) reached";
                break;
            }

            $nid = (string) $node['id'];
            $type = (string) $node['type'];
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $label = trim((string) ($data['label'] ?? '')) ?: $type;
            $handle = 'next';
            $message = '';
            $isTerminal = false;

            switch ($type) {
                case 'start':
                    $message = "Call entered from {$vars['caller']} → DID {$vars['did']}";
                    break;

                case 'announce':
                    $mode = (string) ($data['promptMode'] ?? 'sound');
                    if ($mode === 'sound' && trim((string) ($data['soundFile'] ?? '')) !== '') {
                        $message = 'Play audio: ' . (string) $data['soundFile'];
                    } else {
                        $spoken = VisualIvrFlowLogic::expandTemplate((string) ($data['text'] ?? ''), $vars);
                        $chunks = count(VisualIvrFlowLogic::splitSpeech($spoken));
                        $message = "Announce ({$chunks} chunk): \"{$spoken}\"";
                    }
                    break;

                case 'tts':
                    $spoken = VisualIvrFlowLogic::expandTemplate((string) ($data['text'] ?? ''), $vars);
                    $chunks = count(VisualIvrFlowLogic::splitSpeech($spoken));
                    $message = "TTS ({$chunks} chunk): \"{$spoken}\"";
                    break;

                case 'menu':
                    $retries = (int) ($data['retries'] ?? 2);
                    $res = VisualIvrFlowLogic::resolveMenuDigit($norm, $nid, $dtmfSeq, $dtmfIdx, $retries);
                    $dtmfIdx = $res['nextIdx'];
                    $handle = $res['handle'];
                    $vars['dtmf'] = $handle;
                    $message = "Menu input → {$handle}";
                    break;

                case 'get_key':
                    $varName = trim((string) ($data['name'] ?? 'digits')) ?: 'digits';
                    $minD = max(0, (int) ($data['minDigits'] ?? 1));
                    $maxD = max(1, (int) ($data['maxDigits'] ?? 4));
                    $raw = $dtmfSeq[$dtmfIdx] ?? null;
                    if ($raw !== null) {
                        $dtmfIdx++;
                    }
                    $clean = ($raw !== null && $raw !== 'timeout' && $raw !== 'invalid')
                        ? substr((string) (preg_replace('/[^0-9*]/', '', $raw) ?? ''), 0, $maxD)
                        : '';
                    if (strlen($clean) < $minD) {
                        $handle = 'timeout';
                        $vars[$varName] = $clean;
                        $vars['dtmf'] = '';
                        $message = "Get Key \${$varName} timed out (got " . strlen($clean) . "/{$minD} digits)";
                    } else {
                        $handle = 'next';
                        $vars[$varName] = $clean;
                        $vars['dtmf'] = $clean;
                        $message = "Get Key \${$varName} = \"{$clean}\"";
                    }
                    break;

                case 'api':
                    $url = VisualIvrFlowLogic::expandTemplate((string) ($data['url'] ?? ''), $vars, true);
                    if (array_key_exists($nid, $mockApi)) {
                        $mockVal = $mockApi[$nid];
                        if (is_array($mockVal) && isset($mockVal['_error'])) {
                            $handle = 'error';
                            $vars['http_status'] = (int) ($mockVal['_status'] ?? 500);
                            $message = "API mock error ({$vars['http_status']}): {$mockVal['_error']}";
                        } else {
                            $vars['http_status'] = 200;
                            $mappings = is_array($data['mappings'] ?? null) ? $data['mappings'] : [];
                            if ($mappings !== [] && is_array($mockVal)) {
                                // Support both direct var overrides ({"tier":"VIP"}) and raw JSON payloads matching JSONPath.
                                foreach ($mappings as $m) {
                                    $vn = trim((string) ($m['var'] ?? ''));
                                    $path = trim((string) ($m['path'] ?? ''));
                                    if ($vn === '') {
                                        continue;
                                    }
                                    $extracted = VisualIvrFlowLogic::jsonPath($mockVal, $path);
                                    if ($extracted === '' && array_key_exists($vn, $mockVal) && is_scalar($mockVal[$vn])) {
                                        $extracted = (string) $mockVal[$vn];
                                    }
                                    $vars[$vn] = $extracted;
                                }
                            } elseif (is_array($mockVal)) {
                                foreach ($mockVal as $mk => $mv) {
                                    if (is_scalar($mv)) {
                                        $vars[(string) $mk] = (string) $mv;
                                    }
                                }
                            }
                            $handle = 'success';
                            $message = "API mock 200 {$url}";
                        }
                    } else {
                        $res = VisualIvrHttpClient::execute($data, $vars, $defaultTimeoutMs);
                        $vars['http_status'] = $res['status'];
                        if ($res['ok']) {
                            foreach ($res['mapped'] as $mk => $mv) {
                                $vars[$mk] = $mv;
                            }
                            $handle = 'success';
                            $message = "API {$res['status']} ({$res['ms']} ms) {$url}";
                        } else {
                            $handle = 'error';
                            $message = "API error ({$res['error']}) {$url}";
                        }
                    }
                    break;

                case 'db_query':
                    $qId = (int) ($data['savedQueryId'] ?? 0);
                    if (array_key_exists($nid, $mockApi) && is_array($mockApi[$nid])) {
                        $mockVal = $mockApi[$nid];
                        if (!empty($mockVal['_error'])) {
                            $handle = 'error';
                            $message = "DB mock error: {$mockVal['_error']}";
                        } elseif ($mockVal === []) {
                            $handle = 'not_found';
                            $message = "DB Query #{$qId} mock → not_found";
                        } else {
                            foreach ($mockVal as $mk => $mv) {
                                if (is_scalar($mv)) {
                                    $vars[(string) $mk] = (string) $mv;
                                }
                            }
                            $handle = 'found';
                            $message = "DB Query #{$qId} mock → found";
                        }
                    } else {
                        $dbRes = self::runSavedQuery($qId, $vars);
                        $handle = $dbRes['status'];
                        foreach ($dbRes['vars'] as $dk => $dv) {
                            $vars[$dk] = $dv;
                        }
                        $message = "DB Query #{$qId} → {$handle}" . ($dbRes['error'] !== '' ? " ({$dbRes['error']})" : '');
                    }
                    break;

                case 'condition':
                    $op = (string) ($data['op'] ?? '=');
                    $varName = (string) ($data['variable'] ?? '');
                    $left = VisualIvrFlowLogic::conditionLeft($vars, $varName, $op);
                    $right = VisualIvrFlowLogic::expandTemplate((string) ($data['value'] ?? ''), $vars);
                    $ok = VisualIvrFlowLogic::compare($left, $right, $op);
                    $handle = $ok ? 'true' : 'false';
                    $message = "If \"{$left}\" {$op} \"{$right}\" → {$handle}";
                    break;

                case 'set_var':
                    $varName = trim((string) ($data['name'] ?? 'var')) ?: 'var';
                    $val = VisualIvrFlowLogic::expandTemplate((string) ($data['value'] ?? ''), $vars);
                    $vars[$varName] = $val;
                    $message = "Set \${$varName} = \"{$val}\"";
                    break;

                case 'caller_id':
                    $cidName = VisualIvrFlowLogic::expandTemplate((string) ($data['nameTemplate'] ?? ''), $vars);
                    $cdrTag = VisualIvrFlowLogic::expandTemplate((string) ($data['cdrTag'] ?? ''), $vars);
                    if ($cidName !== '') {
                        $vars['caller_name'] = $cidName;
                    }
                    if ($cdrTag !== '') {
                        $vars['cdr_tag'] = $cdrTag;
                    }
                    $message = 'CallerID' . ($cidName !== '' ? " name=\"{$cidName}\"" : '') . ($cdrTag !== '' ? " tag=\"{$cdrTag}\"" : '');
                    break;

                case 'wait':
                    $sec = max(1, min(VisualIvrFlowSchema::MAX_WAIT_SECONDS, (int) ($data['seconds'] ?? 5)));
                    $moh = trim((string) ($data['moh'] ?? ''));
                    $message = "Wait {$sec}s" . ($moh !== '' ? " (MOH: {$moh})" : ' (silence)');
                    break;

                case 'language':
                    $newLang = preg_replace('/[^a-zA-Z_-]/', '', (string) ($data['language'] ?? 'tr')) ?: 'tr';
                    $vars['lang'] = $newLang;
                    $message = "Language → {$newLang}";
                    break;

                case 'time_condition':
                    $mode = (string) ($data['mode'] ?? 'pbx');
                    if ($mode === 'inline') {
                        $handle = in_array($scheduleOverride, ['open', 'lunch', 'closed', 'holiday'], true)
                            ? $scheduleOverride
                            : VisualIvrFlowLogic::evaluateInlineSchedule($data, $simTs);
                        $message = "Schedule (inline @ {$vars['date']} {$vars['time']}) → {$handle}";
                    } else {
                        $tcId = (int) ($data['timeConditionId'] ?? 0);
                        if ($scheduleOverride === 'open' || $scheduleOverride === 'match') {
                            $handle = 'match';
                        } elseif (in_array($scheduleOverride, ['closed', 'lunch', 'holiday', 'nomatch'], true)) {
                            $handle = 'nomatch';
                        } else {
                            $handle = 'match';
                        }
                        $message = "Time Condition #{$tcId} → {$handle}";
                    }
                    break;

                case 'directory':
                    $raw = $dtmfSeq[$dtmfIdx] ?? '';
                    if ($raw !== '') {
                        $dtmfIdx++;
                    }
                    $exts = is_array($input['directoryExtensions'] ?? null) ? $input['directoryExtensions'] : [];
                    $matched = ($raw !== '' && $raw !== 'timeout')
                        ? ($exts !== [] ? VisualIvrFlowLogic::matchDirectoryExtension($exts, $raw) : ['number' => $raw, 'name' => "Ext {$raw}"])
                        : null;
                    if ($matched !== null) {
                        $handle = 'found';
                        $vars['directory_ext'] = $matched['number'];
                        $vars['directory_name'] = $matched['name'];
                        $message = "Directory \"{$raw}\" → found {$matched['number']} ({$matched['name']})";
                    } else {
                        $handle = 'not_found';
                        $message = "Directory \"{$raw}\" → not_found";
                    }
                    break;

                case 'subflow':
                    $targetId = (int) ($data['flowId'] ?? 0);
                    $depth = (int) ($input['_depth'] ?? 1);
                    $loader = $input['subflowLoader'] ?? null;
                    $handle = 'return';
                    if ($targetId > 0 && is_callable($loader) && $depth < VisualIvrFlowSchema::MAX_SUBFLOW_DEPTH) {
                        $subFlow = $loader($targetId);
                        if (is_array($subFlow)) {
                            $subRes = self::simulate($subFlow, array_merge($input, [
                                '_depth' => $depth + 1,
                                '_initialVars' => $vars,
                                'dtmfSequence' => array_slice($dtmfSeq, $dtmfIdx),
                            ]));
                            $vars = $subRes['finalVariables'] ?: $vars;
                            $message = "Subflow #{$targetId} (" . count($subRes['steps']) . " steps) → return";
                            break;
                        }
                    }
                    $message = "Subflow #{$targetId} → return";
                    break;

                case 'transfer':
                    $dt = (string) ($data['destType'] ?? 'extension');
                    $di = VisualIvrFlowLogic::expandTemplate((string) ($data['destId'] ?? ''), $vars);
                    $message = "Transfer → {$dt}:{$di}";
                    $isTerminal = true;
                    break;

                case 'queue':
                    $qn = (string) ($data['queueName'] ?? $data['queueId'] ?? '');
                    $prio = VisualIvrFlowLogic::expandTemplate((string) ($data['priority'] ?? '0'), $vars);
                    $message = "Enter Queue {$qn} (priority={$prio})";
                    $isTerminal = true;
                    break;

                case 'ai_agent':
                    $appId = (int) ($data['appId'] ?? 0);
                    $message = "Hand off to AI Agent #{$appId}";
                    $isTerminal = true;
                    break;

                case 'voicemail':
                    $ext = VisualIvrFlowLogic::expandTemplate((string) ($data['extension'] ?? ''), $vars);
                    $message = "Voicemail → {$ext}";
                    $isTerminal = true;
                    break;

                case 'hangup':
                    $cause = (string) ($data['cause'] ?? 'normal');
                    $message = "Hangup ({$cause})";
                    $isTerminal = true;
                    break;
            }

            $visitedNodes[] = $nid;

            if ($isTerminal) {
                $steps[] = [
                    'step' => $stepNum,
                    'nodeId' => $nid,
                    'type' => $type,
                    'label' => $label,
                    'handle' => '',
                    'edgeId' => '',
                    'message' => $message,
                    'variables' => $vars,
                ];
                $terminatedReason = $type;
                break;
            }

            $strict = in_array($type, ['menu', 'api', 'db_query', 'condition', 'time_condition', 'directory', 'get_key'], true);
            $hop = VisualIvrFlowLogic::nextHop($norm, $nid, $handle, $strict);
            $edgeId = $hop ? (string) ($hop['edge']['id'] ?? '') : '';
            if ($edgeId !== '') {
                $visitedEdges[] = $edgeId;
            }

            $steps[] = [
                'step' => $stepNum,
                'nodeId' => $nid,
                'type' => $type,
                'label' => $label,
                'handle' => $handle,
                'edgeId' => $edgeId,
                'message' => $message,
                'variables' => $vars,
            ];

            if ($hop === null) {
                $terminatedReason = "Unconnected exit '{$handle}' on {$label}";
                break;
            }
            $node = $hop['node'];
        }

        return [
            'ok' => true,
            'steps' => $steps,
            'visitedNodes' => array_values(array_unique($visitedNodes)),
            'visitedEdges' => array_values(array_unique($visitedEdges)),
            'finalVariables' => $vars,
            'terminatedReason' => $terminatedReason,
        ];
    }

    /**
     * Execute a core Saved Read-Only Query when running DB Query nodes.
     *
     * @param array<string, mixed> $vars
     * @return array{status: string, vars: array<string, string>, error: string}
     */
    public static function runSavedQuery(int $savedQueryId, array $vars): array
    {
        if ($savedQueryId <= 0) {
            return ['status' => 'error', 'vars' => [], 'error' => 'Missing saved query ID'];
        }
        try {
            $candidates = [
                dirname(__DIR__, 4) . '/web/src/services',
                defined('APP_ROOT') ? APP_ROOT . '/src/services' : '',
            ];
            foreach ($candidates as $dir) {
                if ($dir !== '' && is_file($dir . '/ExternalDbQueryService.php') && is_file($dir . '/DataSourceService.php')) {
                    require_once $dir . '/ExternalDbQueryService.php';
                    require_once $dir . '/DataSourceService.php';
                    break;
                }
            }
            if (!class_exists('ExternalDbQueryService', false) || !class_exists('DataSourceService', false)) {
                return ['status' => 'error', 'vars' => [], 'error' => 'External DB service unavailable'];
            }
            $src = ExternalDbQueryService::ivrSource($savedQueryId);
            if (($src['sql'] ?? '') === '') {
                return ['status' => 'error', 'vars' => [], 'error' => 'Saved query not found'];
            }
            $known = [
                'caller_id' => (string) ($vars['caller'] ?? ''),
                'did' => (string) ($vars['did'] ?? ''),
                'input' => (string) ($vars['dtmf'] ?? $vars['pin'] ?? $vars['caller'] ?? ''),
                'lang' => (string) ($vars['lang'] ?? 'tr'),
            ];
            foreach ($vars as $k => $v) {
                if (is_scalar($v) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', (string) $k) === 1) {
                    $known['var_' . $k] = (string) $v;
                }
            }
            $res = DataSourceService::run($src, $known);
            $outVars = ['db_value' => (string) ($res['value'] ?? '')];
            foreach (is_array($res['vars'] ?? null) ? $res['vars'] : [] as $rk => $rv) {
                $outVars[strtolower((string) $rk)] = (string) $rv;
                $outVars[(string) $rk] = (string) $rv;
            }
            $status = match ((string) ($res['status'] ?? 'timeout')) {
                'found' => 'found',
                'not_found' => 'not_found',
                default => 'error',
            };
            return ['status' => $status, 'vars' => $outVars, 'error' => (string) ($res['error'] ?? '')];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'vars' => [], 'error' => $e->getMessage()];
        }
    }
}
