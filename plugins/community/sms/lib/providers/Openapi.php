<?php

declare(strict_types=1);

/**
 * Openapi.com SMS v2 provider.
 * Outbound API: POST https://sms.openapi.com/WW-messages with OAuth Bearer token.
 */
final class SmsOpenapi extends SmsProvider
{
    public static function id(): string { return 'openapi'; }

    public static function label(): string { return 'Openapi.com'; }

    public function configured(): bool
    {
        return $this->setting('openapi_api_token') !== '';
    }

    public function send(string $from, string $to, string $text, array $mediaUrls = []): string
    {
        if ($mediaUrls !== []) {
            throw new \RuntimeException('Openapi.com SMS does not support MMS media attachments.');
        }
        $sender = $this->setting('openapi_sender');
        if ($sender === '') {
            $sender = trim($from);
        }
        $payload = [
            'sender' => $sender,
            'recipient' => self::e164($to),
            'message' => $text,
        ];
        $answer = $this->call(
            'POST',
            'https://sms.openapi.com/WW-messages',
            [
                'Authorization: Bearer ' . $this->setting('openapi_api_token'),
                'Accept: application/json',
                'Content-Type: application/json',
            ],
            self::json($payload)
        );
        return (string) ($answer['data']['id'] ?? $answer['id'] ?? '');
    }

    public function inbound(array $request): array
    {
        return [];
    }

    public function verify(array $request): bool
    {
        return true;
    }
}
