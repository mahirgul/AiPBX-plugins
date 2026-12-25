<?php

declare(strict_types=1);

/**
 * AiPBX live call events -> Zammad Generic CTI (newCall, answer, hangup).
 *
 * Zammad's CTI endpoint is https://<zammad>/api/v1/cti/<token>; the token in the path is the only
 * authentication. Zammad keeps one caller log entry per callId: newCall creates it (a second
 * newCall is an error), answer and hangup update it. Durations are taken from the time Zammad
 * receives each event.
 */
final class ZammadCti
{
    public const SLUG = 'zammad';
    public const EVENTS = ['call.ringing' => 'newCall', 'call.answered' => 'answer', 'call.completed' => 'hangup'];
    private const MAX_BODY = 16384;

    public static function isPrivateLanIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === @inet_pton('fd00:ec2::254')) {
                return false;
            }
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4);
            } else {
                return (ord($packed[0]) & 0xFE) === 0xFC;
            }
        }
        if (strlen($packed) !== 4) {
            return false;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        return $first === 10
            || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }

    /** Return true for loopback, link-local, cloud metadata (IMDS), unspecified, NAT64/6to4/Teredo, CGNAT, or multicast IPs. */
    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            // ::/128 (unspecified), ::1/128 (loopback), AWS IPv6 IMDS (fd00:ec2::254)
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15) . "\x01"
                || $packed === @inet_pton('fd00:ec2::254')) {
                return true;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // fe80::/10 (link-local)
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return true;
            }
            // ff00::/8 (multicast)
            if ($b0 === 0xFF) {
                return true;
            }
            // NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16), Teredo (2001:0000::/32)
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                || substr($packed, 0, 2) === "\x20\x02"
                || substr($packed, 0, 4) === "\x20\x01\x00\x00") {
                return true;
            }
            // IPv4-mapped (::ffff:0:0/96) or IPv4-compatible (::0.0.0.0/96)
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4);
            } else {
                return false;
            }
        }
        if (strlen($packed) !== 4) {
            return true;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        // 0.0.0.0/8 (unspecified), 127.0.0.0/8 (loopback)
        if ($first === 0 || $first === 127) {
            return true;
        }
        // 100.64.0.0/10 (CGNAT, includes Alibaba Cloud IMDS 100.100.100.200)
        if ($first === 100 && ($second & 0xC0) === 64) {
            return true;
        }
        // 169.254.0.0/16 (link-local / cloud metadata IMDS)
        if ($first === 169 && $second === 254) {
            return true;
        }
        // 224.0.0.0/4 (multicast) and 240.0.0.0/4 (reserved/broadcast)
        if ($first >= 224) {
            return true;
        }
        return false;
    }

    /** Validate the CTI endpoint copied from Zammad (Integrations → CTI (generic) → Endpoint). */
    public static function endpoint(string $url, bool $allowHttp = false): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!is_array($parts) || strlen($url) > 1024
            || !in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true)
            || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !preg_match('#\A/api/v1/cti/[A-Za-z0-9_-]{16,128}\z#D', (string) ($parts['path'] ?? ''))) {
            throw new InvalidArgumentException($allowHttp
                ? 'Enter the Zammad CTI endpoint: http(s)://<zammad>/api/v1/cti/<token>.'
                : 'Enter the Zammad CTI endpoint: https://<zammad>/api/v1/cti/<token>.');
        }
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            throw new InvalidArgumentException('Zammad CTI endpoint contains an invalid port.');
        }
        $normalizedHost = rtrim($host, '.');
        if ($normalizedHost === 'localhost' || str_ends_with($normalizedHost, '.localhost')) {
            throw new InvalidArgumentException('Zammad CTI endpoint cannot point to localhost.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                throw new InvalidArgumentException('Blocked Zammad server address.');
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $normalizedHost)) {
            throw new InvalidArgumentException('Blocked Zammad server address.');
        }
        return $url;
    }

    /**
     * Resolve and validate the target host against the SSRF blocklist so cURL can pin the
     * verified IP via CURLOPT_RESOLVE while still allowing RFC 1918 LAN targets.
     *
     * @return array{url: string, host: string, port: int, ip: string, is_ip: bool}
     */
    public static function resolveSafeTarget(string $url, bool $allowHttp = false, ?Closure $resolver = null): array
    {
        $url = self::endpoint($url, $allowHttp);
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                throw new RuntimeException('Blocked Zammad server address.');
            }
            if ($scheme === 'http' && !self::isPrivateLanIp($host)) {
                throw new RuntimeException('Plain HTTP Zammad CTI is only allowed on private LAN addresses; use https://.');
            }
            return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $host, 'is_ip' => true];
        }

        if ($resolver !== null) {
            $addresses = array_values(array_unique(array_map('strval', (array) $resolver($host))));
        } else {
            $addresses = [];
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ip'])) {
                        $addresses[] = (string) $record['ip'];
                    }
                    if (isset($record['ipv6'])) {
                        $addresses[] = (string) $record['ipv6'];
                    }
                }
            }
            $v4List = @gethostbynamel($host);
            if (is_array($v4List)) {
                foreach ($v4List as $ip) {
                    $addresses[] = (string) $ip;
                }
            }
            $addresses = array_values(array_unique($addresses));
        }

        if ($addresses === []) {
            throw new RuntimeException('Zammad host could not be resolved.');
        }
        foreach ($addresses as $ip) {
            if (self::isBlockedIp($ip)) {
                throw new RuntimeException('Blocked Zammad server address.');
            }
            if ($scheme === 'http' && !self::isPrivateLanIp($ip)) {
                throw new RuntimeException('Plain HTTP Zammad CTI is only allowed on private LAN addresses; use https://.');
            }
        }
        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $addresses[0], 'is_ip' => false];
    }

    /**
     * Optional "extension=login" lines: the Zammad login sent as `user` when that extension
     * answers. Zammad first looks the agent up by `answeringNumber` (the extension, against the
     * agent's phone), then by this login.
     *
     * @return array<string, string>
     */
    public static function agentMap(string $text): array
    {
        $map = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $no => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('/\A([0-9A-Za-z_*#+-]{1,32})\s*=\s*([^\s=]{1,190})\z/D', $line, $m)) {
                throw new InvalidArgumentException('Agent map line ' . ($no + 1) . ': use extension=zammad-login.');
            }
            if (isset($map[$m[1]])) {
                throw new InvalidArgumentException("Agent map: extension {$m[1]} appears twice.");
            }
            $map[$m[1]] = $m[2];
        }
        if (count($map) > 1000) {
            throw new InvalidArgumentException('Agent map: at most 1000 lines.');
        }
        return $map;
    }

    public static function countryCode(string $value): string
    {
        $value = trim($value);
        if ($value !== '' && !preg_match('/\A[1-9][0-9]{0,2}\z/D', $value)) {
            throw new InvalidArgumentException('Country code: 1 to 3 digits without + (for example 44).');
        }
        return $value;
    }

    /**
     * A number as Zammad matches it: international digits without + or 00. With a country code,
     * a national number (shorter than 11 digits, or with one trunk 0) gets it in front. Short
     * numbers (extensions) and anything that is not a number stay as they are.
     */
    public static function number(string $raw, string $countryCode = ''): string
    {
        $raw = trim($raw);
        if (!preg_match('/\A\+?[0-9 ().\/-]{1,40}\z/D', $raw)) {
            return $raw;
        }
        $digits = (string) preg_replace('/\D/', '', $raw);
        if (str_starts_with($raw, '+')) {
            return $digits;
        }
        if (str_starts_with($digits, '00')) {
            return substr($digits, 2);
        }
        if ($countryCode === '' || strlen($digits) < 6) {
            return $digits;
        }
        if (str_starts_with($digits, '0')) {
            return $countryCode . substr($digits, 1);
        }
        return strlen($digits) < 11 ? $countryCode . $digits : $digits;
    }

    /**
     * The Zammad request for one AiPBX event, or null when Zammad has no use for it
     * (internal calls, other events, malformed data).
     *
     * @param array<string, mixed> $data the event's `data`
     * @param array{country_code?: string, agents?: array<string, string>} $opt
     * @return array<string, string>|null
     */
    public static function build(string $eventName, array $data, array $opt = []): ?array
    {
        $event = self::EVENTS[$eventName] ?? null;
        $direction = ['inbound' => 'in', 'outbound' => 'out'][$data['direction'] ?? ''] ?? null;
        $callId = $data['linkedid'] ?? null;
        if ($event === null || $direction === null || !is_string($callId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $callId)) {
            return null;
        }
        $cc = (string) ($opt['country_code'] ?? '');
        $agents = $opt['agents'] ?? [];
        $caller = is_array($data['caller'] ?? null) ? $data['caller'] : [];
        $callee = is_array($data['callee'] ?? null) ? $data['callee'] : [];
        $str = static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '';

        if ($direction === 'in') {
            $from = self::number($str($caller['number'] ?? ''), $cc);
            $p = ['from' => $from !== '' && ctype_digit($from) ? $from : 'anonymous', 'to' => self::number($str($data['did'] ?? ''), $cc)];
        } else {
            $p = ['from' => self::number($str($caller['number'] ?? ''), $cc), 'to' => self::number($str($callee['number'] ?? ''), $cc)];
        }
        $p = ['event' => $event, 'direction' => $direction, 'callId' => $callId] + $p;

        $agent = $str($data['agent_extension'] ?? '');
        $fromExt = $str($data['from_extension'] ?? '');
        switch ($event) {
            case 'newCall':
                $queue = $str($data['queue'] ?? '');
                if ($queue !== '') {
                    $p['queue'] = $queue;
                }
                if ($direction === 'out') {
                    // Shown as the caller in Zammad's log (never looked up): the name, else the login.
                    $user = $str($caller['name'] ?? '') ?: ($agents[$fromExt] ?? '');
                    if ($user !== '') {
                        $p['user'] = $user;
                    }
                }
                break;
            case 'answer':
                if ($agent !== '') {
                    $p['answeringNumber'] = $agent;
                    // Zammad writes `user` over the called party's name; outbound that is the customer.
                    // Inbound it is who answered in the caller log: the mapped login (Zammad also finds
                    // the agent by it), else the user's name from AiPBX (agent_name, AiPBX with it only).
                    $name = $str($data['agent_name'] ?? '');
                    if ($direction === 'in' && isset($agents[$agent])) {
                        $p['user'] = $agents[$agent];
                    } elseif ($direction === 'in' && $name !== '') {
                        $p['user'] = mb_substr($name, 0, 120);
                    }
                }
                break;
            case 'hangup':
                $outcome = $data['outcome'] ?? '';
                $p['cause'] = $outcome === 'answered' ? 'normalClearing' : ($direction === 'in' ? 'cancel' : 'noAnswer');
                if ($outcome === 'answered' && $agent !== '') {
                    $p['answeringNumber'] = $agent;
                }
                break;
        }
        return $p;
    }

    /**
     * Send one request if the call's state allows it. Zammad answers 422 to a repeated newCall
     * and to answer/hangup for a call it does not know, so the state of each call is kept here:
     * null (never sent) → ringing → answered → done, or failed when newCall did not get through.
     * A transfer answers the call again in AiPBX; Zammad gets only the first answer, because a
     * second one would restart its talk time.
     *
     * @param array<string, string> $params from build()
     * @param callable(array<string, string>): array{complete: bool, status: int, body: string, error?: string} $send
     * @return array{state: ?string, result: string, status?: int, detail?: string}
     */
    public static function process(array $params, ?string $state, callable $send): array
    {
        $event = $params['event'];
        $allowed = ['newCall' => [null], 'answer' => ['ringing'], 'hangup' => ['ringing', 'answered']][$event] ?? [];
        if (!in_array($state, $allowed, true)) {
            return ['state' => $state, 'result' => 'skipped'];
        }
        $http = $send($params);
        $status = (int) ($http['status'] ?? 0);
        $ok = !empty($http['complete']) && $status >= 200 && $status < 300;
        $next = ['newCall' => 'ringing', 'answer' => 'answered', 'hangup' => 'done'][$event];
        $out = ['state' => $ok ? $next : ($event === 'newCall' ? 'failed' : ($event === 'hangup' ? 'done' : $state)),
            'result' => $ok ? 'sent' : 'error', 'status' => $status];
        $body = json_decode((string) ($http['body'] ?? ''), true);
        if (!$ok) {
            // An HTTP status without Zammad's own error text is shown by its status alone.
            if (is_array($body) && is_string($body['error'] ?? null)) {
                $out['detail'] = mb_substr($body['error'], 0, 200);
            } elseif (empty($http['complete'])) {
                $out['detail'] = is_string($http['error'] ?? null) && $http['error'] !== '' ? mb_substr($http['error'], 0, 200) : 'Zammad did not answer.';
            }
        } elseif (is_array($body) && is_string($body['action'] ?? null)) {
            // reject (blocked caller) and dial (outbound caller ID) need the PBX to wait for
            // Zammad before routing the call; events are asynchronous, so they are only noted.
            $out['detail'] = 'Zammad asked for action "' . mb_substr($body['action'], 0, 20) . '"; not applied.';
        }
        return $out;
    }

    /**
     * POST the event to Zammad. Runs inside the plugin's sandbox when the PBX isolates it, where an
     * exception only reaches the PBX as "Internal plugin error": a refused address or a failed
     * transfer comes back as `error` (never the URL, which holds the token).
     *
     * @param array<string, mixed> $params
     * @return array{complete: bool, status: int, body: string, error?: string}
     */
    public static function executeHttp(string $url, bool $allowHttp, array $params): array
    {
        try {
            $target = self::resolveSafeTarget($url, $allowHttp);
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['complete' => false, 'status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
        $body = '';
        $curl = curl_init($target['url']);
        if ($curl === false) {
            return ['complete' => false, 'status' => 0, 'body' => '', 'error' => 'HTTP client could not be initialized.'];
        }
        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 4000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BODY) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!$target['is_ip']) {
            $pinnedIp = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
            $curlOpts[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . $pinnedIp];
        }
        curl_setopt_array($curl, $curlOpts);
        $complete = curl_exec($curl) !== false;
        $out = ['complete' => $complete, 'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body];
        if (!$complete) {
            $out['error'] = self::transferError(curl_errno($curl));
        }
        return $out;
    }

    /** Why a request did not get an answer, without cURL's own text (it can name the URL). */
    public static function transferError(int $errno): string
    {
        return match ($errno) {
            CURLE_OPERATION_TIMEDOUT => 'Zammad did not answer in time.',
            CURLE_COULDNT_RESOLVE_HOST => 'Zammad host could not be resolved.',
            CURLE_COULDNT_CONNECT => 'Could not connect to Zammad.',
            // 35 handshake, 51/60 certificate not trusted or wrong name, 77 CA file (PHP lacks some names)
            35, 51, 60, 77 => 'TLS with Zammad failed: check its certificate (name and issuer).',
            CURLE_WRITE_ERROR => 'Zammad answered with more than expected.',
            default => "Zammad did not answer (cURL error {$errno}).",
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array{complete: bool, status: int, body: string, error?: string}
     */
    public static function send(string $url, bool $allowHttp, array $params): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced(self::SLUG)) {
            $res = PluginManager::callServiceHook(self::SLUG, 'httpRequest', ['url' => $url, 'allow_http' => $allowHttp, 'params' => $params], 6000);
            $out = ['complete' => !empty($res['complete']), 'status' => (int) ($res['status'] ?? 0), 'body' => (string) ($res['body'] ?? '')];
            if (is_string($res['error'] ?? null) && $res['error'] !== '') {
                $out['error'] = mb_substr($res['error'], 0, 200);
            }
            return $out;
        }
        return self::executeHttp($url, $allowHttp, $params);
    }

    /**
     * Check the endpoint without adding a call to the caller log: an invalid direction passes
     * Zammad's token and configuration checks and is then refused before anything is stored.
     *
     * @param callable(array<string, string>): array{complete: bool, status: int, body: string} $send
     */
    public static function testConnection(callable $send): string
    {
        $http = $send(['event' => 'newCall', 'direction' => 'aipbx-test', 'from' => '0', 'to' => '0', 'callId' => 'aipbx-connection-test']);
        $status = (int) ($http['status'] ?? 0);
        $error = json_decode((string) ($http['body'] ?? ''), true)['error'] ?? null;
        if (empty($http['complete'])) {
            $why = is_string($http['error'] ?? null) && $http['error'] !== '' ? mb_substr($http['error'], 0, 200) . ' ' : 'Zammad did not answer. ';
            throw new RuntimeException($why . 'Check the address and that the PBX can reach it.');
        }
        if ($status === 401) {
            throw new RuntimeException('Zammad refused the token. Copy the endpoint again from Zammad.');
        }
        if ($status === 422 && is_string($error) && str_contains($error, 'direction')) {
            return 'Zammad accepted the endpoint and the CTI integration is on.';
        }
        throw new RuntimeException(is_string($error) ? 'Zammad: ' . mb_substr($error, 0, 200) : "Unexpected answer from Zammad (HTTP {$status}).");
    }

    /**
     * The event hook: never throws, because the PBX turns a plugin off after five errors in a
     * row and does not retry plugin events. Failures are written to the delivery log instead.
     *
     * @param array<string, mixed> $envelope
     * @param array<string, mixed> $settings
     * @param (callable(array<string, string>): array{complete: bool, status: int, body: string})|null $send
     */
    public static function handle(string $eventName, array $envelope, array $settings, ?callable $send = null): void
    {
        if (($settings['send_calls'] ?? '') !== '1' || !isset(self::EVENTS[$eventName])) {
            return;
        }
        $params = null;
        try {
            $allowHttp = ($settings['allow_http'] ?? '') === '1';
            $url = self::endpoint((string) ($settings['endpoint'] ?? ''), $allowHttp);
            $params = self::build($eventName, is_array($envelope['data'] ?? null) ? $envelope['data'] : [], [
                'country_code' => self::countryCode((string) ($settings['country_code'] ?? '')),
                'agents' => self::agentMap((string) ($settings['agent_map'] ?? '')),
            ]);
            if ($params === null) {
                return;
            }
            $send ??= static fn(array $p): array => self::send($url, $allowHttp, $p);
            $state = PluginManager::kvGet(self::SLUG, 'calls', $params['callId'])['value']['state'] ?? null;
            $res = self::process($params, is_string($state) ? $state : null, $send);
            if ($res['result'] === 'skipped') {
                return;
            }
            PluginManager::kvSet(self::SLUG, 'calls', $params['callId'], ['state' => $res['state']]);
            $entry = ['at' => time(), 'event' => $params['event'], 'direction' => $params['direction'],
                'from' => $params['from'], 'to' => $params['to']] + $res;
        } catch (Throwable $e) {
            $entry = ['at' => time(), 'event' => self::EVENTS[$eventName], 'result' => 'error', 'detail' => mb_substr($e->getMessage(), 0, 200)];
            if (is_array($params)) {
                $entry += ['direction' => $params['direction'], 'from' => $params['from'], 'to' => $params['to']];
            }
        }
        try {
            PluginManager::kvSet(self::SLUG, 'log', bin2hex(random_bytes(8)), $entry);
        } catch (Throwable) {
        }
    }
}
