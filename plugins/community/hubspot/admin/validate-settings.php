<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotCalls.php';

return static function (array $settings): void {
    $enabled = ($settings['send_calls'] ?? '') === '1';
    $token = trim((string) ($settings['access_token'] ?? ''));
    if ($token !== '' || $enabled) {
        HubSpotCalls::validateToken($token);
    }
};
