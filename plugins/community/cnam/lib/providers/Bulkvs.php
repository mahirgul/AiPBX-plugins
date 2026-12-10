<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Provider.php';

/**
 * BulkVS CNAM provider (Issue #159).
 * Query: https://cnam.bulkvs.com/?id=YOUR_API_KEY&did=PHONE_NUMBER&format=json
 * Response: {"status":"success","code":200,"did":"12125551234","cnam":"SAMPLE BUSINESS","error":null}
 * Or plain text if format parameter is omitted.
 */
final class CnamBulkvs extends CnamProvider
{
    public static function id(): string
    {
        return 'bulkvs';
    }

    public static function label(): string
    {
        return 'BulkVS';
    }

    public function configured(): bool
    {
        return $this->setting('bulkvs_api_key') !== '';
    }

    protected function lookupName(string $number): ?string
    {
        $apiKey = $this->setting('bulkvs_api_key');
        if ($apiKey === '') {
            return null;
        }

        // BulkVS expects 10 or 11 digits (e.g. 1XXXXXXXXXX or XXXXXXXXXX)
        $digits = self::digits(self::e164($number));
        if ($digits === '') {
            return null;
        }

        $endpoint = rtrim($this->setting('bulkvs_endpoint'), '/');
        if ($endpoint === '') {
            $endpoint = 'https://cnam.bulkvs.com';
        }
        $parts = parse_url($endpoint);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || ($port !== null && (int) $port !== 443)
            || isset($parts['query']) || isset($parts['fragment'])
            || ($path !== '' && (str_contains($path, '..') || preg_match('#^/[A-Za-z0-9/_.-]+$#D', $path) !== 1))
            || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.bulkvs\.com$/iD', $host) !== 1) {
            throw new RuntimeException('Invalid BulkVS endpoint URL.');
        }
        $endpoint = 'https://' . $host . $path;

        $url = $endpoint . '/?' . http_build_query([
            'id' => $apiKey,
            'did' => $digits,
            'format' => 'json',
        ]);

        $body = $this->request('GET', $url, []);
        if ($body === null) {
            return null;
        }

        return self::textOrJsonName($body, checkStatus: true);
    }
}
