<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings): void {
    $inbox = new MessengerInbox(getDB());
    $last = PluginManager::kvGet($slug, 'state', 'maintenance');
    if (time() - (int) ($last['value']['at'] ?? 0) > 60) {
        PluginManager::kvSet($slug, 'state', 'maintenance', ['at' => time()]);
        $inbox->maintain(min(720, max(0, (int) ($settings['auto_unassign_hours'] ?? 0))));
        if (!empty($settings['page_access_token'])) {
            $inbox->syncProfiles(new MessengerClient($settings), 5);
        }
    }

    $base = MessengerWebhook::baseUrl();
    if ($base === '' || (string) ($settings['email_notify'] ?? '0') !== '1' || !($notice = $inbox->takeNotice())) {
        return;
    }
    try {
        if (!class_exists('MailTemplateService')) {
            require_once dirname((string) (new ReflectionClass('PluginManager'))->getFileName(), 2) . '/services/MailTemplateService.php';
        }
        $template = [
            'subject' => 'Messenger conversation awaiting your attention',
            'body'    => '<p>An AiPBX Facebook Messenger conversation is available in {inbox}.</p><p><a href="{link}">Open the inbox</a></p>',
        ];
        $mail = MailTemplateService::render('messenger', 'en', [
            'inbox' => $notice['label'],
            'link'  => $base . '/apps/messenger?conversation=' . (int) $notice['conversation_id'],
        ], [], $template);
        [$address, $name] = MailTemplateService::sender('portal');
        [$headers, $body] = MailTemplateService::buildMime($mail, $address, $name);
        if (!@mail($notice['email'], mb_encode_mimeheader($mail['subject'], 'UTF-8'), $body, $headers, '-f ' . $address)) {
            error_log('messenger notification delivery failed');
        }
    } catch (Throwable $error) {
        error_log('messenger notification failed (' . get_class($error) . ')');
    }
};
