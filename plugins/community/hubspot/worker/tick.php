<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotDeliveryQueue.php';

return static function (string $slug, array $settings): void {
    $token = trim((string) ($settings['access_token'] ?? ''));
    if (($settings['send_calls'] ?? '') !== '1' || $token === '') {
        return;
    }
    $queue = new HubSpotDeliveryQueue(
        getDB(),
        static fn(string $path, ?array $payload = null): array => HubSpotCalls::request($token, $path, $payload),
        hash('sha256', $token)
    );
    $result = $queue->tick();
    if ($result !== null) {
        PluginManager::kvSet($slug, 'state', 'last_delivery', ['at' => time()] + $result);
    }
};
