<?php

declare(strict_types=1);

require_once __DIR__ . '/GoogleWorkspaceClient.php';

/**
 * Synchronizes contacts from Google Workspace (Directory and/or My Contacts via
 * Google People API) into the AiPBX shared phonebook (`phonebook_contacts`,
 * source "google-workspace"). Rows belonging to other sources are never modified.
 */
final class GoogleWorkspaceContacts
{
    public const SOURCE = 'google-workspace';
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
     * Converts one Google People API Person resource into a phonebook row.
     * Returns null when the person lacks a resourceName, displayable name, or phone number.
     *
     * @param array<string, mixed> $person
     * @return array<string, string>|null
     */
    public static function rowFromGooglePerson(array $person, string $prefix = ''): ?array
    {
        $rawId = self::cleanText($person['resourceName'] ?? '', 180);
        if ($rawId === '') {
            return null;
        }
        $id = mb_substr($prefix !== '' ? ($prefix . ':' . $rawId) : $rawId, 0, 191);

        $first = '';
        $last = '';
        $display = '';
        foreach (is_array($person['names'] ?? null) ? $person['names'] : [] as $name) {
            if (!is_array($name)) {
                continue;
            }
            $d = self::cleanText($name['displayName'] ?? '', self::LIMITS['display_name']);
            $f = self::cleanText($name['givenName'] ?? '', self::LIMITS['first_name']);
            $l = self::cleanText($name['familyName'] ?? '', self::LIMITS['last_name']);
            if ($display === '' && $d !== '') {
                $display = $d;
            }
            if ($first === '' && $f !== '') {
                $first = $f;
            }
            if ($last === '' && $l !== '') {
                $last = $l;
            }
            if (!empty($name['metadata']['primary'])) {
                if ($d !== '') {
                    $display = $d;
                }
                if ($f !== '') {
                    $first = $f;
                }
                if ($l !== '') {
                    $last = $l;
                }
                break;
            }
        }

        $company = '';
        foreach (is_array($person['organizations'] ?? null) ? $person['organizations'] : [] as $org) {
            if (!is_array($org)) {
                continue;
            }
            $c = self::cleanText($org['name'] ?? '', self::LIMITS['company']);
            if ($c !== '') {
                $company = $c;
                if (!empty($org['metadata']['primary']) || !empty($org['current'])) {
                    break;
                }
            }
        }

        if ($display === '') {
            $display = trim($first . ' ' . $last) ?: $company;
        }

        $work = '';
        $mobile = '';
        $other = '';
        foreach (is_array($person['phoneNumbers'] ?? null) ? $person['phoneNumbers'] : [] as $phone) {
            if (!is_array($phone)) {
                continue;
            }
            $num = self::cleanPhone($phone['value'] ?? '');
            if ($num === '') {
                continue;
            }
            $type = strtolower(trim((string) ($phone['type'] ?? '')));
            if (in_array($type, ['mobile', 'cell', 'workmobile', 'work_mobile'], true)) {
                if ($mobile === '') {
                    $mobile = $num;
                } elseif ($other === '') {
                    $other = $num;
                }
            } elseif (in_array($type, ['work', 'office', 'main', 'company', 'workfax'], true)) {
                if ($work === '') {
                    $work = $num;
                } elseif ($other === '') {
                    $other = $num;
                }
            } else {
                if ($other === '') {
                    $other = $num;
                } elseif ($work === '') {
                    $work = $num;
                } elseif ($mobile === '') {
                    $mobile = $num;
                }
            }
        }

        if ($display === '' || ($work === '' && $mobile === '' && $other === '')) {
            return null;
        }

        $email = '';
        foreach (is_array($person['emailAddresses'] ?? null) ? $person['emailAddresses'] : [] as $addr) {
            if (!is_array($addr)) {
                continue;
            }
            $candidate = self::cleanText($addr['value'] ?? '', self::LIMITS['email']);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $email = $candidate;
                if (!empty($addr['metadata']['primary'])) {
                    break;
                }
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
     * Fetches Google contacts; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('google-workspace')
        ) {
            $res = PluginManager::callServiceHook('google-workspace', 'googleFetchContacts', [
                'config'  => $cfg,
                'max'     => $max,
                'preview' => $preview,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'Google Workspace contact read failed.'));
            }
            return is_array($res['rows'] ?? null) ? $res['rows'] : [];
        }
        return self::fetchLocal($cfg, $max, $preview);
    }

    /**
     * Executes Google OAuth2 + paginated People API contact reads (Directory and/or My Contacts).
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
        ?string $peopleUrlOverride = null
    ): array {
        if ($tokenUrlOverride !== null) {
            GoogleWorkspaceClient::validateTokenUrl($tokenUrlOverride);
        }
        if ($peopleUrlOverride !== null) {
            GoogleWorkspaceClient::validatePeopleUrl($peopleUrlOverride);
        }

        $scopeMode = strtolower(trim((string) ($cfg['contact_scope'] ?? 'both')));
        if (!in_array($scopeMode, ['both', 'directory', 'personal'], true)) {
            $scopeMode = 'both';
        }

        $scopes = [];
        if ($scopeMode === 'both' || $scopeMode === 'directory') {
            $scopes[] = GoogleWorkspaceClient::SCOPE_DIRECTORY;
        }
        if ($scopeMode === 'both' || $scopeMode === 'personal') {
            $scopes[] = GoogleWorkspaceClient::SCOPE_CONTACTS;
        }

        $accessToken = GoogleWorkspaceClient::obtainAccessToken($cfg, $scopes, $http, $tokenUrlOverride);
        $transport = $http ?? GoogleWorkspaceClient::defaultTransport();

        $out = [];
        $endpoints = [];
        if ($peopleUrlOverride !== null) {
            $isDir = str_contains($peopleUrlOverride, 'listDirectoryPeople');
            $endpoints[] = [
                'base'   => $peopleUrlOverride,
                'key'    => $isDir ? 'people' : 'connections',
                'prefix' => $isDir ? 'dir' : 'con',
                'query'  => [],
            ];
        } else {
            if ($scopeMode === 'both' || $scopeMode === 'directory') {
                $endpoints[] = [
                    'base'   => GoogleWorkspaceClient::PEOPLE_DIRECTORY_URL,
                    'key'    => 'people',
                    'prefix' => 'dir',
                    'query'  => [
                        'readMask' => 'names,emailAddresses,phoneNumbers,organizations',
                        'sources'  => 'DIRECTORY_SOURCE_TYPE_DOMAIN_PROFILE',
                        'pageSize' => '1000',
                    ],
                ];
            }
            if ($scopeMode === 'both' || $scopeMode === 'personal') {
                $endpoints[] = [
                    'base'   => GoogleWorkspaceClient::PEOPLE_CONNECTIONS_URL,
                    'key'    => 'connections',
                    'prefix' => 'con',
                    'query'  => [
                        'personFields' => 'names,emailAddresses,phoneNumbers,organizations',
                        'pageSize'     => '1000',
                    ],
                ];
            }
        }

        foreach ($endpoints as $ep) {
            $pageToken = '';
            $seenTokens = [];
            for ($page = 0; $page < 200; $page++) {
                $query = $ep['query'];
                if ($pageToken !== '') {
                    $query['pageToken'] = $pageToken;
                }
                $sep = str_contains($ep['base'], '?') ? '&' : '?';
                $url = $query !== []
                    ? ($ep['base'] . $sep . http_build_query($query, '', '&', PHP_QUERY_RFC3986))
                    : $ep['base'];
                $url = GoogleWorkspaceClient::validatePeopleUrl($url);

                [$code, $resp] = $transport('GET', $url, ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'], null);
                $json = json_decode($resp, true);
                if ($code < 200 || $code >= 300 || !is_array($json)) {
                    $errMsg = is_array($json) ? (string) ($json['error']['status'] ?? $json['error']['message'] ?? '') : '';
                    throw new RuntimeException('Google People API read failed (HTTP ' . $code . ($errMsg !== '' ? ', ' . mb_substr($errMsg, 0, 120) : '') . ').');
                }

                $entries = is_array($json[$ep['key']] ?? null) ? $json[$ep['key']] : [];
                foreach ($entries as $person) {
                    if (!is_array($person)) {
                        continue;
                    }
                    $row = self::rowFromGooglePerson($person, $ep['prefix']);
                    if ($row !== null) {
                        $out[$row['external_id']] = $row;
                        if (count($out) >= $max) {
                            break;
                        }
                    }
                }

                $nextToken = is_string($json['nextPageToken'] ?? null) ? trim($json['nextPageToken']) : '';
                if (count($out) >= $max) {
                    if ($nextToken !== '' && !$preview) {
                        throw new RuntimeException("Google Workspace returned more than {$max} contacts with a number. Nothing was changed.");
                    }
                    return $out;
                }
                if ($nextToken === '') {
                    break;
                }
                if (isset($seenTokens[$nextToken])) {
                    throw new RuntimeException('Google People API returned a repeating pageToken.');
                }
                $seenTokens[$nextToken] = true;
                $pageToken = $nextToken;
            }
        }

        return $out;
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
            // Delete before insert so case-only external_id changes do not violate MySQL UNIQUE(source, external_id).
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

    /** Identifies source settings that determine which Google contacts belong to this sync. */
    public static function sourceFingerprint(array $cfg): string
    {
        $authMode = strtolower(trim((string) ($cfg['auth_mode'] ?? 'service_account')));
        $saEmail = '';
        if ($authMode === 'service_account') {
            $decoded = json_decode(trim((string) ($cfg['service_account_json'] ?? '')), true);
            if (is_array($decoded) && is_string($decoded['client_email'] ?? null)) {
                $saEmail = strtolower(trim($decoded['client_email']));
            }
        }
        $source = [
            'auth_mode'         => $authMode,
            'sa_email'          => $saEmail,
            'impersonate_email' => strtolower(trim((string) ($cfg['impersonate_email'] ?? ''))),
            'oauth_client_id'   => strtolower(trim((string) ($cfg['oauth_client_id'] ?? ''))),
            'contact_scope'     => strtolower(trim((string) ($cfg['contact_scope'] ?? 'both'))),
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
            throw new RuntimeException('Google Workspace returned no contacts with phone numbers; the phonebook was left as it is.');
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
