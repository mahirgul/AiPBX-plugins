<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';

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
        return PluginNetGuard::isBlockedIp($ip);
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
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            throw new InvalidArgumentException('Request address not allowed.');
        }
        return PluginNetGuard::resolveTarget(
            $url,
            $resolver,
            'Blocked helpdesk server address.',
            'The helpdesk host could not be resolved.'
        );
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
        $res = PluginNetGuard::curlSend($req['method'], $target['url'], [
            'headers'            => $req['headers'],
            'body'               => $req['method'] !== 'GET' ? $req['body'] : null,
            'max_bytes'          => self::MAX_BODY,
            'connect_timeout_ms' => 3000,
            'timeout_ms'         => $req['timeout_ms'],
            'allow_http'         => $req['allow_http'],
            'target'             => $target,
        ]);
        $out = ['complete' => $res['ok'], 'status' => $res['status'], 'body' => $res['body']];
        if (!$res['ok']) {
            $out['error'] = self::transferError($res['errno']);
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
