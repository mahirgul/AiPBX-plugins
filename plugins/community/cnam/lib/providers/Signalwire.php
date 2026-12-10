<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Provider.php';

/**
 * SignalWire Phone Number Lookup (CNAM) provider.
 * Query: GET https://{space}.signalwire.com/api/relay/rest/lookup/phone_number/{e164}?include=cnam
 * Auth: HTTP Basic Auth (Project ID : API Token)
 */
final class CnamSignalwire extends CnamProvider
{
    public static function id(): string
    {
        return 'signalwire';
    }

    public static function label(): string
    {
        return 'SignalWire';
    }

    public function configured(): bool
    {
        return $this->setting('signalwire_space') !== ''
            && $this->setting('signalwire_project_id') !== ''
            && $this->setting('signalwire_token') !== '';
    }

    protected function lookupName(string $number): ?string
    {
        $space = trim($this->setting('signalwire_space'));
        $projectId = trim($this->setting('signalwire_project_id'));
        $token = trim($this->setting('signalwire_token'));

        if ($space === '' || $projectId === '' || $token === '') {
            return null;
        }

        $space = preg_replace('#^https?://#i', '', rtrim($space, '/'));
        if (!str_contains($space, '.')) {
            $space .= '.signalwire.com';
        }
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.signalwire\.com$/iD', (string) $space) !== 1) {
            throw new RuntimeException('Invalid SignalWire space host.');
        }

        $e164 = self::e164($number);
        if ($e164 === '') {
            return null;
        }

        $url = 'https://' . $space . '/api/relay/rest/lookup/phone_number/' . urlencode($e164) . '?include=cnam';
        $headers = [
            'Authorization: Basic ' . base64_encode($projectId . ':' . $token),
            'Accept: application/json',
        ];

        $body = $this->request('GET', $url, $headers);
        if ($body === null) {
            return null;
        }

        $data = self::jsonResponse($body);
        $name = $data['cnam']['caller_id'] ?? $data['cnam']['name'] ?? $data['cnam']['caller_name'] ?? $data['caller_name'] ?? null;
        if (is_string($name) && $name !== '') {
            return self::sanitizeName($name);
        }

        return null;
    }
}
