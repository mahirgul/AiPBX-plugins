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
    $actualHeader = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if (!TelegramClient::acceptsWebhook($secret, $actualHeader)) {
        http_response_code(403);
        return;
    }
    $limit = TelegramClient::MAX_WEBHOOK_BYTES;
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($raw) || strlen($raw) > $limit) {
        http_response_code(413);
        return;
    }
    $ipcPayload = [
        'method'         => $method,
        'secret_header'  => $actualHeader,
        'webhook_secret' => $secret,
        'body_b64'       => base64_encode($raw),
    ];
    try {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('telegram')
        ) {
            $parsed = PluginManager::callServiceHook('telegram', 'parseWebhook', $ipcPayload, 5000);
        } else {
            $parsed = TelegramClient::parseWebhook($ipcPayload);
        }
    } catch (Throwable $error) {
        error_log('telegram webhook parse failed (' . get_class($error) . ')');
        http_response_code(503);
        return;
    }
    $status = (int) ($parsed['status'] ?? 500);
    if (empty($parsed['ok'])) {
        if ($status === 405) {
            header('Allow: POST');
        }
        http_response_code($status >= 400 ? $status : 500);
        return;
    }
    try {
        $inbox = new TelegramInbox(getDB());
        $bot = $inbox->activeBot((string) ($settings['bot_token'] ?? ''), $secret);
        if (!$bot) {
            http_response_code(503);
            return;
        }
        if (is_array($parsed['message'] ?? null)) {
            $inbox->storeIncoming(
                $bot['id'],
                $parsed['message'],
                (string) ($settings['email_notify'] ?? '0') === '1',
                (string) ($settings['chat_notices'] ?? '1') === '1'
            );
        }
        echo 'OK';
    } catch (Throwable $error) {
        error_log('telegram webhook failed (' . get_class($error) . ')');
        http_response_code(500);
    }
};
