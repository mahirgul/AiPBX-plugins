<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Webhook.php';

function waCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$body = '{"object":"whatsapp_business_account","entry":[]}';
$signature = 'sha256=' . hash_hmac('sha256', $body, 'fixture');
waCheck(WhatsAppWebhook::verifies($body, $signature, 'fixture'), 'signed event accepted');
waCheck(!WhatsAppWebhook::verifies($body . ' ', $signature, 'fixture'), 'raw payload change rejected');
waCheck(!WhatsAppWebhook::verifies($body, $signature, ''), 'missing secret rejected');
waCheck(!WhatsAppWebhook::verifies($body, '', 'fixture'), 'missing signature rejected');
waCheck(WhatsAppWebhook::challenge(['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'fixture'], 'fixture') === '09381', 'challenge echoed exactly');
waCheck(WhatsAppWebhook::challenge(['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'wrong'], 'fixture') === null, 'invalid verify token');
foreach (['https://lookaside.fbsbx.com/whatsapp_business/attachments', 'https://mmg.whatsapp.net/some-file'] as $url) {
    waCheck(WhatsAppClient::validMediaUrl($url), 'supported Meta media host');
}
foreach (['http://graph.facebook.com/file', 'https://files.example.org/', 'https://whatsapp.net.example.org/',
    'https://graph.facebook.com:1234/file'] as $url) {
    waCheck(!WhatsAppClient::validMediaUrl($url), 'unexpected URL refused');
}
waCheck(WhatsAppClient::inspect('<html>attachment</html>') === null, 'HTML attachment rejected');
waCheck(WhatsAppClient::inspect("%PDF-1.4\n")['mime'] === 'application/pdf', 'validated file data overrides browser type');
$sample = ['name' => 'support', 'language' => 'en_US', 'body' => 'Hello {{1}}', 'header' => 'Request {{1}}'];
$sent = WhatsAppClient::templatePayload($sample, ['header' => ['ABC'], 'body' => ['Alex']]);
waCheck($sent['template']['components'][1] === ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Alex']]], 'template payload');
try {
    WhatsAppClient::templatePayload($sample, ['body' => ['Alex']]);
    throw new RuntimeException('missing template parameter accepted');
} catch (WhatsAppError) {
}
$api = new WhatsAppClient(['access_token' => 'fixture', 'graph_version' => 'v26.0'], static function (string $url, $payload): string {
    waCheck($url === 'https://graph.facebook.com/v26.0/123/messages', 'fixed Graph URL');
    $message = json_decode($payload, true);
    waCheck($message['to'] === '15551234567' && $message['messaging_product'] === 'whatsapp', 'valid send payload');
    return '{"messages":[{"id":"wamid.fixture"}]}';
});
waCheck($api->send('123', '15551234567', $sent) === 'wamid.fixture', 'provider ID survives');

$getOk = WhatsAppWebhook::handleWebhook([
    'method' => 'GET',
    'query' => ['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'fixture'],
    'verify_token' => 'fixture',
]);
waCheck($getOk['ok'] && $getOk['status'] === 200 && $getOk['body'] === '09381', 'handleWebhook accepts GET challenge');
$getBad = WhatsAppWebhook::handleWebhook([
    'method' => 'GET',
    'query' => ['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'wrong'],
    'verify_token' => 'fixture',
]);
waCheck(!$getBad['ok'] && $getBad['status'] === 403, 'handleWebhook rejects wrong GET verify token');

$waPayload = '{"object":"whatsapp_business_account","entry":[{"id":"101","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"100"},"contacts":[{"wa_id":"15557654321","profile":{"name":"Ada"}}],"messages":[{"id":"wamid.1","from":"15557654321","timestamp":"1700000000","type":"text","text":{"body":"Hi"}}],"statuses":[{"id":"wamid.2","status":"delivered"}]}}]}]}';
$waSig = 'sha256=' . hash_hmac('sha256', $waPayload, 'fixture');
$parsed = WhatsAppWebhook::handleWebhook([
    'method' => 'POST',
    'body_b64' => base64_encode($waPayload),
    'signature' => $waSig,
    'app_secret' => 'fixture',
]);
waCheck($parsed['ok'] && $parsed['status'] === 200 && count($parsed['batches']) === 1
    && $parsed['batches'][0]['phone_number_id'] === '100'
    && $parsed['batches'][0]['messages'][0]['name'] === 'Ada'
    && count($parsed['batches'][0]['receipts']) === 1, 'handleWebhook parses signed payload batches');
waCheck(WhatsAppWebhook::handleWebhook([
    'method' => 'POST',
    'body_b64' => base64_encode($waPayload),
    'signature' => 'sha256=' . str_repeat('0', 64),
    'app_secret' => 'fixture',
])['status'] === 403, 'handleWebhook rejects tampered signature');
$badJson = '{not-json';
waCheck(WhatsAppWebhook::handleWebhook([
    'method' => 'POST',
    'body_b64' => base64_encode($badJson),
    'signature' => 'sha256=' . hash_hmac('sha256', $badJson, 'fixture'),
    'app_secret' => 'fixture',
])['status'] === 400, 'handleWebhook rejects malformed JSON');
waCheck(WhatsAppWebhook::handleWebhook([
    'method' => 'POST',
    'body_b64' => base64_encode(str_repeat('a', WhatsAppWebhook::MAX_WEBHOOK_BYTES + 1)),
    'signature' => 'sha256=' . str_repeat('0', 64),
    'app_secret' => 'fixture',
])['status'] === 413, 'handleWebhook rejects oversized body');
echo "WhatsApp webhook, media and template tests passed.\n";
