<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Provider.php';

return static function (array $settings): void {
    $provider = trim((string) ($settings['provider'] ?? 'bulkvs'));
    $allowedProviders = [
        'bulkvs', 'telnyx', 'twilio', 'vonage', 'opencnam',
        'signalwire', 'numverify', 'abstractapi', 'openapi',
        'custom', 'phonebook_only',
    ];
    if (!in_array($provider, $allowedProviders, true)) {
        throw new InvalidArgumentException('Invalid CNAM provider selected.');
    }

    $timeoutRaw = trim((string) ($settings['provider_timeout_ms'] ?? '1000'));
    if ($timeoutRaw !== '' && (!ctype_digit($timeoutRaw) || (int) $timeoutRaw < 100 || (int) $timeoutRaw > 1000)) {
        throw new InvalidArgumentException('Provider timeout must be between 100 and 1000 ms.');
    }

    $cc = trim((string) ($settings['default_country_code'] ?? ''));
    if ($cc !== '' && preg_match('/^[1-9][0-9]{0,2}$/D', $cc) !== 1) {
        throw new InvalidArgumentException('Default country code must be 1 to 3 digits without a leading + or 0.');
    }

    $cacheDays = trim((string) ($settings['cache_days'] ?? '30'));
    if ($cacheDays !== '' && (!ctype_digit($cacheDays) || (int) $cacheDays > 365)) {
        throw new InvalidArgumentException('Cache duration must be between 0 and 365 days.');
    }

    $bulkvsEndpoint = trim((string) ($settings['bulkvs_endpoint'] ?? ''));
    if ($bulkvsEndpoint !== '') {
        $p = parse_url($bulkvsEndpoint);
        $host = strtolower((string) ($p['host'] ?? ''));
        $port = $p['port'] ?? null;
        $path = rtrim((string) ($p['path'] ?? ''), '/');
        if (!is_array($p)
            || strtolower((string) ($p['scheme'] ?? '')) !== 'https'
            || isset($p['user']) || isset($p['pass'])
            || ($port !== null && (int) $port !== 443)
            || isset($p['query']) || isset($p['fragment'])
            || ($path !== '' && (str_contains($path, '..') || preg_match('#^/[A-Za-z0-9/_.-]+$#D', $path) !== 1))
            || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.bulkvs\.com$/iD', $host) !== 1) {
            throw new InvalidArgumentException('BulkVS endpoint must be a valid https://*.bulkvs.com URL.');
        }
    }

    $signalwireSpace = trim((string) ($settings['signalwire_space'] ?? ''));
    if ($signalwireSpace !== '') {
        $space = preg_replace('#^https?://#i', '', rtrim($signalwireSpace, '/'));
        if (!str_contains((string) $space, '.')) {
            $space .= '.signalwire.com';
        }
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.signalwire\.com$/iD', (string) $space) !== 1) {
            throw new InvalidArgumentException('SignalWire space must be a valid *.signalwire.com hostname.');
        }
    }

    $customUrl = trim((string) ($settings['custom_url'] ?? ''));
    if ($customUrl !== '') {
        if (strlen($customUrl) > 1024 || preg_match('/[\x00-\x20\x7f\\\\]/', $customUrl) === 1) {
            throw new InvalidArgumentException('Custom CNAM URL contains invalid characters.');
        }
        $probeUrl = str_replace('{number}', '15551234567', $customUrl);
        $p = parse_url($probeUrl);
        $scheme = is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '';
        $host = is_array($p) ? strtolower(trim((string) ($p['host'] ?? ''), '[]')) : '';
        if (!is_array($p) || ($scheme !== 'https' && $scheme !== 'http') || $host === ''
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            throw new InvalidArgumentException('Custom CNAM URL must be a valid http(s) URL without embedded credentials.');
        }
        if (isset($p['port']) && ((int) $p['port'] < 1 || (int) $p['port'] > 65535)) {
            throw new InvalidArgumentException('Custom CNAM URL has an invalid port.');
        }
        $normHost = rtrim($host, '.');
        if ($normHost === 'localhost' || str_ends_with($normHost, '.localhost')) {
            throw new InvalidArgumentException('Custom CNAM URL cannot target localhost.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (CnamProvider::isBlockedIp($host)) {
                throw new InvalidArgumentException('Custom CNAM URL targets a blocked IP address.');
            }
            if ($scheme === 'http' && !CnamProvider::isPrivateLanIp($host)) {
                throw new InvalidArgumentException('Plain HTTP Custom CNAM URLs are only allowed on private LAN addresses; use https://.');
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $normHost) === 1) {
            throw new InvalidArgumentException('Custom CNAM URL targets a blocked IP address.');
        }
    }
};
