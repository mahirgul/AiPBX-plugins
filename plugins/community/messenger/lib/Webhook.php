<?php

declare(strict_types=1);

require_once __DIR__ . '/MessengerClient.php';

final class MessengerWebhook
{
    public const MAX_WEBHOOK_BYTES = 2 * 1024 * 1024;

    public static function challenge(array $query, string $token): ?string
    {
        $provided = $query['hub_verify_token'] ?? null;
        $challenge = $query['hub_challenge'] ?? null;
        return ($query['hub_mode'] ?? '') === 'subscribe' && $token !== '' && is_string($provided)
            && hash_equals($token, $provided) && is_string($challenge) && preg_match('/^[0-9]{1,128}$/D', $challenge)
            ? $challenge : null;
    }

    public static function verifies(string $body, string $signature, string $secret): bool
    {
        return $secret !== '' && preg_match('/^sha256=[0-9a-f]{64}$/D', $signature) === 1
            && hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $signature);
    }

    public static function baseUrl(): string
    {
        $host = function_exists('portalEnv') ? (string) portalEnv('PORTAL_DOMAIN', '') : '';
        return preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/D', $host) ? 'https://' . $host : '';
    }

    public static function normalizeTimestamp(mixed $ts): string
    {
        if (is_scalar($ts) && ctype_digit((string) $ts)) {
            $num = (int) $ts;
            if ($num > 9999999999) {
                $num = intdiv($num, 1000);
            }
            if ($num > 0) {
                return gmdate('Y-m-d H:i:s', min($num, time()));
            }
        }
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * Pure normalization of Meta Messenger Platform webhook payloads into per-Page batches.
     *
     * @return list<array{page_id: string, messages: list<array<string, mixed>>, receipts: list<array<string, mixed>>}>
     */
    public static function extractBatches(array $payload): array
    {
        if (($payload['object'] ?? '') !== 'page') {
            return [];
        }
        $batches = [];
        foreach (is_array($payload['entry'] ?? null) ? $payload['entry'] : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pageId = is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '';
            if (!MessengerClient::validId($pageId)) {
                continue;
            }
            $messages = [];
            $receipts = [];
            foreach (is_array($entry['messaging'] ?? null) ? $entry['messaging'] : [] as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $senderId = is_scalar($event['sender']['id'] ?? null) ? (string) $event['sender']['id'] : '';
                $recipientId = is_scalar($event['recipient']['id'] ?? null) ? (string) $event['recipient']['id'] : '';
                if (!MessengerClient::validId($senderId) || $senderId === $pageId) {
                    continue;
                }
                if ($recipientId !== '' && $recipientId !== $pageId) {
                    continue;
                }
                if (isset($event['message']) && is_array($event['message'])) {
                    $msg = $event['message'];
                    if (!empty($msg['is_echo'])) {
                        continue;
                    }
                    $mid = $msg['mid'] ?? '';
                    if (!MessengerClient::validMessageId($mid)) {
                        continue;
                    }
                    $text = is_string($msg['text'] ?? null) ? mb_substr($msg['text'], 0, 4096) : '';
                    $type = 'text';
                    $mediaUrl = null;
                    $filename = '';
                    $attachments = is_array($msg['attachments'] ?? null) ? $msg['attachments'] : [];
                    if ($attachments !== []) {
                        $first = is_array($attachments[0] ?? null) ? $attachments[0] : [];
                        $attType = is_string($first['type'] ?? null) ? $first['type'] : '';
                        $rawUrl = $first['payload']['url'] ?? '';
                        if (is_string($rawUrl) && strlen($rawUrl) <= 1024 && MessengerClient::validMediaUrl($rawUrl)) {
                            $mediaUrl = $rawUrl;
                            $pathName = basename((string) parse_url($rawUrl, PHP_URL_PATH));
                            $filename = mb_substr(preg_replace('/[^A-Za-z0-9._-]+/', '-', $pathName) ?: '', 0, 180);
                            $type = match ($attType) {
                                'image' => 'image',
                                'audio' => 'audio',
                                'video' => 'video',
                                'file'  => 'document',
                                default => 'document',
                            };
                        } elseif ($text === '') {
                            $type = 'unsupported';
                            $text = 'Unsupported Messenger attachment.';
                        }
                    } elseif ($text === '') {
                        $type = 'unsupported';
                        $text = 'Unsupported Messenger message.';
                    }
                    $messages[] = [
                        'mid'       => $mid,
                        'psid'      => $senderId,
                        'type'      => $type,
                        'body'      => $text,
                        'media_url' => $mediaUrl,
                        'filename'  => $filename,
                        'at'        => self::normalizeTimestamp($event['timestamp'] ?? null),
                    ];
                } elseif (isset($event['delivery']) && is_array($event['delivery'])) {
                    $mids = [];
                    foreach (is_array($event['delivery']['mids'] ?? null) ? $event['delivery']['mids'] : [] as $m) {
                        if (MessengerClient::validMessageId($m)) {
                            $mids[] = $m;
                        }
                    }
                    $receipts[] = [
                        'kind'      => 'delivery',
                        'psid'      => $senderId,
                        'mids'      => $mids,
                        'watermark' => self::normalizeTimestamp($event['delivery']['watermark'] ?? ($event['timestamp'] ?? null)),
                    ];
                } elseif (isset($event['read']) && is_array($event['read'])) {
                    $receipts[] = [
                        'kind'      => 'read',
                        'psid'      => $senderId,
                        'watermark' => self::normalizeTimestamp($event['read']['watermark'] ?? ($event['timestamp'] ?? null)),
                    ];
                }
            }
            if ($messages !== [] || $receipts !== []) {
                $batches[] = [
                    'page_id'  => $pageId,
                    'messages' => $messages,
                    'receipts' => $receipts,
                ];
            }
        }
        return $batches;
    }

    /**
     * Pure, PDO-free webhook verification and payload parsing.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, status: int, body?: string, allow?: string, batches?: list<array<string, mixed>>}
     */
    public static function handleWebhook(array $input): array
    {
        $method = strtoupper((string) ($input['method'] ?? ''));
        if ($method === 'GET') {
            $query = is_array($input['query'] ?? null) ? $input['query'] : [];
            $challenge = self::challenge($query, (string) ($input['verify_token'] ?? ''));
            if ($challenge === null) {
                return ['ok' => false, 'status' => 403, 'body' => ''];
            }
            return ['ok' => true, 'status' => 200, 'body' => $challenge];
        }
        if ($method !== 'POST') {
            return ['ok' => false, 'status' => 405, 'body' => '', 'allow' => 'GET, POST'];
        }
        if (!empty($input['body_too_large'])) {
            return ['ok' => false, 'status' => 413, 'body' => ''];
        }
        $raw = null;
        if (isset($input['body_b64']) && is_string($input['body_b64'])) {
            $raw = base64_decode($input['body_b64'], true);
        } elseif (isset($input['body']) && is_string($input['body'])) {
            $raw = $input['body'];
        }
        if (!is_string($raw)) {
            return ['ok' => false, 'status' => 400, 'body' => ''];
        }
        if (strlen($raw) > self::MAX_WEBHOOK_BYTES) {
            return ['ok' => false, 'status' => 413, 'body' => ''];
        }
        $signature = (string) ($input['signature'] ?? ($input['headers']['x-hub-signature-256'] ?? ''));
        $secret = (string) ($input['app_secret'] ?? '');
        if (!self::verifies($raw, $signature, $secret)) {
            return ['ok' => false, 'status' => 403, 'body' => ''];
        }
        $payload = json_decode($raw, true, 64);
        if (!is_array($payload)) {
            return ['ok' => false, 'status' => 400, 'body' => ''];
        }
        return [
            'ok'      => true,
            'status'  => 200,
            'batches' => self::extractBatches($payload),
        ];
    }
}
