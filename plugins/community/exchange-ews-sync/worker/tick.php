<?php
/**
 * Scheduled & on-demand Exchange On-Premises (EWS) contact sync worker.
 */
require_once dirname(__DIR__) . '/lib/ExchangeEwsSync.php';

return static function (string $slug, array $settings): void {
    $configured = (string) ($settings['enabled'] ?? '0') === '1'
        && trim((string) ($settings['ews_url'] ?? '')) !== ''
        && trim((string) ($settings['username'] ?? '')) !== ''
        && (string) ($settings['password'] ?? '') !== '';
    PluginPhonebookSync::runWorkerTick(
        $slug,
        $settings,
        $configured,
        (int) ($settings['interval_minutes'] ?? 60),
        [ExchangeEwsSync::class, 'sourceFingerprint'],
        [ExchangeEwsSync::class, 'fetch'],
        [ExchangeEwsSync::class, 'reconcile'],
        'Exchange EWS sync settings changed during the read. Preview or sync again.'
    );
};
