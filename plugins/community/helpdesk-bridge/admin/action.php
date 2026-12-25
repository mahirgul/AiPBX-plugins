<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['helpdesk_check'])) {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }
    $say = (require dirname(__DIR__) . '/lib/messages.php')(function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en');
    try {
        return ['message' => $say(HelpdeskBridge::test($settings))];
    } catch (Throwable $error) {
        return ['error' => mb_substr($say($error->getMessage()), 0, 300)];
    }
};
