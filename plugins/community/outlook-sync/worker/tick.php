<?php
/**
 * Scheduled & on-demand Outlook / Microsoft 365 contact sync worker.
 */
require_once dirname(__DIR__) . '/lib/OutlookSync.php';

return static function (string $slug, array $settings): void {
    $configured = (string) ($settings['enabled'] ?? '0') === '1'
        && trim((string) ($settings['tenant_id'] ?? '')) !== ''
        && trim((string) ($settings['client_id'] ?? '')) !== ''
        && (string) ($settings['client_secret'] ?? '') !== ''
        && trim((string) ($settings['mailbox_upn'] ?? '')) !== '';
    PluginPhonebookSync::runWorkerTick(
        $slug,
        $settings,
        $configured,
        (int) ($settings['interval_minutes'] ?? 60),
        [OutlookSync::class, 'sourceFingerprint'],
        [OutlookSync::class, 'fetch'],
        [OutlookSync::class, 'reconcile'],
        'Microsoft 365 sync settings changed during the read. Preview or sync again.'
    );
};
