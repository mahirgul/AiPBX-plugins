<?php

declare(strict_types=1);

require_once __DIR__ . '/FlowLogic.php';
require_once __DIR__ . '/SecretVault.php';

/**
 * Shared HTTP API Request Builder & Executor for Visual IVR `api` nodes.
 *
 * Layer 3: Used identically by live calls (`public/handler.php`), the node "Test"
 * button, and the live Simulator (when mock JSON is omitted), guaranteeing parity
 * between tested and live requests. Enforces SSRF protection via core WebhookService.
 */
final class VisualIvrHttpClient
{
    public const MAX_RESPONSE_BYTES = 262144; // 256 KB
    public const MIN_TIMEOUT_MS = 500;
    public const MAX_TIMEOUT_MS = 10000;

    /**
     * Build expanded request specification with injected secret auth headers.
     *
     * @param array<string, mixed> $nodeData
     * @param array<string, mixed> $vars
     * @param callable(int): ?string|null $secretLoader
     * @return array{url: string, method: string, headers: array<string, string>, body: ?string, timeoutMs: int, retries: int}
     */
    public static function buildRequest(array $nodeData, array $vars, ?callable $secretLoader = null, int $defaultTimeoutMs = 3000): array
    {
        $url = trim(VisualIvrFlowLogic::expandTemplate((string) ($nodeData['url'] ?? ''), $vars, true));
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
        $authType = (string) ($nodeData['authType'] ?? 'none');
        $secretId = (int) ($nodeData['secretId'] ?? 0);
        if ($authType !== 'none' && $secretId > 0) {
            $loader = $secretLoader ?? [VisualIvrSecretVault::class, 'decryptById'];
            $secret = $loader($secretId);
            if (is_string($secret) && $secret !== '') {
                if ($authType === 'bearer') {
                    $headers['Authorization'] = 'Bearer ' . $secret;
                } elseif ($authType === 'basic') {
                    $encoded = str_contains($secret, ':') ? base64_encode($secret) : $secret;
                    $headers['Authorization'] = 'Basic ' . $encoded;
                } elseif ($authType === 'header') {
                    $hdrName = trim((string) ($nodeData['authHeader'] ?? 'X-Api-Key'));
                    if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $hdrName) !== 1) {
                        $hdrName = 'X-Api-Key';
                    }
                    $headers[$hdrName] = $secret;
                }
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
        ];
    }

    /**
     * Execute an API node request with SSRF validation, bounded timeout, retry, and JSONPath mapping.
     *
     * @param array<string, mixed> $nodeData
     * @param array<string, mixed> $vars
     * @return array{ok: bool, status: int, mapped: array<string, string>, raw: string, ms: int, error: string}
     */
    public static function execute(array $nodeData, array $vars, int $defaultTimeoutMs = 3000): array
    {
        $t0 = hrtime(true);
        $req = self::buildRequest($nodeData, $vars, null, $defaultTimeoutMs);
        if ($req['url'] === '' || !preg_match('#^https?://#i', $req['url'])) {
            return ['ok' => false, 'status' => 0, 'mapped' => [], 'raw' => '', 'ms' => 0, 'error' => 'Invalid request URL'];
        }

        // SSRF protection via core WebhookService (blocks loopback, RFC1918, metadata IPs, DNS rebinding).
        try {
            self::validateUrl($req['url']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'mapped' => [], 'raw' => '', 'ms' => 0, 'error' => $e->getMessage()];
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
                CURLOPT_CUSTOMREQUEST  => $req['method'],
                CURLOPT_HTTPHEADER     => $hdrLines,
                CURLOPT_CONNECTTIMEOUT_MS => min(2500, $req['timeoutMs']),
                CURLOPT_TIMEOUT_MS     => $req['timeoutMs'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'AiPBX-VisualIVR/1.0',
                CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$rawBuf): int {
                    $remain = self::MAX_RESPONSE_BYTES - strlen($rawBuf);
                    if ($remain <= 0) {
                        return 0;
                    }
                    $rawBuf .= substr($chunk, 0, $remain);
                    return strlen($chunk);
                },
            ];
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
            if ($lastStatus >= 200 && $lastStatus < 300) {
                $decoded = json_decode($lastRaw, true);
                if (json_last_error() !== JSON_ERROR_NONE && trim($lastRaw) !== '') {
                    return ['ok' => false, 'status' => $lastStatus, 'mapped' => [], 'raw' => mb_substr($lastRaw, 0, 4096), 'ms' => $ms, 'error' => 'Response is not valid JSON'];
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
                        $mapped[$varName] = mb_substr(VisualIvrFlowLogic::jsonPath($decoded, $path), 0, 256, 'UTF-8');
                    }
                }
                return ['ok' => true, 'status' => $lastStatus, 'mapped' => $mapped, 'raw' => mb_substr($lastRaw, 0, 4096), 'ms' => $ms, 'error' => ''];
            }
            $lastErr = "HTTP {$lastStatus}";
            if ($lastStatus < 500) {
                break; // Don't retry 4xx client errors.
            }
        }

        $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
        return ['ok' => false, 'status' => $lastStatus, 'mapped' => [], 'raw' => mb_substr($lastRaw, 0, 4096), 'ms' => $ms, 'error' => $lastErr];
    }

    private static function validateUrl(string $url): void
    {
        if (!class_exists('WebhookService', false)) {
            $candidates = [
                dirname(__DIR__, 4) . '/web/src/services/WebhookService.php',
                defined('APP_ROOT') ? APP_ROOT . '/src/services/WebhookService.php' : '',
            ];
            foreach ($candidates as $f) {
                if ($f !== '' && is_file($f)) {
                    require_once $f;
                    break;
                }
            }
        }
        if (class_exists('WebhookService', false)) {
            WebhookService::validateTargetUrl($url);
            return;
        }
        // Fallback SSRF guard in standalone test environments.
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('Invalid URL scheme or host.');
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '169.254.169.254', 'metadata.google.internal'], true)) {
            throw new \InvalidArgumentException('Blocked private/metadata URL host.');
        }
    }
}
