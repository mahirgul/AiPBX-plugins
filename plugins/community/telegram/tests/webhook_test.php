<?php

declare(strict_types=1);

require dirname(__DIR__) . '/lib/TelegramClient.php';

$failed = 0;
$check = static function (bool $ok, string $what) use (&$failed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$what}\n");
        $failed++;
    }
};

$secret = 'tg_secret_token_0123456789abcdef';
$validUpdate = json_encode([
    'update_id' => 101,
    'message' => [
        'message_id' => 55,
        'date' => time(),
        'chat' => ['id' => 424242, 'type' => 'private'],
        'from' => ['id' => 424242, 'is_bot' => false, 'first_name' => 'Ada', 'username' => 'ada_pbx'],
        'text' => 'Hello support',
    ],
], JSON_THROW_ON_ERROR);

$ok = TelegramClient::parseWebhook([
    'method' => 'POST',
    'webhook_secret' => $secret,
    'secret_header' => $secret,
    'body_b64' => base64_encode($validUpdate),
]);
$check($ok['ok'] === true && $ok['status'] === 200 && ($ok['message']['text'] ?? '') === 'Hello support', 'valid private webhook accepted');

$badMethod = TelegramClient::parseWebhook(['method' => 'GET', 'webhook_secret' => $secret, 'secret_header' => $secret]);
$check($badMethod['ok'] === false && $badMethod['status'] === 405, 'non-POST rejected with 405');

$badSecret = TelegramClient::parseWebhook(['method' => 'POST', 'webhook_secret' => $secret, 'secret_header' => 'wrong', 'body_b64' => base64_encode($validUpdate)]);
$check($badSecret['ok'] === false && $badSecret['status'] === 403, 'wrong secret rejected with 403');

$emptySecret = TelegramClient::parseWebhook(['method' => 'POST', 'webhook_secret' => '', 'secret_header' => '', 'body_b64' => base64_encode($validUpdate)]);
$check($emptySecret['ok'] === false && $emptySecret['status'] === 403, 'empty secret fails closed with 403');

$badJson = TelegramClient::parseWebhook(['method' => 'POST', 'webhook_secret' => $secret, 'secret_header' => $secret, 'body_b64' => base64_encode('{bad')]);
$check($badJson['ok'] === false && $badJson['status'] === 400, 'invalid JSON rejected with 400');

$tooBig = TelegramClient::parseWebhook(['method' => 'POST', 'webhook_secret' => $secret, 'secret_header' => $secret, 'body_b64' => base64_encode(str_repeat('a', TelegramClient::MAX_WEBHOOK_BYTES + 1))]);
$check($tooBig['ok'] === false && $tooBig['status'] === 413, 'oversized payload rejected with 413');

$groupMsg = TelegramClient::parseUpdate([
    'message' => [
        'message_id' => 56,
        'date' => time(),
        'chat' => ['id' => 999, 'type' => 'group'],
        'from' => ['id' => 424242, 'is_bot' => false, 'first_name' => 'Ada'],
        'text' => 'Group msg',
    ],
]);
$check($groupMsg === null, 'group chat message ignored');

$botMsg = TelegramClient::parseUpdate([
    'message' => [
        'message_id' => 57,
        'date' => time(),
        'chat' => ['id' => 424242, 'type' => 'private'],
        'from' => ['id' => 424242, 'is_bot' => true, 'first_name' => 'Bot'],
        'text' => 'Bot msg',
    ],
]);
$check($botMsg === null, 'bot message ignored');

echo $failed === 0 ? "telegram webhook_test: OK\n" : "telegram webhook_test: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
