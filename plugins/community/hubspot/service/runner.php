<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotCalls.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $token = (string) ($payload['token'] ?? '');
            $path = (string) ($payload['path'] ?? '');
            $bodyPayload = array_key_exists('payload', $payload) && is_array($payload['payload']) ? $payload['payload'] : null;
            return HubSpotCalls::executeHttp($token, $path, $bodyPayload);
        },
    ],
];
