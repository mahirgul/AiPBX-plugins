<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Provider.php';

/**
 * Openapi.com Phone Advanced Verification & Intelligence provider.
 * Query: POST https://phone.openapi.com/phone-advanced/{e164}
 * Auth: Authorization: Bearer <openapi_api_token>
 */
final class CnamOpenapi extends CnamProvider
{
    public static function id(): string
    {
        return 'openapi';
    }

    public static function label(): string
    {
        return 'Openapi.com (Phone Intelligence)';
    }

    public function configured(): bool
    {
        return $this->setting('openapi_api_token') !== '';
    }

    public function lookup(string $number): ?string
    {
        $token = $this->setting('openapi_api_token');
        if ($token === '') {
            return null;
        }

        $e164 = self::e164($number);
        if (!preg_match('/^\+[1-9][0-9]{6,14}$/', $e164)) {
            return null;
        }

        $url = 'https://phone.openapi.com/phone-advanced/' . rawurlencode($e164);

        try {
            [$code, $body] = $this->request(
                'POST',
                $url,
                [
                    'Authorization: Bearer ' . $token,
                    'Accept: application/json',
                    'Content-Type: application/json',
                ],
                '{}',
                2
            );
            if ($code !== 200 || $body === '') {
                return null;
            }

            $json = json_decode($body, true);
            $data = is_array($json) ? ($json['data'] ?? null) : null;
            if (!is_array($data) || empty($json['success']) || empty($data['valid'])) {
                return null;
            }

            $carrier = trim((string) ($data['carrier'] ?? ''));
            $city = trim((string) ($data['city'] ?? ''));
            $country = trim((string) ($data['country'] ?? ''));
            $loc = implode(', ', array_values(array_filter([$city, $country], static fn(string $s): bool => $s !== '')));

            $label = $carrier !== '' && $loc !== ''
                ? "{$carrier} ({$loc})"
                : ($carrier !== '' ? $carrier : $loc);

            $isSpam = !empty($data['spammer']) || !empty($data['risky']) || (int) ($data['fraudScore'] ?? 0) >= 80;
            if ($isSpam) {
                $label = $label !== '' ? "[Spam] {$label}" : '[Spam]';
            }

            return $label !== '' ? self::sanitizeName($label) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
