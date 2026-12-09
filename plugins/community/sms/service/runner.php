<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Sms.php';

return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            $method = strtoupper(trim((string) ($payload['method'] ?? 'POST')));
            $url = (string) ($payload['url'] ?? '');
            $headers = is_array($payload['headers'] ?? null) ? array_values(array_map('strval', $payload['headers'])) : [];
            $body = array_key_exists('body', $payload) && is_string($payload['body']) ? $payload['body'] : null;
            try {
                [$code, $respBody] = SmsProvider::curlLocal($method, $url, $headers, $body);
                return [
                    'ok'   => true,
                    'code' => $code,
                    'body' => $respBody,
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'    => false,
                    'error' => $e->getMessage(),
                ];
            }
        },
        'mediaDownload' => static function (array $payload): array {
            $provInfo = is_array($payload['provider'] ?? null) ? $payload['provider'] : [];
            $provId = (string) ($provInfo['id'] ?? '');
            $provCfg = is_array($provInfo['settings'] ?? null) ? $provInfo['settings'] : [];
            $url = (string) ($payload['url'] ?? '');
            $limit = max(1, min(15 * 1024 * 1024, (int) ($payload['limit'] ?? Sms::MAX_MEDIA_BYTES)));
            try {
                $provider = Sms::provider($provId, $provCfg);
                if ($provider === null) {
                    return ['ok' => false, 'error' => 'Unknown SMS provider'];
                }
                [$contentType, $bytes] = SmsMedia::downloadLocal($provider, $url, $limit);
                return [
                    'ok'           => true,
                    'content_type' => $contentType,
                    'body_b64'     => base64_encode($bytes),
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'    => false,
                    'error' => $e->getMessage(),
                ];
            }
        },
        'parseWebhook' => static function (array $payload): array {
            return Sms::parseWebhookLocal($payload);
        },
    ],
];
