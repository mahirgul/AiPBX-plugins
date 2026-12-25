<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZendeskCalls.php';

return static function (string $name, array $envelope, array $settings): void {
    $slug = 'zendesk';
    $token = trim((string) ($settings['access_token'] ?? ''));
    if ($name !== 'call.completed' || ($settings['send_calls'] ?? '') !== '1' || $token === '') {
        return;
    }
    try {
        $subdomain = ZendeskCalls::subdomain((string) ($settings['subdomain'] ?? ''));
        $call = ZendeskCalls::prepare($envelope['data'] ?? [], (string) ($envelope['instance_id'] ?? ''), $subdomain, ZendeskCalls::routing((string) ($settings['routing'] ?? '')), (int) ($settings['merge_minutes'] ?? 0));
        if ($call === null) {
            return;
        }
        $request = static fn(string $path, ?array $body = null, ?string $key = null): array =>
            ZendeskCalls::request($subdomain, $token, $path, $body, $key);
        $result = ZendeskCalls::deliver(getDB(), $request, $call);
    } catch (ZendeskRateLimited $error) {
        // Never rethrow 429s: five consecutive exceptions would trip core Safe Mode and disable the plugin.
        $result = ['status' => 'rate_limited', 'message' => $error->getMessage()];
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
