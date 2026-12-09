<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Webhook.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $url = (string) ($payload['url'] ?? '');
            $token = (string) ($payload['token'] ?? '');
            $jsonBody = array_key_exists('json_body', $payload) && is_string($payload['json_body']) ? $payload['json_body'] : null;
            $multipart = array_key_exists('multipart', $payload) && is_array($payload['multipart']) ? $payload['multipart'] : null;
            $limit = (int) ($payload['limit'] ?? MessengerClient::MAX_MEDIA);
            $res = MessengerClient::executeHttp($url, $token, $jsonBody, $multipart, $limit);
            return [
                'ok'       => $res['ok'],
                'status'   => $res['status'],
                'body_b64' => base64_encode($res['body']),
            ];
        },
        'parseWebhook' => static function (array $payload): array {
            return MessengerWebhook::handleWebhook($payload);
        },
    ],
];
