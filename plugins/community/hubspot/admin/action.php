<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotCalls.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['hubspot_check'] ?? '') !== '1') {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }

    $token = trim((string) ($settings['access_token'] ?? ''));
    try {
        $request = static fn(string $path, ?array $body = null): array => HubSpotCalls::request($token, $path, $body);
        HubSpotCalls::testConnection($request);
        return ['message' => 'HubSpot accepted the credentials for read access.'];
    } catch (InvalidArgumentException | RuntimeException $error) {
        return ['error' => $error->getMessage()];
    }
};
