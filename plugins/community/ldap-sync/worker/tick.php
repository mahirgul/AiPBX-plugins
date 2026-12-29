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
    PluginPhonebookSync::runWorkerTick(
        $slug,
        $settings,
        true,
        (int) ($settings['interval_minutes'] ?? 60),
        [LdapSync::class, 'sourceFingerprint'],
        [LdapSync::class, 'fetchAll'],
        [LdapSync::class, 'reconcile'],
        'Directory settings changed during the read. Preview or read again.'
    );
};
