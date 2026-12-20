<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZammadCti.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
            return ZammadCti::executeHttp((string) ($payload['url'] ?? ''), ($payload['allow_http'] ?? false) === true, $params);
        },
    ],
];
