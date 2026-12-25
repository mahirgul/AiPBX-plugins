<?php

declare(strict_types=1);

/**
 * Base class for CNAM (Caller Name) providers.
 */
abstract class CnamProvider
{
    /** Sends HTTP requests; tests replace it. fn(string $method, string $url, array $headers, ?string $body, int $timeoutMs): array{0: int, 1: string} */
    public static $http = null;

    /** @param array<string, mixed> $settings the plugin's settings */
    public function __construct(protected array $settings)
    {
    }

    abstract public static function id(): string;
    abstract public static function label(): string;
    abstract public function configured(): bool;

    /**
     * Look up caller name for $number. Returns clean name or null if not found.
     */
    abstract protected function lookupName(string $number): ?string;

    final public function lookup(string $number): ?string
    {
        return $this->lookupResult($number)['name'];
    }

    /** @return array{name: ?string, status: 'found'|'not_found'|'provider_error'} */
    final public function lookupResult(string $number): array
    {
        try {
            $name = $this->lookupName($number);
            return ['name' => $name, 'status' => $name === null ? 'not_found' : 'found'];
        } catch (Throwable $e) {
            return ['name' => null, 'status' => 'provider_error'];
        }
    }

    protected function setting(string $key): string
    {
        return trim((string) ($this->settings[$key] ?? ''));
    }

    /** Cleans phone number digits */
    public static function digits(string $number): string
    {
        return preg_replace('/\D+/', '', $number) ?? '';
    }

    /** +15551234567 format */
    public static function e164(string $number, string $countryCode = ''): string
    {
        $d = self::digits($number);
        if ($d === '') {
            return '';
        }
        if (str_starts_with(trim($number), '+')) {
            return '+' . $d;
        }
        if (str_starts_with($d, '00')) {
            return '+' . substr($d, 2);
        }
        if (str_starts_with($d, '0') && preg_match('/^[1-9][0-9]{0,2}$/D', $countryCode)) {
            return '+' . $countryCode . substr($d, 1);
        }
        return '+' . (strlen($d) === 10 ? '1' . $d : $d);
    }

    /**
     * Sanitizes caller ID name:
     * - Trims whitespace
     * - Removes invalid ASCII/control chars
     * - Standard maximum length
     */
    public static function sanitizeName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $n = trim($name);
        if ($n === '') {
            return null;
        }
        // Known generic responses that mean "no name available"
        $lower = strtolower($n);
        $invalid = ['unavailable', 'unknown', 'anonymous', 'private', 'restricted', 'null', 'none'];
        if (in_array($lower, $invalid, true)) {
            return null;
        }
        // Remove control characters and characters that might break Asterisk, SIP display names, or HTML
        $clean = preg_replace('/[\x00-\x1F\x7F"\\\\;<>]/', '', $n);
        $clean = trim((string) preg_replace('/\s+/', ' ', (string) $clean));
        if ($clean === '') {
            return null;
        }
        return mb_substr($clean, 0, 60);
    }

    /** Returns the response body. HTTP 204 explicitly means no name. */
    protected function request(string $method, string $url, array $headers = [], ?string $body = null): ?string
    {
        $http = self::$http ?? [self::class, 'curl'];
        $configuredMs = filter_var($this->setting('provider_timeout_ms'), FILTER_VALIDATE_INT);
        $timeoutMs = $configuredMs === false ? 1000 : max(100, min(1000, $configuredMs));
        [$code, $response] = $http($method, $url, $headers, $body, $timeoutMs);
        return match ($code) {
            200 => $response,
            204 => null,
            default => throw new RuntimeException('Unexpected CNAM provider HTTP status'),
        };
    }

    protected static function jsonResponse(string $response): array
    {
        $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !empty($data['error']) || !empty($data['errors'])) {
            throw new RuntimeException('Invalid CNAM provider response');
        }
        return $data;
    }

    protected static function textOrJsonName(string $body, bool $checkStatus = false): ?string
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }
        if ($body[0] !== '{' && $body[0] !== '[' && $body[0] !== '<') {
            return self::sanitizeName($body);
        }
        $data = self::jsonResponse($body);
        if ($checkStatus && isset($data['status']) && $data['status'] !== 'success') {
            throw new RuntimeException('CNAM provider reported an error');
        }
        $fields = ['cnam', 'name', 'caller_name', 'callerid'];
        if (!array_intersect_key($data, array_flip($fields))) {
            throw new RuntimeException('Missing CNAM provider name field');
        }
        $name = $data['cnam'] ?? $data['name'] ?? $data['caller_name'] ?? $data['callerid'] ?? null;
        if ($name !== null && !is_string($name)) {
            throw new RuntimeException('Invalid CNAM provider name');
        }
        return self::sanitizeName($name);
    }

    /** @return array{0: int, 1: string} */
    public static function curl(string $method, string $url, array $headers, ?string $body, int $timeoutMs = 1000): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('cnam')
        ) {
            $res = PluginManager::callServiceHook('cnam', 'httpRequest', [
                'method'     => $method,
                'url'        => $url,
                'headers'    => $headers,
                'body'       => $body,
                'timeout_ms' => $timeoutMs,
            ], max(2000, $timeoutMs + 1500));
            if (empty($res['ok'])) {
                throw new \RuntimeException((string) ($res['error'] ?? 'CNAM HTTP error'));
            }
            return [(int) ($res['code'] ?? 0), (string) ($res['body'] ?? '')];
        }
        return self::curlLocal($method, $url, $headers, $body, $timeoutMs);
    }

    public static function isPrivateLanIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // AWS IPv6 IMDS (fd00:ec2::254) is never treated as a safe LAN endpoint
            if ($packed === @inet_pton('fd00:ec2::254')) {
                return false;
            }
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4);
            } else {
                // IPv6 ULA fc00::/7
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

    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15) . "\x01") {
                return true; // ::/128, ::1
            }
            if ($packed === @inet_pton('fd00:ec2::254')) {
                return true; // AWS IPv6 IMDS
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return true; // fe80::/10 (link-local)
            }
            if ($b0 === 0xFF) {
                return true; // ff00::/8 (multicast)
            }
            // NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16), Teredo (2001:0000::/32)
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                || substr($packed, 0, 2) === "\x20\x02"
                || substr($packed, 0, 4) === "\x20\x01\x00\x00") {
                return true;
            }
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4); // IPv4-mapped / IPv4-compatible IPv6
            } else {
                return false;
            }
        }
        if (strlen($packed) !== 4) {
            return true;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if ($first === 0 || $first === 127) {
            return true; // 0.0.0.0/8, 127.0.0.0/8
        }
        if ($first === 100 && ($second & 0xC0) === 64) {
            return true; // 100.64.0.0/10 (CGNAT, includes Alibaba Cloud IMDS 100.100.100.200)
        }
        if ($first === 169 && $second === 254) {
            return true; // 169.254.0.0/16 (link-local / cloud IMDS)
        }
        if ($first >= 224) {
            return true; // 224.0.0.0/4 multicast, 240.0.0.0/4 reserved/broadcast
        }
        return false;
    }

    /**
     * Direct cURL transport invoked locally or inside the isolated CNAM service runner.
     *
     * @return array{0: int, 1: string}
     */
    public static function curlLocal(string $method, string $url, array $headers, ?string $body, int $timeoutMs = 1000): array
    {
        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new \RuntimeException('Unsupported CNAM HTTP method.');
        }
        $cleanHeaders = [];
        foreach ($headers as $h) {
            $hs = (string) $h;
            if (preg_match('/[\r\n\0]/', $hs) === 1) {
                throw new \RuntimeException('Invalid CNAM HTTP header.');
            }
            $cleanHeaders[] = $hs;
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new \RuntimeException('Invalid CNAM provider URL.');
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';
        if (!is_array($parts) || ($scheme !== 'http' && $scheme !== 'https') || $host === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('Invalid or unsupported CNAM provider URL.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('Invalid CNAM provider port.');
        }

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIpLiteral) {
            $addresses = [$host];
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
            throw new \RuntimeException('CNAM host could not be resolved.');
        }
        foreach ($addresses as $ip) {
            if (self::isBlockedIp($ip)) {
                throw new \RuntimeException('Blocked CNAM provider address.');
            }
            if ($scheme === 'http' && !self::isPrivateLanIp($ip)) {
                throw new \RuntimeException('Plain HTTP CNAM endpoints are only allowed on private LAN addresses; use https://.');
            }
        }

        $boundedTimeout = max(100, min(5000, $timeoutMs));
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('CNAM HTTP client could not be initialized.');
        }
        $maxBytes = 262144;
        $respBody = '';
        $pinnedIp = str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0];
        $curlOpts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $cleanHeaders,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => $scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_TIMEOUT_MS => $boundedTimeout,
            CURLOPT_CONNECTTIMEOUT_MS => $boundedTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$respBody, $maxBytes): int {
                if (strlen($respBody) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $respBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!$isIpLiteral) {
            $curlOpts[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $pinnedIp];
        }
        curl_setopt_array($ch, $curlOpts);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($ok === false) {
            $err = curl_error($ch);
            throw new \RuntimeException('CNAM HTTP error: ' . $err);
        }
        return [$code, $respBody];
    }
}
