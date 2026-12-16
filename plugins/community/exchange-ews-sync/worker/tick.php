<?php
/**
 * Scheduled & on-demand Exchange On-Premises (EWS) contact sync worker.
 */
require_once dirname(__DIR__) . '/lib/ExchangeEwsSync.php';

return static function (string $slug, array $settings): void {
    $configured = trim((string) ($settings['ews_url'] ?? '')) !== ''
        && trim((string) ($settings['username'] ?? '')) !== ''
        && (string) ($settings['password'] ?? '') !== '';
    $request = PluginManager::kvGet($slug, 'state', 'run_now')['value'] ?? null;
    if (!$request && ((string) ($settings['enabled'] ?? '0') !== '1' || !$configured)) {
        return;
    }

    $db = getDB();
    $lock = "SHA2(CONCAT(DATABASE(), ':aipbx:exchange-ews-sync'), 256)";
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
            $currentSource = ExchangeEwsSync::sourceFingerprint($settings);
            $incoming = ExchangeEwsSync::fetch($settings);
            if ($currentSource !== ExchangeEwsSync::sourceFingerprint(PluginManager::getAllSettings($slug))) {
                throw new RuntimeException('Exchange EWS sync settings changed during the read. Preview or sync again.');
            }
            $approval = is_array($request) ? ($request['approval'] ?? null) : null;
            $expired = $approval !== null && (int) ($request['expires'] ?? 0) <= time();
            $result = ExchangeEwsSync::reconcile($db, $incoming, $currentSource, is_string($source) ? $source : null,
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
