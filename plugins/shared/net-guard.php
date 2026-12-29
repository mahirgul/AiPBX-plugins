<?php

declare(strict_types=1);

/**
 * Shared L0 outbound network & SSRF guard for AiPBX community plugins.
 *
 * Symlinked into `plugins/community/<slug>/lib/net-guard.php` so `build-catalog.php`
 * embeds a self-contained physical file into each plugin archive (compatible with
 * systemd `DynamicUser=yes` isolated runners and older AiPBX cores). Wrapped in a
 * `class_exists(..., false)` guard so multiple in-process plugins can safely require
 * their own packaged copy within the same PHP request.
 */
if (!class_exists('PluginNetGuard', false)) {
    final class PluginNetGuard
    {
        /**
         * True when $ip is strictly RFC 1918 (10/8, 172.16/12, 192.168/16) or IPv6 ULA
         * (fc00::/7, excluding AWS EC2 IPv6 IMDS fd00:ec2::/32).
         */
        public static function isPrivateLanIp(string $ip): bool
        {
            $ip = trim($ip, '[]');
            $packed = @inet_pton($ip);
            if ($packed === false) {
                return false;
            }
            if (strlen($packed) === 16) {
                if ($packed === @inet_pton('fd00:ec2::254') || substr($packed, 0, 4) === "\xfd\x00\x0e\xc2") {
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

        /**
         * True for loopback, link-local, cloud metadata (IMDS), CGNAT (including Alibaba
         * Cloud IMDS 100.100.100.200), NAT64/6to4/Teredo transition ranges, unspecified,
         * multicast, or malformed IP literals. RFC 1918 and IPv6 ULA LAN addresses return false.
         */
        public static function isBlockedIp(string $ip): bool
        {
            $ip = trim($ip, '[]');
            $packed = @inet_pton($ip);
            if ($packed === false) {
                return true;
            }
            if (strlen($packed) === 16) {
                // ::/128 (unspecified), ::1/128 (loopback), AWS IPv6 IMDS (fd00:ec2::/32)
                if ($packed === str_repeat("\x00", 16)
                    || $packed === str_repeat("\x00", 15) . "\x01"
                    || $packed === @inet_pton('fd00:ec2::254')
                    || substr($packed, 0, 4) === "\xfd\x00\x0e\xc2"
                ) {
                    return true;
                }
                $b0 = ord($packed[0]);
                $b1 = ord($packed[1]);
                // fe80::/10 (link-local), fec0::/10 (site-local deprecated), ff00::/8 (multicast)
                if (($b0 === 0xFE && ($b1 & 0xC0) === 0x80)
                    || ($b0 === 0xFE && ($b1 & 0xC0) === 0xC0)
                    || $b0 === 0xFF
                ) {
                    return true;
                }
                // NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16), Teredo (2001:0000::/32), SIIT (::ffff:0:0:0/96)
                if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                    || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                    || substr($packed, 0, 2) === "\x20\x02"
                    || substr($packed, 0, 4) === "\x20\x01\x00\x00"
                    || substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
                ) {
                    return true;
                }
                // Unwrap IPv4-mapped (::ffff:0:0/96) or IPv4-compatible (::0.0.0.0/96)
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
            return $first === 0
                || $first === 127
                || ($first === 100 && ($second & 0xC0) === 64)
                || ($first === 169 && $second === 254)
                || $first >= 224;
        }

        public static function normalizeHost(string $host): string
        {
            return strtolower(rtrim(trim($host, '[]'), '.'));
        }

        public static function isLocalhostOrMetadataHost(string $host): bool
        {
            $norm = self::normalizeHost($host);
            return $norm === ''
                || $norm === 'localhost'
                || $norm === 'localhost.localdomain'
                || str_ends_with($norm, '.localhost')
                || $norm === 'metadata.google.internal'
                || str_ends_with($norm, '.metadata.google.internal')
                || $norm === 'metadata.goog'
                || str_ends_with($norm, '.metadata.goog')
                || $norm === 'instance-data'
                || $norm === 'instance-data.ec2.internal';
        }

        /**
         * Detects non-canonical integer, hex, or octal IPv4 host encodings (e.g. 0x7f000001, 2130706433).
         */
        public static function isNonCanonicalIpv4Host(string $host): bool
        {
            $norm = self::normalizeHost($host);
            if ($norm === '' || filter_var($norm, FILTER_VALIDATE_IP) !== false) {
                return false;
            }
            return preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $norm) === 1;
        }

        /**
         * Resolves A + AAAA records for $host (or delegates to an injected test $resolver).
         *
         * @return list<string>
         */
        public static function resolveHostIps(string $host, ?Closure $resolver = null): array
        {
            $cleanHost = rtrim(trim($host, '[]'), '.');
            if ($resolver !== null) {
                return array_values(array_unique(array_filter(
                    array_map('strval', (array) $resolver($cleanHost)),
                    static fn (string $ip): bool => $ip !== ''
                )));
            }
            $addresses = [];
            $records = @dns_get_record($cleanHost, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ip']) && is_string($record['ip']) && $record['ip'] !== '') {
                        $addresses[] = $record['ip'];
                    }
                    if (isset($record['ipv6']) && is_string($record['ipv6']) && $record['ipv6'] !== '') {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
            $v4List = @gethostbynamel($cleanHost);
            if (is_array($v4List)) {
                foreach ($v4List as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $addresses[] = $ip;
                    }
                }
            }
            return array_values(array_unique($addresses));
        }

        /**
         * Formats a CURLOPT_RESOLVE entry pinning all verified IPs for $host:$port.
         *
         * @param list<string> $ips
         * @return list<string>
         */
        public static function formatCurlResolve(string $host, int $port, array $ips): array
        {
            $cleanHost = strtolower(rtrim(trim($host, '[]'), '.'));
            $unique = array_values(array_unique(array_filter($ips, static fn (string $ip): bool => $ip !== '')));
            if ($cleanHost === '' || $unique === []) {
                return [];
            }
            $formatted = array_map(
                static fn (string $ip): string => str_contains($ip, ':') ? '[' . trim($ip, '[]') . ']' : $ip,
                $unique
            );
            return [$cleanHost . ':' . $port . ':' . implode(',', $formatted)];
        }

        /**
         * Resolves and verifies an already syntax-checked HTTP(S) target URL against SSRF blocklists.
         *
         * @return array{url: string, scheme: string, host: string, port: int, ip: string, ips: list<string>, is_ip: bool}
         */
        public static function resolveTarget(
            string $url,
            ?Closure $resolver,
            string $blockedMessage,
            string $unresolvedMessage,
            ?string $httpLanOnlyMessage = null
        ): array {
            $parts = parse_url($url);
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? 'https')) : 'https';
            $rawHost = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';
            $host = strtolower(rtrim($rawHost, '.'));
            $port = (int) (($parts['port'] ?? null) ?: ($scheme === 'https' ? 443 : 80));

            if ($host === '' || self::isLocalhostOrMetadataHost($host)) {
                throw new RuntimeException($blockedMessage);
            }

            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                if (self::isBlockedIp($host)) {
                    throw new RuntimeException($blockedMessage);
                }
                if ($scheme === 'http' && $httpLanOnlyMessage !== null && !self::isPrivateLanIp($host)) {
                    throw new RuntimeException($httpLanOnlyMessage);
                }
                return [
                    'url'    => $url,
                    'scheme' => $scheme,
                    'host'   => $host,
                    'port'   => $port,
                    'ip'     => $host,
                    'ips'    => [$host],
                    'is_ip'  => true,
                ];
            }

            if (self::isNonCanonicalIpv4Host($host)) {
                throw new RuntimeException($blockedMessage);
            }

            $addresses = self::resolveHostIps($rawHost, $resolver);
            if ($addresses === []) {
                throw new RuntimeException($unresolvedMessage);
            }
            foreach ($addresses as $ip) {
                if (self::isBlockedIp($ip)) {
                    throw new RuntimeException($blockedMessage);
                }
                if ($scheme === 'http' && $httpLanOnlyMessage !== null && !self::isPrivateLanIp($ip)) {
                    throw new RuntimeException($httpLanOnlyMessage);
                }
            }

            return [
                'url'    => $url,
                'scheme' => $scheme,
                'host'   => strtolower($rawHost),
                'port'   => $port,
                'ip'     => $addresses[0],
                'ips'    => $addresses,
                'is_ip'  => false,
            ];
        }

        /**
         * Executes a bounded HTTP/HTTPS request via cURL with redirects and environment
         * proxies disabled, optional CURLOPT_RESOLVE DNS pinning, and strict byte cap.
         *
         * @param array<string, mixed> $opts
         * @return array{ok: bool, status: int, body: string, errno: int, error: string}
         */
        public static function curlSend(string $method, string $url, array $opts = []): array
        {
            $ch = curl_init($url);
            if ($ch === false) {
                return [
                    'ok'     => false,
                    'status' => 0,
                    'body'   => '',
                    'errno'  => 1,
                    'error'  => 'HTTP client could not be initialized.',
                ];
            }

            $upperMethod = strtoupper(trim($method));
            $allowHttp = !empty($opts['allow_http']);
            $insecureTls = !empty($opts['insecure_tls']);
            $maxBytes = max(1024, (int) ($opts['max_bytes'] ?? (4 * 1024 * 1024)));
            $connectTimeoutMs = max(100, (int) ($opts['connect_timeout_ms'] ?? 5000));
            $timeoutMs = max(100, (int) ($opts['timeout_ms'] ?? 15000));

            $respBody = '';
            $curlOpts = [
                CURLOPT_RETURNTRANSFER    => false,
                CURLOPT_FOLLOWLOCATION    => false,
                CURLOPT_PROXY             => '',
                CURLOPT_NOSIGNAL          => true,
                CURLOPT_PROTOCOLS         => $allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER    => !$insecureTls,
                CURLOPT_SSL_VERIFYHOST    => $insecureTls ? 0 : 2,
                CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
                CURLOPT_TIMEOUT_MS        => $timeoutMs,
                CURLOPT_WRITEFUNCTION     => static function ($handle, string $chunk) use (&$respBody, $maxBytes): int {
                    if (strlen($respBody) + strlen($chunk) > $maxBytes) {
                        return 0;
                    }
                    $respBody .= $chunk;
                    return strlen($chunk);
                },
            ];

            if ($upperMethod === 'POST') {
                $curlOpts[CURLOPT_POST] = true;
            } elseif ($upperMethod !== 'GET') {
                $curlOpts[CURLOPT_CUSTOMREQUEST] = $upperMethod;
            } else {
                $curlOpts[CURLOPT_HTTPGET] = true;
            }

            if (!empty($opts['headers']) && is_array($opts['headers'])) {
                $curlOpts[CURLOPT_HTTPHEADER] = $opts['headers'];
            }
            if (array_key_exists('body', $opts) && $opts['body'] !== null) {
                $curlOpts[CURLOPT_POSTFIELDS] = $opts['body'];
            }
            if (isset($opts['http_version']) && is_int($opts['http_version'])) {
                $curlOpts[CURLOPT_HTTP_VERSION] = $opts['http_version'];
            }
            if (isset($opts['http_auth']) && is_int($opts['http_auth'])) {
                $curlOpts[CURLOPT_HTTPAUTH] = $opts['http_auth'];
            }
            if (isset($opts['userpwd']) && is_string($opts['userpwd']) && $opts['userpwd'] !== '') {
                $curlOpts[CURLOPT_USERPWD] = $opts['userpwd'];
            }

            $target = is_array($opts['target'] ?? null) ? $opts['target'] : null;
            if ($target !== null && empty($target['is_ip'])) {
                $ips = is_array($target['ips'] ?? null) && $target['ips'] !== []
                    ? $target['ips']
                    : (isset($target['ip']) && is_string($target['ip']) ? [$target['ip']] : []);
                $resolve = self::formatCurlResolve((string) ($target['host'] ?? ''), (int) ($target['port'] ?? 443), $ips);
                if ($resolve !== []) {
                    $curlOpts[CURLOPT_RESOLVE] = $resolve;
                }
            }

            curl_setopt_array($ch, $curlOpts);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);

            return [
                'ok'     => $ok !== false,
                'status' => $status,
                'body'   => $respBody,
                'errno'  => $errno,
                'error'  => $error,
            ];
        }

        /**
         * Returns a Closure `(string $method, string $url, list<string> $headers, ?string $body): array{0: int, 1: string}`
         * for strict HTTPS-only cloud API clients (e.g. Microsoft Graph, Google Workspace).
         *
         * @return Closure(string, string, list<string>, ?string): array{0: int, 1: string}
         */
        public static function httpsTransport(
            string $failureMessage,
            int $maxBytes = 4194304,
            int $connectTimeoutMs = 5000,
            int $timeoutMs = 15000
        ): Closure {
            return static function (string $method, string $url, array $headers, ?string $body) use (
                $failureMessage,
                $maxBytes,
                $connectTimeoutMs,
                $timeoutMs
            ): array {
                $res = self::curlSend($method, $url, [
                    'headers'            => $headers,
                    'body'               => $body,
                    'max_bytes'          => $maxBytes,
                    'connect_timeout_ms' => $connectTimeoutMs,
                    'timeout_ms'         => $timeoutMs,
                    'allow_http'         => false,
                ]);
                if (!$res['ok']) {
                    throw new RuntimeException($failureMessage);
                }
                return [$res['status'], $res['body']];
            };
        }
    }
}
