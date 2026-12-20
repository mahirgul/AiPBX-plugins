<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZammadCti.php';

return static function (array $settings): void {
    $endpoint = trim((string) ($settings['endpoint'] ?? ''));
    if ($endpoint !== '' || ($settings['send_calls'] ?? '') === '1') {
        ZammadCti::endpoint($endpoint, ($settings['allow_http'] ?? '') === '1');
    }
    ZammadCti::countryCode((string) ($settings['country_code'] ?? ''));
    ZammadCti::agentMap((string) ($settings['agent_map'] ?? ''));
};
