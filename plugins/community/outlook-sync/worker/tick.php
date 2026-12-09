<?php
/**
 * Scheduled & on-demand Outlook / Microsoft 365 contact sync worker.
 */
require_once dirname(__DIR__) . '/lib/OutlookSync.php';

return static function (string $slug, array $settings): void {
    $configured = trim((string) ($settings['tenant_id'] ?? '')) !== ''
        && trim((string) ($settings['client_id'] ?? '')) !== ''
        && (string) ($settings['client_secret'] ?? '') !== ''
        && trim((string) ($settings['mailbox_upn'] ?? '')) !== '';
    $request = PluginManager::kvGet($slug, 'state', 'run_now')['value'] ?? null;
    if (!$request && ((string) ($settings['enabled'] ?? '0') !== '1' || !$configured)) {
        return;
    }

    $db = getDB();
    $lock = "SHA2(CONCAT(DATABASE(), ':aipbx:outlook-sync'), 256)";
    if ((int) $db->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        return;
    }
    try {
        $every = max(5, (int) ($settings['interval_minutes'] ?? 60)) * 60;
        $state = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
        if (!$request && time() - (int) ($state['at'] ?? 0) < $every) {
            return;
        }
        PluginManager::kvDelete($slug, 'state', 'run_now');
        try {
            $source = PluginManager::kvGet($slug, 'state', 'source_fingerprint')['value'] ?? null;
            $currentSource = OutlookSync::sourceFingerprint($settings);
            $incoming = OutlookSync::fetch($settings);
            if ($currentSource !== OutlookSync::sourceFingerprint(PluginManager::getAllSettings($slug))) {
                throw new RuntimeException('Microsoft 365 sync settings changed during the read. Preview or sync again.');
            }
            $approval = is_array($request) ? ($request['approval'] ?? null) : null;
            $expired = $approval !== null && (int) ($request['expires'] ?? 0) <= time();
            $result = OutlookSync::reconcile($db, $incoming, $currentSource, is_string($source) ? $source : null,
                !$expired && is_string($approval) ? $approval : null, !empty($request['preview']) || $expired);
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
