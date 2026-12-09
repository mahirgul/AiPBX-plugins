<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/LdapSync.php';

return [
    'hooks' => [
        'ldapFetch' => static function (array $payload): array {
            $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $max = max(1, min(50000, (int) ($payload['max'] ?? 20000)));
            $preview = !empty($payload['preview']);
            try {
                return [
                    'ok'   => true,
                    'rows' => LdapSync::fetchLocal($cfg, $max, $preview),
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
