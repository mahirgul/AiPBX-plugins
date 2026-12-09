<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TelegramClient.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $token = (string) ($payload['token'] ?? '');
            $path = (string) ($payload['path'] ?? '');
            $isFile = !empty($payload['is_file']);
            $jsonBody = array_key_exists('json_body', $payload) && is_string($payload['json_body']) ? $payload['json_body'] : null;
            $multipart = array_key_exists('multipart', $payload) && is_array($payload['multipart']) ? $payload['multipart'] : null;
            $limit = (int) ($payload['limit'] ?? TelegramClient::MAX_FILE);
            $res = TelegramClient::executeHttp($token, $path, $isFile, $jsonBody, $multipart, $limit);
            return [
                'ok'       => $res['ok'],
                'status'   => $res['status'],
                'body_b64' => base64_encode($res['body']),
            ];
        },
        'parseWebhook' => static function (array $payload): array {
            return TelegramClient::parseWebhook($payload);
        },
    ],
];
