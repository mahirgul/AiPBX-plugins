<?php

declare(strict_types=1);

/**
 * Synchronizes contacts from a Microsoft 365 / Outlook mailbox into the AiPBX
 * shared phonebook (phonebook_contacts, source "outlook-sync"). Rows belonging
 * to other sources are never modified.
 */
final class OutlookSync
{
    public const SOURCE = 'outlook-sync';
    public const APPROVAL_SECONDS = 900;
    public const FIELDS = ['display_name', 'first_name', 'last_name', 'company', 'phone_work', 'phone_mobile', 'phone_other', 'email'];
    private const LIMITS = [
        'display_name' => 150,
        'first_name'   => 80,
        'last_name'    => 80,
        'company'      => 120,
        'phone_work'   => 40,
        'phone_mobile' => 40,
        'phone_other'  => 40,
        'email'        => 191,
    ];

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
        if (!is_string($value)) {
            return '';
        }
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
        return mb_substr($clean, 0, $max);
    }

    private static function cleanPhone(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
        $clean = trim(preg_replace('/[^0-9+*# ]/', '', $clean) ?? '');
        return mb_substr($clean, 0, self::LIMITS['phone_work']);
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
     * Computes insert/update/delete diffs so phonebook_contacts matches $incoming.
     *
     * @param array<string, array<string, mixed>> $existing external_id => row (with id)
     * @param array<string, array<string, string>> $incoming external_id => row
     * @return array{insert: list<array<string, mixed>>, update: list<array<string, mixed>>, delete: list<int>}
     */
    public static function plan(array $existing, array $incoming): array
    {
        $plan = ['insert' => [], 'update' => [], 'delete' => []];
        foreach ($incoming as $ext => $row) {
            $old = $existing[$ext] ?? null;
            if ($old === null) {
                $plan['insert'][] = $row;
                continue;
            }
            foreach (self::FIELDS as $f) {
                if ((string) ($old[$f] ?? '') !== $row[$f]) {
                    $plan['update'][] = $row + ['id' => (int) $old['id']];
                    break;
                }
            }
        }
        foreach ($existing as $ext => $old) {
            if (!isset($incoming[(string) $ext])) {
                $plan['delete'][] = (int) $old['id'];
            }
        }
        return $plan;
    }

    /** @return array{insert: int, update: int, delete: int} */
    public static function apply(PDO $db, array $plan): array
    {
        $cols = self::FIELDS;
        $ins = $db->prepare('INSERT INTO phonebook_contacts (source, external_id, ' . implode(', ', $cols) . ') VALUES (?, ?'
            . str_repeat(', ?', count($cols)) . ')');
        $upd = $db->prepare('UPDATE phonebook_contacts SET ' . implode(', ', array_map(static fn (string $c): string => "$c = ?", $cols))
            . ' WHERE id = ? AND source = ?');
        $del = $db->prepare('DELETE FROM phonebook_contacts WHERE id = ? AND source = ?');
        $db->beginTransaction();
        try {
            // Delete before insert so case-only external_id changes do not violate MySQL's UNIQUE(source, external_id).
            foreach ($plan['delete'] as $id) {
                $del->execute([$id, self::SOURCE]);
            }
            foreach ($plan['update'] as $r) {
                $upd->execute([...array_map(static fn (string $c): string => (string) $r[$c], $cols), $r['id'], self::SOURCE]);
            }
            foreach ($plan['insert'] as $r) {
                $ins->execute([self::SOURCE, $r['external_id'], ...array_map(static fn (string $c): string => (string) $r[$c], $cols)]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return ['insert' => count($plan['insert']), 'update' => count($plan['update']), 'delete' => count($plan['delete'])];
    }

    /** @return array<string, array<string, mixed>> external_id => row */
    public static function existing(PDO $db): array
    {
        $st = $db->prepare('SELECT id, external_id, ' . implode(', ', self::FIELDS) . ' FROM phonebook_contacts WHERE source = ?');
        $st->execute([self::SOURCE]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['external_id']] = $r;
        }
        return $out;
    }

    /**
     * Fetches Microsoft 365 mailbox contacts; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('outlook-sync')
        ) {
            $res = PluginManager::callServiceHook('outlook-sync', 'graphFetch', [
                'config'  => $cfg,
                'max'     => $max,
                'preview' => $preview,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'Microsoft Graph contact read failed.'));
            }
            return is_array($res['rows'] ?? null) ? $res['rows'] : [];
        }
        return self::fetchLocal($cfg, $max, $preview);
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

        $transport = $http ?? static function (string $method, string $url, array $headers, ?string $body): array {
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
                throw new RuntimeException('Microsoft Graph request failed.');
            }
            return [$status, $resp];
        };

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
     * Binds approval to the exact diff plan shown to the administrator.
     *
     * @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool}
     */
    public static function reviewPlan(array $plan, array $existing, int $found, string $source, ?string $previousSource): array
    {
        usort($plan['insert'], static fn (array $a, array $b): int => strcmp($a['external_id'], $b['external_id']));
        usort($plan['update'], static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        sort($plan['delete'], SORT_NUMERIC);
        $deletions = count($plan['delete']);
        $sourceChanged = $previousSource !== null && $previousSource !== $source && $existing !== [];
        $bulkDelete = $deletions >= 50 || ($deletions >= 2 && $deletions * 5 >= count($existing));
        $names = array_column($existing, 'display_name', 'id');
        return [
            'approval'          => hash('sha256', json_encode([$source, count($existing), $found, $plan], JSON_THROW_ON_ERROR)),
            'requires_approval' => $sourceChanged || $bulkDelete || ($previousSource === null && $deletions > 0),
            'found'             => $found,
            'insert'            => count($plan['insert']),
            'update'            => count($plan['update']),
            'delete'            => $deletions,
            'examples'          => array_map(static fn (int $id): string => (string) ($names[$id] ?? ''), array_slice($plan['delete'], 0, 10)),
            'source_changed'    => $sourceChanged,
        ];
    }

    /** Reconciles a snapshot returned by fetch(). */
    public static function reconcile(PDO $db, array $incoming, string $source, ?string $previousSource, ?string $approval, bool $preview): array
    {
        $existing = self::existing($db);
        if ($incoming === [] && $existing !== []) {
            throw new RuntimeException('The mailbox returned no contacts with phone numbers; the phonebook was left as it is.');
        }
        $plan = self::plan($existing, $incoming);
        $review = self::reviewPlan($plan, $existing, count($incoming), $source, $previousSource);
        $approved = $approval !== null && hash_equals($review['approval'], $approval);
        if ($preview || ($approval !== null && !$approved) || ($review['requires_approval'] && !$approved)) {
            return ['preview' => true] + $review;
        }
        return self::apply($db, $plan) + ['found' => count($incoming), 'source_fingerprint' => $source];
    }
}
