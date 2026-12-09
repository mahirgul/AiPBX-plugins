<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Provider.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $method = strtoupper(trim((string) ($payload['method'] ?? 'GET')));
            $url = (string) ($payload['url'] ?? '');
            $headers = is_array($payload['headers'] ?? null) ? array_values(array_map('strval', $payload['headers'])) : [];
            $body = array_key_exists('body', $payload) && is_string($payload['body']) ? $payload['body'] : null;
            $timeoutMs = (int) ($payload['timeout_ms'] ?? 1000);
            try {
                [$code, $respBody] = CnamProvider::curlLocal($method, $url, $headers, $body, $timeoutMs);
                return [
                    'ok'   => true,
                    'code' => $code,
                    'body' => $respBody,
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'    => false,
                    'error' => $e->getMessage(),
                ];
            }
        },
    ],
];
