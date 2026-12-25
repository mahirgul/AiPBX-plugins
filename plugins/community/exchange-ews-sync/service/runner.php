<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ExchangeEwsSync.php';

return [
    'hooks' => [
        'ewsFetch' => static function (array $payload): array {
            $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $max = max(1, min(50000, (int) ($payload['max'] ?? 20000)));
            $preview = !empty($payload['preview']);
            try {
                if (!empty($payload['with_meta'])) {
                    $res = ExchangeEwsSync::fetchLocalWithMeta($cfg, $max, $preview);
                    return [
                        'ok'   => true,
                        'rows' => $res['rows'],
                        'meta' => [
                            'total_items' => $res['total_items'],
                            'access_mode' => $res['access_mode'],
                        ],
                    ];
                }
                return [
                    'ok'   => true,
                    'rows' => ExchangeEwsSync::fetchLocal($cfg, $max, $preview),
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
