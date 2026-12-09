<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZendeskCalls.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $subdomain = (string) ($payload['subdomain'] ?? '');
            $token = (string) ($payload['token'] ?? '');
            $path = (string) ($payload['path'] ?? '');
            $bodyPayload = array_key_exists('payload', $payload) && is_array($payload['payload']) ? $payload['payload'] : null;
            $key = isset($payload['key']) && is_string($payload['key']) ? $payload['key'] : null;
            return ZendeskCalls::executeHttp($subdomain, $token, $path, $bodyPayload, $key);
        },
    ],
];
