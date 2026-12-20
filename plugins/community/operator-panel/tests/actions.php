<?php
/**
 * php tests/actions.php: checks for the call actions' pure parts (roles, input, AMI command
 * strings, call lookup) against the fixtures. No Asterisk, AMI or database.
 * Exits non-zero when a check fails.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/lib/Actions.php';

$fail = 0;
$check = static function (string $what, $got, $want) use (&$fail): void {
    if ($got === $want) {
        echo "ok   $what\n";
        return;
    }
    $fail++;
    echo "FAIL $what\n     got:  " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n     want: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
};

$raw = require __DIR__ . '/fixtures.php';
$channels = OperatorPanel::parseChannels($raw['channels']);
$calls = OperatorPanel::callsByExtension($channels);

// ---- roles
$user = static fn(string $role, string $ext = '150'): array => ['id' => 1, 'role' => $role, 'extension' => $ext];
$check('kinds', [OperatorPanelActions::kindOf('hangup'), OperatorPanelActions::kindOf('transfer'), OperatorPanelActions::kindOf('barge'), OperatorPanelActions::kindOf('state'), OperatorPanelActions::kindOf('')],
    ['control', 'control', 'listen', null, null]);
$check('admin may control and listen by default', [OperatorPanelActions::may($user('admin'), [], 'control'), OperatorPanelActions::may($user('admin'), [], 'listen')], [true, true]);
$check('read_only_admin sees the panel but never acts', [OperatorPanel::userMayView($user('read_only_admin'), []), OperatorPanelActions::may($user('read_only_admin'), [], 'control'), OperatorPanelActions::may($user('read_only_admin'), [], 'listen')],
    [true, false, false]);
$check('read_only_admin in the setting is ignored', OperatorPanelActions::may($user('read_only_admin'), ['control_roles' => 'read_only_admin,admin'], 'control'), false);
$check('empty setting: nobody', OperatorPanelActions::may($user('admin'), ['control_roles' => ''], 'control'), false);
$receptionist = ['visible_roles' => 'admin,user', 'control_roles' => 'admin,user', 'listen_roles' => 'admin'];
$check('receptionist role: control yes, listen no', [OperatorPanelActions::may($user('user'), $receptionist, 'control'), OperatorPanelActions::may($user('user'), $receptionist, 'listen')], [true, false]);
$check('a role that cannot open the panel cannot act', OperatorPanelActions::may($user('cc_agent'), ['control_roles' => 'cc_agent'], 'control'), false);
$check('unknown kind', OperatorPanelActions::rolesFor([], 'nope'), []);

// ---- input
$check('ext', [OperatorPanelActions::cleanExt('205'), OperatorPanelActions::cleanExt(' 205 '), OperatorPanelActions::cleanExt('205x'), OperatorPanelActions::cleanExt("205\r\nAction: Command"), OperatorPanelActions::cleanExt('')],
    ['205', '205', null, null, null]);
$check('target', [OperatorPanelActions::cleanTarget('101'), OperatorPanelActions::cleanTarget('+44 7700-900-123'), OperatorPanelActions::cleanTarget('(0113) 496 0456'), OperatorPanelActions::cleanTarget('*97'), OperatorPanelActions::cleanTarget('1+2'), OperatorPanelActions::cleanTarget("101\r\nAction: Originate"), OperatorPanelActions::cleanTarget('')],
    ['101', '+447700900123', '01134960456', null, null, null, null]);
$check('call id', [OperatorPanelActions::cleanCallId('1734700000.123'), OperatorPanelActions::cleanCallId('pbx-1734700000.12'), OperatorPanelActions::cleanCallId("1\r\n"), OperatorPanelActions::cleanCallId('a b')],
    ['1734700000.123', 'pbx-1734700000.12', null, null]);
$check('a trailing newline never passes', [OperatorPanelActions::cleanCallId("1\n"), OperatorPanelActions::safeChannel("PJSIP/x-1\n"), OperatorPanelActions::hangupCommand("PJSIP/100-sip-00000102\n")], [null, false, null]);
$check('safe channel names', [OperatorPanelActions::safeChannel('PJSIP/operador_principal-00000101'), OperatorPanelActions::safeChannel('Local/300@from-internal-pbx-0000000a;1'), OperatorPanelActions::safeChannel("PJSIP/x\r\nAction: Command"), OperatorPanelActions::safeChannel('PJSIP/a b')],
    [true, true, false, false]);

// ---- call lookup: the action hits the call the tile showed
$id100 = $calls['100'][0]['id'];
$check('tile JSON carries the call id but not the channel name', array_key_exists('leg', OperatorPanel::build($raw, [])['extensions'][0]['call']) || !isset(OperatorPanel::build($raw, [])['extensions'][0]['call']['id']), false);
$check('find the shown call', OperatorPanelActions::findCall($calls, '100', $id100)['leg'] ?? null, 'PJSIP/100-sip-00000102');
$check('another extension\'s call id does not match', OperatorPanelActions::findCall($calls, '100', $calls['205'][0]['id']), null);
$check('an ended call is gone', OperatorPanelActions::findCall($calls, '100', 'uid-ended'), null);
$check('ringing call found (may be hung up)', OperatorPanelActions::findCall($calls, '101', $calls['101'][0]['id'])['state'] ?? null, 'ringing');

// ---- AMI commands
$check('hangup the device leg only', OperatorPanelActions::hangupCommand('PJSIP/100-sip-00000102'), "Action: Hangup\r\nChannel: PJSIP/100-sip-00000102\r\nCause: 16\r\n\r\n");
$check('no hangup of a trunk or Local channel', [OperatorPanelActions::hangupCommand('PJSIP/operador_principal-00000101'), OperatorPanelActions::hangupCommand('Local/300@from-internal-pbx-0000000a;1')], [null, null]);
$check('spy: operator phones first, then ChanSpy on the exact leg', OperatorPanelActions::spyCommand('150', 'PJSIP/300-webrtc-0000000b', 'spy'),
    "Action: Originate\r\nChannel: Local/150@from-internal-pbx-ortak/n\r\nApplication: ChanSpy\r\nData: PJSIP/300-webrtc-0000000b,qE\r\nCallerID: SPY: 300 <*90>\r\nAsync: true\r\n\r\n");
$check('whisper and barge flags', [substr_count((string) OperatorPanelActions::spyCommand('150', 'PJSIP/300-webrtc-0000000b', 'whisper'), ',qwE'), substr_count((string) OperatorPanelActions::spyCommand('150', 'PJSIP/300-webrtc-0000000b', 'barge'), ',qBE')], [1, 1]);
$check('spy refuses unknown modes, bad operator and non-device legs', [OperatorPanelActions::spyCommand('150', 'PJSIP/300-webrtc-0000000b', 'record'), OperatorPanelActions::spyCommand('15 0', 'PJSIP/300-webrtc-0000000b', 'spy'), OperatorPanelActions::spyCommand('150', 'PJSIP/operador_principal-00000109', 'spy')],
    [null, null, null]);

// ---- run(): refusals that happen before Asterisk is touched
$run = static fn(string $a, array $post, array $u, array $s = []): array => OperatorPanelActions::run($a, $post, $u, $s);
$check('unknown action', $run('reboot', [], $user('admin')), ['ok' => false, 'error' => 'unknown']);
$check('read_only_admin refused', $run('hangup', ['ext' => '100', 'call_id' => $id100], $user('read_only_admin')), ['ok' => false, 'error' => 'forbidden']);
$check('bad ext refused', $run('hangup', ['ext' => '100;1', 'call_id' => $id100], $user('admin')), ['ok' => false, 'error' => 'bad_request']);
$check('bad transfer target refused', $run('transfer', ['ext' => '100', 'call_id' => $id100, 'to' => '*97'], $user('admin')), ['ok' => false, 'error' => 'bad_target']);
$check('transfer to itself refused', $run('transfer', ['ext' => '100', 'call_id' => $id100, 'to' => '100'], $user('admin')), ['ok' => false, 'error' => 'same_target']);
$check('listen without own extension', $run('spy', ['ext' => '100', 'call_id' => $id100], $user('admin', '')), ['ok' => false, 'error' => 'no_own_ext']);
$check('listen to own extension', $run('spy', ['ext' => '100', 'call_id' => $id100], $user('admin', '100')), ['ok' => false, 'error' => 'self']);
$check('core helpers missing: fail closed', $run('hangup', ['ext' => '100', 'call_id' => $id100], $user('admin')), ['ok' => false, 'error' => 'unavailable']);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
