<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotCalls.php';

return static function (string $name, array $envelope, array $settings): void {
    $slug = 'hubspot';
    $token = trim((string) ($settings['access_token'] ?? ''));
    if ($name !== 'call.completed' || ($settings['send_calls'] ?? '') !== '1' || $token === '') {
        return;
    }
    $call = HubSpotCalls::prepare($envelope['data'] ?? [], (string) ($envelope['instance_id'] ?? ''));
    if ($call === null) {
        return;
    }

    try {
        $request = static fn(string $path, ?array $body = null): array => HubSpotCalls::request($token, $path, $body);
        $result = HubSpotCalls::deliver(getDB(), $request, $call);
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($error instanceof PDOException) {
            throw $error;
        }
        $result = ['status' => 'error', 'message' => $error->getMessage()];
    }
    if ($result['status'] !== 'duplicate') {
        PluginManager::kvSet($slug, 'state', 'last_delivery', ['at' => time()] + $result);
    }
};
