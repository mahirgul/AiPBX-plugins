<?php
declare(strict_types=1);

// php plugins/community/gigapipe/tests/gigapipe_test.php
// No database, no network: PluginManager is an in-memory fake and every HTTP
// answer comes from the test transport set on Gigapipe::$transport.

final class PluginManager
{
    /** @var array<string, mixed> */
    public static array $settings = [];
    /** @var array<string, mixed> */
    public static array $kv = [];

    public static function getSetting(string $slug, string $key, string $default = ''): string
    {
        $v = self::$settings["{$slug}/{$key}"] ?? null;
        return is_string($v) ? $v : $default;
    }

    public static function setSetting(string $slug, string $key, string $value, bool $isSecret = false): void
    {
        self::$settings["{$slug}/{$key}"] = (string) $value;
    }

    /** @return array<string, mixed> */
    public static function getAllSettings(string $slug, bool $maskSecrets = false): array
    {
        $out = [];
        foreach (self::$settings as $k => $v) {
            if (str_starts_with($k, $slug . '/')) {
                $out[substr($k, strlen($slug) + 1)] = $v;
            }
        }
        return $out;
    }

    public static function kvGet(string $slug, string $collection, string $key): ?array
    {
        $k = "{$slug}/{$collection}/{$key}";
        return array_key_exists($k, self::$kv) ? ['key' => $key, 'value' => self::$kv[$k]] : null;
    }

    public static function kvSet(string $slug, string $collection, string $key, mixed $value): void
    {
        self::$kv["{$slug}/{$collection}/{$key}"] = json_decode((string) json_encode($value), true);
    }
}

require_once dirname(__DIR__) . '/lib/Gigapipe.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class FakeGigapipe
{
    /** @var list<array<string, mixed>> */
    public array $requests = [];
    public string $mode = 'ok';
    /** @var array<string, mixed> */
    public array $lines = [];
    /** @var array<string, mixed> */
    public array $matrix = [];

    public function __invoke(string $method, string $url, string $user, string $pass, ?string $body, int $timeout): array
    {
        $parts = parse_url($url);
        parse_str((string) ($parts['query'] ?? ''), $q);
        $this->requests[] = ['method' => $method, 'url' => $url, 'path' => $parts['path'] ?? '', 'query' => $q, 'user' => $user, 'pass' => $pass, 'timeout' => $timeout];
        if ($this->mode === 'down') {
            return ['status' => 0, 'body' => '', 'error' => 'Could not connect to server'];
        }
        if ($this->mode === 'auth') {
            return ['status' => 401, 'body' => '{"error":"unauthorized"}', 'error' => ''];
        }
        if ($this->mode === '500') {
            return ['status' => 500, 'body' => 'oops', 'error' => ''];
        }
        if (($parts['path'] ?? '') === '/ready') {
            return ['status' => 200, 'body' => '{"status":"ready"}', 'error' => ''];
        }
        if (($parts['path'] ?? '') === '/loki/api/v1/query_range') {
            $queryText = (string) ($q['query'] ?? '');
            if (str_contains($queryText, 'count_over_time')) {
                return ['status' => 200, 'body' => (string) json_encode(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => $this->matrix]]), 'error' => ''];
            }
            return ['status' => 200, 'body' => (string) json_encode(['status' => 'success', 'data' => ['resultType' => 'streams', 'result' => $this->lines]]), 'error' => ''];
        }
        return ['status' => 404, 'body' => 'not found', 'error' => ''];
    }
}

$fake = new FakeGigapipe();
Gigapipe::$transport = $fake;

// ---------------------------------------------------------------- settings
$s = Gigapipe::settings([]);
check($s['url'] === 'http://127.0.0.1:3100' && $s['job'] === 'phone-debug' && $s['login'] === 'gigapipe' && $s['port'] === 3100, 'Defaults match the shipped stack.');
check($s['on'] === true && $s['password'] === '', 'Logs are on by default and a fresh install has no password.');
$s = Gigapipe::settings(['url' => 'ftp://x', 'login' => 'bad login!', 'job' => 'a b', 'port' => '99999']);
check($s['url'] === 'http://127.0.0.1:3100' && $s['login'] === 'gigapipe' && $s['job'] === 'phone-debug' && $s['port'] === 3100, 'Bad settings fall back to safe defaults.');
$s = Gigapipe::settings(['url' => 'https://logs.example.com:8443/', 'job' => 'phone_1-x', 'port' => '3200', 'logs_on' => '0']);
check($s['url'] === 'https://logs.example.com:8443' && $s['job'] === 'phone_1-x' && $s['port'] === 3200 && $s['on'] === false, 'A valid https address is kept, trailing slash removed.');
check(Gigapipe::validUrl('http://127.0.0.1:3100'), 'Loopback http address is allowed for the local stack.');
check(!Gigapipe::validUrl('http://user:pass@127.0.0.1:3100'), 'Address with credentials in it is refused.');
check(!Gigapipe::validUrl('http://127.0.0.1:3100/?x=1'), 'Address with a query is refused.');
check(!Gigapipe::validUrl('gopher://127.0.0.1'), 'Non-http scheme is refused.');

// ------------------------------------------------------------------ status
$s = Gigapipe::settings(['password' => 'secret1', 'url' => 'http://127.0.0.1:3100']);
$fake->requests = [];
$st = Gigapipe::status(Gigapipe::settings([]));
check($st['state'] === 'unconfigured' && $st['ok'] === false, 'No password means unconfigured, with no network call.');
$st = Gigapipe::status($s);
check($st['state'] === 'connected' && $st['ok'] === true, 'HTTP 200 on /ready means connected.');
check($fake->requests[0]['path'] === '/ready' && $fake->requests[0]['user'] === 'gigapipe' && $fake->requests[0]['pass'] === 'secret1', 'The status call sends basic auth to /ready.');
check($fake->requests[0]['timeout'] <= 4, 'The status call has a short timeout.');
$fake->mode = 'auth';
$st = Gigapipe::status($s);
check($st['state'] === 'auth' && str_contains($st['message'], 'refused'), '401 is reported as a refused login.');
$fake->mode = 'down';
$st = Gigapipe::status($s);
check($st['state'] === 'unreachable' && !str_contains($st['message'], 'secret1'), 'Unreachable is reported without leaking the password.');
$fake->mode = 'ok';
Gigapipe::remember($st, $s);
check(Gigapipe::cached()['state'] === 'unreachable', 'The check result is stored in the KV state collection.');

// ------------------------------------------------------------------- lines
$fake->lines = [
    ['stream' => ['job' => 'phone-debug', 'source' => 'gxv3240', 'host' => '192.168.1.231', 'endpoint' => '1001'], 'values' => [
        ['1798007100000000000', 'Dec 23 01:20:00 GXV3240D: WARNING registration failed'],
        ['1798007400000000000', 'Dec 23 01:25:00 GXV3240D: ERROR timeout to server'],
    ]],
    ['stream' => ['job' => 'phone-debug', 'source' => 'asterisk', 'host' => 'aipbx'], 'values' => [
        ['1798007200000000000', 'SIP/2.0 401 Unauthorized'],
    ]],
];
$fake->mode = 'ok';
$fake->requests = [];
$res = Gigapipe::lines($s, 60, 10, '(?i)error');
check($res['ok'] === true && count($res['lines']) === 3, 'All stream lines are returned.');
check($res['lines'][0]['line'] === 'Dec 23 01:25:00 GXV3240D: ERROR timeout to server', 'Lines are newest first.');
check($res['lines'][0]['source'] === 'gxv3240' && $res['lines'][0]['host'] === '192.168.1.231', 'Labels source and host are kept on each line.');
$q = $fake->requests[0]['query'];
check(str_starts_with($q['query'], '{job="phone-debug"} |~ "'), 'The query asks for the configured job and the filter.');
check((int) $q['start'] < (int) $q['end'] && (int) $q['end'] - (int) $q['start'] === 3600 * 1000000000, 'start and end are sent in nanoseconds, one hour apart.');
check($q['limit'] === '10' && $q['direction'] === 'backward', 'The newest lines are requested with the given limit.');
$res = Gigapipe::lines($s, 60, 999);
check($fake->requests[1]['query']['limit'] === '200', 'The limit is capped at 200.');
$fake->mode = '500';
$res = Gigapipe::lines($s, 60, 5);
check($res['ok'] === false && $res['error'] === 'The log store answered with HTTP 500.', 'A server error is reported in plain words.');

// ------------------------------------------------------------------- chart
$fake->mode = 'ok';
$fake->matrix = [
    ['metric' => ['host' => '192.168.1.231'], 'values' => [[1797993199, '3'], [1797996800, '5']]],
    ['metric' => ['host' => 'aipbx'], 'values' => [[1797993200, '2']]],
];
$fake->requests = [];
$chart = Gigapipe::chart($s, 24);
check($chart['ok'] === true && $chart['total'] === 10, 'Chart total is the sum of all hosts and buckets.');
check(count($chart['buckets']) === 2, 'Buckets are aligned to whole hours and merged.');
check($chart['buckets'][0]['count'] === 5 && $chart['buckets'][0]['hosts']['192.168.1.231'] === 3 && $chart['buckets'][0]['hosts']['aipbx'] === 2, 'The first bucket holds both hosts.');
check($chart['hosts'] === ['192.168.1.231', 'aipbx'], 'Host list is sorted and unique.');
$q = $fake->requests[0]['query'];
check(str_contains($q['query'], 'sum by (host) (count_over_time({job="phone-debug"}[1h]))') && $q['step'] === '3600', 'The chart uses a one-hour metric query, no LogQL typed by the user.');
check((int) $q['end'] - (int) $q['start'] === 24 * 3600 * 1000000000, 'The chart asks for 24 hours in nanoseconds.');

// ---------------------------------------------------------------- evidence
$fake->lines = [
    ['stream' => ['job' => 'phone-debug', 'source' => 'asterisk', 'host' => 'aipbx'], 'values' => [
        ['1798007200000000000', 'SIP/2.0 401 Unauthorized'],
    ]],
];
$fake->matrix = [['metric' => ['host' => '192.168.1.231'], 'values' => [[1798000000, '7']]]];
Gigapipe::$settingsOverride = ['logs_on' => '1', 'url' => 'http://127.0.0.1:3100', 'login' => 'gigapipe', 'password' => 'secret1', 'job' => 'phone-debug', 'port' => 3100];
$ev = Gigapipe::evidenceFor('why did the phone fail?');
check(str_contains($ev, 'Phone log store (Gigapipe), job "phone-debug"'), 'Evidence names the store and job.');
check(str_contains($ev, 'Last 24 hours: 7 log line(s).'), 'Evidence includes the 24-hour total.');
check(str_contains($ev, 'Newest warning/error lines in the last 60 minutes'), 'Evidence includes warning lines.');
check(str_contains($ev, '[' . date('H:i', 1798007200) . '] asterisk aipbx: SIP/2.0 401 Unauthorized'), 'Evidence has clock, source, host and line.');
check(str_contains($ev, 'Do not name Loki, LogQL, Gigapipe or Grafana'), 'Evidence tells the engineer to keep the answer plain.');
check(!str_contains($ev, 'secret1'), 'Evidence never contains the password.');
check(mb_strlen($ev) <= 4000, 'Evidence is bounded.');
$fake->mode = 'down';
$ev = Gigapipe::evidenceFor('any errors?');
check(str_contains($ev, 'not readable now') && str_contains($ev, 'Do not invent log content'), 'A dead store tells the engineer to say it cannot see logs.');
Gigapipe::$settingsOverride['logs_on'] = '0';
check(Gigapipe::evidenceFor('any errors?') === '', 'Switched off logs give no evidence block.');
Gigapipe::$settingsOverride['logs_on'] = '1';
Gigapipe::$settingsOverride['password'] = '';
check(Gigapipe::evidenceFor('any errors?') === '', 'An unconfigured store gives no evidence block.');
$fake->mode = 'ok';

// --------------------------------------------------------------- chart svg
$svg = Gigapipe::svgChart(['buckets' => [
    ['ts' => 1798000000, 'label' => '10:00', 'count' => 2, 'hosts' => []],
    ['ts' => 1800000000, 'label' => '<b>x</b>', 'count' => 6, 'hosts' => []],
]]);
check(str_contains($svg, '<svg') && substr_count($svg, '<rect') === 2, 'The chart draws one bar per bucket.');
check(str_contains($svg, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($svg, '<b>x</b>'), 'Chart labels are escaped.');
check(Gigapipe::svgChart(['buckets' => []]) === '', 'No buckets means no chart.');

// --------------------------------------------------------------- setup kit
$s = Gigapipe::settings(['password' => 'made-password-1', 'port' => '3200', 'job' => 'pbx-logs']);
$files = Gigapipe::setupFiles($s, 'clickhouse-pw-1');
foreach (['docker-compose.yml', '.env', 'collector.py', 'install.sh', 'README.txt'] as $name) {
    check(isset($files[$name]) && trim($files[$name]) !== '', 'Setup zip contains ' . $name . '.');
}
check(str_contains($files['.env'], 'GIGAPIPE_PASSWORD=made-password-1'), 'The .env carries the plugin password.');
check(str_contains($files['.env'], 'CLICKHOUSE_PASSWORD=clickhouse-pw-1') && !str_contains($files['.env'], '{{'), 'The .env carries the ClickHouse password and no placeholder.');
check(str_contains($files['docker-compose.yml'], 'ghcr.io/metrico/gigapipe:latest') && str_contains($files['docker-compose.yml'], 'clickhouse/clickhouse-server'), 'The compose file runs Gigapipe and ClickHouse.');
check(str_contains($files['docker-compose.yml'], '127.0.0.1:${GIGAPIPE_PORT}:3100'), 'The store binds to loopback on the configured port.');
check(str_contains($files['.env'], 'GIGAPIPE_URL=http://127.0.0.1:3200') && str_contains($files['.env'], 'JOB=pbx-logs'), 'Collector settings match the plugin settings.');
check(str_contains($files['install.sh'], 'pbx-logs') && !str_contains($files['install.sh'], '{{JOB}}'), 'install.sh has no placeholders left.');
$sec1 = Gigapipe::randomSecret(24);
$sec2 = Gigapipe::randomSecret(24);
check(strlen($sec1) === 24 && preg_match('/^[A-Za-z0-9]+$/', $sec1) === 1 && $sec1 !== $sec2, 'Generated passwords are long, plain ASCII and different each time.');

echo "gigapipe: all checks passed\n";
