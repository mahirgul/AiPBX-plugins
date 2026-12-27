<?php
/**
 * "Test the connection" reads each directory without changing the phonebook;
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
    $w = (require dirname(__DIR__) . '/lib/i18n.php')(function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en');
    $say = static fn(string $key, array $vars = []): string => strtr($w[$key] ?? $key, $vars);
    if ($_POST['ldap_sync_action'] === 'test') {
        $lines = [];
        $failed = false;
        foreach (LdapSync::directories($settings) as $directory) {
            $server = trim((string) ($directory['host'] ?? ''));
            try {
                $found = LdapSync::fetch($directory, 2000, true);
                $first = array_slice(array_column($found, 'display_name'), 0, 5);
                $n = count($found) >= 2000 ? $say('msg_at_least', ['{count}' => '2000']) : (string) count($found);
                $lines[] = $say('msg_connected', ['{server}' => $server, '{count}' => $n])
                    . ($first !== [] ? ' ' . $say('msg_examples', ['{names}' => implode(', ', $first)]) : '');
            } catch (Throwable $e) {
                $failed = true;
                $lines[] = $server . ': ' . $e->getMessage();
            }
        }
        return [$failed ? 'error' : 'message' => implode(' · ', $lines)];
    }
    if ($_POST['ldap_sync_action'] === 'preview') {
        PluginManager::kvSet($slug, 'state', 'run_now', ['preview' => true]);
        return ['message' => $say('msg_preview')];
    }
    if ($_POST['ldap_sync_action'] === 'approve') {
        $last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
        $approval = $_POST['approval'] ?? '';
        $expires = (int) ($last['at'] ?? 0) + LdapSync::APPROVAL_SECONDS;
        if (empty($last['preview']) || !is_string($approval) || !is_string($last['approval'] ?? null)
            || $expires <= time() || !hash_equals($last['approval'], $approval)) {
            return ['error' => $say('msg_stale')];
        }
        PluginManager::kvSet($slug, 'state', 'run_now', ['approval' => $approval, 'expires' => $expires]);
        return ['message' => $say('msg_approve')];
    }
    if ($_POST['ldap_sync_action'] === 'run_now') {
        PluginManager::kvSet($slug, 'state', 'run_now', true);
        return ['message' => $say('msg_run')];
    }
    return ['error' => $say('msg_unknown')];
};
