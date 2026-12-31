<?php

declare(strict_types=1);

/**
 * Standalone unit test suite for `visual-ivr` plugin (runs cleanly under PHP 8.5 CLI
 * with zero external DB / pdo_sqlite dependencies, matching AiPBX-plugins CI).
 *
 * Usage: php plugins/community/visual-ivr/tests/VisualIvrTest.php
 */

require_once dirname(__DIR__) . '/lib/FlowSchema.php';
require_once dirname(__DIR__) . '/lib/FlowLogic.php';
require_once dirname(__DIR__) . '/lib/FlowHttpClient.php';
require_once dirname(__DIR__) . '/lib/FlowSimulator.php';
require_once dirname(__DIR__) . '/lib/FlowCompiler.php';
require_once dirname(__DIR__) . '/lib/FlowRuntime.php';

$passed = 0;
$failed = 0;

function assertEq(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL [{$label}]: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
}

function assertTrue(bool $cond, string $label): void
{
    assertEq(true, $cond, $label);
}

function assertContains(string $needle, string $haystack, string $label): void
{
    global $passed, $failed;
    if (str_contains($haystack, $needle)) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL [{$label}]: expected substring " . var_export($needle, true) . " not found\n");
}

// ---------------------------------------------------------------------------
// 1. Speech Filters & Template Expansion
// ---------------------------------------------------------------------------
assertEq('Ankara', VisualIvrFlowLogic::expandTemplate('{{p|il}}', ['p' => '06']), 'filter il 06');
assertEq('İstanbul', VisualIvrFlowLogic::expandTemplate('{{p|province}}', ['p' => '34']), 'filter province 34');
assertEq('', VisualIvrFlowLogic::expandTemplate('{{p|il}}', ['p' => '99']), 'filter il invalid');
assertEq('0 3 1 2 8 4 4 0 6 9 5', VisualIvrFlowLogic::expandTemplate('{{tel|rakam}}', ['tel' => '0312-844-0695']), 'filter rakam');
assertEq('16', VisualIvrFlowLogic::expandTemplate('{{temp|tamsayi}}', ['temp' => '15.72']), 'filter tamsayi');
assertEq('kırk dokuz virgül elli sekiz', VisualIvrFlowLogic::expandTemplate('{{amt|tl}}', ['amt' => '49.578']), 'filter tl 49.578');
assertEq('altı bin beş yüz altmış altı virgül yetmiş yedi', VisualIvrFlowLogic::expandTemplate('{{amt|amount}}', ['amt' => '6566.77']), 'filter amount 6566.77');
assertEq('eksi bir virgül elli', VisualIvrFlowLogic::expandTemplate('{{amt|tl}}', ['amt' => '-1.5']), 'filter tl negative');
assertEq('on virgül sıfır beş', VisualIvrFlowLogic::expandTemplate('{{amt|tl}}', ['amt' => '10.05']), 'filter tl leading zero frac');
assertEq('yüz', VisualIvrFlowLogic::expandTemplate('{{amt|tl}}', ['amt' => '100.00']), 'filter tl omits .00 and yuz');
assertEq('bin', VisualIvrFlowLogic::expandTemplate('{{amt|tl}}', ['amt' => '1000']), 'filter tl bin not bir bin');
assertEq('forty nine point fifty eight', VisualIvrFlowLogic::expandTemplate('{{amt|amount_en}}', ['amt' => '49.58']), 'filter amount_en');
assertEq('izmir', VisualIvrFlowLogic::expandTemplate('{{city|ascii}}', ['city' => 'İzmir']), 'filter ascii Izmir');
assertEq('sanliurfa', VisualIvrFlowLogic::expandTemplate('{{city|ascii}}', ['city' => 'Şanlıurfa']), 'filter ascii Sanliurfa');
assertEq('istanbul', VisualIvrFlowLogic::expandTemplate('{{p|il|ascii}}', ['p' => '34']), 'chained filters il|ascii');
assertEq('PIN: 4242', VisualIvrFlowLogic::expandTemplate('PIN: $pin', ['pin' => '4242']), 'dollar shorthand $pin');

// ---------------------------------------------------------------------------
// 2. Condition Operators, JSONPath, Turkish T9 Directory & Schedule
// ---------------------------------------------------------------------------
assertTrue(VisualIvrFlowLogic::compare('VIP', 'VIP', '='), 'op =');
assertTrue(VisualIvrFlowLogic::compare('120.5', '100', '>'), 'op >');
assertTrue(VisualIvrFlowLogic::compare('hello world', 'WORLD', 'contains'), 'op contains');
assertTrue(VisualIvrFlowLogic::compare('   ', '', 'empty'), 'op empty');
assertTrue(VisualIvrFlowLogic::compare('5551234567', '^5\\d{9}$', 'regex'), 'op regex');
assertTrue(VisualIvrFlowLogic::compare('+902125551234', '212', 'area_code'), 'op area_code TR');
assertTrue(VisualIvrFlowLogic::compare('05321234567', 'TR', 'country_code'), 'op country_code TR');
assertTrue(VisualIvrFlowLogic::compare('+4369010484622', 'AT', 'country_code'), 'op country_code AT');

$sampleJson = ['result' => [['selling' => 3142.55, 'name' => 'Gram Altın']]];
assertEq('3142.55', VisualIvrFlowLogic::jsonPath($sampleJson, '$.result.0.selling'), 'jsonPath dot index');
assertEq('Gram Altın', VisualIvrFlowLogic::jsonPath($sampleJson, '$.result[0].name'), 'jsonPath bracket index');

$exts = [
    ['number' => '1001', 'name' => 'Ahmet Yılmaz'],
    ['number' => '1002', 'name' => 'Ayşe Şahin'],
    ['number' => '1003', 'name' => 'Mehmet Çelik'],
];
$hit1 = VisualIvrFlowLogic::matchDirectoryExtension($exts, '7244'); // Ş A H İ (7-2-4-4)
assertEq('1002', $hit1['number'] ?? '', 'T9 directory Turkish Sahin');
$hit2 = VisualIvrFlowLogic::matchDirectoryExtension($exts, '2354'); // Ç E L İ (2-3-5-4)
assertEq('1003', $hit2['number'] ?? '', 'T9 directory Turkish Celik');

$schedData = ['days' => ['1', '2', '3', '4', '5'], 'openStart' => '09:00', 'openEnd' => '18:00', 'lunchStart' => '12:00', 'lunchEnd' => '13:00', 'holidays' => '01-01, 2026-10-29'];
assertEq('open', VisualIvrFlowLogic::evaluateInlineSchedule($schedData, strtotime('2026-12-30 10:30:00')), 'schedule open');
assertEq('lunch', VisualIvrFlowLogic::evaluateInlineSchedule($schedData, strtotime('2026-12-30 12:15:00')), 'schedule lunch');
assertEq('closed', VisualIvrFlowLogic::evaluateInlineSchedule($schedData, strtotime('2026-12-30 20:00:00')), 'schedule after hours');
assertEq('holiday', VisualIvrFlowLogic::evaluateInlineSchedule($schedData, strtotime('2026-10-29 10:30:00')), 'schedule holiday');

$overnightSched = ['days' => ['1', '2', '3', '4', '5'], 'openStart' => '22:00', 'openEnd' => '06:00'];
assertEq('open', VisualIvrFlowLogic::evaluateInlineSchedule($overnightSched, strtotime('2026-12-30 23:30:00')), 'overnight schedule late night open');
assertEq('open', VisualIvrFlowLogic::evaluateInlineSchedule($overnightSched, strtotime('2026-12-30 02:15:00')), 'overnight schedule early morning open');
assertEq('closed', VisualIvrFlowLogic::evaluateInlineSchedule($overnightSched, strtotime('2026-12-30 14:00:00')), 'overnight schedule midday closed');

$chunks = VisualIvrFlowLogic::splitSpeech('İlk cümle oldukça hızlı başlar. İkinci cümlede 6.568,24 TL tutar bölünmez! Üçüncü cümle de ayrı parçadır.');
assertTrue(count($chunks) >= 2, 'splitSpeech chunks sentences without breaking decimals');
assertContains('6.568,24', implode(' ', $chunks), 'splitSpeech preserves decimals');

// ---------------------------------------------------------------------------
// 3. Schema Validation & Graph Properties
// ---------------------------------------------------------------------------
assertEq(20, count(VisualIvrFlowSchema::NODE_TYPES), '20 node types declared');
$emptyVal = VisualIvrFlowSchema::validate(VisualIvrFlowSchema::emptyFlow());
assertEq(false, $emptyVal['ok'], 'empty flow has unconnected start');

// API node without error exit must fail publish validation
$badApiFlow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'api1', 'type' => 'api', 'position' => ['x' => 200, 'y' => 0], 'data' => ['url' => 'https://api.example.com/x', 'method' => 'GET']],
        ['id' => 'end1', 'type' => 'hangup', 'position' => ['x' => 400, 'y' => 0], 'data' => []],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'api1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'api1', 'target' => 'end1', 'sourceHandle' => 'success'],
    ],
];
$badApiRes = VisualIvrFlowSchema::validate($badApiFlow);
assertEq(false, $badApiRes['ok'], 'API node missing error exit blocked');

// Tight zero-interaction loop must fail validation
$loopFlow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 's1', 'type' => 'set_var', 'position' => ['x' => 200, 'y' => 0], 'data' => ['name' => 'x', 'value' => '1']],
        ['id' => 's2', 'type' => 'set_var', 'position' => ['x' => 400, 'y' => 0], 'data' => ['name' => 'y', 'value' => '2']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 's1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 's1', 'target' => 's2', 'sourceHandle' => 'next'],
        ['id' => 'e3', 'source' => 's2', 'target' => 's1', 'sourceHandle' => 'next'],
    ],
];
$loopRes = VisualIvrFlowSchema::validate($loopFlow);
assertEq(false, $loopRes['ok'], 'tight pure-logic loop rejected');

// ---------------------------------------------------------------------------
// 4. HTTP Request Builder (Encrypted Secret Injection & SSRF Guard)
// ---------------------------------------------------------------------------
$builtReq = VisualIvrHttpClient::buildRequest(
    [
        'method' => 'POST',
        'url' => 'https://crm.example.com/lookup?city={{city|ascii}}',
        'authType' => 'bearer',
        'secretId' => 42,
        'headers' => ['X-Caller' => '{{caller}}'],
        'body' => '{"phone":"{{caller}}"}',
        'timeoutMs' => 4000,
        'retry' => 1,
    ],
    ['caller' => '05551234567', 'city' => 'İzmir'],
    static fn(int $id): ?string => $id === 42 ? 'super-secret-token-xyz' : null
);
assertEq('https://crm.example.com/lookup?city=izmir', $builtReq['url'], 'HTTP URL expanded with ascii filter');
assertEq('Bearer super-secret-token-xyz', $builtReq['headers']['Authorization'] ?? '', 'Bearer secret injected');
assertEq('05551234567', $builtReq['headers']['X-Caller'] ?? '', 'Custom header expanded');
assertEq('{"phone":"05551234567"}', $builtReq['body'], 'JSON body expanded');

$ssrfRes = VisualIvrHttpClient::execute(['url' => 'http://169.254.169.254/latest/meta-data/', 'method' => 'GET'], []);
assertEq(false, $ssrfRes['ok'], 'SSRF metadata IP blocked');
assertEq(false, VisualIvrHttpClient::execute(['url' => 'http://[::1]/secret', 'method' => 'GET'], [])['ok'], 'SSRF IPv6 loopback blocked');
assertEq(false, VisualIvrHttpClient::execute(['url' => 'http://[::ffff:127.0.0.1]/secret', 'method' => 'GET'], [])['ok'], 'SSRF IPv4-mapped IPv6 loopback blocked');
assertEq(false, VisualIvrHttpClient::execute(['url' => 'http://10.0.0.1/internal', 'method' => 'GET'], [])['ok'], 'SSRF RFC1918 blocked');
assertEq(false, VisualIvrHttpClient::execute(['url' => 'https://{{host}}/path', 'method' => 'GET'], ['host' => 'example.com'])['ok'], 'Dynamic URL host blocked');
assertEq('prefix [REDACTED] suffix', VisualIvrHttpClient::redactSecrets('prefix my-super-secret suffix', ['my-super-secret']), 'Secret redaction masks secret');

// ---------------------------------------------------------------------------
// 5. Full Flow Simulation (Menu -> Get Key -> Mock API -> CallerID -> Condition -> TTS -> Queue)
// ---------------------------------------------------------------------------
$fullFlow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Start']],
        ['id' => 'menu1', 'type' => 'menu', 'position' => ['x' => 200, 'y' => 0], 'data' => ['label' => 'Menu', 'digits' => ['1', '2'], 'retries' => 1]],
        ['id' => 'key1', 'type' => 'get_key', 'position' => ['x' => 400, 'y' => 0], 'data' => ['label' => 'PIN', 'name' => 'pin', 'minDigits' => 4, 'maxDigits' => 4]],
        ['id' => 'api1', 'type' => 'api', 'position' => ['x' => 600, 'y' => 0], 'data' => [
            'label' => 'CRM API', 'method' => 'GET', 'url' => 'https://api.example.com/c/{{pin}}',
            'mappings' => [['path' => '$.tier', 'var' => 'tier'], ['path' => '$.balance', 'var' => 'balance']],
        ]],
        ['id' => 'cid1', 'type' => 'caller_id', 'position' => ['x' => 800, 'y' => 0], 'data' => ['label' => 'CID', 'mode' => 'replace', 'nameTemplate' => '[{{tier}}] {{pin}}', 'cdrTag' => 'TIER:{{tier}}']],
        ['id' => 'cond1', 'type' => 'condition', 'position' => ['x' => 1000, 'y' => 0], 'data' => ['label' => 'Is VIP', 'variable' => 'tier', 'op' => '=', 'value' => 'VIP']],
        ['id' => 'tts1', 'type' => 'tts', 'position' => ['x' => 1200, 'y' => 0], 'data' => ['label' => 'Speak', 'text' => 'Bakiyeniz {{balance|tl}} TL.']],
        ['id' => 'q1', 'type' => 'queue', 'position' => ['x' => 1400, 'y' => 0], 'data' => ['label' => 'VIP Queue', 'queueName' => 'vip_q', 'priority' => '10']],
        ['id' => 'tr1', 'type' => 'transfer', 'position' => ['x' => 1400, 'y' => 200], 'data' => ['label' => 'Ext 1001', 'destType' => 'extension', 'destId' => '1001', 'timeout' => 25]],
        ['id' => 'end1', 'type' => 'hangup', 'position' => ['x' => 1600, 'y' => 200], 'data' => ['label' => 'End', 'cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'menu1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'menu1', 'target' => 'key1', 'sourceHandle' => '1'],
        ['id' => 'e3', 'source' => 'menu1', 'target' => 'tr1', 'sourceHandle' => '2'],
        ['id' => 'e4', 'source' => 'menu1', 'target' => 'end1', 'sourceHandle' => 'timeout'],
        ['id' => 'e5', 'source' => 'menu1', 'target' => 'end1', 'sourceHandle' => 'invalid'],
        ['id' => 'e6', 'source' => 'key1', 'target' => 'api1', 'sourceHandle' => 'next'],
        ['id' => 'e7', 'source' => 'key1', 'target' => 'end1', 'sourceHandle' => 'timeout'],
        ['id' => 'e8', 'source' => 'api1', 'target' => 'cid1', 'sourceHandle' => 'success'],
        ['id' => 'e9', 'source' => 'api1', 'target' => 'end1', 'sourceHandle' => 'error'],
        ['id' => 'e10', 'source' => 'cid1', 'target' => 'cond1', 'sourceHandle' => 'next'],
        ['id' => 'e11', 'source' => 'cond1', 'target' => 'tts1', 'sourceHandle' => 'true'],
        ['id' => 'e12', 'source' => 'cond1', 'target' => 'tr1', 'sourceHandle' => 'false'],
        ['id' => 'e13', 'source' => 'tts1', 'target' => 'q1', 'sourceHandle' => 'next'],
        ['id' => 'e14', 'source' => 'tr1', 'target' => 'end1', 'sourceHandle' => 'busy'],
        ['id' => 'e15', 'source' => 'tr1', 'target' => 'end1', 'sourceHandle' => 'noanswer'],
        ['id' => 'e16', 'source' => 'tr1', 'target' => 'end1', 'sourceHandle' => 'chanunavail'],
    ],
];

$fullVal = VisualIvrFlowSchema::validate($fullFlow);
assertTrue($fullVal['ok'], 'full flow passes strict publish validation: ' . implode('; ', $fullVal['errors']));

$sim = VisualIvrFlowSimulator::simulate($fullFlow, [
    'caller' => '05551234567',
    'did' => '8501234567',
    'dtmfSequence' => ['1', '4242'],
    'mockApiResponses' => ['api1' => ['tier' => 'VIP', 'balance' => 49.578]],
]);
assertTrue($sim['ok'], 'simulation succeeded');
assertEq('queue', $sim['terminatedReason'], 'simulation reached VIP queue');
assertEq('VIP', $sim['finalVariables']['tier'] ?? '', 'mock API mapped tier=VIP');
assertEq('[VIP] 4242', $sim['finalVariables']['caller_name'] ?? '', 'caller_id node formatted name');
$ttsStep = array_values(array_filter($sim['steps'], static fn(array $s): bool => $s['nodeId'] === 'tts1'));
assertContains('kırk dokuz virgül elli sekiz', $ttsStep[0]['message'] ?? '', 'TTS step applied tl speech filter');

// ---------------------------------------------------------------------------
// 6. Native Asterisk Dialplan Compiler (Versioned Contexts + Security)
// ---------------------------------------------------------------------------
$conf = VisualIvrFlowCompiler::compileAll([
    [
        'id' => 7,
        'name' => "VIP Flow\n[injected]\nexten => s,1,System(id)",
        'version_num' => 2,
        'flow' => $fullFlow,
        'previous_version' => ['version_num' => 1, 'flow' => $fullFlow],
    ],
], [
    'exec_token' => str_repeat('a', 64),
    'max_steps' => 250,
    'default_language' => 'tr',
]);

assertContains('[aipbx-plg-visual-ivr-7]', $conf, 'entry context generated');
assertContains('Goto(aipbx-plg-visual-ivr-7-v2,s,1)', $conf, 'entry jumps to current v2');
assertContains('[aipbx-plg-visual-ivr-7-v2]', $conf, 'v2 context generated');
assertContains('[aipbx-plg-visual-ivr-7-v1]', $conf, 'v1 previous version retained for in-flight calls');
assertContains('[aipbx-plg-visual-ivr-7-v2-m-n1]', $conf, 'menu sub-context generated');
assertContains('WaitExten(', $conf, 'menu uses native WaitExten');
assertContains('Read(VFU_pin,', $conf, 'get_key compiles to Read into isolated VFU_ namespace');
assertContains('CURLOPT(userpwd)=visualivr:' . str_repeat('a', 64), $conf, 'loopback auth token wired');
assertContains('Set(VFC_STATUS=${FILTER(A-Za-z0-9_-,${CUT(VFC_RAW,|,1)})})', $conf, 'VFC_STATUS filtered before expression eval');
assertContains('EXTENSION_STATE(${VFC_DIAL_EXT}@from-internal-pbx-ortak)', $conf, 'transfer busy pre-check uses EXTENSION_STATE hint');
assertContains('Custom:DND${VFC_DIAL_EXT}', $conf, 'transfer DND pre-check generated');
assertContains('Custom:BREAK${VFC_DIAL_EXT}', $conf, 'transfer BREAK pre-check generated');
assertContains('Queue(vip_q,tT,,,', $conf, 'queue node compiles cleanly');
assertContains('QUEUESTATUS', $conf, 'queue overflow branching compiled');
assertContains('FIELDQTY(VFC_RAW,|)', $conf, 'quote-safe FIELDQTY unpacker used on VFC_RAW');
assertContains('Set(VFU_${CUT(VFC_KV,=,1)}=${CUT(VFC_KV,=,2-)})', $conf, 'loopback unpacker writes strictly to VFU_ user namespace');
assertContains('ExecIf($[${VFC_DEPTH} <= 1]?Set(VFC_STEPS=0))', $conf, 'subflow preserves global VFC_STEPS budget');
assertContains('Goto(vf_end)', $conf, 'normal hangup routes through vf_end for subflow Return() compatibility');
assertTrue(!str_contains($conf, 'ExecIf($[${LEN(${VF__cid_name})}') && !str_contains($conf, 'ExecIf($[${LEN(${VFC_CID_NAME})}'), 'no ExecIf around CALLERID(name)');
assertTrue(!str_contains($conf, 'ExecIf($[${LEN(${VF__tts_files})}') && !str_contains($conf, 'ExecIf($[${LEN(${VFC_TTS_FILES})}'), 'no ExecIf around TTS Playback');
assertContains('GotoIf($[${LEN(${VFC_CID_NAME})} = 0]?vf_cid_skip_', $conf, 'caller_id uses safe GotoIf skip label');
assertContains('GotoIf($[${LEN(${VFC_TTS_FILES})} = 0]?vf_tts_skip_', $conf, 'tts uses safe GotoIf skip label');
assertTrue(!str_contains($conf, '[injected]'), 'dialplan section injection sanitized');
assertTrue(!str_contains($conf, 'System(id)'), 'dialplan command injection sanitized');

// Fallback destination builder must sanitize newlines/sections in destId
$evilDestFlow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'tr', 'type' => 'transfer', 'position' => ['x' => 200, 'y' => 0], 'data' => ['destType' => 'ring_group', 'destId' => "1\n[evil]\nexten => s,1,System(id)"]],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'tr', 'sourceHandle' => 'next'],
    ],
];
$evilDestConf = VisualIvrFlowCompiler::compileFlowVersion(9, 1, 'SafeDest', $evilDestFlow, ['exec_token' => str_repeat('b', 64)]);
assertTrue(!str_contains($evilDestConf, '[evil]') && !str_contains($evilDestConf, 'System(id)'), 'fallback destBuilder sanitizes destId');

// Recursive Subflow simulation propagates variables back to parent flow
$childSubflow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'sv', 'type' => 'set_var', 'position' => ['x' => 200, 'y' => 0], 'data' => ['name' => 'city', 'value' => '{{plate|il}}']],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 400, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'sv', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'sv', 'target' => 'end', 'sourceHandle' => 'next'],
    ],
];
$parentWithSubflow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'setp', 'type' => 'set_var', 'position' => ['x' => 200, 'y' => 0], 'data' => ['name' => 'plate', 'value' => '06']],
        ['id' => 'sub1', 'type' => 'subflow', 'position' => ['x' => 400, 'y' => 0], 'data' => ['flowId' => 99]],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 600, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'setp', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'setp', 'target' => 'sub1', 'sourceHandle' => 'next'],
        ['id' => 'e3', 'source' => 'sub1', 'target' => 'end', 'sourceHandle' => 'return'],
    ],
];
$subSim = VisualIvrFlowSimulator::simulate($parentWithSubflow, [
    'subflowLoader' => static fn(int $id): ?array => $id === 99 ? $childSubflow : null,
]);
assertEq('Ankara', $subSim['finalVariables']['city'] ?? '', 'recursive subflow simulation returned computed variable');

// Loopback response encoder safety (strips pipes, semicolons, newlines, control chars, and double quotes)
$enc = VisualIvrFlowRuntime::encodeResult('success', ['name' => "Ali \"VIP\";|Veli\nHack", 'tier' => 'VIP']);
assertEq("success|name=Ali 'VIP' Veli Hack|tier=VIP", $enc, 'encodeResult sanitizes pipes, semicolons, newlines, and quotes');

// [H-04] PBX time_condition evaluator honors override_mode, timezone, time_groups, closed holidays, and open workdays
$tcRecord = [
    'id' => 1,
    'override_mode' => 'auto',
    'timezone' => 'Europe/Vienna',
    'rules_json' => json_encode([['time_group_id' => 10, 'match_dest_type' => 'queue', 'match_dest_id' => 'support']]),
];
$tgMap = [
    10 => [
        'id' => 10,
        'time_start' => '09:00:00',
        'time_end' => '17:00:00',
        'days_of_week' => '1,2,3,4,5',
        'days_of_month' => '',
        'months' => '',
        'holidays_json' => json_encode(['2026-12-25']),
    ],
];
$overrides = [10 => ['closed' => ['2026-12-31'], 'open' => ['2026-12-26']]];
assertEq(true, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord($tcRecord, $tgMap, $overrides, strtotime('2026-12-30 10:00:00 Europe/Vienna')), 'pbx TC open during business hours');
assertEq(false, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord($tcRecord, $tgMap, $overrides, strtotime('2026-12-30 20:00:00 Europe/Vienna')), 'pbx TC closed after hours');
assertEq(false, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord($tcRecord, $tgMap, $overrides, strtotime('2026-12-25 10:00:00 Europe/Vienna')), 'pbx TC closed on inline holiday');
assertEq(false, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord($tcRecord, $tgMap, $overrides, strtotime('2026-12-31 10:00:00 Europe/Vienna')), 'pbx TC closed on calendar holiday');
assertEq(true, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord($tcRecord, $tgMap, $overrides, strtotime('2026-12-26 10:00:00 Europe/Vienna')), 'pbx TC open on Saturday make-up workday');
assertEq(true, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord(['override_mode' => 'force_open'] + $tcRecord, $tgMap, $overrides, strtotime('2026-12-30 22:00:00 Europe/Vienna')), 'pbx TC force_open overrides');
assertEq(false, VisualIvrFlowRuntime::evaluatePbxTimeConditionRecord(['override_mode' => 'force_closed'] + $tcRecord, $tgMap, $overrides, strtotime('2026-12-30 10:00:00 Europe/Vienna')), 'pbx TC force_closed overrides');

// [H-06] Simulator enforces global step budget across recursive subflows & advances shared DTMF cursor
$mutualA = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 's1', 'type' => 'subflow', 'position' => ['x' => 100, 'y' => 0], 'data' => ['flowId' => 2]],
        ['id' => 's2', 'type' => 'subflow', 'position' => ['x' => 200, 'y' => 0], 'data' => ['flowId' => 2]],
        ['id' => 's3', 'type' => 'subflow', 'position' => ['x' => 300, 'y' => 0], 'data' => ['flowId' => 2]],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 400, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 's1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 's1', 'target' => 's2', 'sourceHandle' => 'return'],
        ['id' => 'e3', 'source' => 's2', 'target' => 's3', 'sourceHandle' => 'return'],
        ['id' => 'e4', 'source' => 's3', 'target' => 'end', 'sourceHandle' => 'return'],
    ],
];
$mutualB = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 's1', 'type' => 'subflow', 'position' => ['x' => 100, 'y' => 0], 'data' => ['flowId' => 1]],
        ['id' => 's2', 'type' => 'subflow', 'position' => ['x' => 200, 'y' => 0], 'data' => ['flowId' => 1]],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 300, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 's1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 's1', 'target' => 's2', 'sourceHandle' => 'return'],
        ['id' => 'e3', 'source' => 's2', 'target' => 'end', 'sourceHandle' => 'return'],
    ],
];
$loadCalls = 0;
$boundedSim = VisualIvrFlowSimulator::simulate($mutualA, [
    'maxSteps' => 25,
    'subflowLoader' => static function (int $id) use (&$loadCalls, $mutualA, $mutualB): ?array {
        $loadCalls++;
        return $id === 1 ? $mutualA : ($id === 2 ? $mutualB : null);
    },
]);
assertTrue(str_contains($boundedSim['terminatedReason'], 'Max step limit'), 'mutual subflows halt at global maxSteps budget');
assertTrue($loadCalls <= 2, 'subflowLoader results memoized per flow id');

$dtmfChild = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'k1', 'type' => 'get_key', 'position' => ['x' => 200, 'y' => 0], 'data' => ['name' => 'first', 'minDigits' => 1, 'maxDigits' => 4]],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 400, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'k1', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'k1', 'target' => 'end', 'sourceHandle' => 'next'],
    ],
];
$dtmfParent = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'sub', 'type' => 'subflow', 'position' => ['x' => 200, 'y' => 0], 'data' => ['flowId' => 55]],
        ['id' => 'k2', 'type' => 'get_key', 'position' => ['x' => 400, 'y' => 0], 'data' => ['name' => 'second', 'minDigits' => 1, 'maxDigits' => 4]],
        ['id' => 'end', 'type' => 'hangup', 'position' => ['x' => 600, 'y' => 0], 'data' => ['cause' => 'normal']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'sub', 'sourceHandle' => 'next'],
        ['id' => 'e2', 'source' => 'sub', 'target' => 'k2', 'sourceHandle' => 'return'],
        ['id' => 'e3', 'source' => 'k2', 'target' => 'end', 'sourceHandle' => 'next'],
    ],
];
$dtmfSim = VisualIvrFlowSimulator::simulate($dtmfParent, [
    'dtmfSequence' => ['1111', '2222'],
    'subflowLoader' => static fn(int $id): ?array => $id === 55 ? $dtmfChild : null,
]);
assertEq('1111', $dtmfSim['finalVariables']['first'] ?? '', 'subflow consumed first DTMF input');
assertEq('2222', $dtmfSim['finalVariables']['second'] ?? '', 'parent advanced to second DTMF input after subflow return');

// [M-10] FlowHttpClient fails closed when authType requires a missing secret
$missingSecretThrew = false;
try {
    VisualIvrHttpClient::buildRequest(
        ['method' => 'GET', 'url' => 'https://api.example.com/secure', 'authType' => 'bearer', 'secretId' => 999],
        [],
        static fn(int $id): ?string => null
    );
} catch (RuntimeException) {
    $missingSecretThrew = true;
}
assertTrue($missingSecretThrew, 'FlowHttpClient fails closed when configured secret is missing');

// [L-06] External dynamic {{var}} transfer preserves leading '+' for E.164 dialing
$extPlusFlow = [
    'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ['id' => 'tr', 'type' => 'transfer', 'position' => ['x' => 200, 'y' => 0], 'data' => ['destType' => 'external', 'destId' => '{{target_phone}}']],
    ],
    'edges' => [
        ['id' => 'e1', 'source' => 'start', 'target' => 'tr', 'sourceHandle' => 'next'],
    ],
];
$extPlusConf = VisualIvrFlowCompiler::compileFlowVersion(12, 1, 'ExtPlus', $extPlusFlow, ['exec_token' => str_repeat('c', 64)]);
assertContains('${FILTER(0-9+,${VFU_target_phone})}', $extPlusConf, 'external dynamic transfer preserves + in FILTER');

echo "VisualIvrTest: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
