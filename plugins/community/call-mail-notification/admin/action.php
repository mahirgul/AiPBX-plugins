<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Notification.php';
require_once dirname(__DIR__) . '/lib/SmtpClient.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return [];
    }
    $isTest = isset($_POST['call_mail_test']);
    $isRetry = isset($_POST['call_mail_retry']);
    if (!$isTest && !$isRetry) {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }

    if ($isTest) {
        try {
            return ['message' => CallMailNotification::sendTestEmail($settings)];
        } catch (Throwable $e) {
            return ['error' => mb_substr($e->getMessage(), 0, 300, 'UTF-8')];
        }
    }

    try {
        $db = CallMailNotification::db();
        $stmt = $db->prepare("UPDATE plg_call_mail_queue SET state = 'pending', attempts = 0, next_attempt = NOW(), last_error = NULL WHERE state = 'failed'");
        $stmt->execute();
        $count = $stmt->rowCount();
        return ['message' => $count > 0
            ? sprintf('Re-queued %d failed notification(s) for delivery.', $count)
            : 'No failed notifications to retry.'];
    } catch (Throwable $e) {
        return ['error' => 'Could not re-queue failed notifications.'];
    }
};
