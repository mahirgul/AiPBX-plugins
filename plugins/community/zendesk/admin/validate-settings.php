<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZendeskCalls.php';

return static function (array $settings): void {
    ZendeskCalls::routing((string) ($settings['routing'] ?? ''));
    $enabled = ($settings['send_calls'] ?? '') === '1';
    $token = trim((string) ($settings['access_token'] ?? ''));
    if ($token !== '' || $enabled) {
        ZendeskCalls::validateToken($token);
    }
    $subdomain = trim((string) ($settings['subdomain'] ?? ''));
    if ($subdomain !== '' || $enabled) {
        ZendeskCalls::subdomain($subdomain);
    }
};
