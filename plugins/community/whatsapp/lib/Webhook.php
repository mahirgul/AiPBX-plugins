<?php

declare(strict_types=1);

require_once __DIR__ . '/WhatsAppClient.php';
require_once __DIR__ . '/meta-inbox.php';

final class WhatsAppWebhook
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

    /**
     * Pure normalization of Meta WhatsApp Business Cloud webhook payloads into per-number batches.
     *
     * @return list<array{phone_number_id: string, waba_id: string, messages: list<array{message: array<string, mixed>, name: string}>, receipts: list<array<string, mixed>>}>
     */
    public static function extractBatches(array $payload): array
    {
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            return [];
        }
        $batches = [];
        foreach (is_array($payload['entry'] ?? null) ? $payload['entry'] : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $wabaId = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                if (!is_array($change)) {
                    continue;
                }
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $id = $value['metadata']['phone_number_id'] ?? '';
                if (($change['field'] ?? '') !== 'messages' || !WhatsAppClient::validId($id)) {
                    continue;
                }
                $contacts = [];
                foreach (is_array($value['contacts'] ?? null) ? $value['contacts'] : [] as $contact) {
                    if (is_array($contact) && is_string($contact['wa_id'] ?? null) && is_string($contact['profile']['name'] ?? null)) {
                        $contacts[$contact['wa_id']] = $contact['profile']['name'];
                    }
                }
                $messages = [];
                foreach (is_array($value['messages'] ?? null) ? $value['messages'] : [] as $message) {
                    if (is_array($message)) {
                        $from = is_string($message['from'] ?? null) ? $message['from'] : '';
                        $messages[] = [
                            'message' => $message,
                            'name'    => $contacts[$from] ?? '',
                        ];
                    }
                }
                $receipts = [];
                foreach (is_array($value['statuses'] ?? null) ? $value['statuses'] : [] as $status) {
                    if (is_array($status)) {
                        $receipts[] = $status;
                    }
                }
                if ($messages !== [] || $receipts !== []) {
                    $batches[] = [
                        'phone_number_id' => $id,
                        'waba_id'         => $wabaId,
                        'messages'        => $messages,
                        'receipts'        => $receipts,
                    ];
                }
            }
        }
        return $batches;
    }

    /**
     * Pure, PDO-free webhook request verification and payload parsing.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, status: int, body?: string, allow?: string, batches?: list<array<string, mixed>>}
     */
    public static function handleWebhook(array $input): array
    {
        return PluginMetaWebhook::handleWebhook($input, [self::class, 'extractBatches']);
    }
}
