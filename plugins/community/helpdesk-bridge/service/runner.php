<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HelpdeskHttp.php';

return [
    'hooks' => [
        // The request is checked again here (method, headers, address, SSRF) before it is sent.
        'httpRequest' => static function (array $payload): array {
            try {
                return HelpdeskHttp::execute(is_array($payload['request'] ?? null) ? $payload['request'] : []);
            } catch (Throwable $e) {
                return ['complete' => false, 'status' => 0, 'body' => '', 'error' => mb_substr($e->getMessage(), 0, 200)];
            }
        },
    ],
];
