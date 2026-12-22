<?php

declare(strict_types=1);

// php plugins/community/zammad/tests/zammad_test.php (AIPBX_CORE_DIR = an AiPBX checkout)
// The calls come from AiPBX's own CallEventTracker; Zammad is a fake that answers like
// Integration::CtiController / Cti::Log.process (Zammad 7.3).

$root = dirname(__DIR__, 4);
$core = getenv('AIPBX_CORE_DIR') ?: dirname($root) . '/AiPBX';
require_once $core . '/web/src/services/CallEventTracker.php';

/** The plugin key-value store, in memory. */
final class PluginManager
{
    /** @var array<string, mixed> */
    public static array $kv = [];

    public static function kvGet(string $slug, string $collection, string $key): ?array
    {
        $k = "{$slug}/{$collection}/{$key}";
        return array_key_exists($k, self::$kv) ? ['key' => $key, 'value' => self::$kv[$k]] : null;
    }

    public static function kvSet(string $slug, string $collection, string $key, mixed $value): void
    {
        self::$kv["{$slug}/{$collection}/{$key}"] = json_decode((string) json_encode($value), true);
    }

    public static function isServiceEnforced(string $slug): bool
    {
        return false;
    }

    /** @return list<array<string, mixed>> */
    public static function log(): array
    {
        $out = [];
        foreach (self::$kv as $k => $v) {
            if (str_starts_with($k, 'zammad/log/')) {
                $out[] = $v;
            }
        }
        return $out;
    }
}

require_once $root . '/plugins/community/zammad/lib/ZammadCti.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** A Zammad CTI endpoint: one log entry per callId, like Cti::Log.process. */
final class FakeZammad
{
    /** @var list<array<string, string>> */
    public array $requests = [];
    /** @var array<string, string> callId => state */
    public array $calls = [];
    public bool $down = false;

    /** @return array{complete: bool, status: int, body: string} */
    public function __invoke(array $p): array
    {
        if ($this->down) {
            return ['complete' => false, 'status' => 0, 'body' => ''];
        }
        $this->requests[] = $p;
        if (!in_array($p['direction'] ?? '', ['in', 'out'], true)) {
            return ['complete' => true, 'status' => 422, 'body' => '{"error":"Invalid \'direction\'!"}'];
        }
        $id = $p['callId'];
        if ($p['event'] === 'newCall') {
            if (isset($this->calls[$id])) {
                return ['complete' => true, 'status' => 422, 'body' => '{"error":"call_id ' . $id . ' already exists!"}'];
            }
            $this->calls[$id] = 'newCall';
            return ['complete' => true, 'status' => 200, 'body' => '{}'];
        }
        if (!isset($this->calls[$id])) {
            return ['complete' => true, 'status' => 422, 'body' => '{"error":"No such call_id ' . $id . '"}'];
        }
        $this->calls[$id] = $p['event'];
        return ['complete' => true, 'status' => 200, 'body' => '{}'];
    }

    /** @return list<string> */
    public function events(string $callId): array
    {
        return array_values(array_map(static fn(array $r): string => $r['event'], array_filter($this->requests, static fn(array $r): bool => ($r['callId'] ?? '') === $callId)));
    }

    /** @return array<string, string> */
    public function last(string $callId, string $event): array
    {
        foreach (array_reverse($this->requests) as $r) {
            if (($r['callId'] ?? '') === $callId && $r['event'] === $event) {
                return $r;
            }
        }
        throw new RuntimeException("No {$event} for {$callId}");
    }
}

$settings = [
    'send_calls' => '1',
    'endpoint' => 'https://zammad.example.com/api/v1/cti/Abcdefghijklmnop1234',
    'country_code' => '44',
    'agent_map' => "# comment\n1001 = agent2@example.com\n",
];
$zammad = new FakeZammad();
$tracker = new CallEventTracker(['provider'], static fn(string $number): ?array => null);
$feed = static function (array $amiEvents) use ($tracker, $zammad, &$settings): void {
    $t = 1700000000;
    foreach ($amiEvents as $ev) {
        foreach ($tracker->handle($ev, $t += 2) as [$name, $data]) {
            ZammadCti::handle($name, ['event' => $name, 'data' => $data], $settings, $zammad);
        }
    }
};

// 1. Inbound through a queue, answered by 1000, transferred to 1001.
$in = ['Channel' => 'PJSIP/provider-00000001', 'Uniqueid' => '1700.1', 'Linkedid' => '1700.1'];
$feed([
    ['Event' => 'Newchannel', 'CallerIDNum' => '07700 900123', 'Exten' => '+442079460100'] + $in,
    ['Event' => 'QueueCallerJoin', 'Queue' => 'support'] + $in,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/1000-00000002', 'DestUniqueid' => '1700.2'] + $in,
    ['Event' => 'DialEnd', 'DestUniqueid' => '1700.2', 'DialStatus' => 'ANSWER'] + $in,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/1001-00000003', 'DestUniqueid' => '1700.3'] + $in,
    ['Event' => 'DialEnd', 'DestUniqueid' => '1700.3', 'DialStatus' => 'ANSWER'] + $in,
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/1000-00000002', 'Uniqueid' => '1700.2', 'Linkedid' => '1700.1'],
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-00000003', 'Uniqueid' => '1700.3', 'Linkedid' => '1700.1'],
    ['Event' => 'Hangup'] + $in,
]);
check($zammad->events('1700.1') === ['newCall', 'answer', 'hangup'], 'Inbound: newCall, one answer (no second one on transfer), hangup. Got ' . json_encode($zammad->events('1700.1')));
$new = $zammad->last('1700.1', 'newCall');
check($new['direction'] === 'in' && $new['from'] === '447700900123' && $new['to'] === '442079460100', 'Inbound newCall numbers: ' . json_encode($new));
check(!isset($new['queue']), 'The queue is not known when the call starts ringing.');
check($zammad->last('1700.1', 'answer')['answeringNumber'] === '1000' && !isset($zammad->last('1700.1', 'answer')['user']), 'The first agent answers; 1000 has no login mapped.');
$hang = $zammad->last('1700.1', 'hangup');
check($hang['cause'] === 'normalClearing' && $hang['answeringNumber'] === '1001', 'Hangup names the last agent: ' . json_encode($hang));

// 2. Inbound, the caller gives up in the queue.
$ab = ['Channel' => 'PJSIP/provider-00000010', 'Uniqueid' => '1701.1', 'Linkedid' => '1701.1'];
$feed([
    ['Event' => 'Newchannel', 'CallerIDNum' => '+44 20 7946 0000', 'Exten' => '02079460100'] + $ab,
    ['Event' => 'QueueCallerJoin', 'Queue' => 'support'] + $ab,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/1000-00000011', 'DestUniqueid' => '1701.2'] + $ab,
    ['Event' => 'QueueCallerAbandon', 'Queue' => 'support'] + $ab,
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/1000-00000011', 'Uniqueid' => '1701.2', 'Linkedid' => '1701.1'],
    ['Event' => 'Hangup'] + $ab,
]);
check($zammad->events('1701.1') === ['newCall', 'hangup'], 'Abandoned: newCall and hangup only.');
check($zammad->last('1701.1', 'newCall')['from'] === '442079460000', 'A + number is sent as it is, without +.');
check($zammad->last('1701.1', 'hangup')['cause'] === 'cancel' && !isset($zammad->last('1701.1', 'hangup')['answeringNumber']), 'An unanswered inbound call is a cancel, so Zammad lists it as missed.');

// 3. Outbound from 1001, answered.
$out = ['Channel' => 'PJSIP/1001-00000020', 'Uniqueid' => '1702.1', 'Linkedid' => '1702.1'];
$feed([
    ['Event' => 'Newchannel', 'CallerIDNum' => '1001', 'CallerIDName' => 'Agent Two', 'Exten' => '0044 113 496 0123'] + $out,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/provider-00000021', 'DestUniqueid' => '1702.2', 'Exten' => 's'] + $out,
    ['Event' => 'DialEnd', 'DestUniqueid' => '1702.2', 'DialStatus' => 'ANSWER'] + $out,
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/provider-00000021', 'Uniqueid' => '1702.2', 'Linkedid' => '1702.1'],
    ['Event' => 'Hangup'] + $out,
]);
check($zammad->events('1702.1') === ['newCall', 'answer', 'hangup'], 'Outbound: newCall, answer, hangup.');
$o = $zammad->last('1702.1', 'newCall');
check($o['direction'] === 'out' && $o['from'] === '1001' && $o['to'] === '441134960123' && $o['user'] === 'Agent Two', 'Outbound newCall: ' . json_encode($o));
check(!isset($zammad->last('1702.1', 'answer')['user']), 'Outbound answer sends no user: Zammad would write it over the customer name.');
check(ZammadCti::build('call.answered', ['linkedid' => '1', 'direction' => 'inbound', 'agent_extension' => '1001'], ['agents' => ['1001' => 'agent2@example.com']])['user'] === 'agent2@example.com', 'Inbound, a mapped extension also sends its Zammad login.');

// 4. Internal calls stay on the PBX.
$int = ['Channel' => 'PJSIP/1000-00000030', 'Uniqueid' => '1703.1', 'Linkedid' => '1703.1'];
$before = count($zammad->requests);
$feed([
    ['Event' => 'Newchannel', 'CallerIDNum' => '1000', 'Exten' => '1001'] + $int,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/1001-00000031', 'DestUniqueid' => '1703.2'] + $int,
    ['Event' => 'DialEnd', 'DestUniqueid' => '1703.2', 'DialStatus' => 'ANSWER'] + $int,
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-00000031', 'Uniqueid' => '1703.2', 'Linkedid' => '1703.1'],
    ['Event' => 'Hangup'] + $int,
]);
check(count($zammad->requests) === $before, 'Internal calls are not sent.');

// 5. A repeated event does not send a second newCall.
$data = ['linkedid' => '1700.1', 'direction' => 'inbound', 'did' => '02079460100', 'caller' => ['number' => '7700900123']];
ZammadCti::handle('call.ringing', ['data' => $data], $settings, $zammad);
check($zammad->events('1700.1') === ['newCall', 'answer', 'hangup'], 'A replayed ringing event is skipped.');

// 6. Zammad down: nothing throws, the rest of the call is skipped, the log says why.
$zammad->down = true;
$down = ['Channel' => 'PJSIP/provider-00000040', 'Uniqueid' => '1704.1', 'Linkedid' => '1704.1'];
$feed([
    ['Event' => 'Newchannel', 'CallerIDNum' => '7700900001', 'Exten' => '02079460100'] + $down,
    ['Event' => 'DialBegin', 'DestChannel' => 'PJSIP/1000-00000041', 'DestUniqueid' => '1704.2'] + $down,
    ['Event' => 'DialEnd', 'DestUniqueid' => '1704.2', 'DialStatus' => 'ANSWER'] + $down,
    ['Event' => 'Hangup', 'Channel' => 'PJSIP/1000-00000041', 'Uniqueid' => '1704.2', 'Linkedid' => '1704.1'],
    ['Event' => 'Hangup'] + $down,
]);
$zammad->down = false;
check(PluginManager::kvGet('zammad', 'calls', '1704.1')['value']['state'] === 'failed', 'A newCall that did not get through marks the call failed.');
$errors = array_filter(PluginManager::log(), static fn(array $e): bool => $e['result'] === 'error' && ($e['event'] ?? '') === 'newCall');
check(count($errors) === 1 && $errors[array_key_first($errors)]['detail'] === 'Zammad did not answer.', 'One logged error for the call, not three.');

// 7. Bad settings are logged, never thrown (five errors in a row would switch the plugin off).
ZammadCti::handle('call.ringing', ['data' => $data], ['send_calls' => '1', 'endpoint' => 'http://zammad.example.com/api/v1/cti/Abcdefghijklmnop1234'], $zammad);
$last = PluginManager::log()[array_key_last(PluginManager::log())];
check($last['result'] === 'error' && str_contains($last['detail'], 'https://'), 'Plain HTTP is refused unless allowed.');
ZammadCti::handle('call.ringing', ['data' => $data], ['send_calls' => '0'] + $settings, static fn(): never => throw new LogicException('Off means off.'));

// 8. Validation.
foreach (['https://z.example.com/api/v1/cti/short', 'https://u:p@z.example.com/api/v1/cti/Abcdefghijklmnop1234',
    'https://z.example.com/api/v1/cti/Abcdefghijklmnop1234?x=1', 'ftp://z.example.com/api/v1/cti/Abcdefghijklmnop1234',
    'https://z.example.com/api/v1/users/Abcdefghijklmnop1234'] as $bad) {
    try {
        ZammadCti::endpoint($bad, true);
        throw new LogicException("Accepted {$bad}");
    } catch (InvalidArgumentException) {
    }
}
check(ZammadCti::endpoint(' http://zammad:8080/api/v1/cti/Abc_def-ghijklmnop12 ', true) === 'http://zammad:8080/api/v1/cti/Abc_def-ghijklmnop12', 'HTTP with a port when allowed.');
check(ZammadCti::number('7700 900 456', '44') === '447700900456' && ZammadCti::number('0113 496 0999', '44') === '441134960999'
    && ZammadCti::number('447700900123', '44') === '447700900123' && ZammadCti::number('1000', '44') === '1000'
    && ZammadCti::number('anonymous', '44') === 'anonymous' && ZammadCti::number('7700900123') === '7700900123', 'Number normalization.');
foreach (["1000", "1000=a\n1000=b", "1000=a b"] as $bad) {
    try {
        ZammadCti::agentMap($bad);
        throw new LogicException("Accepted agent map {$bad}");
    } catch (InvalidArgumentException) {
    }
}
foreach (['+34', '0', '1234'] as $bad) {
    try {
        ZammadCti::countryCode($bad);
        throw new LogicException("Accepted country code {$bad}");
    } catch (InvalidArgumentException) {
    }
}
check(ZammadCti::build('call.offered', $data) === null && ZammadCti::build('call.ringing', ['linkedid' => '../x'] + $data) === null, 'Other events and odd call IDs are ignored.');
check(ZammadCti::build('call.ringing', ['caller' => ['number' => '']] + $data)['from'] === 'anonymous', 'No caller number: anonymous.');

// 9. Connection test and Zammad's actions.
check(str_contains(ZammadCti::testConnection(new FakeZammad()), 'accepted'), 'The test request is refused for its direction only, so nothing is logged in Zammad.');
try {
    ZammadCti::testConnection(static fn(): array => ['complete' => true, 'status' => 401, 'body' => '{"error":"Invalid token, please contact your admin!"}']);
    throw new LogicException('A wrong token must fail the test.');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'token'), 'The test names the token.');
}
$reject = ZammadCti::process(ZammadCti::build('call.ringing', ['linkedid' => '1705.1'] + $data), null,
    static fn(): array => ['complete' => true, 'status' => 200, 'body' => '{"action":"reject","reason":"busy"}']);
check($reject['state'] === 'ringing' && str_contains($reject['detail'], 'not applied'), 'A reject from Zammad is noted, the call stays logged.');

// 9b. 0.1.1: who answered, and why a request failed.
$answered = ['linkedid' => '1706.1', 'direction' => 'inbound', 'did' => '02079460100', 'caller' => ['number' => '7700900123'],
    'agent_extension' => '1000', 'agent_name' => 'Jane Doe'];
check(ZammadCti::build('call.answered', $answered)['user'] === 'Jane Doe', 'Inbound answer: the agent\'s name from AiPBX when the extension is not mapped.');
check(ZammadCti::build('call.answered', ['agent_extension' => '1001'] + $answered, ['agents' => ['1001' => 'agent2@example.com']])['user'] === 'agent2@example.com', 'A mapped login wins (Zammad also finds the agent by it).');
check(!isset(ZammadCti::build('call.answered', ['direction' => 'outbound', 'callee' => ['number' => '1']] + $answered)['user']), 'Outbound answer: still no user.');
check(!isset(ZammadCti::build('call.answered', ['agent_name' => ''] + $answered)['user']), 'An AiPBX without agent_name: as before.');

$why = ZammadCti::process(ZammadCti::build('call.ringing', ['linkedid' => '1707.1'] + $data), null,
    static fn(): array => ['complete' => false, 'status' => 0, 'body' => '', 'error' => 'Zammad host could not be resolved.']);
check($why['state'] === 'failed' && $why['detail'] === 'Zammad host could not be resolved.', 'The delivery log says why Zammad was not reached.');
$bad = ZammadCti::process(ZammadCti::build('call.ringing', ['linkedid' => '1708.1'] + $data), null,
    static fn(): array => ['complete' => true, 'status' => 502, 'body' => '<html>Bad Gateway</html>']);
check($bad['status'] === 502 && !isset($bad['detail']), 'An HTTP error is shown by its status, not twice.');

$blocked = ZammadCti::executeHttp('https://127.0.0.1/api/v1/cti/Abcdefghijklmnop1234', false, []);
check($blocked['complete'] === false && $blocked['error'] === 'Blocked Zammad server address.', 'A refused address comes back as an error, not an exception (the sandbox would hide it).');
$http = ZammadCti::executeHttp('http://zammad.example.com/api/v1/cti/Abcdefghijklmnop1234', false, []);
check($http['complete'] === false && str_contains($http['error'], 'https://'), 'Plain HTTP without the setting: an error too.');
check(ZammadCti::transferError(60) === 'TLS with Zammad failed: check its certificate (name and issuer).'
    && ZammadCti::transferError(CURLE_OPERATION_TIMEDOUT) === 'Zammad did not answer in time.'
    && ZammadCti::transferError(9999) === 'Zammad did not answer (cURL error 9999).', 'cURL failures in plain words, never with the URL.');
try {
    ZammadCti::testConnection(static fn(): array => ['complete' => false, 'status' => 0, 'body' => '', 'error' => 'Could not connect to Zammad.']);
    throw new LogicException('An unreachable Zammad must fail the test.');
} catch (RuntimeException $e) {
    check(str_starts_with($e->getMessage(), 'Could not connect to Zammad.'), 'The connection test names the reason: ' . $e->getMessage());
}
ZammadCti::handle('call.ringing', ['data' => ['linkedid' => '1709.1'] + $data], $settings,
    static fn(): never => throw new RuntimeException('Isolated plugin service down.'));
$last = PluginManager::log()[array_key_last(PluginManager::log())];
check($last['event'] === 'newCall' && $last['from'] === '447700900123' && $last['to'] === '442079460100' && $last['detail'] === 'Isolated plugin service down.',
    'An exception is logged with the Zammad event and the numbers: ' . json_encode($last));

// 10. SSRF guard and DNS pinning (RFC 1918 LAN / IPv6 ULA allowed; loopback/link-local/IMDS/multicast blocked).
foreach ([
    'https://10.0.0.5/api/v1/cti/Abcdefghijklmnop1234',
    'https://172.16.1.2:8443/api/v1/cti/Abcdefghijklmnop1234',
    'https://192.168.1.50/api/v1/cti/Abcdefghijklmnop1234',
    'https://[fd00::10]/api/v1/cti/Abcdefghijklmnop1234',
] as $lanUrl) {
    check(ZammadCti::endpoint($lanUrl, false) === $lanUrl, "LAN/ULA endpoint allowed: {$lanUrl}");
}
foreach ([
    'https://localhost/api/v1/cti/Abcdefghijklmnop1234',
    'https://localhost./api/v1/cti/Abcdefghijklmnop1234',
    'https://sub.localhost/api/v1/cti/Abcdefghijklmnop1234',
    'https://127.0.0.1/api/v1/cti/Abcdefghijklmnop1234',
    'https://127.1.2.3/api/v1/cti/Abcdefghijklmnop1234',
    'https://169.254.169.254/api/v1/cti/Abcdefghijklmnop1234',
    'https://100.100.100.200/api/v1/cti/Abcdefghijklmnop1234',
    'https://0.0.0.0/api/v1/cti/Abcdefghijklmnop1234',
    'https://224.0.0.1/api/v1/cti/Abcdefghijklmnop1234',
    'https://[::1]/api/v1/cti/Abcdefghijklmnop1234',
    'https://[::]/api/v1/cti/Abcdefghijklmnop1234',
    'https://[fe80::1]/api/v1/cti/Abcdefghijklmnop1234',
    'https://[ff02::1]/api/v1/cti/Abcdefghijklmnop1234',
    'https://[::ffff:127.0.0.1]/api/v1/cti/Abcdefghijklmnop1234',
    'https://[::ffff:169.254.169.254]/api/v1/cti/Abcdefghijklmnop1234',
    'https://2130706433/api/v1/cti/Abcdefghijklmnop1234',
    'https://0x7f000001/api/v1/cti/Abcdefghijklmnop1234',
    'https://0177.0.0.1/api/v1/cti/Abcdefghijklmnop1234',
    'https://127.0.0.1\\@zammad.example/api/v1/cti/Abcdefghijklmnop1234',
    'https://zammad.example:0/api/v1/cti/Abcdefghijklmnop1234',
] as $blockedUrl) {
    try {
        ZammadCti::endpoint($blockedUrl, true);
        throw new LogicException("Accepted SSRF/blocked URL {$blockedUrl}");
    } catch (InvalidArgumentException) {
    }
}
$pinnedLan = ZammadCti::resolveSafeTarget('https://zammad.corp.local:8443/api/v1/cti/Abcdefghijklmnop1234', false, static fn(string $h): array => ['192.168.1.50']);
check($pinnedLan['ip'] === '192.168.1.50' && $pinnedLan['port'] === 8443 && $pinnedLan['is_ip'] === false, 'resolveSafeTarget pins LAN IP.');
$pinnedUla = ZammadCti::resolveSafeTarget('https://zammad6.corp.local/api/v1/cti/Abcdefghijklmnop1234', false, static fn(string $h): array => ['fd00::10']);
check($pinnedUla['ip'] === 'fd00::10' && $pinnedUla['port'] === 443 && $pinnedUla['is_ip'] === false, 'resolveSafeTarget pins IPv6 ULA.');
foreach ([
    ['records' => [], 'label' => 'unresolved host'],
    ['records' => ['192.168.1.50', '169.254.169.254'], 'label' => 'mixed LAN + IMDS DNS records'],
    ['records' => ['::ffff:127.0.0.1'], 'label' => 'IPv4-mapped loopback DNS record'],
] as $case) {
    try {
        ZammadCti::resolveSafeTarget('https://rebind.example/api/v1/cti/Abcdefghijklmnop1234', false, static fn(string $h): array => $case['records']);
        throw new LogicException('resolveSafeTarget accepted ' . $case['label']);
    } catch (RuntimeException) {
    }
}

echo "zammad: all checks passed\n";
