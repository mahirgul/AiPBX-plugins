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
        // Remove characters that might break Asterisk or SIP display names (like " or ;)
        $clean = preg_replace('/["\\\\;\\r\\n]/', '', $n);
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

    /**
     * Direct cURL transport invoked locally or inside the isolated CNAM service runner.
     *
     * @return array{0: int, 1: string}
     */
    public static function curlLocal(string $method, string $url, array $headers, ?string $body, int $timeoutMs = 1000): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('Unsupported CNAM provider URL scheme.');
        }
        $boundedTimeout = max(100, min(5000, $timeoutMs));
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('CNAM HTTP client could not be initialized.');
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_MAXFILESIZE => 262144,
            CURLOPT_TIMEOUT_MS => $boundedTimeout,
            CURLOPT_CONNECTTIMEOUT_MS => $boundedTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $answer = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($answer === false) {
            $err = curl_error($ch);
            throw new \RuntimeException('CNAM HTTP error: ' . $err);
        }
        return [$code, (string) $answer];
    }
}
