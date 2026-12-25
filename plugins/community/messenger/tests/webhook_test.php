<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Webhook.php';

function msgCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$body = json_encode([
    'object' => 'page',
    'entry'  => [[
        'id'        => '101',
        'messaging' => [
            [
                'sender'    => ['id' => '999000111'],
                'recipient' => ['id' => '101'],
                'timestamp' => 1700000000000,
                'message'   => [
                    'mid'         => 'm_inbound_1',
                    'text'        => 'Hello Messenger',
                    'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://lookaside.fbsbx.com/img.jpg']]],
                ],
            ],
            [
                'sender'    => ['id' => '101'],
                'recipient' => ['id' => '999000111'],
                'timestamp' => 1700000001000,
                'message'   => ['mid' => 'm_echo_1', 'is_echo' => true, 'text' => 'echo ignored'],
            ],
            [
                'sender'    => ['id' => '999000111'],
                'recipient' => ['id' => '101'],
                'timestamp' => 1700000002000,
                'delivery'  => ['mids' => ['m_out_1'], 'watermark' => 1700000002000],
            ],
            [
                'sender'    => ['id' => '999000111'],
                'recipient' => ['id' => '101'],
                'timestamp' => 1700000003000,
                'read'      => ['watermark' => 1700000003000],
            ],
        ],
    ]],
], JSON_THROW_ON_ERROR);
$signature = 'sha256=' . hash_hmac('sha256', $body, 'fixture');

msgCheck(MessengerWebhook::verifies($body, $signature, 'fixture'), 'signed event accepted');
msgCheck(!MessengerWebhook::verifies($body . ' ', $signature, 'fixture'), 'raw payload change rejected');
msgCheck(!MessengerWebhook::verifies($body, $signature, ''), 'missing secret rejected');
msgCheck(!MessengerWebhook::verifies($body, '', 'fixture'), 'missing signature rejected');
msgCheck(MessengerWebhook::challenge(['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'fixture'], 'fixture') === '09381', 'challenge echoed exactly');
msgCheck(MessengerWebhook::challenge(['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'wrong'], 'fixture') === null, 'invalid verify token');

$getOk = MessengerWebhook::handleWebhook([
    'method'       => 'GET',
    'query'        => ['hub_mode' => 'subscribe', 'hub_challenge' => '09381', 'hub_verify_token' => 'fixture'],
    'verify_token' => 'fixture',
]);
msgCheck($getOk['ok'] && $getOk['status'] === 200 && $getOk['body'] === '09381', 'handleWebhook accepts GET challenge');

$parsed = MessengerWebhook::handleWebhook([
    'method'     => 'POST',
    'body_b64'   => base64_encode($body),
    'signature'  => $signature,
    'app_secret' => 'fixture',
]);
msgCheck($parsed['ok'] && $parsed['status'] === 200 && count($parsed['batches']) === 1, 'handleWebhook parses signed page webhook');
$batch = $parsed['batches'][0];
msgCheck($batch['page_id'] === '101' && count($batch['messages']) === 1 && $batch['messages'][0]['mid'] === 'm_inbound_1'
    && $batch['messages'][0]['type'] === 'image' && count($batch['receipts']) === 2, 'echo skipped and delivery/read receipts parsed');

msgCheck(MessengerWebhook::handleWebhook([
    'method'     => 'POST',
    'body_b64'   => base64_encode($body),
    'signature'  => 'sha256=' . str_repeat('0', 64),
    'app_secret' => 'fixture',
])['status'] === 403, 'handleWebhook rejects tampered signature');

$badJson = '{not-json';
msgCheck(MessengerWebhook::handleWebhook([
    'method'     => 'POST',
    'body_b64'   => base64_encode($badJson),
    'signature'  => 'sha256=' . hash_hmac('sha256', $badJson, 'fixture'),
    'app_secret' => 'fixture',
])['status'] === 400, 'handleWebhook rejects malformed JSON');

msgCheck(MessengerWebhook::handleWebhook([
    'method'     => 'POST',
    'body_b64'   => base64_encode(str_repeat('a', MessengerWebhook::MAX_WEBHOOK_BYTES + 1)),
    'signature'  => 'sha256=' . str_repeat('0', 64),
    'app_secret' => 'fixture',
])['status'] === 413, 'handleWebhook rejects oversized body');

foreach (['https://lookaside.fbsbx.com/ig_messaging_cdn/', 'https://scontent.xx.fbcdn.net/v/file.jpg'] as $url) {
    msgCheck(MessengerClient::validMediaUrl($url), 'supported Meta Messenger media URL');
}
msgCheck(MessengerClient::validGraphUrl('https://graph.facebook.com/v26.0/101'), 'supported Meta Graph API URL');
foreach (['https://graph.facebook.com/v26.0/101', 'http://graph.facebook.com/file', 'https://files.example.org/', 'https://fbcdn.net.example.org/', 'https://127.0.0.1/steal', 'https://graph.facebook.com:1234/file'] as $url) {
    msgCheck(!MessengerClient::validMediaUrl($url), 'unexpected or Graph URL refused as media attachment URL');
}

msgCheck(MessengerClient::inspect('<html>attachment</html>') === null, 'HTML attachment rejected');
msgCheck(MessengerClient::inspect("%PDF-1.4\n")['mime'] === 'application/pdf', 'PDF attachment detected');

$api = new MessengerClient(['page_access_token' => 'fixture', 'graph_version' => 'v26.0'], static function (string $url, $payload): string {
    msgCheck($url === 'https://graph.facebook.com/v26.0/101/messages', 'fixed Graph URL');
    $msg = json_decode((string) $payload, true);
    msgCheck($msg['recipient']['id'] === '999000111' && $msg['messaging_type'] === 'RESPONSE' && $msg['message']['text'] === 'Hi', 'valid send payload');
    return '{"message_id":"m_out_fixture"}';
});
msgCheck($api->sendText('101', '999000111', 'Hi') === 'm_out_fixture', 'provider message_id survives');
echo "Messenger webhook, media and Graph client tests passed.\n";
