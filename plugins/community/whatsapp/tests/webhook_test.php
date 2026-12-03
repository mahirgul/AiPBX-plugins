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
echo "WhatsApp webhook, media and template tests passed.\n";
