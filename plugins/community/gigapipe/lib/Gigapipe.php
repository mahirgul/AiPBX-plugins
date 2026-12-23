<?php
declare(strict_types=1);

/**
 * Gigapipe log store: connection, setup files and plain-language log evidence.
 *
 * This plugin owns the log store (a Gigapipe + ClickHouse stack and a small
 * collector) and the only door into it. No page asks the administrator to
 * write a LogQL query or to open Gigapipe: the plugin tests the connection,
 * draws a 24-hour activity chart, lists the newest warning lines and gives the
 * AI engineers one bounded evidence block (`evidenceFor`).
 *
 * Detection and reads are passive: HTTP requests to the address the
 * administrator configured, with short timeouts, GET only. Nothing here
 * changes the PBX, restarts a service or ends a call.
 */

final class Gigapipe
{
    public const SLUG = 'gigapipe';
    public const DEFAULT_URL = 'http://127.0.0.1:3100';
    public const DEFAULT_JOB = 'phone-debug';
    public const DEFAULT_LOGIN = 'gigapipe';
    public const DEFAULT_PORT = 3100;
    public const ERROR_FILTER = '(?i)(error|warn|fail|unreach|timeout|reject|refus|401|403|404|5[0-9][0-9])';
    private const MAX_LINE = 400;

    /**
     * For tests: fn(string $method, string $url, string $user, string $pass, ?string $body, int $timeout)
     * returns ['status' => int, 'body' => string, 'error' => string].
     */
    public static $transport = null;

    /** @var array<string, mixed>|null For tests: settings without PluginManager. */
    public static ?array $settingsOverride = null;

    public static function settings(?array $raw = null): array
    {
        if ($raw === null) {
            if (self::$settingsOverride !== null) {
                $raw = self::$settingsOverride;
            } else {
                try {
                    $raw = \PluginManager::getAllSettings(self::SLUG, false);
                } catch (\Throwable $e) {
                    $raw = [];
                }
            }
        }
        $url = trim((string) ($raw['url'] ?? self::DEFAULT_URL));
        if (!self::validUrl($url)) {
            $url = self::DEFAULT_URL;
        }
        $url = rtrim($url, '/');
        $login = trim((string) ($raw['login'] ?? self::DEFAULT_LOGIN));
        if ($login === '' || !preg_match('/^[A-Za-z0-9_.@-]{1,64}$/', $login)) {
            $login = self::DEFAULT_LOGIN;
        }
        $job = trim((string) ($raw['job'] ?? self::DEFAULT_JOB));
        if ($job === '' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $job)) {
            $job = self::DEFAULT_JOB;
        }
        $port = (int) ($raw['port'] ?? self::DEFAULT_PORT);
        if ($port < 1 || $port > 65535) {
            $port = self::DEFAULT_PORT;
        }
        return [
            'on' => (string) ($raw['logs_on'] ?? '1') === '1',
            'url' => $url,
            'login' => $login,
            'password' => (string) ($raw['password'] ?? ''),
            'job' => $job,
            'port' => $port,
        ];
    }

    /** http or https address, host present, no credentials, query or fragment. */
    public static function validUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 300) {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return false;
        }
        if (!in_array(strtolower((string) $p['scheme']), ['http', 'https'], true)) {
            return false;
        }
        return !isset($p['user']) && !isset($p['pass']) && !isset($p['query']) && !isset($p['fragment']);
    }

    // ------------------------------------------------------------------ http

    /**
     * One GET/POST against the configured store. Never includes the password
     * in the returned error text.
     *
     * @param array<string, string> $query
     * @return array{ok: bool, status: int, json: ?array, error: string}
     */
    public static function request(array $s, string $path, array $query = [], string $method = 'GET', ?string $body = null, int $timeout = 4): array
    {
        $url = $s['url'] . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $res = self::send($method, $url, (string) $s['login'], (string) $s['password'], $body, $timeout);
        $json = null;
        if ($res['body'] !== '') {
            $decoded = json_decode($res['body'], true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }
        $ok = $res['error'] === '' && $res['status'] >= 200 && $res['status'] < 300;
        return ['ok' => $ok, 'status' => $res['status'], 'json' => $json, 'error' => $res['error']];
    }

    /** @return array{status: int, body: string, error: string} */
    private static function send(string $method, string $url, string $user, string $pass, ?string $body, int $timeout): array
    {
        if (is_callable(self::$transport)) {
            $r = (self::$transport)($method, $url, $user, $pass, $body, $timeout);
            return [
                'status' => (int) ($r['status'] ?? 0),
                'body' => (string) ($r['body'] ?? ''),
                'error' => (string) ($r['error'] ?? ''),
            ];
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP curl is not available.'];
        }
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max(1, min(3, $timeout)),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERPWD => $user . ':' . $pass,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = (string) $body;
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = $out === false ? (string) curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'body' => is_string($out) ? $out : '', 'error' => $err];
    }

    // --------------------------------------------------------------- status

    /**
     * Live connection check. `state` is one of: connected, auth, unreachable,
     * unconfigured.
     *
     * @return array{state: string, ok: bool, message: string}
     */
    public static function status(?array $s = null): array
    {
        $s = $s ?? self::settings();
        if ($s['password'] === '') {
            return [
                'state' => 'unconfigured',
                'ok' => false,
                'message' => 'No Gigapipe password is set yet. Download the setup files to make one, or type the password you chose, then test again.',
            ];
        }
        $r = self::request($s, '/ready');
        if ($r['status'] === 200) {
            return ['state' => 'connected', 'ok' => true, 'message' => 'Gigapipe answers at ' . $s['url'] . '.'];
        }
        if ($r['status'] === 401 || $r['status'] === 403) {
            return ['state' => 'auth', 'ok' => false, 'message' => 'Gigapipe answered, but the login or password was refused.'];
        }
        $why = $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status']);
        return ['state' => 'unreachable', 'ok' => false, 'message' => 'No answer from ' . $s['url'] . ' (' . $why . ').'];
    }

    /** Store the latest check result for the page and for other plugins. */
    public static function remember(array $status, ?array $s = null): void
    {
        $s = $s ?? self::settings();
        try {
            \PluginManager::kvSet(self::SLUG, 'state', 'connection', [
                'state' => (string) $status['state'],
                'ok' => !empty($status['ok']),
                'message' => mb_substr((string) $status['message'], 0, 240),
                'url' => $s['url'],
                'job' => $s['job'],
                'at' => time(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** @return array<string, mixed>|null last stored check result */
    public static function cached(): ?array
    {
        try {
            $row = \PluginManager::kvGet(self::SLUG, 'state', 'connection');
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($row['value'] ?? null) ? (array) $row['value'] : null;
    }

    // ---------------------------------------------------------------- queries

    /**
     * Newest log lines for the configured job.
     *
     * @return array{ok: bool, lines: list<array<string, mixed>>, error: string}
     */
    public static function lines(array $s, int $minutes = 60, int $limit = 20, string $filter = ''): array
    {
        $now = time();
        $start = $now - max(1, $minutes) * 60;
        $selector = '{job="' . $s['job'] . '"}';
        if ($filter !== '') {
            $selector .= ' |~ ' . json_encode($filter, JSON_UNESCAPED_SLASHES);
        }
        $limit = max(1, min(200, $limit));
        $r = self::request($s, '/loki/api/v1/query_range', [
            'query' => $selector,
            'start' => (string) ($start * 1000000000),
            'end' => (string) ($now * 1000000000),
            'limit' => (string) $limit,
            'direction' => 'backward',
        ]);
        if (!$r['ok']) {
            return ['ok' => false, 'lines' => [], 'error' => self::failure($r)];
        }
        $lines = [];
        foreach ((array) ($r['json']['data']['result'] ?? []) as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $labels = is_array($stream['stream'] ?? null) ? $stream['stream'] : [];
            foreach ((array) ($stream['values'] ?? []) as $v) {
                if (!is_array($v) || count($v) < 2) {
                    continue;
                }
                $ns = (int) $v[0];
                $sec = intdiv($ns, 1000000000);
                $lines[] = [
                    'ns' => $ns,
                    'time' => date('Y-m-d H:i:s', $sec),
                    'clock' => date('H:i', $sec),
                    'line' => mb_substr(trim((string) $v[1]), 0, self::MAX_LINE),
                    'source' => (string) ($labels['source'] ?? 'logs'),
                    'host' => (string) ($labels['host'] ?? ''),
                    'endpoint' => (string) ($labels['endpoint'] ?? ''),
                ];
            }
        }
        usort($lines, static fn(array $a, array $b): int => $b['ns'] <=> $a['ns']);
        return ['ok' => true, 'lines' => array_slice($lines, 0, $limit), 'error' => ''];
    }

    /**
     * Lines per hour for the last hours, split by the `host` label.
     *
     * @return array{ok: bool, error: string, buckets: list<array<string, mixed>>, hosts: list<string>, total: int}
     */
    public static function chart(array $s, int $hours = 24): array
    {
        $hours = max(1, min(168, $hours));
        $end = time();
        $start = $end - $hours * 3600;
        $query = 'sum by (host) (count_over_time({job="' . $s['job'] . '"}[1h]))';
        $r = self::request($s, '/loki/api/v1/query_range', [
            'query' => $query,
            'start' => (string) ($start * 1000000000),
            'end' => (string) ($end * 1000000000),
            'step' => '3600',
        ], 'GET', null, 6);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => self::failure($r), 'buckets' => [], 'hosts' => [], 'total' => 0];
        }
        $byBucket = [];
        $hosts = [];
        foreach ((array) ($r['json']['data']['result'] ?? []) as $series) {
            if (!is_array($series)) {
                continue;
            }
            $metric = is_array($series['metric'] ?? null) ? $series['metric'] : [];
            $host = (string) ($metric['host'] ?? 'unknown');
            $hosts[$host] = true;
            foreach ((array) ($series['values'] ?? []) as $v) {
                if (!is_array($v) || count($v) < 2) {
                    continue;
                }
                $ts = (int) floor((float) $v[0] / 3600) * 3600;
                $byBucket[$ts][$host] = (int) round((float) $v[1]);
            }
        }
        ksort($byBucket);
        $buckets = [];
        $total = 0;
        foreach ($byBucket as $ts => $perHost) {
            $sum = array_sum($perHost);
            $total += $sum;
            $buckets[] = ['ts' => $ts, 'label' => date('H:00', $ts), 'count' => $sum, 'hosts' => $perHost];
        }
        $list = array_keys($hosts);
        sort($list);
        return ['ok' => true, 'error' => '', 'buckets' => $buckets, 'hosts' => $list, 'total' => $total];
    }

    private static function failure(array $r): string
    {
        if ($r['status'] === 401 || $r['status'] === 403) {
            return 'The log store refused the login.';
        }
        if ($r['error'] !== '') {
            return 'No answer from the log store (' . $r['error'] . ').';
        }
        if ($r['status'] > 0) {
            return 'The log store answered with HTTP ' . $r['status'] . '.';
        }
        return 'The log store did not answer.';
    }

    // --------------------------------------------------------- NLP evidence

    /**
     * The one bounded block the AI engineers read. Empty when the store is not
     * configured, switched off, or this plugin is not installed.
     */
    public static function evidenceFor(string $question = ''): string
    {
        $s = self::settings();
        if (!$s['on'] || $s['password'] === '') {
            return '';
        }
        $lines = self::lines($s, 60, 8, self::ERROR_FILTER);
        $chart = self::chart($s, 24);
        if (!$lines['ok'] && !$chart['ok']) {
            $why = $lines['error'] !== '' ? $lines['error'] : $chart['error'];
            return 'Phone log store (Gigapipe): not readable now. ' . $why
                . ' Do not invent log content. Say the log store is not answering and that you cannot see the logs.';
        }
        $out = ['Phone log store (Gigapipe), job "' . $s['job'] . '":'];
        if ($chart['ok']) {
            $out[] = '- Last 24 hours: ' . $chart['total'] . ' log line(s).';
            if ($chart['buckets'] !== []) {
                $busy = $chart['buckets'][0];
                foreach ($chart['buckets'] as $b) {
                    if ($b['count'] > $busy['count']) {
                        $busy = $b;
                    }
                }
                if ($busy['count'] > 0) {
                    $out[] = '- Busiest hour: ' . date('Y-m-d H:00', (int) $busy['ts']) . ' with ' . $busy['count'] . ' line(s).';
                }
            }
            if ($chart['hosts'] !== []) {
                $out[] = '- Sources (host labels): ' . implode(', ', array_slice($chart['hosts'], 0, 8)) . '.';
            }
        } elseif ($chart['error'] !== '') {
            $out[] = '- 24-hour summary not available: ' . $chart['error'];
        }
        if ($lines['ok']) {
            if ($lines['lines'] === []) {
                $out[] = '- No warning or error lines in the last 60 minutes.';
            } else {
                $out[] = '- Newest warning/error lines in the last 60 minutes (newest first):';
                foreach ($lines['lines'] as $l) {
                    $who = trim((string) $l['source'] . ((string) $l['host'] !== '' ? ' ' . $l['host'] : ''));
                    $out[] = '  - [' . $l['clock'] . '] ' . $who . ': ' . $l['line'];
                }
            }
        }
        $out[] = '- This is the whole log evidence you have. Answer from it in plain words. Do not name Loki, LogQL, Gigapipe or Grafana unless the user asks about them. The administrator can see the 24-hour chart on Integrations -> Gigapipe Logs.';
        return mb_substr(implode("\n", $out), 0, 4000);
    }

    // ------------------------------------------------------------- setup kit

    /** @return array<string, string> filename => content */
    public static function setupFiles(array $s, string $clickhousePassword): array
    {
        $dir = dirname(__DIR__) . '/stack/';
        $read = static function (string $name) use ($dir): string {
            $text = @file_get_contents($dir . $name);
            if (!is_string($text)) {
                throw new \RuntimeException('The setup file ' . $name . ' is missing from the plugin.');
            }
            return $text;
        };
        $replace = static fn(string $text): string => str_replace(
            ['{{PORT}}', '{{JOB}}'],
            [(string) $s['port'], (string) $s['job']],
            $text
        );
        $env = implode("\n", [
            '# Generated by the AiPBX Gigapipe Logs plugin. Keep this file private.',
            'GIGAPIPE_PORT=' . $s['port'],
            'GIGAPIPE_LOGIN=' . $s['login'],
            'GIGAPIPE_PASSWORD=' . $s['password'],
            'CLICKHOUSE_USER=default',
            'CLICKHOUSE_PASSWORD=' . $clickhousePassword,
            '',
            '# Collector settings (host service on the PBX)',
            'GIGAPIPE_URL=http://127.0.0.1:' . $s['port'],
            'JOB=' . $s['job'],
            'SYSLOG_PORT=5514',
            'DEVICE_LABEL=handset',
            'AIPBX_CONTAINER=',
            'ASTERISK_LOGS=/var/log/asterisk/full,/var/log/asterisk/sip-trace',
            '',
        ]);
        return [
            'docker-compose.yml' => $replace($read('docker-compose.yml')),
            '.env' => $env,
            'collector.py' => $read('collector.py'),
            'install.sh' => $replace($read('install.sh')),
            'README.txt' => $replace($read('README.txt')),
        ];
    }

    /** Random password for a new stack (no ambiguous characters). */
    public static function randomSecret(int $length = 24): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    // ------------------------------------------------------------- chart svg

    /**
     * Small inline bar chart of lines per hour. Numbers only; every label is
     * escaped. Returns '' when there is nothing to draw.
     */
    public static function svgChart(array $chart, int $width = 640, int $height = 150): string
    {
        $buckets = is_array($chart['buckets'] ?? null) ? $chart['buckets'] : [];
        if ($buckets === []) {
            return '';
        }
        $max = 0;
        foreach ($buckets as $b) {
            $max = max($max, (int) ($b['count'] ?? 0));
        }
        if ($max <= 0) {
            return '';
        }
        $padL = 36;
        $padB = 22;
        $padT = 8;
        $plotW = $width - $padL - 8;
        $plotH = $height - $padB - $padT;
        $n = count($buckets);
        $slot = $plotW / max(1, $n);
        $barW = max(2.0, $slot - 2.0);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" height="' . $height . '" role="img" aria-label="Log lines per hour">';
        $svg .= '<line x1="' . $padL . '" y1="' . ($padT + $plotH) . '" x2="' . ($width - 8) . '" y2="' . ($padT + $plotH) . '" stroke="#cbd5e1"/>';
        foreach ([0, (int) ceil($max / 2), $max] as $tick) {
            $y = $padT + $plotH - (int) round($plotH * ($tick / $max));
            $svg .= '<text x="' . ($padL - 6) . '" y="' . ($y + 3) . '" font-size="10" text-anchor="end" fill="#64748b">' . $tick . '</text>';
        }
        foreach ($buckets as $i => $b) {
            $count = (int) ($b['count'] ?? 0);
            $h = (int) round($plotH * ($count / $max));
            $x = $padL + $i * $slot + 1;
            $y = $padT + $plotH - $h;
            $label = htmlspecialchars((string) ($b['label'] ?? ''), ENT_QUOTES, 'UTF-8');
            $svg .= '<rect x="' . round($x, 1) . '" y="' . $y . '" width="' . round($barW, 1) . '" height="' . max(0, $h) . '" rx="1" fill="#f59e0b"><title>' . $label . ' - ' . $count . ' line(s)</title></rect>';
            if ($i % max(1, (int) ceil($n / 8)) === 0 || $i === $n - 1) {
                $svg .= '<text x="' . round($x + $barW / 2, 1) . '" y="' . ($height - 6) . '" font-size="10" text-anchor="middle" fill="#64748b">' . $label . '</text>';
            }
        }
        return $svg . '</svg>';
    }
}
