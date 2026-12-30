<?php
/**
 * php tests/parsers.php — parser and builder checks against fixtures, no Asterisk or database.
 * Exits non-zero on the first failure.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/lib/OperatorPanel.php';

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
$settings = ['groups' => "Recepción: 100-103\nVentas: 200-207\nSoporte: 300-305"];
$s = OperatorPanel::build($raw, $settings);
$x = [];
foreach ($s['extensions'] as $e) {
    $x[$e['ext']] = $e;
}

// endpoints
$ep = OperatorPanel::parseEndpoints($raw['endpoints']);
$check('endpoint with spaces in state', $ep['102-sip'] ?? null, 'Not in use');
$check('trunk endpoint', $ep['operador_backup'] ?? null, 'Unavailable');

// extension states
$check('100 talking on an incoming outside call', [$x['100']['state'], $x['100']['call']['dir'], $x['100']['call']['other']], ['busy', 'in', '07700900123']);
$check('101 ringing from 202, named', [$x['101']['state'], $x['101']['call']['other'], $x['101']['call']['other_name'] ?? ''], ['ringing', '202', 'Marta Iglesias']);
$check('202 dialing 101', [$x['202']['state'], $x['202']['call']['dir'], $x['202']['call']['other']], ['dialing', 'out', '101']);
$check('200 outgoing to the dialed number', [$x['200']['call']['dir'], $x['200']['call']['other'], $x['200']['call']['duration']], ['out', '01134960456', 95]);
$check('205 incoming from 201', [$x['205']['call']['dir'], $x['205']['call']['other']], ['in', '201']);
$check('300 queue call through a Local pair', [$x['300']['state'], $x['300']['call']['other']], ['busy', '07700900766']);
$check('302 in voicemail', [$x['302']['call']['where'], $x['302']['call']['other']], ['voicemail', '']);
$check('401 in conference', $x['401']['call']['where'], 'conference:8000');
$check('103 offline', $x['103']['state'], 'offline');
$check('203 DND while registered', $x['203']['state'], 'dnd');
$check('400 DND', [$x['400']['state'], $x['400']['dnd']], ['dnd', true]);
$check('102 free', $x['102']['state'], 'available');
$check('204 two devices', $x['204']['devices'], ['sip' => true, 'webrtc' => false, 'mobile' => true]);
$check('202 paused in a queue with reason', [$x['202']['paused'], $x['202']['pause_reason']], [true, 'Comida']);

// queues
$q = [];
foreach ($s['queues'] as $one) {
    $q[$one['name']] = $one;
}
$check('queue title from database', $q['soporte']['title'], 'Soporte técnico');
$check('queue header figures', [$q['soporte']['waiting'], $q['soporte']['strategy'], $q['soporte']['holdtime'], $q['soporte']['completed'], $q['soporte']['abandoned'], $q['soporte']['sl']],
    [2, 'ringall', 41, 58, 6, '79.3%']);
$check('waiting callers with caller id and wait', array_map(static fn($c) => [$c['pos'], $c['cid'], $c['wait']], $q['soporte']['callers']),
    [[1, '07700900099', 95], [2, '07700900322', 48]]);
$check('members parsed, one without a display name', count($q['soporte']['members']), 7);
$m = array_column($q['soporte']['members'], null, 'ext');
$check('paused member reason', [$m['301']['paused'], $m['301']['reason'], $m['301']['status']], [true, 'Formación', 'idle']);
$check('ringing / unavailable members', [$m['303']['status'], $m['305']['status']], ['ringing', 'offline']);
$check('member name from users', $m['300']['name'], 'Soporte 1');
$check('member without display name', [$m['306']['status'] ?? null, $m['306']['dynamic'] ?? null], ['idle', true]);
$check('caller lines are not members', in_array('operador_principal', array_column($q['soporte']['members'], 'ext'), true), false);

// hours in the wait
$hq = OperatorPanel::parseQueueShow(["q1 has 1 calls (max unlimited) in 'ringall' strategy (0s holdtime, 0s talktime), W:0, C:0, A:0, SL:0.0%", '   Callers: ', '      1. PJSIP/t-1 (wait:1:02:03, prio:0)']);
$check('wait with hours', $hq['q1']['callers'][0]['wait'], 3723);
$check('queue with no members', OperatorPanel::parseQueueShow(["empty has 0 calls (max unlimited) in 'ringall' strategy (0s holdtime, 0s talktime), W:0, C:0, A:0, SL:0.0%", '   No Members', '   No Callers'])['empty']['members'], []);

// parking, conferences, trunks
$check('parked call', $s['parking'], [['space' => '701', 'cid' => '07700900344', 'from' => '100', 'duration' => 75]]);
$conf = array_column($s['conferences'], null, 'room');
$check('conference members with names and mute', array_map(static fn($c) => [$c['ext'], $c['name'], $c['muted'], $c['admin']], $conf['8000']['members']),
    [['401', 'Administración', false, true], ['402', 'Contabilidad', true, false]]);
$check('empty conference room listed', $conf['8001']['members'], []);
$t = array_column($s['trunks'], null, 'name');
$check('trunk up with active calls', [$t['operador_principal']['status'], $t['operador_principal']['calls']], ['idle', 7]);
$check('trunk down', $t['operador_backup']['status'], 'down');
$check('disabled trunk', $t['moviles']['enabled'], false);
$check('trunk name that prefixes another counts only its own channels', $t['operador']['calls'], 0);

// groups
$check('groups from setting', array_map(static fn($g) => [$g['name'], count($g['exts'])], $s['groups']),
    [['Recepción', 4], ['Ventas', 8], ['Soporte', 6], ['', 5]]);
$check('no group setting: one block', OperatorPanel::groups('', ['1', '2']), [['name' => '', 'exts' => ['1', '2']]]);
$check('junk group lines ignored', OperatorPanel::groups("nonsense\n: 1\nA: 999", ['1']), [['name' => '', 'exts' => ['1']]]);

// per-user favorites applied cleanly after build/cache
$withFavs = OperatorPanel::applyUserFavorites($s, ['204', '401']);
$favExts = array_values(array_map(static fn($e) => $e['ext'], array_filter($withFavs['extensions'], static fn($e) => !empty($e['favorite']))));
$check('applyUserFavorites marks only matching extensions', $favExts, ['204', '401']);
$check('original cached state stays unmodified', array_values(array_filter($s['extensions'], static fn($e) => !empty($e['favorite']))), []);

// user_id forwarded when present in sys_users rows
$rawWithId = $raw;
$rawWithId['users'][0]['id'] = 42;
$rawWithId['push_extensions'] = ['103', '400'];
$sWithId = OperatorPanel::build($rawWithId, []);
$xWithId = array_column($sWithId['extensions'], null, 'ext');
$check('user_id preserved for favorite toggle', $sWithId['extensions'][0]['user_id'], 42);
$check('offline extension with active push resolves to standby', $xWithId['103']['state'], 'standby');
$check('DND takes priority over push standby', $xWithId['400']['state'], 'dnd');

// Asterisk down: nothing claims to be free
$down = OperatorPanel::build(['asterisk' => false, 'users' => $raw['users']], []);
$check('Asterisk down → unknown, not offline or free', array_unique(array_column($down['extensions'], 'state')), ['unknown']);
$check('Asterisk down flag', $down['asterisk'], false);

// hostile caller id stays data
$evil = $raw;
$evil['channels'][] = implode('!', ['PJSIP/104-sip-000000ff', 'from-internal-pbx', '104', '1', 'Ringing', 'AppDial', '(Outgoing Line)', '<img src=x onerror=alert(1)>', '', '', '3', '2', '', 'u']);
$evil['users'][] = ['extension' => '104', 'full_name' => 'Test', 'dnd_enabled' => 0];
$e = OperatorPanel::build($evil, []);
$last = end($e['extensions']);
$check('caller id passed through as plain data (escaped by the page script)', $last['call']['other'], '<img src=x onerror=alert(1)>');

// access
$check('default roles', OperatorPanel::allowedRoles([]), ['admin', 'cc_manager', 'read_only_admin']);
$check('cc_agent not allowed by default', OperatorPanel::userMayView(['role' => 'cc_agent'], []), false);
$check('admin allowed', OperatorPanel::userMayView(['role' => 'admin'], []), true);
$check('custom role list', OperatorPanel::userMayView(['role' => 'cc_agent'], ['visible_roles' => 'admin, cc_agent']), true);

// words: every language has the same keys and the same %1/%2 placeholders as English
$words = require dirname(__DIR__) . '/lib/i18n.php';
$en = $words('en');
$marks = static fn(array $w): array => array_map(static function (string $v): array {
    preg_match_all('/%\d/', $v, $m);
    sort($m[0]);
    return $m[0];
}, $w);
foreach (['es', 'tr', 'de'] as $code) {
    $w = $words($code . '_XX');
    $check("words $code: same keys as English", array_keys($w), array_keys($en));
    $check("words $code: same placeholders as English", $marks($w), $marks($en));
    $check("words $code: not the English list", $w !== $en, true);
}
$check('other languages get English', $words('fr'), $en);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
