<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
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
    if ($method !== 'GET' && $method !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
        return;
    }
    $body = '';
    if ($method === 'GET') {
        $challenge = WhatsAppWebhook::challenge($_GET, (string) ($settings['verify_token'] ?? ''));
        if ($challenge === null) {
            http_response_code(403);
            return;
        }
        echo $challenge;
        return;
    }
    if ($method === 'POST') {
        $limit = WhatsAppWebhook::MAX_WEBHOOK_BYTES;
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) {
            http_response_code(413);
            return;
        }
        $sig = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        if (!WhatsAppWebhook::verifies($raw, $sig, (string) ($settings['app_secret'] ?? ''))) {
            http_response_code(403);
            return;
        }
        $body = $raw;
    }
    $ipcPayload = [
        'method'       => $method,
        'query'        => $_GET,
        'body_b64'     => $method === 'POST' ? base64_encode($body) : '',
        'signature'    => (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''),
        'verify_token' => (string) ($settings['verify_token'] ?? ''),
        'app_secret'   => (string) ($settings['app_secret'] ?? ''),
    ];
    try {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('whatsapp')
        ) {
            $parsed = PluginManager::callServiceHook('whatsapp', 'parseWebhook', $ipcPayload, 5000);
        } else {
            $parsed = WhatsAppWebhook::handleWebhook($ipcPayload);
        }
    } catch (Throwable $error) {
        // A public caller or transient sidecar failure cannot trigger core plugin Safe Mode.
        error_log('whatsapp webhook parse failed (' . get_class($error) . ')');
        http_response_code(503);
        return;
    }
    $status = (int) ($parsed['status'] ?? 500);
    if (empty($parsed['ok'])) {
        if ($status === 405) {
            header('Allow: GET, POST');
        }
        http_response_code($status >= 400 ? $status : 500);
        return;
    }
    if ($method === 'GET') {
        echo (string) ($parsed['body'] ?? '');
        return;
    }
    try {
        $batches = is_array($parsed['batches'] ?? null) ? $parsed['batches'] : [];
        (new WhatsAppInbox(getDB()))->ingestBatches(
            $batches,
            (string) ($settings['email_notify'] ?? '0') === '1',
            (string) ($settings['chat_notices'] ?? '1') === '1'
        );
        echo 'OK';
    } catch (Throwable $error) {
        // A public caller cannot trigger core plugin Safe Mode or receive a database error.
        error_log('whatsapp webhook delivery failed (' . get_class($error) . ')');
        http_response_code(500);
    }
};
