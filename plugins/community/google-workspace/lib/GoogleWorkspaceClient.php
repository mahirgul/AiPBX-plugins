<?php

declare(strict_types=1);

/**
 * Hardened Google Workspace OAuth2 / People API / Calendar FreeBusy HTTP client.
 *
 * All outbound requests execute over strict HTTPS allowlists with redirects and proxies
 * disabled. Designed to run inside the isolated `aipbx-plugin-google-workspace.service`
 * process (`network: "outbound_public"`).
 */
final class GoogleWorkspaceClient
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const PEOPLE_CONNECTIONS_URL = 'https://people.googleapis.com/v1/people/me/connections';
    public const PEOPLE_DIRECTORY_URL = 'https://people.googleapis.com/v1/people:listDirectoryPeople';
    public const FREEBUSY_URL = 'https://www.googleapis.com/calendar/v3/freeBusy';

    public const SCOPE_CONTACTS = 'https://www.googleapis.com/auth/contacts.readonly';
    public const SCOPE_DIRECTORY = 'https://www.googleapis.com/auth/directory.readonly';
    public const SCOPE_CALENDAR = 'https://www.googleapis.com/auth/calendar.readonly';

    public const FREEBUSY_BATCH_SIZE = 50;

    public static function validEmail(string $email): bool
    {
        $email = trim($email);
        return $email !== ''
            && strlen($email) <= 191
            && preg_match('/[\x00-\x1F\x7F\s]/', $email) !== 1
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function validateTokenUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p)
            || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || isset($p['query'])
            || (isset($p['port']) && (int) $p['port'] !== 443)
            || strtolower((string) ($p['host'] ?? '')) !== 'oauth2.googleapis.com'
            || (string) ($p['path'] ?? '') !== '/token'
        ) {
            throw new InvalidArgumentException('Refused non-Google OAuth2 token URL.');
        }
        return $url;
    }

    public static function validatePeopleUrl(string $url): string
    {
        $p = parse_url($url);
        $path = (string) ($p['path'] ?? '');
        $allowedPaths = [
            '/v1/people/me/connections',
            '/v1/people:listDirectoryPeople',
        ];
        if (!is_array($p)
            || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || (isset($p['port']) && (int) $p['port'] !== 443)
            || strtolower((string) ($p['host'] ?? '')) !== 'people.googleapis.com'
            || !in_array($path, $allowedPaths, true)
        ) {
            throw new InvalidArgumentException('Refused non-Google People API URL.');
        }
        return $url;
    }

    public static function validateFreeBusyUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p)
            || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || isset($p['query'])
            || (isset($p['port']) && (int) $p['port'] !== 443)
            || strtolower((string) ($p['host'] ?? '')) !== 'www.googleapis.com'
            || (string) ($p['path'] ?? '') !== '/calendar/v3/freeBusy'
        ) {
            throw new InvalidArgumentException('Refused non-Google Calendar FreeBusy URL.');
        }
        return $url;
    }

    public static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Parses and validates a Google Cloud Service Account JSON key string.
     *
     * @return array{client_email: string, private_key: string, token_uri: string}
     */
    public static function parseServiceAccountJson(string $rawJson): array
    {
        $trimmed = trim($rawJson);
        if ($trimmed === '') {
            throw new RuntimeException('Configure the Google Service Account JSON key first.');
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Service Account JSON key is not valid JSON.');
        }
        $clientEmail = trim((string) ($decoded['client_email'] ?? ''));
        $privateKey = (string) ($decoded['private_key'] ?? '');
        if (!self::validEmail($clientEmail)) {
            throw new RuntimeException('Service Account JSON key is missing a valid client_email.');
        }
        // Handle keys pasted with literal "\n" sequences in single-line password inputs.
        if (str_contains($privateKey, '\\n') && !str_contains($privateKey, "\n")) {
            $privateKey = str_replace('\\n', "\n", $privateKey);
        }
        if (trim($privateKey) === '' || !str_contains($privateKey, 'PRIVATE KEY')) {
            throw new RuntimeException('Service Account JSON key is missing a valid private_key.');
        }
        $tokenUri = trim((string) ($decoded['token_uri'] ?? self::TOKEN_URL));
        if ($tokenUri === '') {
            $tokenUri = self::TOKEN_URL;
        }
        self::validateTokenUrl($tokenUri);

        return [
            'client_email' => $clientEmail,
            'private_key'  => $privateKey,
            'token_uri'    => $tokenUri,
        ];
    }

    /**
     * Builds an RS256-signed OAuth2 JWT assertion for Google Domain-Wide Delegation.
     *
     * @param list<string> $scopes
     */
    public static function buildServiceAccountJwt(
        array $serviceAccount,
        string $subjectEmail,
        array $scopes,
        ?int $now = null
    ): string {
        if (!self::validEmail($subjectEmail)) {
            throw new RuntimeException('Enter a valid delegated Google Workspace user email.');
        }
        $scopeStr = trim(implode(' ', array_unique(array_filter($scopes, static fn ($s): bool => is_string($s) && $s !== ''))));
        if ($scopeStr === '') {
            throw new RuntimeException('At least one Google OAuth2 scope is required.');
        }
        $iat = $now ?? time();
        $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::base64UrlEncode(json_encode([
            'iss'   => $serviceAccount['client_email'],
            'sub'   => trim($subjectEmail),
            'scope' => $scopeStr,
            'aud'   => self::TOKEN_URL,
            'iat'   => $iat,
            'exp'   => $iat + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header . '.' . $claims;
        $key = openssl_pkey_get_private($serviceAccount['private_key']);
        if ($key === false) {
            throw new RuntimeException('Service Account private_key could not be loaded by OpenSSL.');
        }
        $signature = '';
        if (!openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign Google Service Account JWT assertion.');
        }
        return $signingInput . '.' . self::base64UrlEncode($signature);
    }

    /**
     * Default hardened HTTPS transport (TLS verified, no redirects, no proxy, 4 MB cap).
     *
     * @return Closure(string, string, list<string>, ?string): array{0: int, 1: string}
     */
    public static function defaultTransport(): Closure
    {
        return static function (string $method, string $url, array $headers, ?string $body): array {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('Failed to initialize HTTP client.');
            }
            $resp = '';
            $maxBytes = 4 * 1024 * 1024;
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY          => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$resp, $maxBytes): int {
                    if (strlen($resp) + strlen($chunk) > $maxBytes) {
                        return 0;
                    }
                    $resp .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($ok === false) {
                throw new RuntimeException('Google API request failed.');
            }
            return [$status, $resp];
        };
    }

    /**
     * Exchanges configured credentials (Service Account JWT or OAuth2 Refresh Token) for a Google access token.
     *
     * @param array<string, mixed> $cfg
     * @param list<string> $scopes
     */
    public static function obtainAccessToken(
        array $cfg,
        array $scopes,
        ?Closure $http = null,
        ?string $tokenUrlOverride = null,
        ?int $now = null
    ): string {
        $authMode = strtolower(trim((string) ($cfg['auth_mode'] ?? 'service_account')));
        if ($tokenUrlOverride !== null) {
            self::validateTokenUrl($tokenUrlOverride);
        }
        $transport = $http ?? self::defaultTransport();

        if ($authMode === 'oauth_refresh') {
            $clientId = trim((string) ($cfg['oauth_client_id'] ?? ''));
            $clientSecret = (string) ($cfg['oauth_client_secret'] ?? '');
            $refreshToken = trim((string) ($cfg['oauth_refresh_token'] ?? ''));
            if ($clientId === '' || strlen($clientId) > 256 || preg_match('/[\x00-\x1F\x7F]/', $clientId)) {
                throw new RuntimeException('Enter a valid Google OAuth2 Client ID.');
            }
            if ($clientSecret === '') {
                throw new RuntimeException('Configure the Google OAuth2 Client secret first.');
            }
            if ($refreshToken === '' || preg_match('/[\x00-\x1F\x7F]/', $refreshToken)) {
                throw new RuntimeException('Configure the Google OAuth2 Refresh token first.');
            }
            $tokenUrl = self::validateTokenUrl($tokenUrlOverride ?? self::TOKEN_URL);
            $formBody = http_build_query([
                'client_id'     => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type'    => 'refresh_token',
            ], '', '&', PHP_QUERY_RFC3986);
        } elseif ($authMode === 'service_account') {
            $sa = self::parseServiceAccountJson((string) ($cfg['service_account_json'] ?? ''));
            $subject = trim((string) ($cfg['impersonate_email'] ?? ''));
            $jwt = self::buildServiceAccountJwt($sa, $subject, $scopes, $now);
            $tokenUrl = self::validateTokenUrl($tokenUrlOverride ?? $sa['token_uri']);
            $formBody = http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ], '', '&', PHP_QUERY_RFC3986);
        } else {
            throw new RuntimeException('Unsupported Google Workspace authentication mode.');
        }

        [$code, $resp] = $transport(
            'POST',
            $tokenUrl,
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            $formBody
        );
        $json = json_decode($resp, true);
        if ($code < 200 || $code >= 300 || !is_array($json) || !is_string($json['access_token'] ?? null) || $json['access_token'] === '') {
            $errCode = is_array($json) ? (string) ($json['error'] ?? '') : '';
            throw new RuntimeException('Google OAuth2 token exchange failed' . ($errCode !== '' ? " ({$errCode})" : '') . '.');
        }
        $token = $json['access_token'];
        if (preg_match('/[\r\n\0]/', $token) === 1) {
            throw new RuntimeException('Google OAuth2 returned an invalid access token.');
        }
        return $token;
    }

    /**
     * Queries Google Calendar FreeBusy API for a list of user emails (batched in groups of 50).
     * Uses a [now - 24h, now + 24h] window so all-day events (>= 23h) remain unclipped and detectable.
     *
     * @param array<string, mixed> $cfg
     * @param list<string> $emails
     * @return array<string, array{busy: list<array{start: string, end: string}>, errors: list<string>}>
     */
    public static function fetchFreeBusyLocal(
        array $cfg,
        array $emails,
        ?int $now = null,
        ?Closure $http = null,
        ?string $tokenUrlOverride = null,
        ?string $freeBusyUrlOverride = null
    ): array {
        if ($tokenUrlOverride !== null) {
            self::validateTokenUrl($tokenUrlOverride);
        }
        $freeBusyUrl = self::validateFreeBusyUrl($freeBusyUrlOverride ?? self::FREEBUSY_URL);

        $cleanEmails = [];
        foreach ($emails as $email) {
            $e = strtolower(trim($email));
            if (self::validEmail($e)) {
                $cleanEmails[$e] = $e;
            }
        }
        if ($cleanEmails === []) {
            return [];
        }

        $nowTs = $now ?? time();
        $accessToken = self::obtainAccessToken($cfg, [self::SCOPE_CALENDAR], $http, $tokenUrlOverride, $nowTs);
        $transport = $http ?? self::defaultTransport();

        $timeMin = gmdate('Y-m-d\TH:i:s\Z', $nowTs - 86400);
        $timeMax = gmdate('Y-m-d\TH:i:s\Z', $nowTs + 86400);

        $out = [];
        foreach (array_chunk(array_values($cleanEmails), self::FREEBUSY_BATCH_SIZE) as $batch) {
            $payload = json_encode([
                'timeMin' => $timeMin,
                'timeMax' => $timeMax,
                'items'   => array_map(static fn (string $id): array => ['id' => $id], $batch),
            ], JSON_THROW_ON_ERROR);

            [$code, $resp] = $transport(
                'POST',
                $freeBusyUrl,
                [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                $payload
            );
            $json = json_decode($resp, true);
            if ($code < 200 || $code >= 300 || !is_array($json) || !is_array($json['calendars'] ?? null)) {
                $errMsg = is_array($json) ? (string) ($json['error']['message'] ?? $json['error']['status'] ?? '') : '';
                throw new RuntimeException('Google Calendar FreeBusy read failed (HTTP ' . $code . ($errMsg !== '' ? ', ' . mb_substr($errMsg, 0, 120) : '') . ').');
            }

            foreach ($json['calendars'] as $calId => $calData) {
                if (!is_string($calId) || !is_array($calData)) {
                    continue;
                }
                $key = strtolower(trim($calId));
                $busy = [];
                foreach (is_array($calData['busy'] ?? null) ? $calData['busy'] : [] as $slot) {
                    if (is_array($slot) && is_string($slot['start'] ?? null) && is_string($slot['end'] ?? null)) {
                        $busy[] = ['start' => $slot['start'], 'end' => $slot['end']];
                    }
                }
                $errors = [];
                foreach (is_array($calData['errors'] ?? null) ? $calData['errors'] : [] as $err) {
                    if (is_array($err) && is_string($err['reason'] ?? null)) {
                        $errors[] = $err['reason'];
                    }
                }
                $out[$key] = ['busy' => $busy, 'errors' => $errors];
            }
        }
        return $out;
    }

    /**
     * Checks whether the minimum credentials for the selected auth_mode are present.
     *
     * @param array<string, mixed> $cfg
     */
    public static function isConfigured(array $cfg): bool
    {
        $authMode = strtolower(trim((string) ($cfg['auth_mode'] ?? 'service_account')));
        if ($authMode === 'oauth_refresh') {
            return trim((string) ($cfg['oauth_client_id'] ?? '')) !== ''
                && (string) ($cfg['oauth_client_secret'] ?? '') !== ''
                && trim((string) ($cfg['oauth_refresh_token'] ?? '')) !== '';
        }
        return trim((string) ($cfg['service_account_json'] ?? '')) !== ''
            && self::validEmail((string) ($cfg['impersonate_email'] ?? ''));
    }
}
