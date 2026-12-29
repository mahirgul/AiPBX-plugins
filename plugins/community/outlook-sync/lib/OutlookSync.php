<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';
require_once __DIR__ . '/phonebook-sync.php';

/**
 * Synchronizes contacts from a Microsoft 365 / Outlook mailbox into the AiPBX
 * shared phonebook (phonebook_contacts, source "outlook-sync"). Rows belonging
 * to other sources are never modified.
 */
final class OutlookSync
{
    public const SOURCE = 'outlook-sync';
    public const APPROVAL_SECONDS = PluginPhonebookSync::APPROVAL_SECONDS;
    public const FIELDS = PluginPhonebookSync::FIELDS;
    private const LIMITS = PluginPhonebookSync::LIMITS;

    public static function validTenantId(string $tenant): bool
    {
        return preg_match('/^[A-Za-z0-9.-]{1,128}$/D', $tenant) === 1 && !str_contains($tenant, '..');
    }

    public static function validUpn(string $upn): bool
    {
        return preg_match('/^[A-Za-z0-9._%+\-@]{3,191}$/D', $upn) === 1 && !str_contains($upn, '..');
    }

    public static function validateTokenUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || (isset($p['port']) && (int) $p['port'] !== 443)
            || strtolower((string) ($p['host'] ?? '')) !== 'login.microsoftonline.com'
            || preg_match('#^/[A-Za-z0-9.-]{1,128}/oauth2/v2\.0/token$#D', (string) ($p['path'] ?? '')) !== 1
            || str_contains((string) ($p['path'] ?? ''), '..')) {
            throw new InvalidArgumentException('Refused non-Microsoft token URL.');
        }
        return $url;
    }

    public static function validateGraphUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https'
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || (isset($p['port']) && (int) $p['port'] !== 443)
            || strtolower((string) ($p['host'] ?? '')) !== 'graph.microsoft.com'
            || preg_match('#^/v1\.0/users/[A-Za-z0-9._%+\-@~]{1,256}/contacts$#D', (string) ($p['path'] ?? '')) !== 1
            || str_contains((string) ($p['path'] ?? ''), '..')) {
            throw new InvalidArgumentException('Refused non-Microsoft Graph contacts URL.');
        }
        return $url;
    }

    private static function cleanText(mixed $value, int $max): string
    {
        return PluginPhonebookSync::cleanText($value, $max);
    }

    private static function cleanPhone(mixed $value): string
    {
        return PluginPhonebookSync::cleanPhone($value);
    }

    /**
     * Converts one Microsoft Graph contact resource to a phonebook row; returns null
     * when the contact lacks an ID, displayable name, or any phone number.
     *
     * @param array<string, mixed> $contact
     * @return array<string, string>|null
     */
    public static function rowFromGraphContact(array $contact): ?array
    {
        $id = self::cleanText($contact['id'] ?? '', 191);
        if ($id === '') {
            return null;
        }
        $first = self::cleanText($contact['givenName'] ?? '', self::LIMITS['first_name']);
        $last = self::cleanText($contact['surname'] ?? '', self::LIMITS['last_name']);
        $company = self::cleanText($contact['companyName'] ?? '', self::LIMITS['company']);
        $display = self::cleanText($contact['displayName'] ?? '', self::LIMITS['display_name']);
        if ($display === '') {
            $display = trim($first . ' ' . $last) ?: $company;
        }

        $work = '';
        foreach (is_array($contact['businessPhones'] ?? null) ? $contact['businessPhones'] : [] as $p) {
            $candidate = self::cleanPhone($p);
            if ($candidate !== '') {
                $work = $candidate;
                break;
            }
        }
        $mobile = self::cleanPhone($contact['mobilePhone'] ?? '');
        $other = '';
        foreach (is_array($contact['homePhones'] ?? null) ? $contact['homePhones'] : [] as $p) {
            $candidate = self::cleanPhone($p);
            if ($candidate !== '') {
                $other = $candidate;
                break;
            }
        }
        if ($display === '' || ($work === '' && $mobile === '' && $other === '')) {
            return null;
        }

        $email = '';
        foreach (is_array($contact['emailAddresses'] ?? null) ? $contact['emailAddresses'] : [] as $addr) {
            if (!is_array($addr)) {
                continue;
            }
            $candidate = self::cleanText($addr['address'] ?? '', self::LIMITS['email']);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $email = $candidate;
                break;
            }
        }

        return [
            'external_id'  => $id,
            'display_name' => mb_substr($display, 0, self::LIMITS['display_name']),
            'first_name'   => $first,
            'last_name'    => $last,
            'company'      => $company,
            'phone_work'   => $work,
            'phone_mobile' => $mobile,
            'phone_other'  => $other,
            'email'        => $email,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $existing
     * @param array<string, array<string, string>> $incoming
     * @return array{insert: list<array<string, mixed>>, update: list<array<string, mixed>>, delete: list<int>}
     */
    public static function plan(array $existing, array $incoming): array
    {
        return PluginPhonebookSync::plan($existing, $incoming);
    }

    /** @return array{insert: int, update: int, delete: int} */
    public static function apply(PDO $db, array $plan): array
    {
        return PluginPhonebookSync::apply($db, self::SOURCE, $plan);
    }

    /** @return array<string, array<string, mixed>> external_id => row */
    public static function existing(PDO $db): array
    {
        return PluginPhonebookSync::existing($db, self::SOURCE);
    }

    /**
     * Fetches Microsoft 365 mailbox contacts; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        return PluginPhonebookSync::fetchViaServiceIfEnforced(
            self::SOURCE,
            'graphFetch',
            $cfg,
            $max,
            $preview,
            'Microsoft Graph contact read failed.'
        ) ?? self::fetchLocal($cfg, $max, $preview);
    }

    /**
     * Executes OAuth2 client_credentials token exchange + paginated Microsoft Graph contact fetch.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetchLocal(
        array $cfg,
        int $max = 20000,
        bool $preview = false,
        ?Closure $http = null,
        ?string $tokenUrlOverride = null,
        ?string $graphUrlOverride = null
    ): array {
        $tenantId = trim((string) ($cfg['tenant_id'] ?? ''));
        $clientId = trim((string) ($cfg['client_id'] ?? ''));
        $clientSecret = (string) ($cfg['client_secret'] ?? '');
        $mailboxUpn = trim((string) ($cfg['mailbox_upn'] ?? ''));

        if ($tokenUrlOverride !== null) {
            self::validateTokenUrl($tokenUrlOverride);
        }
        if ($graphUrlOverride !== null) {
            self::validateGraphUrl($graphUrlOverride);
        }
        if (!self::validTenantId($tenantId)) {
            throw new RuntimeException('Enter a valid Microsoft Entra Tenant ID or domain.');
        }
        if ($clientId === '' || strlen($clientId) > 128 || preg_match('/[\x00-\x1F\x7F]/', $clientId)) {
            throw new RuntimeException('Enter a valid Application (client) ID.');
        }
        if ($clientSecret === '') {
            throw new RuntimeException('Configure the Microsoft Entra client secret first.');
        }
        if (!self::validUpn($mailboxUpn)) {
            throw new RuntimeException('Enter a valid target mailbox UPN or Object ID.');
        }

        $transport = $http ?? PluginNetGuard::httpsTransport('Microsoft Graph request failed.');

        $tokenUrl = self::validateTokenUrl(
            $tokenUrlOverride ?? ('https://login.microsoftonline.com/' . rawurlencode($tenantId) . '/oauth2/v2.0/token')
        );
        $tokenBody = http_build_query([
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'scope'         => 'https://graph.microsoft.com/.default',
            'grant_type'    => 'client_credentials',
        ], '', '&', PHP_QUERY_RFC3986);

        [$tokCode, $tokResp] = $transport('POST', $tokenUrl, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $tokenBody);
        $tokJson = json_decode($tokResp, true);
        if ($tokCode < 200 || $tokCode >= 300 || !is_array($tokJson) || !is_string($tokJson['access_token'] ?? null) || $tokJson['access_token'] === '') {
            $errCode = is_array($tokJson) ? (string) ($tokJson['error'] ?? '') : '';
            throw new RuntimeException('Microsoft OAuth2 token exchange failed' . ($errCode !== '' ? " ({$errCode})" : '') . '.');
        }
        $accessToken = $tokJson['access_token'];
        if (preg_match('/[\r\n\0]/', $accessToken) === 1) {
            throw new RuntimeException('Microsoft OAuth2 returned an invalid access token.');
        }

        $select = 'id,displayName,givenName,surname,companyName,businessPhones,mobilePhone,homePhones,emailAddresses';
        $nextUrl = self::validateGraphUrl(
            $graphUrlOverride ?? ('https://graph.microsoft.com/v1.0/users/' . rawurlencode($mailboxUpn) . '/contacts?'
                . http_build_query(['$select' => $select, '$top' => '250'], '', '&', PHP_QUERY_RFC3986))
        );

        $out = [];
        $seenUrls = [];
        for ($page = 0; $page < 200 && $nextUrl !== ''; $page++) {
            $nextUrl = self::validateGraphUrl($nextUrl);
            if (isset($seenUrls[$nextUrl])) {
                throw new RuntimeException('Microsoft Graph returned a repeating pagination link.');
            }
            $seenUrls[$nextUrl] = true;

            [$code, $resp] = $transport('GET', $nextUrl, ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'], null);
            $json = json_decode($resp, true);
            if ($code < 200 || $code >= 300 || !is_array($json) || !is_array($json['value'] ?? null)) {
                $errCode = is_array($json) ? (string) ($json['error']['code'] ?? '') : '';
                throw new RuntimeException('Microsoft Graph contacts read failed (HTTP ' . $code . ($errCode !== '' ? ', ' . $errCode : '') . ').');
            }
            foreach ($json['value'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $row = self::rowFromGraphContact($entry);
                if ($row !== null) {
                    $out[$row['external_id']] = $row;
                    if (count($out) >= $max) {
                        break;
                    }
                }
            }
            $nextLink = is_string($json['@odata.nextLink'] ?? null) ? $json['@odata.nextLink'] : '';
            if (count($out) >= $max) {
                if ($nextLink !== '' && !$preview) {
                    throw new RuntimeException("The mailbox has more than {$max} contacts with a number. Nothing was changed.");
                }
                break;
            }
            $nextUrl = $nextLink;
        }
        return $out;
    }

    /** Identifies source settings that determine which mailbox contacts belong to this sync. */
    public static function sourceFingerprint(array $cfg): string
    {
        $source = [
            'tenant_id'   => strtolower(trim((string) ($cfg['tenant_id'] ?? ''))),
            'client_id'   => strtolower(trim((string) ($cfg['client_id'] ?? ''))),
            'mailbox_upn' => strtolower(trim((string) ($cfg['mailbox_upn'] ?? ''))),
        ];
        return hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool}
     */
    public static function reviewPlan(array $plan, array $existing, int $found, string $source, ?string $previousSource): array
    {
        return PluginPhonebookSync::reviewPlan($plan, $existing, $found, $source, $previousSource);
    }

    /** Reconciles a snapshot returned by fetch(). */
    public static function reconcile(PDO $db, array $incoming, string $source, ?string $previousSource, ?string $approval, bool $preview): array
    {
        return PluginPhonebookSync::reconcile(
            $db,
            self::SOURCE,
            $incoming,
            $source,
            $previousSource,
            $approval,
            $preview,
            'The mailbox returned no contacts with phone numbers; the phonebook was left as it is.'
        );
    }
}
