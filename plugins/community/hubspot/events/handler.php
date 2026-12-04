<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotDeliveryQueue.php';

return static function (string $name, array $envelope, array $settings): void {
    $token = trim((string) ($settings['access_token'] ?? ''));
    if ($name !== 'call.completed' || ($settings['send_calls'] ?? '') !== '1' || $token === '') {
        return;
    }
    $call = HubSpotCalls::prepare($envelope['data'] ?? [], (string) ($envelope['instance_id'] ?? ''));
    if ($call === null) {
        return;
    }

    HubSpotDeliveryQueue::enqueue(getDB(), $call, hash('sha256', $token));
};
