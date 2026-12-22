<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZammadCti.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
            // An exception would reach the PBX only as "Internal plugin error": say what went wrong.
            try {
                return ZammadCti::executeHttp((string) ($payload['url'] ?? ''), ($payload['allow_http'] ?? false) === true, $params);
            } catch (Throwable $e) {
                return ['complete' => false, 'status' => 0, 'body' => '', 'error' => mb_substr($e->getMessage(), 0, 200)];
            }
        },
    ],
];
