<?php

declare(strict_types=1);

require_once __DIR__ . '/CoreBridge.php';
require_once __DIR__ . '/FlowLogic.php';
require_once __DIR__ . '/SecretVault.php';

/**
 * Shared HTTP API Request Builder & Executor for Visual IVR `api` nodes.
 *
 * Layer 3: Used identically by live calls (`public/handler.php`), the node "Test"
 * button, and the live Simulator (when mock JSON is omitted), guaranteeing parity
 * between tested and live requests. Enforces SSRF protection and DNS-rebinding
 * pinning via core `WebhookService::validatedResolve()`.
 */
final class VisualIvrHttpClient
{
    public const MAX_RESPONSE_BYTES = 262144; // 256 KB
    public const MIN_TIMEOUT_MS = 500;
    public const MAX_TIMEOUT_MS = 10000;

    /** Returns true when template variables appear inside the URL scheme or authority (host/port). */
    public static function hasDynamicAuthority(string $rawUrl): bool
    {
        return preg_match('~^(?:[^:/?#]*(?:\{\{|\$)|https?://[^/?#]*(?:\{\{|\$))~i', trim($rawUrl)) === 1;
    }

    /**
     * Build expanded request specification with injected secret auth headers.
     *
     * @param array<string, mixed> $nodeData
     * @param array<string, mixed> $vars
     * @param callable(int): ?string|null $secretLoader
     * @return array{url: string, method: string, headers: array<string, string>, body: ?string, timeoutMs: int, retries: int, secrets?: list<string>}
     */
    public static function buildRequest(array $nodeData, array $vars, ?callable $secretLoader = null, int $defaultTimeoutMs = 3000): array
    {
        $rawUrl = trim((string) ($nodeData['url'] ?? ''));
        if ($rawUrl !== '' && self::hasDynamicAuthority($rawUrl)) {
            throw new \InvalidArgumentException('Template variables are not allowed in the URL scheme or host.');
        }
        $url = trim(VisualIvrFlowLogic::expandTemplate($rawUrl, $vars, true));
        $method = strtoupper(trim((string) ($nodeData['method'] ?? 'GET')));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = 'GET';
        }
        $rawTimeout = (int) ($nodeData['timeoutMs'] ?? $defaultTimeoutMs);
        $timeoutMs = $rawTimeout > 0
            ? max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $rawTimeout))
            : max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $defaultTimeoutMs));
        $retries = max(0, min(1, (int) ($nodeData['retry'] ?? 0)));

        $headers = [];
        $rawHeaders = $nodeData['headers'] ?? [];
        if (is_string($rawHeaders)) {
            foreach (preg_split('/\r?\n/', trim($rawHeaders)) ?: [] as $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $k = trim(substr($line, 0, $pos));
                    $v = trim(substr($line, $pos + 1));
                    if ($k !== '' && preg_match('/^[A-Za-z0-9-]{1,64}$/', $k) === 1) {
                        $headers[$k] = VisualIvrFlowLogic::expandTemplate($v, $vars);
                    }
                }
            }
        } elseif (is_array($rawHeaders)) {
            foreach ($rawHeaders as $k => $v) {
                $kStr = trim((string) $k);
                if ($kStr !== '' && preg_match('/^[A-Za-z0-9-]{1,64}$/', $kStr) === 1) {
                    $headers[$kStr] = VisualIvrFlowLogic::expandTemplate((string) $v, $vars);
                }
            }
        }

        // Auth secret injected strictly from encrypted vault — never stored in flow JSON.
        // Fail closed whenever authentication is configured but the secret is missing/undecryptable.
        $authType = (string) ($nodeData['authType'] ?? 'none');
        $secretId = (int) ($nodeData['secretId'] ?? 0);
        $usedSecrets = [];
        if ($authType !== 'none') {
            if ($secretId <= 0) {
                throw new \RuntimeException("API node requires an encrypted secret for '{$authType}' authentication.");
            }
            $loader = $secretLoader ?? [VisualIvrSecretVault::class, 'decryptById'];
            $secret = $loader($secretId);
            if (!is_string($secret) || $secret === '') {
                throw new \RuntimeException("Encrypted secret #{$secretId} was not found or could not be decrypted.");
            }
            $usedSecrets[] = $secret;
            if ($authType === 'bearer') {
                $headers['Authorization'] = 'Bearer ' . $secret;
            } elseif ($authType === 'basic') {
                $encoded = str_contains($secret, ':') ? base64_encode($secret) : $secret;
                $usedSecrets[] = $encoded;
                $headers['Authorization'] = 'Basic ' . $encoded;
            } elseif ($authType === 'header') {
                $hdrName = trim((string) ($nodeData['authHeader'] ?? 'X-Api-Key'));
                if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $hdrName) !== 1) {
                    $hdrName = 'X-Api-Key';
                }
                $headers[$hdrName] = $secret;
            }
        }

        $body = null;
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            $rawBody = (string) ($nodeData['body'] ?? '');
            if ($rawBody !== '') {
                $body = VisualIvrFlowLogic::expandTemplate($rawBody, $vars);
                $hasContentType = false;
                foreach (array_keys($headers) as $hk) {
                    if (strtolower($hk) === 'content-type') {
                        $hasContentType = true;
                        break;
                    }
                }
                if (!$hasContentType) {
                    $headers['Content-Type'] = 'application/json';
                }
            }
        }

        return [
            'url' => $url,
            'method' => $method,
            'headers' => $headers,
            'body' => $body,
            'timeoutMs' => $timeoutMs,
            'retries' => $retries,
            'secrets' => $usedSecrets,
        ];
    }

    /**
     * Execute an API node request with SSRF validation, DNS pinning, bounded timeout,
     * secret redaction, retry, and JSONPath mapping.
     *
     * @param array<string, mixed> $nodeData
     * @param array<string, mixed> $vars
     * @return array{ok: bool, status: int, mapped: array<string, string>, raw: string, ms: int, error: string}
     */
    public static function execute(array $nodeData, array $vars, int $defaultTimeoutMs = 3000): array
    {
        $t0 = hrtime(true);
        try {
            $req = self::buildRequest($nodeData, $vars, null, $defaultTimeoutMs);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'mapped' => [], 'raw' => '', 'ms' => 0, 'error' => $e->getMessage()];
        }
        $secrets = is_array($req['secrets'] ?? null) ? $req['secrets'] : [];
        if ($req['url'] === '' || !preg_match('#^https?://#i', $req['url'])) {
            return ['ok' => false, 'status' => 0, 'mapped' => [], 'raw' => '', 'ms' => 0, 'error' => 'Invalid request URL'];
        }

        // SSRF protection & DNS-rebinding pinning via core WebhookService::validatedResolve().
        try {
            $resolve = self::validateAndResolveUrl($req['url']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'mapped' => [], 'raw' => '', 'ms' => 0, 'error' => self::redactSecrets($e->getMessage(), $secrets)];
        }

        $attempts = 1 + $req['retries'];
        $lastErr = '';
        $lastStatus = 0;
        $lastRaw = '';

        for ($a = 0; $a < $attempts; $a++) {
            $ch = curl_init($req['url']);
            if ($ch === false) {
                $lastErr = 'cURL init failed';
                break;
            }
            $hdrLines = [];
            foreach ($req['headers'] as $k => $v) {
                $hdrLines[] = $k . ': ' . str_replace(["\r", "\n"], '', $v);
            }
            $rawBuf = '';
            $opts = [
                CURLOPT_CUSTOMREQUEST     => $req['method'],
                CURLOPT_HTTPHEADER        => $hdrLines,
                CURLOPT_CONNECTTIMEOUT_MS => min(2500, $req['timeoutMs']),
                CURLOPT_TIMEOUT_MS        => $req['timeoutMs'],
                CURLOPT_FOLLOWLOCATION    => false,
                CURLOPT_PROXY             => '',
                CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER    => true,
                CURLOPT_SSL_VERIFYHOST    => 2,
                CURLOPT_USERAGENT         => 'AiPBX-VisualIVR/1.0',
                CURLOPT_WRITEFUNCTION     => static function ($ch, string $chunk) use (&$rawBuf): int {
                    $remain = self::MAX_RESPONSE_BYTES - strlen($rawBuf);
                    if ($remain <= 0) {
                        return 0;
                    }
                    $rawBuf .= substr($chunk, 0, $remain);
                    return strlen($chunk);
                },
            ];
            if ($resolve !== []) {
                $opts[CURLOPT_RESOLVE] = $resolve;
            }
            if ($req['body'] !== null) {
                $opts[CURLOPT_POSTFIELDS] = $req['body'];
            }
            curl_setopt_array($ch, $opts);
            $ok = curl_exec($ch);
            $lastStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $lastRaw = $rawBuf;
            if ($ok === false && $rawBuf === '') {
                $lastErr = $curlErr !== '' ? $curlErr : 'HTTP request failed';
                continue;
            }

            $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
            $safeRaw = self::redactSecrets(mb_substr($lastRaw, 0, 4096), $secrets);
            if ($lastStatus >= 200 && $lastStatus < 300) {
                $decoded = json_decode($lastRaw, true);
                if (json_last_error() !== JSON_ERROR_NONE && trim($lastRaw) !== '') {
                    return ['ok' => false, 'status' => $lastStatus, 'mapped' => [], 'raw' => $safeRaw, 'ms' => $ms, 'error' => 'Response is not valid JSON'];
                }
                $mapped = [];
                $mappings = is_array($nodeData['mappings'] ?? null) ? $nodeData['mappings'] : [];
                foreach ($mappings as $m) {
                    if (!is_array($m)) {
                        continue;
                    }
                    $varName = trim((string) ($m['var'] ?? ''));
                    $path = trim((string) ($m['path'] ?? ''));
                    if ($varName !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $varName) === 1) {
                        $val = mb_substr(VisualIvrFlowLogic::jsonPath($decoded, $path), 0, 256, 'UTF-8');
                        $mapped[$varName] = self::redactSecrets($val, $secrets);
                    }
                }
                return ['ok' => true, 'status' => $lastStatus, 'mapped' => $mapped, 'raw' => $safeRaw, 'ms' => $ms, 'error' => ''];
            }
            $lastErr = "HTTP {$lastStatus}";
            if ($lastStatus < 500) {
                break; // Don't retry 4xx client errors.
            }
        }

        $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
        return [
            'ok' => false,
            'status' => $lastStatus,
            'mapped' => [],
            'raw' => self::redactSecrets(mb_substr($lastRaw, 0, 4096), $secrets),
            'ms' => $ms,
            'error' => self::redactSecrets($lastErr, $secrets),
        ];
    }

    /**
     * @param list<string> $secrets
     */
    public static function redactSecrets(string $text, array $secrets): string
    {
        if ($text === '' || $secrets === []) {
            return $text;
        }
        foreach ($secrets as $s) {
            if ($s !== '' && strlen($s) >= 4) {
                $text = str_replace($s, '[REDACTED]', $text);
            }
        }
        return $text;
    }

    /**
     * Validate target URL against SSRF rules and return `CURLOPT_RESOLVE` pins.
     *
     * @return list<string>
     */
    private static function validateAndResolveUrl(string $url): array
    {
        VisualIvrCoreBridge::load('services/WebhookService.php');
        if (class_exists('WebhookService')) {
            if (method_exists('WebhookService', 'validatedResolve')) {
                return WebhookService::validatedResolve($url);
            }
            WebhookService::validateTargetUrl($url);
            return [];
        }
        if (class_exists('PluginManager', false)) {
            throw new \RuntimeException('Core SSRF validation service is unavailable.');
        }

        // Hardened standalone fallback for CLI unit tests without core loaded.
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $rawHost = strtolower((string) ($parts['host'] ?? ''));
        $host = trim($rawHost, '[]');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('Invalid URL scheme or host.');
        }
        if (in_array($host, ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata.goog'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            throw new \InvalidArgumentException('Blocked private/metadata URL host.');
        }
        $checkIp = static function (string $ip): void {
            if (str_starts_with(strtolower($ip), '::ffff:')) {
                $ip = substr($ip, 7);
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new \InvalidArgumentException('Blocked private/reserved IP address.');
            }
        };
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $checkIp($host);
            return [];
        }
        $ips = @gethostbynamel($host);
        if (is_array($ips)) {
            foreach ($ips as $ip) {
                $checkIp($ip);
            }
        }
        return [];
    }
}
