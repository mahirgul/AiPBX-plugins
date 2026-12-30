<?php
/**
 * The panel's script asks here (POST; the core has already checked the CSRF token and visible.php):
 *   opp_action=state                         → the live picture as JSON.
 *   opp_action=hangup|transfer|spy|whisper|barge, ext, call_id[, to]
 *                                           → {ok, error?}; see lib/Actions.php.
 */
require_once dirname(__DIR__) . '/lib/OperatorPanel.php';
require_once dirname(__DIR__) . '/lib/Actions.php';

return static function (string $slug, array $settings, array $user): array {
    $action = (string) ($_POST['opp_action'] ?? '');
    header('Cache-Control: no-store');
    // Defence in depth: visible.php gates the route, check again before showing every call.
    if (!OperatorPanel::userMayView($user, $settings)) {
        return ['json' => ['ok' => false, 'error' => 'forbidden']];
    }
    // Free the session lock: a slow Asterisk must not block the operator's other tabs.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if ($action !== 'state') {
        if (class_exists('ApiRequestContext', false) && method_exists('ApiRequestContext', 'rateLimitClient')) {
            ApiRequestContext::rateLimitClient('operator-panel-action:' . (int) ($user['id'] ?? 0), 30, false);
        }
        try {
            return ['json' => OperatorPanelActions::run($action, $_POST, $user, $settings)];
        } catch (\Throwable $e) {
            // The core would show the exception text to the browser: keep it in the log.
            error_log('operator-panel action ' . preg_replace('/[^a-z]/', '', $action) . ': ' . $e->getMessage());
            return ['json' => ['ok' => false, 'error' => 'failed']];
        }
    }

    $state = OperatorPanel::scopeStateForUser(OperatorPanel::state($settings), $user);
    $userId = (int) ($user['id'] ?? 0);
    $state = OperatorPanel::applyUserFavorites(
        $state,
        $userId > 0 ? OperatorPanel::favoriteExtensionsForUser($userId) : []
    );
    foreach (['queues' => 'show_queues', 'parking' => 'show_parking', 'conferences' => 'show_conferences', 'trunks' => 'show_trunks'] as $part => $key) {
        if (($settings[$key] ?? '1') !== '1') {
            $state[$part] = null;
        }
    }
    $state['now'] = microtime(true);
    return ['json' => $state];
};
