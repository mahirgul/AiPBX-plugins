<?php
/**
 * /apps/auto-dialer forms (the core has checked CSRF): a campaign's manager may start or pause it,
 * add or reset numbers, read its database source again and download its results.
 */
require_once dirname(__DIR__) . '/AutoDialerService.php';

$adminAction = require dirname(__DIR__) . '/admin/action.php';

return static function (string $slug, array $settings, array $user) use ($adminAction): array {
    $action = (string)($_POST['autodial_action'] ?? '');
    if (!in_array($action, ['set_status', 'add_numbers', 'reset_numbers', 'close_attempt_review', 'import_db', 'export_csv'], true)) {
        return [];
    }
    $campaignId = (int)($_POST['campaign_id'] ?? 0);
    if ($action === 'export_csv' && isset($_GET['export_csv']) && (int)$_GET['export_csv'] !== $campaignId) {
        return ['error' => t('auth.forbidden')];
    }
    if (!AutoDialerService::canManage($campaignId, $user)) {
        return ['error' => t('auth.forbidden')];
    }
    $roles = function_exists('userRoles') ? userRoles() : [(string)($user['role'] ?? '')];
    if ($action !== 'export_csv' && !in_array('admin', $roles, true) && in_array('read_only_admin', $roles, true) && count($roles) === 1) {
        return ['error' => t('auth.forbidden')];
    }
    return $adminAction($slug, $settings, true);
};
