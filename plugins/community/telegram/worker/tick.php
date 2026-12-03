<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings): void {
    $inbox = new TelegramInbox(getDB());
    $last = PluginManager::kvGet($slug, 'state', 'maintenance');
    if (time() - (int) ($last['value']['at'] ?? 0) > 60) {
        PluginManager::kvSet($slug, 'state', 'maintenance', ['at' => time()]);
        $inbox->maintain();
    }
    $base = TelegramClient::origin();
    if ($base === '' || (string) ($settings['email_notify'] ?? '0') !== '1') {
        return;
    }
    $bot = $inbox->activeBot((string) ($settings['bot_token'] ?? ''), (string) ($settings['webhook_secret'] ?? ''));
    if (!$bot || !($notice = $inbox->takeNotice($bot['id']))) {
        return;
    }
    try {
        if (!class_exists('MailTemplateService')) {
            require_once dirname((string) (new ReflectionClass('PluginManager'))->getFileName(), 2) . '/services/MailTemplateService.php';
        }
        $template = ['subject' => 'Telegram conversation awaiting your attention',
            'body' => '<p>An AiPBX Telegram conversation is available.</p><p><a href="{link}">Open the inbox</a></p>'];
        $mail = MailTemplateService::render('telegram', 'en',
            ['link' => $base . '/apps/telegram?thread=' . (int) $notice['thread_id']], [], $template);
        [$address, $name] = MailTemplateService::sender('portal');
        [$headers, $body] = MailTemplateService::buildMime($mail, $address, $name);
        if (!@mail($notice['email'], mb_encode_mimeheader($mail['subject'], 'UTF-8'), $body, $headers, '-f ' . $address)) {
            error_log('telegram notification delivery failed');
        }
    } catch (Throwable $error) {
        error_log('telegram notification failed (' . get_class($error) . ')');
    }
};
