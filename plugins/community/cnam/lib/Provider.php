<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';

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
        return PluginNetGuard::isPrivateLanIp($ip);
    }

    public static function isBlockedIp(string $ip): bool
    {
        return PluginNetGuard::isBlockedIp($ip);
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

        $target = PluginNetGuard::resolveTarget(
            $url,
            null,
            'Blocked CNAM provider address.',
            'CNAM host could not be resolved.',
            'Plain HTTP CNAM endpoints are only allowed on private LAN addresses; use https://.'
        );

        $boundedTimeout = max(100, min(5000, $timeoutMs));
        $res = PluginNetGuard::curlSend($method, $url, [
            'headers'            => $cleanHeaders,
            'body'               => $body,
            'max_bytes'          => 262144,
            'connect_timeout_ms' => $boundedTimeout,
            'timeout_ms'         => $boundedTimeout,
            'allow_http'         => $scheme === 'http',
            'target'             => $target,
        ]);
        if (!$res['ok']) {
            throw new \RuntimeException('CNAM HTTP error: ' . $res['error']);
        }
        return [$res['status'], $res['body']];
    }
}
