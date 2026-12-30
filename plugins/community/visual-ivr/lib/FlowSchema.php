<?php

declare(strict_types=1);

/**
 * Pure Visual IVR Flow Schema, Node Catalog, Graph Validation & Starter Templates.
 *
 * Layer 1 (zero DB / zero Asterisk / zero HTTP dependencies).
 * Single source of truth shared by the UI designer, simulator, repository, and dialplan compiler.
 */
final class VisualIvrFlowSchema
{
    public const MAX_NODES = 150;
    public const MAX_EDGES = 400;
    public const MAX_WAIT_SECONDS = 600;
    public const MAX_SUBFLOW_DEPTH = 5;

    /** All 20 supported node types (17 standard visual IVR + 3 AiPBX native nodes). */
    public const NODE_TYPES = [
        'start',
        'announce',
        'tts',
        'menu',
        'get_key',
        'api',
        'db_query',
        'condition',
        'set_var',
        'caller_id',
        'wait',
        'language',
        'time_condition',
        'directory',
        'subflow',
        'transfer',
        'queue',
        'ai_agent',
        'voicemail',
        'hangup',
    ];

    public const CONDITION_OPS = [
        '=',
        '!=',
        '>',
        '<',
        '>=',
        '<=',
        'contains',
        'starts_with',
        'ends_with',
        'empty',
        'regex',
        'area_code',
        'country_code',
    ];

    public const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    public const AUTH_TYPES = ['none', 'bearer', 'basic', 'header'];
    public const DEFAULT_MENU_DIGITS = ['1', '2', '3'];

    /**
     * Required source handles for strict pre-publish validation.
     *
     * @var array<string, list<string>>
     */
    private const REQUIRED_EXITS = [
        'api'        => ['success', 'error'],
        'db_query'   => ['found', 'not_found'],
        'condition'  => ['true', 'false'],
        'directory'  => ['found', 'not_found'],
        'menu'       => ['timeout'],
        'get_key'    => ['next', 'timeout'],
        'subflow'    => ['return'],
    ];

    /**
     * Node metadata catalog exported to the canvas designer.
     *
     * @return array<string, array{category: string, color: string, icon: string, shape: string, terminal: bool}>
     */
    public static function nodeCatalog(): array
    {
        return [
            'start'          => ['category' => 'entry',   'color' => '#64748b', 'icon' => 'fa-play',             'shape' => 'pill',    'terminal' => false],
            'announce'       => ['category' => 'speech',  'color' => '#0d9488', 'icon' => 'fa-volume-high',      'shape' => 'bubble',  'terminal' => false],
            'tts'            => ['category' => 'speech',  'color' => '#0284c7', 'icon' => 'fa-comment-dots',     'shape' => 'bubble',  'terminal' => false],
            'menu'           => ['category' => 'input',   'color' => '#ea580c', 'icon' => 'fa-table-cells',      'shape' => 'tag',     'terminal' => false],
            'get_key'        => ['category' => 'input',   'color' => '#d97706', 'icon' => 'fa-hashtag',          'shape' => 'tag',     'terminal' => false],
            'directory'      => ['category' => 'input',   'color' => '#2563eb', 'icon' => 'fa-address-book',     'shape' => 'tag',     'terminal' => false],
            'api'            => ['category' => 'data',    'color' => '#4f46e5', 'icon' => 'fa-plug',             'shape' => 'slanted', 'terminal' => false],
            'db_query'       => ['category' => 'data',    'color' => '#4338ca', 'icon' => 'fa-database',         'shape' => 'slanted', 'terminal' => false],
            'condition'      => ['category' => 'logic',   'color' => '#7c3aed', 'icon' => 'fa-code-branch',      'shape' => 'diamond', 'terminal' => false],
            'time_condition' => ['category' => 'logic',   'color' => '#ca8a04', 'icon' => 'fa-clock',            'shape' => 'diamond', 'terminal' => false],
            'set_var'        => ['category' => 'logic',   'color' => '#65a30d', 'icon' => 'fa-sliders',          'shape' => 'rect',    'terminal' => false],
            'caller_id'      => ['category' => 'logic',   'color' => '#16a34a', 'icon' => 'fa-id-badge',         'shape' => 'rect',    'terminal' => false],
            'wait'           => ['category' => 'control', 'color' => '#0891b2', 'icon' => 'fa-hourglass-half',   'shape' => 'rect',    'terminal' => false],
            'language'       => ['category' => 'control', 'color' => '#db2777', 'icon' => 'fa-globe',            'shape' => 'rect',    'terminal' => false],
            'subflow'        => ['category' => 'control', 'color' => '#9333ea', 'icon' => 'fa-diagram-next',     'shape' => 'rect',    'terminal' => false],
            'transfer'       => ['category' => 'routing', 'color' => '#059669', 'icon' => 'fa-phone-arrow-up-right', 'shape' => 'card', 'terminal' => false],
            'queue'          => ['category' => 'routing', 'color' => '#0f766e', 'icon' => 'fa-headset',          'shape' => 'card',    'terminal' => false],
            'ai_agent'       => ['category' => 'routing', 'color' => '#7e22ce', 'icon' => 'fa-robot',            'shape' => 'card',    'terminal' => true],
            'voicemail'      => ['category' => 'routing', 'color' => '#e11d48', 'icon' => 'fa-voicemail',        'shape' => 'pill',    'terminal' => true],
            'hangup'         => ['category' => 'routing', 'color' => '#dc2626', 'icon' => 'fa-phone-slash',      'shape' => 'pill',    'terminal' => true],
        ];
    }

    /**
     * Valid exit handle names for a node based on its type and configuration.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function exitsForNode(string $type, array $data = []): array
    {
        return match ($type) {
            'start', 'announce', 'tts', 'set_var', 'caller_id', 'wait', 'language' => ['next'],
            'get_key'        => ['next', 'timeout'],
            'directory'      => ['found', 'not_found'],
            'subflow'        => ['return'],
            'menu'           => [...self::menuDigits($data), 'timeout', 'invalid'],
            'api'            => ['success', 'error'],
            'db_query'       => ['found', 'not_found', 'error'],
            'condition'      => ['true', 'false'],
            'time_condition' => ($data['mode'] ?? 'pbx') === 'inline'
                ? ['open', 'lunch', 'closed', 'holiday']
                : ['match', 'nomatch'],
            'transfer'       => (string) ($data['destType'] ?? 'extension') === 'extension'
                ? ['noanswer', 'busy', 'chanunavail']
                : [],
            'queue'          => ['timeout', 'full', 'no_agents'],
            'ai_agent', 'voicemail', 'hangup' => [],
            default          => ['next'],
        };
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function menuDigits(array $data): array
    {
        $raw = $data['digits'] ?? null;
        if (is_array($raw) && $raw !== []) {
            $out = [];
            foreach ($raw as $d) {
                $clean = preg_replace('/[^0-9*#]/', '', trim((string) $d)) ?? '';
                if ($clean !== '' && !in_array($clean, $out, true)) {
                    $out[] = $clean;
                }
            }
            if ($out !== []) {
                return $out;
            }
        }
        return self::DEFAULT_MENU_DIGITS;
    }

    /**
     * Empty flow skeleton with only the undeletable `start` node.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, variables: list<string>}
     */
    public static function emptyFlow(): array
    {
        return [
            'nodes' => [
                [
                    'id' => 'start',
                    'type' => 'start',
                    'position' => ['x' => 80, 'y' => 160],
                    'data' => ['label' => 'Start'],
                ],
            ],
            'edges' => [],
            'variables' => ['caller', 'did', 'time', 'lang'],
        ];
    }

    /**
     * Ready-to-use starter templates so admins can launch a complete flow in seconds.
     *
     * @return array<string, array{name_en: string, name_tr: string, desc_en: string, desc_tr: string, flow: array<string, mixed>}>
     */
    public static function starterTemplates(string $lang = 'tr'): array
    {
        $isTr = ($lang === 'tr');
        return [
            'blank' => [
                'name_en' => 'Blank Flow',
                'name_tr' => 'Boş Akış',
                'desc_en' => 'Start with a single entry node.',
                'desc_tr' => 'Tek bir başlangıç düğümü ile sıfırdan başla.',
                'flow' => self::emptyFlow(),
            ],
            'basic_menu' => [
                'name_en' => 'Receptionist Menu (1/2/0)',
                'name_tr' => 'Karşılama Menüsü (1/2/0)',
                'desc_en' => 'Greeting + keypad menu with Sales, Support, Operator and timeout hangup.',
                'desc_tr' => 'Karşılama anonsu + Satış, Destek, Operatör tuşlamaları ve zaman aşımı.',
                'flow' => [
                    'nodes' => [
                        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 60, 'y' => 180], 'data' => ['label' => $isTr ? 'Başlangıç' : 'Start']],
                        ['id' => 'menu_1', 'type' => 'menu', 'position' => ['x' => 300, 'y' => 150], 'data' => [
                            'label' => $isTr ? 'Ana Menü' : 'Main Menu',
                            'promptMode' => 'tts',
                            'text' => $isTr
                                ? 'Hoş geldiniz. Satış için 1, teknik destek için 2, operatör için 0 tuşlayınız.'
                                : 'Welcome. Press 1 for Sales, 2 for Support, or 0 for Operator.',
                            'language' => $isTr ? 'tr' : 'en',
                            'digits' => ['1', '2', '0'],
                            'maxDigits' => 1,
                            'timeoutSec' => 10,
                            'retries' => 2,
                        ]],
                        ['id' => 'q_1', 'type' => 'queue', 'position' => ['x' => 620, 'y' => 40], 'data' => ['label' => $isTr ? 'Satış Kuyruğu' : 'Sales Queue', 'queueName' => '', 'timeout' => 60, 'priority' => '0']],
                        ['id' => 'q_2', 'type' => 'queue', 'position' => ['x' => 620, 'y' => 180], 'data' => ['label' => $isTr ? 'Destek Kuyruğu' : 'Support Queue', 'queueName' => '', 'timeout' => 60, 'priority' => '0']],
                        ['id' => 'tr_0', 'type' => 'transfer', 'position' => ['x' => 620, 'y' => 320], 'data' => ['label' => $isTr ? 'Operatör' : 'Operator', 'destType' => 'extension', 'destId' => '', 'timeout' => 30]],
                        ['id' => 'end_1', 'type' => 'hangup', 'position' => ['x' => 920, 'y' => 240], 'data' => ['label' => $isTr ? 'Kapat' : 'Hangup', 'cause' => 'normal']],
                    ],
                    'edges' => [
                        ['id' => 'e1', 'source' => 'start', 'target' => 'menu_1', 'sourceHandle' => 'next'],
                        ['id' => 'e2', 'source' => 'menu_1', 'target' => 'q_1', 'sourceHandle' => '1'],
                        ['id' => 'e3', 'source' => 'menu_1', 'target' => 'q_2', 'sourceHandle' => '2'],
                        ['id' => 'e4', 'source' => 'menu_1', 'target' => 'tr_0', 'sourceHandle' => '0'],
                        ['id' => 'e5', 'source' => 'menu_1', 'target' => 'end_1', 'sourceHandle' => 'timeout'],
                        ['id' => 'e6', 'source' => 'menu_1', 'target' => 'end_1', 'sourceHandle' => 'invalid'],
                        ['id' => 'e7', 'source' => 'tr_0', 'target' => 'end_1', 'sourceHandle' => 'noanswer'],
                        ['id' => 'e8', 'source' => 'tr_0', 'target' => 'end_1', 'sourceHandle' => 'busy'],
                        ['id' => 'e9', 'source' => 'tr_0', 'target' => 'end_1', 'sourceHandle' => 'chanunavail'],
                    ],
                    'variables' => ['caller', 'did', 'time', 'lang'],
                ],
            ],
            'crm_api_vip' => [
                'name_en' => 'CRM API Lookup + VIP Routing',
                'name_tr' => 'CRM API Sorgusu + VIP Yönlendirme',
                'desc_en' => 'Look up caller via HTTP API with encrypted secret, tag Caller ID, and route VIP callers to priority queue.',
                'desc_tr' => 'Şifreli secret ile HTTP API’den arayanı sorgula, Caller ID etiketle ve VIP müşteriyi öncelikli kuyruğa yönlendir.',
                'flow' => [
                    'nodes' => [
                        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 50, 'y' => 170], 'data' => ['label' => $isTr ? 'Başlangıç' : 'Start']],
                        ['id' => 'api_1', 'type' => 'api', 'position' => ['x' => 270, 'y' => 150], 'data' => [
                            'label' => 'CRM Lookup',
                            'method' => 'GET',
                            'url' => 'https://api.example.com/v1/customers?phone={{caller}}',
                            'authType' => 'bearer',
                            'secretId' => '',
                            'timeoutMs' => 3000,
                            'retry' => 1,
                            'headers' => [],
                            'mappings' => [
                                ['path' => '$.tier', 'var' => 'tier'],
                                ['path' => '$.name', 'var' => 'customer_name'],
                            ],
                        ]],
                        ['id' => 'cid_1', 'type' => 'caller_id', 'position' => ['x' => 530, 'y' => 80], 'data' => [
                            'label' => 'Set Caller Name',
                            'mode' => 'replace',
                            'nameTemplate' => '[{{tier}}] {{customer_name}}',
                            'cdrTag' => 'CRM:{{tier}}',
                        ]],
                        ['id' => 'cond_1', 'type' => 'condition', 'position' => ['x' => 770, 'y' => 80], 'data' => [
                            'label' => 'VIP?',
                            'variable' => 'tier',
                            'op' => '=',
                            'value' => 'VIP',
                        ]],
                        ['id' => 'tts_vip', 'type' => 'tts', 'position' => ['x' => 1020, 'y' => 20], 'data' => [
                            'label' => $isTr ? 'VIP Karşılama' : 'VIP Greeting',
                            'text' => $isTr ? 'Hoş geldiniz {{customer_name}}, öncelikli temsilcinize bağlanıyorsunuz.' : 'Welcome {{customer_name}}, connecting you to priority support.',
                            'language' => $isTr ? 'tr' : 'en',
                        ]],
                        ['id' => 'q_vip', 'type' => 'queue', 'position' => ['x' => 1270, 'y' => 20], 'data' => ['label' => 'VIP Queue', 'queueName' => '', 'priority' => '10']],
                        ['id' => 'q_std', 'type' => 'queue', 'position' => ['x' => 1020, 'y' => 230], 'data' => ['label' => $isTr ? 'Genel Kuyruk' : 'General Queue', 'queueName' => '', 'priority' => '0']],
                    ],
                    'edges' => [
                        ['id' => 'e1', 'source' => 'start', 'target' => 'api_1', 'sourceHandle' => 'next'],
                        ['id' => 'e2', 'source' => 'api_1', 'target' => 'cid_1', 'sourceHandle' => 'success'],
                        ['id' => 'e3', 'source' => 'api_1', 'target' => 'q_std', 'sourceHandle' => 'error'],
                        ['id' => 'e4', 'source' => 'cid_1', 'target' => 'cond_1', 'sourceHandle' => 'next'],
                        ['id' => 'e5', 'source' => 'cond_1', 'target' => 'tts_vip', 'sourceHandle' => 'true'],
                        ['id' => 'e6', 'source' => 'cond_1', 'target' => 'q_std', 'sourceHandle' => 'false'],
                        ['id' => 'e7', 'source' => 'tts_vip', 'target' => 'q_vip', 'sourceHandle' => 'next'],
                    ],
                    'variables' => ['caller', 'did', 'time', 'lang', 'tier', 'customer_name'],
                ],
            ],
            'pin_balance' => [
                'name_en' => 'PIN Entry + Speech Filter Readout',
                'name_tr' => 'PIN Girişi + Tutar/Plaka Okuma',
                'desc_en' => 'Collect a 4-digit code with Get Key, query API, and speak formatted amount using speech filters.',
                'desc_tr' => 'Tuş Al ile 4 haneli kod al, API’den bakiye çek ve konuşma filtresi ({{amount|tl}}) ile doğal okut.',
                'flow' => [
                    'nodes' => [
                        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 60, 'y' => 170], 'data' => ['label' => $isTr ? 'Başlangıç' : 'Start']],
                        ['id' => 'key_1', 'type' => 'get_key', 'position' => ['x' => 290, 'y' => 150], 'data' => [
                            'label' => $isTr ? 'Müşteri Kodu' : 'Customer PIN',
                            'name' => 'pin',
                            'promptMode' => 'tts',
                            'text' => $isTr ? 'Lütfen 4 haneli müşteri numaranızı tuşlayınız.' : 'Please enter your 4 digit customer code.',
                            'language' => $isTr ? 'tr' : 'en',
                            'minDigits' => 4,
                            'maxDigits' => 4,
                            'timeoutSec' => 10,
                        ]],
                        ['id' => 'api_1', 'type' => 'api', 'position' => ['x' => 560, 'y' => 100], 'data' => [
                            'label' => $isTr ? 'Bakiye Sorgula' : 'Balance API',
                            'method' => 'GET',
                            'url' => 'https://api.example.com/v1/balance/{{pin}}',
                            'authType' => 'none',
                            'timeoutMs' => 3000,
                            'retry' => 0,
                            'mappings' => [['path' => '$.balance', 'var' => 'balance']],
                        ]],
                        ['id' => 'tts_1', 'type' => 'tts', 'position' => ['x' => 830, 'y' => 60], 'data' => [
                            'label' => $isTr ? 'Bakiye Oku' : 'Speak Balance',
                            'text' => $isTr ? 'Güncel bakiyeniz {{balance|tl}} Türk lirasıdır.' : 'Your current balance is {{balance|amount_en}}.',
                            'language' => $isTr ? 'tr' : 'en',
                        ]],
                        ['id' => 'end_1', 'type' => 'hangup', 'position' => ['x' => 1100, 'y' => 150], 'data' => ['label' => $isTr ? 'Kapat' : 'Hangup', 'cause' => 'normal']],
                    ],
                    'edges' => [
                        ['id' => 'e1', 'source' => 'start', 'target' => 'key_1', 'sourceHandle' => 'next'],
                        ['id' => 'e2', 'source' => 'key_1', 'target' => 'api_1', 'sourceHandle' => 'next'],
                        ['id' => 'e3', 'source' => 'key_1', 'target' => 'end_1', 'sourceHandle' => 'timeout'],
                        ['id' => 'e4', 'source' => 'api_1', 'target' => 'tts_1', 'sourceHandle' => 'success'],
                        ['id' => 'e5', 'source' => 'api_1', 'target' => 'end_1', 'sourceHandle' => 'error'],
                        ['id' => 'e6', 'source' => 'tts_1', 'target' => 'end_1', 'sourceHandle' => 'next'],
                    ],
                    'variables' => ['caller', 'did', 'time', 'lang', 'pin', 'balance'],
                ],
            ],
        ];
    }

    /**
     * Normalize raw decoded JSON into canonical FlowJson array shape.
     *
     * @param mixed $raw
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, variables: list<string>}
     */
    public static function normalize(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return self::emptyFlow();
        }
        $nodes = [];
        $seenNodes = [];
        foreach (is_array($raw['nodes'] ?? null) ? $raw['nodes'] : [] as $n) {
            if (!is_array($n)) {
                continue;
            }
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($n['id'] ?? '')) ?? '';
            $type = (string) ($n['type'] ?? '');
            if ($id === '' || isset($seenNodes[$id]) || !in_array($type, self::NODE_TYPES, true)) {
                continue;
            }
            $seenNodes[$id] = true;
            $pos = is_array($n['position'] ?? null) ? $n['position'] : [];
            $data = is_array($n['data'] ?? null) ? $n['data'] : [];
            $nodes[] = [
                'id' => substr($id, 0, 48),
                'type' => $type,
                'position' => [
                    'x' => is_numeric($pos['x'] ?? null) ? (float) $pos['x'] : 0.0,
                    'y' => is_numeric($pos['y'] ?? null) ? (float) $pos['y'] : 0.0,
                ],
                'data' => $data,
            ];
            if (count($nodes) >= self::MAX_NODES) {
                break;
            }
        }
        $edges = [];
        $seenEdges = [];
        foreach (is_array($raw['edges'] ?? null) ? $raw['edges'] : [] as $idx => $e) {
            if (!is_array($e)) {
                continue;
            }
            $src = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($e['source'] ?? '')) ?? '';
            $tgt = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($e['target'] ?? '')) ?? '';
            if ($src === '' || $tgt === '') {
                continue;
            }
            $handle = isset($e['sourceHandle']) ? trim((string) $e['sourceHandle']) : '';
            $eid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($e['id'] ?? '')) ?? '';
            if ($eid === '' || isset($seenEdges[$eid])) {
                $eid = 'e_' . $src . '_' . ($handle !== '' ? $handle : 'next') . '_' . $tgt . '_' . $idx;
            }
            $seenEdges[$eid] = true;
            $edges[] = [
                'id' => substr($eid, 0, 80),
                'source' => $src,
                'target' => $tgt,
                'sourceHandle' => $handle !== '' ? $handle : 'next',
                'label' => isset($e['label']) && is_string($e['label']) ? $e['label'] : ($handle !== '' ? $handle : 'next'),
            ];
            if (count($edges) >= self::MAX_EDGES) {
                break;
            }
        }
        $vars = ['caller', 'did', 'time', 'lang'];
        foreach (is_array($raw['variables'] ?? null) ? $raw['variables'] : [] as $v) {
            $vn = trim((string) $v);
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $vn) === 1 && !in_array($vn, $vars, true)) {
                $vars[] = $vn;
            }
        }
        return ['nodes' => $nodes, 'edges' => $edges, 'variables' => $vars];
    }

    /**
     * Pre-publish strict graph and per-node validation.
     *
     * @param array<string, mixed> $flow
     * @param array{currentFlowId?: int, publishedFlowIds?: list<int>} $ctx
     * @return array{ok: bool, errors: list<string>, warnings: list<string>}
     */
    public static function validate(array $flow, array $ctx = []): array
    {
        $errors = [];
        $warnings = [];
        $nodes = is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [];
        $edges = is_array($flow['edges'] ?? null) ? $flow['edges'] : [];

        if (count($nodes) > self::MAX_NODES) {
            $errors[] = 'Flow exceeds maximum of ' . self::MAX_NODES . ' nodes.';
        }
        if (count($edges) > self::MAX_EDGES) {
            $errors[] = 'Flow exceeds maximum of ' . self::MAX_EDGES . ' edges.';
        }

        $nodeById = [];
        $startNodes = [];
        foreach ($nodes as $n) {
            if (!is_array($n)) {
                continue;
            }
            $id = (string) ($n['id'] ?? '');
            $type = (string) ($n['type'] ?? '');
            if ($id === '' || !in_array($type, self::NODE_TYPES, true)) {
                $errors[] = "Unknown or invalid node type '{$type}' ({$id}).";
                continue;
            }
            if (isset($nodeById[$id])) {
                $errors[] = "Duplicate node ID '{$id}'.";
                continue;
            }
            $nodeById[$id] = $n;
            if ($type === 'start') {
                $startNodes[] = $n;
            }
        }

        if (count($startNodes) === 0) {
            $errors[] = 'Flow is missing a Start node.';
        } elseif (count($startNodes) > 1) {
            $errors[] = 'Flow cannot have more than one Start node.';
        }

        $outsByNode = [];
        foreach ($edges as $e) {
            if (!is_array($e)) {
                continue;
            }
            $src = (string) ($e['source'] ?? '');
            $tgt = (string) ($e['target'] ?? '');
            if (!isset($nodeById[$src]) || !isset($nodeById[$tgt])) {
                $errors[] = "Edge '" . (string) ($e['id'] ?? '?') . "' references a missing node.";
                continue;
            }
            $outsByNode[$src][] = $e;
        }

        $hasEdge = static function (string $nodeId, string $handle) use ($outsByNode): bool {
            foreach ($outsByNode[$nodeId] ?? [] as $e) {
                $sh = (string) ($e['sourceHandle'] ?? '');
                $lb = (string) ($e['label'] ?? '');
                if ($sh === $handle || $lb === $handle) {
                    return true;
                }
            }
            return false;
        };

        $currentFlowId = (int) ($ctx['currentFlowId'] ?? 0);
        $publishedIds = array_map('intval', is_array($ctx['publishedFlowIds'] ?? null) ? $ctx['publishedFlowIds'] : []);

        foreach ($nodeById as $id => $node) {
            $type = (string) $node['type'];
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $label = trim((string) ($data['label'] ?? '')) ?: "{$type} ({$id})";
            $outs = $outsByNode[$id] ?? [];

            if (in_array($type, ['hangup', 'voicemail', 'ai_agent'], true)) {
                if ($type === 'voicemail' && trim((string) ($data['extension'] ?? '')) === '') {
                    $errors[] = "Voicemail node '{$label}' requires a mailbox extension.";
                }
                if ($type === 'ai_agent' && (int) ($data['appId'] ?? 0) <= 0) {
                    $errors[] = "AI Agent node '{$label}' requires selecting an AI agent.";
                }
                continue;
            }

            if ($type === 'queue') {
                if (trim((string) ($data['queueName'] ?? $data['queueId'] ?? '')) === '') {
                    $errors[] = "Queue node '{$label}' requires selecting a queue.";
                }
                continue;
            }

            if ($type === 'transfer') {
                $destType = trim((string) ($data['destType'] ?? 'extension'));
                $destId = trim((string) ($data['destId'] ?? ''));
                if ($destType === '') {
                    $errors[] = "Transfer node '{$label}' is missing a destination type.";
                } elseif ($destType !== 'hangup' && $destId === '') {
                    $errors[] = "Transfer node '{$label}' is missing a destination target.";
                } elseif ($destType === 'external' && (str_contains($destId, '{{') || str_contains($destId, '$'))) {
                    $warnings[] = "Transfer node '{$label}' dials a dynamic external number — ensure upstream input is strictly validated to prevent toll fraud.";
                }
                continue;
            }

            if ($outs === []) {
                $errors[] = "Node '{$label}' has no outgoing connections.";
            }

            if (isset(self::REQUIRED_EXITS[$type])) {
                foreach (self::REQUIRED_EXITS[$type] as $req) {
                    if (!$hasEdge($id, $req)) {
                        $errors[] = "Node '{$label}' is missing required '{$req}' exit.";
                    }
                }
            }

            if ($type === 'time_condition') {
                $mode = (string) ($data['mode'] ?? 'pbx');
                if ($mode === 'inline') {
                    foreach (['open', 'closed'] as $req) {
                        if (!$hasEdge($id, $req)) {
                            $errors[] = "Schedule node '{$label}' is missing required '{$req}' exit.";
                        }
                    }
                } else {
                    if ((int) ($data['timeConditionId'] ?? 0) <= 0) {
                        $errors[] = "Schedule node '{$label}' requires selecting a time condition.";
                    }
                    foreach (['match', 'nomatch'] as $req) {
                        if (!$hasEdge($id, $req)) {
                            $errors[] = "Schedule node '{$label}' is missing required '{$req}' exit.";
                        }
                    }
                }
            }

            if ($type === 'menu') {
                $digitOuts = array_filter(
                    $outs,
                    static fn(array $e): bool => !in_array((string) ($e['sourceHandle'] ?? ''), ['timeout', 'invalid', 'next', ''], true)
                );
                if ($digitOuts === []) {
                    $errors[] = "Menu node '{$label}' must connect at least one digit exit.";
                }
                $maxDigits = (int) ($data['maxDigits'] ?? 1);
                if ($maxDigits < 1 || $maxDigits > 12) {
                    $errors[] = "Menu node '{$label}' maxDigits must be between 1 and 12.";
                }
            }

            if ($type === 'get_key') {
                $varName = trim((string) ($data['name'] ?? ''));
                if ($varName === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $varName) !== 1) {
                    $errors[] = "Get Key node '{$label}' requires a valid variable name (letters, digits, underscore).";
                }
                $maxD = (int) ($data['maxDigits'] ?? 4);
                $minD = (int) ($data['minDigits'] ?? 1);
                if ($maxD < 1 || $maxD > 30 || $minD < 0 || $minD > $maxD) {
                    $errors[] = "Get Key node '{$label}' has invalid min/max digit limits.";
                }
            }

            if ($type === 'api') {
                $url = trim((string) ($data['url'] ?? ''));
                if ($url === '' || !preg_match('#^https?://#i', $url)) {
                    $errors[] = "API node '{$label}' requires an http:// or https:// URL.";
                } elseif (preg_match('~^(?:[^:/?#]*(?:\{\{|\$)|https?://[^/?#]*(?:\{\{|\$))~i', $url) === 1) {
                    $errors[] = "API node '{$label}' cannot use variables in the URL scheme or host.";
                }
                $method = strtoupper((string) ($data['method'] ?? 'GET'));
                if (!in_array($method, self::HTTP_METHODS, true)) {
                    $errors[] = "API node '{$label}' has unsupported HTTP method '{$method}'.";
                }
                $authType = (string) ($data['authType'] ?? 'none');
                if (!in_array($authType, self::AUTH_TYPES, true)) {
                    $errors[] = "API node '{$label}' has unsupported auth type '{$authType}'.";
                }
                if ($authType !== 'none' && (int) ($data['secretId'] ?? 0) <= 0) {
                    $errors[] = "API node '{$label}' uses '{$authType}' authentication but no encrypted secret is selected.";
                }
            }

            if ($type === 'db_query') {
                if ((int) ($data['savedQueryId'] ?? 0) <= 0) {
                    $errors[] = "DB Query node '{$label}' requires selecting a saved read-only query.";
                }
            }

            if ($type === 'condition') {
                $op = (string) ($data['op'] ?? '=');
                if (!in_array($op, self::CONDITION_OPS, true)) {
                    $errors[] = "Condition node '{$label}' has unknown operator '{$op}'.";
                } elseif ($op === 'regex') {
                    $pat = (string) ($data['value'] ?? '');
                    if ($pat === '' || @preg_match('/' . str_replace('/', '\/', $pat) . '/u', '') === false) {
                        $errors[] = "Condition node '{$label}' has an invalid regular expression.";
                    }
                }
            }

            if ($type === 'set_var') {
                $varName = trim((string) ($data['name'] ?? ''));
                if ($varName === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $varName) !== 1) {
                    $errors[] = "Set Variable node '{$label}' requires a valid variable name.";
                }
            }

            if ($type === 'wait') {
                $sec = (int) ($data['seconds'] ?? 5);
                if ($sec < 1 || $sec > self::MAX_WAIT_SECONDS) {
                    $errors[] = "Wait node '{$label}' seconds must be between 1 and " . self::MAX_WAIT_SECONDS . '.';
                }
            }

            if ($type === 'subflow') {
                $targetFlowId = (int) ($data['flowId'] ?? 0);
                if ($targetFlowId <= 0) {
                    $errors[] = "Subflow node '{$label}' requires selecting a target flow.";
                } elseif ($currentFlowId > 0 && $targetFlowId === $currentFlowId) {
                    $errors[] = "Subflow node '{$label}' cannot call itself directly.";
                } elseif ($publishedIds !== [] && !in_array($targetFlowId, $publishedIds, true)) {
                    $errors[] = "Subflow node '{$label}' points to flow #{$targetFlowId} which is not published.";
                }
            }
        }

        // Reachability & cycle warnings (loops through menu/get_key/wait are valid; tight pure-logic cycles are flagged).
        if (count($startNodes) === 1) {
            $startId = (string) $startNodes[0]['id'];
            $reachable = [];
            $queue = [$startId];
            while ($queue !== []) {
                $cur = array_shift($queue);
                if (isset($reachable[$cur])) {
                    continue;
                }
                $reachable[$cur] = true;
                foreach ($outsByNode[$cur] ?? [] as $e) {
                    $tgt = (string) $e['target'];
                    if (!isset($reachable[$tgt])) {
                        $queue[] = $tgt;
                    }
                }
            }
            foreach ($nodeById as $id => $node) {
                if (!isset($reachable[$id])) {
                    $lbl = trim((string) ($node['data']['label'] ?? '')) ?: "{$node['type']} ({$id})";
                    $warnings[] = "Node '{$lbl}' is unreachable from Start.";
                }
            }

            // Detect tight zero-interaction cycles (e.g. set_var -> condition -> set_var without menu/get_key/wait).
            $interactive = ['menu', 'get_key', 'directory', 'wait', 'announce', 'tts'];
            $state = []; // 0=unvisited, 1=visiting, 2=done
            $cycleFound = false;
            $dfs = static function (string $u) use (&$dfs, &$state, &$cycleFound, $outsByNode, $nodeById, $interactive): void {
                $state[$u] = 1;
                foreach ($outsByNode[$u] ?? [] as $e) {
                    $v = (string) $e['target'];
                    if (!isset($nodeById[$v])) {
                        continue;
                    }
                    if (in_array((string) $nodeById[$v]['type'], $interactive, true)) {
                        continue;
                    }
                    if (($state[$v] ?? 0) === 1) {
                        $cycleFound = true;
                        return;
                    }
                    if (($state[$v] ?? 0) === 0) {
                        $dfs($v);
                    }
                }
                $state[$u] = 2;
            };
            foreach ($nodeById as $id => $node) {
                if (!in_array((string) $node['type'], $interactive, true) && ($state[$id] ?? 0) === 0) {
                    $dfs($id);
                }
            }
            if ($cycleFound) {
                $errors[] = 'Flow contains a tight loop without any user-input or wait node.';
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
