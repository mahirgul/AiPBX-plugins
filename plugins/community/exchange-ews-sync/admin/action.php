<?php
/**
 * Handles Exchange EWS connection tests, change previews, approvals, and manual sync requests.
 */
require_once dirname(__DIR__) . '/lib/ExchangeEwsSync.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['exchange_ews_sync_action'])) {
        return [];
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }
    $action = (string) $_POST['exchange_ews_sync_action'];
    if ($action === 'test') {
        try {
            $res = ExchangeEwsSync::fetchWithMeta($settings, 500, true);
            $found = $res['rows'];
            $totalItems = (int) $res['total_items'];
            $modeLabel = match ($res['access_mode']) {
                'impersonation' => 'impersonation',
                'delegate'      => 'delegate',
                default         => 'own mailbox',
            };
            $first = array_slice(array_column($found, 'display_name'), 0, 5);
            return ['message' => sprintf('Connected (%s). %s contact(s) with a number found out of %d item(s) in Contacts%s.',
                $modeLabel,
                (count($found) >= 500 ? 'at least ' : '') . count($found),
                $totalItems,
                $first ? ', e.g. ' . implode(', ', $first) : '')];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
    if ($action === 'preview') {
        PluginManager::kvSet($slug, 'state', 'run_now', ['preview' => true]);
        return ['message' => 'The worker will prepare a preview. Reload this page to see it.'];
    }
    if ($action === 'approve') {
        $last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
        $approval = $_POST['approval'] ?? '';
        $expires = (int) ($last['at'] ?? 0) + ExchangeEwsSync::APPROVAL_SECONDS;
        if (empty($last['preview']) || !is_string($approval) || !is_string($last['approval'] ?? null)
            || $expires <= time() || !hash_equals($last['approval'], $approval)) {
            return ['error' => 'This preview has changed or expired. Request a new preview before applying.'];
        }
        PluginManager::kvSet($slug, 'state', 'run_now', ['approval' => $approval, 'expires' => $expires]);
        return ['message' => 'The worker will read Exchange EWS again and apply the changes if they still match the approved preview.'];
    }
    if ($action === 'run_now') {
        PluginManager::kvSet($slug, 'state', 'run_now', true);
        return ['message' => 'Exchange EWS contacts will be synced within a few seconds; reload this page to see the result.'];
    }
    return ['error' => 'Unknown action.'];
};
