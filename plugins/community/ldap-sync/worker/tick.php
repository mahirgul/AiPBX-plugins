<?php
/**
 * Called by aipbx-webhook-worker every few seconds; reads the directory once
 * per interval. The result (or the error) is kept for the plugin page.
 */
require_once dirname(__DIR__) . '/lib/LdapSync.php';

return static function (string $slug, array $settings): void {
    if (trim((string) ($settings['host'] ?? '')) === '') {
        return;
    }
    $db = getDB();
    $lock = "SHA2(CONCAT(DATABASE(), ':aipbx:ldap-sync'), 256)";
    if ((int) $db->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        return;
    }
    try {
        $every = max(5, (int) ($settings['interval_minutes'] ?? 60)) * 60;
        $state = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
        $request = PluginManager::kvGet($slug, 'state', 'run_now')['value'] ?? null;
        $requestArr = is_array($request) ? $request : null;
        if ($requestArr === null && time() - (int) ($state['at'] ?? 0) < $every) {
            return;
        }
        PluginManager::kvDelete($slug, 'state', 'run_now');
        try {
            $source = PluginManager::kvGet($slug, 'state', 'source_fingerprint')['value'] ?? null;
            $currentSource = LdapSync::sourceFingerprint($settings);
            $incoming = LdapSync::fetchAll($settings);
            if ($currentSource !== LdapSync::sourceFingerprint(PluginManager::getAllSettings($slug))) {
                throw new RuntimeException('Directory settings changed during the read. Preview or read again.');
            }
            $approval = $requestArr['approval'] ?? null;
            $expired = $approval !== null && (int) ($requestArr['expires'] ?? 0) <= time();
            $result = LdapSync::reconcile($db, $incoming, $currentSource, is_string($source) ? $source : null,
                !$expired && is_string($approval) ? $approval : null, !empty($requestArr['preview']) || $expired);
            if (isset($result['source_fingerprint'])) {
                PluginManager::kvSet($slug, 'state', 'source_fingerprint', $result['source_fingerprint']);
                unset($result['source_fingerprint']);
            }
            PluginManager::kvSet($slug, 'state', 'last_run', ['at' => time(), 'ok' => empty($result['preview'])] + $result);
        } catch (Throwable $e) {
            PluginManager::kvSet($slug, 'state', 'last_run', ['at' => time(), 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)");
    }
};
