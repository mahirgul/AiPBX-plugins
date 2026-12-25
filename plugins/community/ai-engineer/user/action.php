<?php
declare(strict_types=1);

/**
 * POST actions for /apps/ai-engineer. The core checks the CSRF token before
 * this file runs. Returns ['json' => ...] so the page script gets JSON back.
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

return static function (string $slug, array $settings, array $user): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return ['json' => ['success' => false, 'error' => 'Method not allowed.']];
    }
    $isAdmin = (($user['role'] ?? '') === 'admin') || \AiEngineerActions::isAdmin();
    if (!$isAdmin) {
        return ['json' => ['success' => false, 'error' => 'Administrator access is required.']];
    }
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (function_exists('verifyCSRFToken') && !verifyCSRFToken($csrf)) {
        return ['json' => ['success' => false, 'error' => 'Invalid security token.']];
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'chat') {
            if (class_exists('ApiRequestContext', false) && method_exists('ApiRequestContext', 'rateLimitClient')) {
                \ApiRequestContext::rateLimitClient('ai-engineer-chat:' . (int) ($user['id'] ?? 0), 20, false);
            }
            $message = is_string($_POST['message'] ?? null) ? $_POST['message'] : '';
            $turnId = is_string($_POST['turn_id'] ?? null) ? $_POST['turn_id'] : '';
            $res = \AiEngineer::chatSend($message, $turnId);
            return ['json' => $res];
        }
        if ($action === 'mark_read') {
            \AiEngineer::markAllRead();
            return ['json' => ['success' => true]];
        }
        if ($action === 'clear_chat') {
            \AiEngineer::clearHistory();
            return ['json' => ['success' => true]];
        }
    } catch (\Throwable $e) {
        return ['json' => ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]];
    }
    return ['json' => ['success' => false, 'error' => 'Unknown action.']];
};
