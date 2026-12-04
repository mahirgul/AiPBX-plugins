<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZendeskCalls.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || (!isset($_POST['zendesk_check']) && !isset($_POST['zendesk_reconcile']))) {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }

    $token = trim((string) ($settings['access_token'] ?? ''));
    try {
        $request = static fn(string $path, ?array $body = null): array => ZendeskCalls::request($settings['subdomain'] ?? '', $token, $path, $body);
        if (isset($_POST['zendesk_reconcile'])) {
            $key = $_POST['call_key'] ?? null;
            $ticket = $_POST['ticket_id'] ?? null;
            if (!is_string($key) || !is_string($ticket) || !ZendeskCalls::reconcile(getDB(), $request, trim($key), trim($ticket))) {
                return ['error' => 'The ticket was not verified for this call reference.'];
            }
            return ['message' => 'The existing Zendesk ticket was linked.'];
        }
        ZendeskCalls::testConnection($request);
        return ['message' => 'Zendesk accepted the credentials for read access.'];
    } catch (InvalidArgumentException | RuntimeException $error) {
        return ['error' => $error->getMessage()];
    }
};
