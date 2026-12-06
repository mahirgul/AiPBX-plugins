<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';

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
    if ($method === 'GET') {
        $challenge = WhatsAppWebhook::challenge($_GET, (string) ($settings['verify_token'] ?? ''));
        if ($challenge === null) {
            http_response_code(403);
        } else {
            echo $challenge;
        }
        return;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
        return;
    }
    $limit = 2 * 1024 * 1024;
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($body) || strlen($body) > $limit) {
        http_response_code(413);
        return;
    }
    if (!WhatsAppWebhook::verifies($body, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''), (string) ($settings['app_secret'] ?? ''))) {
        http_response_code(403);
        return;
    }
    $payload = json_decode($body, true, 64);
    if (!is_array($payload)) {
        http_response_code(400);
        return;
    }
    try {
        (new WhatsAppInbox(getDB()))->webhook($payload, (string) ($settings['email_notify'] ?? '0') === '1');
        echo 'OK';
    } catch (Throwable $error) {
        // A public caller cannot trigger core plugin Safe Mode or receive a database error.
        error_log('whatsapp webhook delivery failed (' . get_class($error) . ')');
        http_response_code(500);
    }
};
