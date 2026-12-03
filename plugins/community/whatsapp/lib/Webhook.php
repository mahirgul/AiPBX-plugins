<?php

declare(strict_types=1);

require_once __DIR__ . '/Inbox.php';

final class WhatsAppWebhook
{
    public static function challenge(array $query, string $token): ?string
    {
        $provided = $query['hub_verify_token'] ?? null;
        $challenge = $query['hub_challenge'] ?? null;
        return ($query['hub_mode'] ?? '') === 'subscribe' && $token !== '' && is_string($provided)
            && hash_equals($token, $provided) && is_string($challenge) && preg_match('/^[0-9]{1,128}$/D', $challenge)
            ? $challenge : null;
    }

    public static function verifies(string $body, string $signature, string $secret): bool
    {
        return $secret !== '' && preg_match('/^sha256=[0-9a-f]{64}$/D', $signature) === 1
            && hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $signature);
    }

    public static function baseUrl(): string
    {
        $host = function_exists('portalEnv') ? (string) portalEnv('PORTAL_DOMAIN', '') : '';
        return preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/D', $host) ? 'https://' . $host : '';
    }
}
