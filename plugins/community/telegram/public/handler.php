<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $path, array $settings): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (in_array($path, ['inbox.js', 'inbox_core.js', 'admin.js'], true) && $method === 'GET') {
        header('Content-Type: application/javascript; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        readfile(__DIR__ . '/' . $path);
        return;
    }
    if (in_array($path, ['inbox.css', 'inbox-lightbox.css'], true) && $method === 'GET') {
        header('Content-Type: text/css; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        readfile(__DIR__ . '/' . $path);
        return;
    }
    header('Content-Type: text/plain; charset=utf-8');
    if ($path !== 'webhook') {
        http_response_code(404);
        return;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        return;
    }
    $secret = (string) ($settings['webhook_secret'] ?? '');
    if (!TelegramClient::acceptsWebhook($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
        http_response_code(403);
        return;
    }
    $limit = 2 * 1024 * 1024;
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($raw) || strlen($raw) > $limit) {
        http_response_code(413);
        return;
    }
    $update = json_decode($raw, true, 64, JSON_BIGINT_AS_STRING);
    if (!is_array($update)) {
        http_response_code(400);
        return;
    }
    try {
        $inbox = new TelegramInbox(getDB());
        $bot = $inbox->activeBot((string) ($settings['bot_token'] ?? ''), $secret);
        if (!$bot) {
            http_response_code(503);
            return;
        }
        $inbox->receive($bot['id'], $update, (string) ($settings['email_notify'] ?? '0') === '1');
        echo 'OK';
    } catch (Throwable $error) {
        error_log('telegram webhook failed (' . get_class($error) . ')');
        http_response_code(500);
    }
};
