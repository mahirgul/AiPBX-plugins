<?php

declare(strict_types=1);

require_once __DIR__ . '/WhatsAppClient.php';

final class WhatsAppWebhook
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
