<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/OutlookSync.php';

return [
    'hooks' => [
        'graphFetch' => static function (array $payload): array {
            $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $max = max(1, min(50000, (int) ($payload['max'] ?? 20000)));
            $preview = !empty($payload['preview']);
            $tokenUrl = array_key_exists('token_url', $payload) && is_string($payload['token_url']) ? $payload['token_url'] : null;
            $graphUrl = array_key_exists('graph_url', $payload) && is_string($payload['graph_url']) ? $payload['graph_url'] : null;
            try {
                return [
                    'ok'   => true,
                    'rows' => OutlookSync::fetchLocal($cfg, $max, $preview, null, $tokenUrl, $graphUrl),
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
