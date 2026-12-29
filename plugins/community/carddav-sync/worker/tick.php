<?php
/**
 * Scheduled & on-demand CardDAV contact sync worker.
 */
require_once dirname(__DIR__) . '/lib/CardDavSync.php';

return static function (string $slug, array $settings): void {
    $configured = trim((string) ($settings['addressbook_url'] ?? '')) !== ''
        && (string) ($settings['enabled'] ?? '0') === '1';
    PluginPhonebookSync::runWorkerTick(
        $slug,
        $settings,
        $configured,
        (int) ($settings['interval_minutes'] ?? 60),
        [CardDavSync::class, 'sourceFingerprint'],
        [CardDavSync::class, 'fetch'],
        [CardDavSync::class, 'reconcile'],
        'CardDAV sync settings changed during the read. Preview or sync again.'
    );
};
