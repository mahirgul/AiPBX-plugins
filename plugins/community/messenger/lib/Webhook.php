<?php

declare(strict_types=1);

require_once __DIR__ . '/MessengerClient.php';
require_once __DIR__ . '/meta-inbox.php';

final class MessengerWebhook
{
    public const MAX_WEBHOOK_BYTES = PluginMetaWebhook::MAX_WEBHOOK_BYTES;

    public static function challenge(array $query, string $token): ?string
    {
        return PluginMetaWebhook::challenge($query, $token);
    }

    public static function verifies(string $body, string $signature, string $secret): bool
    {
        return PluginMetaWebhook::verifies($body, $signature, $secret);
    }

    public static function baseUrl(): string
    {
        return PluginMetaWebhook::baseUrl();
    }

    public static function normalizeTimestamp(mixed $ts): string
    {
        return PluginMetaWebhook::normalizeTimestamp($ts);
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
        return PluginMetaWebhook::handleWebhook($input, [self::class, 'extractBatches']);
    }
}
