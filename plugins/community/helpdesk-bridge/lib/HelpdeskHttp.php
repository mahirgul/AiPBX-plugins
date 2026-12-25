<?php

declare(strict_types=1);

/**
 * Outbound HTTP for Helpdesk Bridge: one request description, executed in the plugin's isolated
 * service when the PBX enforces it, or here otherwise. Helpdesks usually live on the company LAN,
 * so RFC 1918 targets are allowed; loopback, link-local/IMDS, unspecified and multicast are not.
 * The checked address is pinned with CURLOPT_RESOLVE, redirects are not followed.
 */
final class HelpdeskHttp
{
    public const SLUG = 'helpdesk-bridge';
    private const MAX_BODY = 262144;
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH'];

    /** Return true for loopback, link-local, cloud metadata (IMDS), CGNAT, tunneling, unspecified, or multicast IPs. */
    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            // ::/128 (unspecified), ::1/128 (loopback), AWS IPv6 IMDS (fd00:ec2::254)
            if ($packed === str_repeat("\x00", 16)
                || $packed === str_repeat("\x00", 15) . "\x01"
                || $packed === @inet_pton('fd00:ec2::254')
            ) {
                return true;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // fe80::/10 (link-local), ff00::/8 (multicast)
            if (($b0 === 0xFE && ($b1 & 0xC0) === 0x80) || $b0 === 0xFF) {
                return true;
            }
            // NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16), Teredo (2001:0000::/32)
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                || substr($packed, 0, 2) === "\x20\x02"
                || substr($packed, 0, 4) === "\x20\x01\x00\x00"
            ) {
                return true;
            }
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
        // 0.0.0.0/8, 127.0.0.0/8, 100.64.0.0/10 (CGNAT + Alibaba IMDS), 169.254.0.0/16 (IMDS), 224.0.0.0/4+
        if ($first === 0 || $first === 127
            || ($first === 100 && ($second & 0xC0) === 64)
            || ($first === 169 && $second === 254)
            || $first >= 224
        ) {
            return true;
        }
        return false;
    }

    /** A base address such as https://glpi.example.com/glpi (no query, no fragment, no credentials). */
    public static function baseUrl(string $url, bool $allowHttp = false): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            throw new InvalidArgumentException('The helpdesk address is empty.');
        }
        if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('The helpdesk address is not valid.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException($allowHttp
                ? 'The helpdesk address must start with https:// or http://.'
                : 'The helpdesk address must start with https:// (plain HTTP only with "Plain HTTP" ticked).');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The helpdesk address must not contain credentials, ? or #.');
        }
        return $url;
    }

    /** A full request address (a query is allowed, credentials and # are not). */
    public static function requestUrl(string $url, bool $allowHttp = false): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('The request address is not valid.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('The request address must start with https://' . ($allowHttp ? ' or http://' : '') . '.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The request address must not contain credentials or #.');
        }
        return $url;
    }

    /**
     * @return array{url: string, host: string, port: int, ip: string, is_ip: bool}
     */
    public static function resolveSafeTarget(string $url, bool $allowHttp = false, ?Closure $resolver = null): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('Request address not allowed.');
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new RuntimeException('Blocked helpdesk server address.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                throw new RuntimeException('Blocked helpdesk server address.');
            }
            return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $host, 'is_ip' => true];
        }
        // Reject non-standard integer / hex / octal IPv4 host encodings (e.g. 0x7f000001, 2130706433).
        if (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $host)) {
            throw new RuntimeException('Blocked helpdesk server address.');
        }
        if ($resolver !== null) {
            $addresses = array_values(array_unique(array_map('strval', (array) $resolver($host))));
        } else {
            $addresses = [];
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record['ip'])) {
                    $addresses[] = (string) $record['ip'];
                }
                if (isset($record['ipv6'])) {
                    $addresses[] = (string) $record['ipv6'];
                }
            }
            foreach ((array) @gethostbynamel($host) as $ip) {
                if (is_string($ip)) {
                    $addresses[] = $ip;
                }
            }
            $addresses = array_values(array_unique($addresses));
        }
        if ($addresses === []) {
            throw new RuntimeException('The helpdesk host could not be resolved.');
        }
        foreach ($addresses as $ip) {
            if (self::isBlockedIp($ip)) {
                throw new RuntimeException('Blocked helpdesk server address.');
            }
        }
        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $addresses[0], 'is_ip' => false];
    }

    /**
     * A request description, checked again in the isolated service before it is sent.
     *
     * @param array<string, mixed> $req {method, url, headers: list<string>, body?: string, allow_http?: bool, timeout_ms?: int}
     * @return array{method: string, url: string, headers: list<string>, body: string, allow_http: bool, timeout_ms: int}
     */
    public static function normalize(array $req): array
    {
        $method = strtoupper((string) ($req['method'] ?? 'GET'));
        if (!in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException('HTTP method not allowed.');
        }
        $headers = [];
        foreach ((array) ($req['headers'] ?? []) as $h) {
            $h = (string) $h;
            if (!preg_match('/^[A-Za-z0-9-]{1,64}: [^\r\n\x00]{0,4000}$/', $h)) {
                throw new InvalidArgumentException('Invalid HTTP header.');
            }
            $headers[] = $h;
        }
        return [
            'method' => $method,
            'url' => (string) ($req['url'] ?? ''),
            'headers' => $headers,
            'body' => (string) ($req['body'] ?? ''),
            'allow_http' => ($req['allow_http'] ?? false) === true,
            'timeout_ms' => max(1000, min(15000, (int) ($req['timeout_ms'] ?? 8000))),
        ];
    }

    /**
     * @param array<string, mixed> $req
     * @return array{complete: bool, status: int, body: string, error?: string}
     */
    public static function execute(array $req): array
    {
        $req = self::normalize($req);
        try {
            $target = self::resolveSafeTarget($req['url'], $req['allow_http']);
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['complete' => false, 'status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
        $body = '';
        $curl = curl_init($target['url']);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $req['method'],
            CURLOPT_HTTPHEADER => $req['headers'],
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
            CURLOPT_TIMEOUT_MS => $req['timeout_ms'],
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $req['allow_http'] ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BODY) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!$target['is_ip']) {
            $opts[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'])];
        }
        if ($req['method'] !== 'GET') {
            $opts[CURLOPT_POSTFIELDS] = $req['body'];
        }
        curl_setopt_array($curl, $opts);
        $complete = curl_exec($curl) !== false;
        $out = ['complete' => $complete, 'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body];
        if (!$complete) {
            $out['error'] = self::transferError(curl_errno($curl));
        }
        return $out;
    }

    public static function transferError(int $errno): string
    {
        return match ($errno) {
            CURLE_COULDNT_RESOLVE_HOST => 'The helpdesk host could not be resolved.',
            CURLE_COULDNT_CONNECT => 'The helpdesk server refused the connection.',
            CURLE_OPERATION_TIMEDOUT => 'The helpdesk server did not answer in time.',
            CURLE_SSL_CONNECT_ERROR, CURLE_PEER_FAILED_VERIFICATION => 'TLS error: check the helpdesk certificate.',
            CURLE_WRITE_ERROR => 'The helpdesk answer is too large.',
            default => 'Connection to the helpdesk failed (cURL ' . $errno . ').',
        };
    }

    /**
     * Send through the isolated service when the PBX enforces it.
     *
     * @param array<string, mixed> $req
     * @return array{complete: bool, status: int, body: string, error?: string}
     */
    public static function send(array $req): array
    {
        $req = self::normalize($req);
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced(self::SLUG)) {
            $res = PluginManager::callServiceHook(self::SLUG, 'httpRequest', ['request' => $req], $req['timeout_ms'] + 3000);
            $out = ['complete' => !empty($res['complete']), 'status' => (int) ($res['status'] ?? 0), 'body' => (string) ($res['body'] ?? '')];
            if (is_string($res['error'] ?? null) && $res['error'] !== '') {
                $out['error'] = mb_substr($res['error'], 0, 200);
            }
            return $out;
        }
        return self::execute($req);
    }
}
