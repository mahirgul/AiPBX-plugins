<?php
/**
 * "Test the connection" reads the directory without changing the phonebook;
 * Manual reads and approvals run through the same locked worker as scheduled reads.
 */
require_once dirname(__DIR__) . '/lib/LdapSync.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['ldap_sync_action'])) {
        return [];
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }
    if ($_POST['ldap_sync_action'] === 'test') {
        try {
            $found = LdapSync::fetch($settings, 2000, true);
            $first = array_slice(array_column($found, 'display_name'), 0, 5);
            return ['message' => sprintf('Connected. %s contact(s) with a number found%s.', (count($found) >= 2000 ? 'at least ' : '') . count($found),
                $first ? ', e.g. ' . implode(', ', $first) : '')];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
    if ($_POST['ldap_sync_action'] === 'preview') {
        PluginManager::kvSet($slug, 'state', 'run_now', ['preview' => true]);
        return ['message' => 'The worker will prepare a preview. Reload this page to see it.'];
    }
    if ($_POST['ldap_sync_action'] === 'approve') {
        $last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
        $approval = $_POST['approval'] ?? '';
        $expires = (int) ($last['at'] ?? 0) + LdapSync::APPROVAL_SECONDS;
        if (empty($last['preview']) || !is_string($approval) || !is_string($last['approval'] ?? null)
            || $expires <= time() || !hash_equals($last['approval'], $approval)) {
            return ['error' => 'This preview has changed or expired. Request a new preview before applying.'];
        }
        PluginManager::kvSet($slug, 'state', 'run_now', ['approval' => $approval, 'expires' => $expires]);
        return ['message' => 'The worker will read the directory again and apply the changes if they still match the approved preview.'];
    }
    if ($_POST['ldap_sync_action'] === 'run_now') {
        PluginManager::kvSet($slug, 'state', 'run_now', true);
        return ['message' => 'The directory is read within a few seconds; reload this page to see the result.'];
    }
    return ['error' => 'Unknown action.'];
};
