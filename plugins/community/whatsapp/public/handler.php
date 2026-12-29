<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $path, array $settings): void {
    PluginMetaWebhook::servePublicEndpoint(
        'whatsapp',
        __DIR__,
        $path,
        (string) ($settings['verify_token'] ?? ''),
        (string) ($settings['app_secret'] ?? ''),
        (string) ($settings['email_notify'] ?? '0') === '1',
        (string) ($settings['chat_notices'] ?? '1') === '1',
        [WhatsAppWebhook::class, 'handleWebhook'],
        static function (array $batches, bool $emailNotify, bool $chatNotices): void {
            (new WhatsAppInbox(getDB()))->ingestBatches($batches, $emailNotify, $chatNotices);
        }
    );
};
