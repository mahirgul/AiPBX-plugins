<?php
/**
 * php tests/actions_flow.php [path/to/AiPBX/web/src/services/AgentCallControl.php]
 * or AIPBX_CORE_DIR=<an AiPBX checkout> php tests/actions_flow.php
 *
 * Runs hangup, transfer and listen end to end with the core's own call-control functions
 * (findCallerChannelForAgent, redirectAgentCaller, agentDialScope) loaded from an AiPBX
 * checkout. Asterisk is replaced: the CLI answers with the fixtures and sendAMICommand
 * records what would go to AMI and answers Success.
 */
declare(strict_types=1);

$core = $argv[1] ?? (getenv('AIPBX_CORE_DIR') ? rtrim((string) getenv('AIPBX_CORE_DIR'), '/') . '/web/src/services/AgentCallControl.php' : '');
if (!is_file($core)) {
    fwrite(STDERR, "usage: php tests/actions_flow.php <AiPBX>/web/src/services/AgentCallControl.php (or set AIPBX_CORE_DIR)\n");
    exit(2);
}
// The core file defines sendAMICommand too: load it under another name and record AMI here.
$src = file_get_contents($core);
$src = preg_replace('/^<\?php/', '', $src);
$src = str_replace('function sendAMICommand(', 'function core_sendAMICommand_unused(', $src);
eval($src);
$GLOBALS['ami'] = [];
$GLOBALS['ami_answer'] = "Response: Success\r\nMessage: ok\r\n\r\n";
function sendAMICommand($cmd, ?string $completionEvent = null) { $GLOBALS['ami'][] = $cmd; return $GLOBALS['ami_answer']; }
function getDB(): PDO { return new class extends PDO { public function __construct() {} }; }
$GLOBALS['audit'] = [];
function writeAuditLog($domain, $type, $id, $label, $action, $user = null) { $GLOBALS['audit'][] = [$domain, $type, $id, $label, $action, $user]; }

require dirname(__DIR__) . '/lib/Actions.php';
$raw = require __DIR__ . '/fixtures.php';
OperatorPanel::$cliRunner = static fn(string $cmd): ?array => $cmd === 'core show channels concise' ? $raw['channels'] : null;
$calls = OperatorPanel::callsByExtension(OperatorPanel::parseChannels($raw['channels']));
$id = static fn(string $ext): string => $calls[$ext][0]['id'];

$fail = 0;
$check = static function (string $what, $got, $want) use (&$fail): void {
    if ($got === $want) { echo "ok   $what\n"; return; }
    $fail++;
    echo "FAIL $what\n     got:  " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n     want: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
};
$op = ['id' => 7, 'role' => 'admin', 'extension' => '150', 'outbound_group' => 1, 'permission_group_id' => 3];
$go = static function (string $a, array $post, array $u = []) use ($op): array {
    $GLOBALS['ami'] = [];
    return OperatorPanelActions::run($a, $post, $u ?: $op, []);
};

// hangup
$check('hangup answered outside call', $go('hangup', ['ext' => '100', 'call_id' => $id('100')]), ['ok' => true]);
$check('hangup sends one Hangup on 100\'s leg', $GLOBALS['ami'], ["Action: Hangup\r\nChannel: PJSIP/100-sip-00000102\r\nCause: 16\r\n\r\n"]);
$check('audit written', $GLOBALS['audit'][0], ['plugins', 'operator-panel', '100', 'Operator Panel: hung up the call of 100', 'update', 7]);
$check('hangup a ringing call', [$go('hangup', ['ext' => '101', 'call_id' => $id('101')]), $GLOBALS['ami']], [['ok' => true], ["Action: Hangup\r\nChannel: PJSIP/101-sip-00000104\r\nCause: 16\r\n\r\n"]]);
$check('stale call id: nothing sent', [$go('hangup', ['ext' => '100', 'call_id' => $id('205')]), $GLOBALS['ami']], [['ok' => false, 'error' => 'gone'], []]);

// transfer
$r = $go('transfer', ['ext' => '100', 'call_id' => $id('100'), 'to' => '205']);
$check('transfer outside caller of 100', $r, ['ok' => true]);
$check('redirects the CALLER (trunk leg), under the operator\'s permission group', $GLOBALS['ami'], [
    "Action: Setvar\r\nChannel: PJSIP/operador_principal-00000101\r\nVariable: __PERMISSION_GROUP_ID\r\nValue: 3\r\n\r\n",
    "Action: Redirect\r\nChannel: PJSIP/operador_principal-00000101\r\nContext: cc-internal\r\nExten: 205\r\nPriority: 1\r\n\r\n",
]);
$go('transfer', ['ext' => '300', 'call_id' => $id('300'), 'to' => '301']);
$check('queue call: the caller across the Local pair is redirected, not the Local half', $GLOBALS['ami'][1] ?? null,
    "Action: Redirect\r\nChannel: PJSIP/operador_principal-00000109\r\nContext: cc-internal\r\nExten: 301\r\nPriority: 1\r\n\r\n");
$go('transfer', ['ext' => '205', 'call_id' => $id('205'), 'to' => '+447700900222'], ['outbound_group' => 2] + $op);
$check('internal call: the other extension is redirected, in the operator\'s outbound group', $GLOBALS['ami'][1] ?? null,
    "Action: Redirect\r\nChannel: PJSIP/201-webrtc-00000107\r\nContext: from-internal-web-2\r\nExten: +447700900222\r\nPriority: 1\r\n\r\n");
$check('ringing call cannot be transferred', [$go('transfer', ['ext' => '101', 'call_id' => $id('101'), 'to' => '205']), $GLOBALS['ami']], [['ok' => false, 'error' => 'not_talking'], []]);
$check('conference leg cannot be transferred', $go('transfer', ['ext' => '401', 'call_id' => $id('401'), 'to' => '205']), ['ok' => false, 'error' => 'not_talking']);

// listen
$check('listen to 300', [$go('spy', ['ext' => '300', 'call_id' => $id('300')]), $GLOBALS['ami']], [['ok' => true], [
    "Action: Originate\r\nChannel: Local/150@from-internal-pbx-ortak/n\r\nApplication: ChanSpy\r\nData: PJSIP/300-webrtc-0000000b,qE\r\nCallerID: SPY: 300 <*90>\r\nAsync: true\r\n\r\n"]]);
$check('cannot listen to a ringing phone', $go('barge', ['ext' => '101', 'call_id' => $id('101')]), ['ok' => false, 'error' => 'not_talking']);
$check('cannot listen to a voicemail session', $go('spy', ['ext' => '302', 'call_id' => $id('302')]), ['ok' => false, 'error' => 'not_talking']);

// PBX says no
$GLOBALS['ami_answer'] = "Response: Error\r\nMessage: No such channel\r\n\r\n";
$n = count($GLOBALS['audit']);
$check('PBX refusal reported, no audit', [$go('hangup', ['ext' => '100', 'call_id' => $id('100')]), count($GLOBALS['audit']) === $n], [['ok' => false, 'error' => 'refused'], true]);
$GLOBALS['ami_answer'] = "Response: Success\r\n\r\n";

// Asterisk down
OperatorPanel::$cliRunner = static fn(string $cmd): ?array => null;
$check('Asterisk down', $go('hangup', ['ext' => '100', 'call_id' => $id('100')]), ['ok' => false, 'error' => 'no_asterisk']);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
