<?php

declare(strict_types=1);

/**
 * Reads people from a company LDAP / Active Directory and keeps them in the
 * AiPBX shared phonebook (phonebook_contacts, source "ldap-sync"). The desk
 * phones see them through the core LDAP phonebook; rows of other sources are
 * never touched.
 */
final class LdapSync
{
    public const SOURCE = 'ldap-sync';
    public const APPROVAL_SECONDS = 900;
    public const FIELDS = ['display_name', 'first_name', 'last_name', 'company', 'phone_work', 'phone_mobile', 'phone_other', 'email'];
    private const LIMITS = ['display_name' => 150, 'first_name' => 80, 'last_name' => 80, 'company' => 120,
        'phone_work' => 40, 'phone_mobile' => 40, 'phone_other' => 40, 'email' => 191];

    /** Phonebook field => settings key of the LDAP attribute it is read from. */
    public const MAP = ['display_name' => 'attr_name', 'first_name' => 'attr_first', 'last_name' => 'attr_last',
        'company' => 'attr_company', 'phone_work' => 'attr_work', 'phone_mobile' => 'attr_mobile',
        'phone_other' => 'attr_other', 'email' => 'attr_mail'];

    /** @return array<string, string> phonebook field => lower-case LDAP attribute */
    public static function attributeMap(array $settings): array
    {
        $map = [];
        foreach (self::MAP as $field => $key) {
            $attr = strtolower(trim((string) ($settings[$key] ?? '')));
            if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $attr)) {
                $map[$field] = $attr;
            }
        }
        return $map;
    }

    /** Validated lower-case unique ID attribute, or '' when falling back to DN. */
    public static function idAttribute(array $settings): string
    {
        $attr = strtolower(trim((string) ($settings['attr_id'] ?? '')));
        if ($attr === '') {
            return '';
        }
        if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/', $attr)) {
            throw new InvalidArgumentException('Invalid unique id attribute name.');
        }
        return $attr;
    }

    /**
     * One directory entry (as ldap_get_entries gives it: lower-case keys,
     * 'count' + values, 'dn') to a phonebook row; null when it has no name or
     * no number.
     *
     * @return array<string, string>|null
     */
    public static function rowFromEntry(array $entry, array $map, string $idAttr = ''): ?array
    {
        $first = static function (string $attr) use ($entry): string {
            $v = $entry[$attr] ?? null;
            return is_array($v) ? (string) ($v[0] ?? '') : (is_string($v) ? $v : '');
        };
        $row = [];
        foreach (self::FIELDS as $f) {
            $v = isset($map[$f]) ? $first($map[$f]) : '';
            $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $v) ?? '');
            if (str_starts_with($f, 'phone_')) {
                $v = trim(preg_replace('/[^0-9+*# ]/', '', $v) ?? '');
            }
            $row[$f] = mb_substr($v, 0, self::LIMITS[$f]);
        }
        if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            $row['email'] = '';
        }
        if ($row['display_name'] === '') {
            $row['display_name'] = trim($row['first_name'] . ' ' . $row['last_name']) ?: $row['company'];
        }
        if ($row['display_name'] === '' || ($row['phone_work'] === '' && $row['phone_mobile'] === '' && $row['phone_other'] === '')) {
            return null;
        }
        $id = $idAttr !== '' ? $first($idAttr) : '';
        if ($id !== '' && ($idAttr === 'objectguid' || !mb_check_encoding($id, 'UTF-8'))) {
            $id = bin2hex($id); // objectGUID is binary
        }
        $id = $id !== '' ? $id : strtolower((string) ($entry['dn'] ?? ''));
        if ($id === '') {
            return null;
        }
        $row['external_id'] = mb_substr($id, 0, 191);
        return $row;
    }

    /**
     * What to change so the phonebook holds exactly $incoming.
     *
     * @param array<string, array<string, string>> $existing external_id => row (with id)
     * @param array<string, array<string, string>> $incoming external_id => row
     * @return array{insert: list<array>, update: list<array>, delete: list<int>}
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
        $upd = $db->prepare('UPDATE phonebook_contacts SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols))
            . ' WHERE id = ? AND source = ?');
        $del = $db->prepare('DELETE FROM phonebook_contacts WHERE id = ? AND source = ?');
        $db->beginTransaction();
        try {
            // Delete before insert so case-only external_id changes do not hit
            // MySQL's case-insensitive UNIQUE(source, external_id).
            foreach ($plan['delete'] as $id) {
                $del->execute([$id, self::SOURCE]);
            }
            foreach ($plan['update'] as $r) {
                $upd->execute([...array_map(fn($c) => $r[$c], $cols), $r['id'], self::SOURCE]);
            }
            foreach ($plan['insert'] as $r) {
                $ins->execute([self::SOURCE, $r['external_id'], ...array_map(fn($c) => $r[$c], $cols)]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return ['insert' => count($plan['insert']), 'update' => count($plan['update']), 'delete' => count($plan['delete'])];
    }

    /** @return array<string, array<string, string>> external_id => row */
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

    // ---- the directory ----

    public static function isPrivateLanIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === @inet_pton('fd00:ec2::254')) {
                return false;
            }
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4);
            } else {
                return (ord($packed[0]) & 0xFE) === 0xFC;
            }
        }
        if (strlen($packed) !== 4) {
            return false;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        return $first === 10
            || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }

    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15) . "\x01") {
                return true;
            }
            if ($packed === @inet_pton('fd00:ec2::254')) {
                return true;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return true;
            }
            if ($b0 === 0xFF) {
                return true;
            }
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                || substr($packed, 0, 2) === "\x20\x02"
                || substr($packed, 0, 4) === "\x20\x01\x00\x00") {
                return true;
            }
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $packed = substr($packed, 12, 4);
            } else {
                return false;
            }
        }
        if (strlen($packed) !== 4) {
            return true;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if ($first === 0 || $first === 127) {
            return true;
        }
        if ($first === 100 && ($second & 0xC0) === 64) {
            return true;
        }
        if ($first === 169 && $second === 254) {
            return true;
        }
        if ($first >= 224) {
            return true;
        }
        return false;
    }

    /**
     * Validates directory host, security mode, port, and DNS targets before opening a connection.
     *
     * @return array{host: string, security: string, port: int, skip_cert: bool}
     */
    public static function validateTarget(array $s, ?Closure $resolver = null, bool $resolveDns = true): array
    {
        $rawHost = trim((string) ($s['host'] ?? ''));
        $host = trim($rawHost, '[]');
        if ($host === '' || strlen($host) > 255 || preg_match('/^[A-Za-z0-9.\-:]+$/D', $host) !== 1) {
            throw new RuntimeException('Enter the directory server address.');
        }
        $normHost = strtolower(rtrim($host, '.'));
        if ($normHost === 'localhost' || str_ends_with($normHost, '.localhost')) {
            throw new RuntimeException('Directory server cannot point to localhost.');
        }

        $security = strtolower(trim((string) ($s['security'] ?? 'ldaps')));
        if (!in_array($security, ['ldaps', 'starttls', 'none'], true)) {
            throw new RuntimeException('Invalid LDAP connection security mode.');
        }
        $rawPort = trim((string) ($s['port'] ?? ''));
        if ($rawPort === '') {
            $port = $security === 'ldaps' ? 636 : 389;
        } elseif (ctype_digit($rawPort) && (int) $rawPort >= 1 && (int) $rawPort <= 65535) {
            $port = (int) $rawPort;
        } else {
            throw new RuntimeException('Directory port must be between 1 and 65535.');
        }

        $skipCert = !empty($s['skip_cert_check']);
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIp) {
            if (self::isBlockedIp($host)) {
                throw new RuntimeException('Blocked directory server address.');
            }
            if (($security === 'none' || $skipCert) && !self::isPrivateLanIp($host)) {
                throw new RuntimeException('Unencrypted LDAP or disabled certificate verification is only allowed on private LAN addresses.');
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $normHost) === 1) {
            throw new RuntimeException('Blocked directory server address.');
        } elseif ($resolveDns) {
            if ($resolver !== null) {
                $addresses = array_values(array_unique(array_map('strval', (array) $resolver($host))));
            } else {
                $addresses = [];
                $records = @dns_get_record($host, DNS_A | DNS_AAAA);
                if (is_array($records)) {
                    foreach ($records as $record) {
                        if (isset($record['ip'])) {
                            $addresses[] = (string) $record['ip'];
                        }
                        if (isset($record['ipv6'])) {
                            $addresses[] = (string) $record['ipv6'];
                        }
                    }
                }
                $v4List = @gethostbynamel($host);
                if (is_array($v4List)) {
                    foreach ($v4List as $ip) {
                        $addresses[] = (string) $ip;
                    }
                }
                $addresses = array_values(array_unique($addresses));
            }
            if ($addresses === []) {
                throw new RuntimeException('Directory server host could not be resolved.');
            }
            foreach ($addresses as $ip) {
                if (self::isBlockedIp($ip)) {
                    throw new RuntimeException('Blocked directory server address.');
                }
                if (($security === 'none' || $skipCert) && !self::isPrivateLanIp($ip)) {
                    throw new RuntimeException('Unencrypted LDAP or disabled certificate verification is only allowed on private LAN addresses.');
                }
            }
        }

        $formattedHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        return ['host' => $formattedHost, 'security' => $security, 'port' => $port, 'skip_cert' => $skipCert];
    }

    /** @return \LDAP\Connection */
    public static function connect(array $s)
    {
        if (!function_exists('ldap_connect')) {
            throw new RuntimeException('PHP LDAP support (php-ldap) is not installed on this PBX.');
        }
        $target = self::validateTarget($s);
        $security = $target['security'];
        $dn = trim((string) ($s['bind_dn'] ?? ''));
        $pass = (string) ($s['bind_password'] ?? '');
        if ($dn !== '' && $pass === '') {
            throw new RuntimeException('A bind password is required when Bind DN is set.');
        }
        // Certificate check: on unless turned off for a private LAN test directory.
        $conn = ldap_connect(($security === 'ldaps' ? 'ldaps://' : 'ldap://') . $target['host'] . ':' . $target['port']);
        if (!$conn) {
            throw new RuntimeException('The directory address is not valid.');
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 10);
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, 60);
        try {
            if (in_array($security, ['ldaps', 'starttls'], true)) {
                $verify = !$target['skip_cert'] ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER;
                if (!ldap_set_option($conn, LDAP_OPT_X_TLS_REQUIRE_CERT, $verify)) {
                    throw new RuntimeException('Could not set certificate verification for the directory connection.');
                }
                if (defined('LDAP_OPT_X_TLS_NEWCTX')) {
                    @ldap_set_option($conn, LDAP_OPT_X_TLS_NEWCTX, 0);
                }
            }
            if ($security === 'starttls' && !@ldap_start_tls($conn)) {
                throw new RuntimeException('StartTLS failed: ' . ldap_error($conn));
            }
            if (!@ldap_bind($conn, $dn !== '' ? $dn : null, $dn !== '' ? $pass : null)) {
                throw new RuntimeException('Sign-in to the directory failed: ' . ldap_error($conn));
            }
        } catch (Throwable $e) {
            @ldap_unbind($conn);
            throw $e;
        }
        return $conn;
    }

    /**
     * Every matching entry, read in pages (Active Directory gives 1000 at most per answer).
     * Delegates to the isolated `ldap-sync` systemd service when enabled on the PBX.
     *
     * @return array<string, array<string, string>> external_id => row
     */
    public static function fetch(array $s, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('ldap-sync')
        ) {
            $res = PluginManager::callServiceHook('ldap-sync', 'ldapFetch', [
                'config'  => $s,
                'max'     => $max,
                'preview' => $preview,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'LDAP directory read failed.'));
            }
            return is_array($res['rows'] ?? null) ? $res['rows'] : [];
        }
        return self::fetchLocal($s, $max, $preview);
    }

    /**
     * Direct LDAP/AD connection and paged directory read executed inside the isolated runner.
     *
     * @return array<string, array<string, string>> external_id => row
     */
    public static function fetchLocal(array $s, int $max = 20000, bool $preview = false): array
    {
        $map = self::attributeMap($s);
        $idAttr = self::idAttribute($s);
        $conn = self::connect($s);
        $attrs = array_values(array_unique(array_filter([...array_values($map), $idAttr])));
        $base = (string) ($s['base_dn'] ?? '');
        $filter = trim((string) ($s['filter'] ?? '')) ?: '(objectClass=person)';
        $out = [];
        $cookie = '';
        try {
            do {
                $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 500, 'cookie' => $cookie]]];
                $res = @ldap_search($conn, $base, $filter, $attrs, 0, 0, 0, LDAP_DEREF_NEVER, $controls);
                if ($res === false) {
                    throw new RuntimeException('Search failed: ' . ldap_error($conn));
                }
                $entries = ldap_get_entries($conn, $res);
                for ($i = 0; $i < (int) ($entries['count'] ?? 0); $i++) {
                    $row = self::rowFromEntry($entries[$i], $map, $idAttr);
                    if ($row !== null) {
                        $out[$row['external_id']] = $row;
                    }
                }
                $ctrl = [];
                ldap_parse_result($conn, $res, $code, $mdn, $msg, $refs, $ctrl);
                if ($code !== 0) {
                    // A part of the list (size or time limit): removing the rest would be wrong.
                    throw new RuntimeException('The directory gave only a part of the list (' . ldap_err2str((int) $code)
                        . '). Nothing was changed; raise its limit for this user or narrow the filter.');
                }
                $cookie = (string) ($ctrl[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '');
            } while ($cookie !== '' && count($out) < $max);
            if ($cookie !== '' && !$preview) {
                throw new RuntimeException("The directory has more than {$max} contacts with a number. Nothing was changed; narrow the filter or the search base.");
            }
        } finally {
            @ldap_unbind($conn);
        }
        return $out;
    }

    /** Connection settings the second directory has of its own: `<key>_2`. */
    public const SECOND_KEYS = ['host', 'security', 'port', 'skip_cert_check', 'bind_dn', 'bind_password', 'base_dn', 'filter'];

    /**
     * The directories to read: the first, and the second when it is turned on and has a server.
     * The second has its own connection, user, search base and filter (empty: the first one's)
     * and shares the attribute mapping, as two Active Directory domains of one company do.
     *
     * @return list<array<string, mixed>>
     */
    public static function directories(array $s): array
    {
        $out = [$s];
        if (!empty($s['second_directory']) && trim((string) ($s['host_2'] ?? '')) !== '') {
            $second = $s;
            foreach (self::SECOND_KEYS as $key) {
                $second[$key] = $s[$key . '_2'] ?? '';
            }
            if (trim((string) $second['filter']) === '') {
                $second['filter'] = $s['filter'] ?? '';
            }
            if (trim((string) $second['security']) === '') {
                $second['security'] = 'ldaps';
            }
            $out[] = $second;
        }
        return $out;
    }

    /**
     * The contacts of every directory, as one list.
     *
     * A directory that cannot be read stops the whole read: otherwise its people would look gone
     * and be removed from the phonebook while it is only unreachable. With two directories the
     * error names the server it came from.
     *
     * @param (Closure(array<string, mixed>): array<string, array<string, string>>)|null $fetcher for the tests
     * @return array<string, array<string, string>> external_id => row
     */
    public static function fetchAll(array $s, int $max = 20000, bool $preview = false, ?Closure $fetcher = null): array
    {
        $fetcher ??= static fn(array $directory): array => self::fetch($directory, $max, $preview);
        $directories = self::directories($s);
        $lists = [];
        foreach ($directories as $directory) {
            try {
                $lists[] = $fetcher($directory);
            } catch (Throwable $e) {
                if (count($directories) === 1) {
                    throw $e;
                }
                throw new RuntimeException(trim((string) $directory['host']) . ': ' . $e->getMessage(), 0, $e);
            }
        }
        return self::merge($lists);
    }

    /**
     * Joins the lists of several directories. A person found in an earlier directory is kept
     * as that directory has them: the same id, or the same e-mail address, which is how the
     * same person with an account in two domains shows. Inside one directory nothing is merged.
     *
     * @param list<array<array-key, array<string, string>>> $lists
     * @return array<string, array<string, string>>
     */
    public static function merge(array $lists): array
    {
        $out = [];
        $mails = [];
        foreach ($lists as $rows) {
            $mailsHere = [];
            foreach ($rows as $id => $row) {
                $id = (string) $id;
                $mail = strtolower((string) ($row['email'] ?? ''));
                if (isset($out[$id]) || ($mail !== '' && isset($mails[$mail]))) {
                    continue;
                }
                $out[$id] = $row;
                if ($mail !== '') {
                    $mailsHere[$mail] = true;
                }
            }
            $mails += $mailsHere;
        }
        return $out;
    }

    /** Identifies settings that affect which contacts the directory returns. */
    public static function sourceFingerprint(array $settings): string
    {
        $source = [];
        foreach (['host', 'security', 'port', 'bind_dn', 'base_dn', 'filter'] as $key) {
            $source[$key] = trim((string) ($settings[$key] ?? ''));
        }
        $source['id_attribute'] = self::idAttribute($settings);
        $source['attributes'] = self::attributeMap($settings);
        // Only when there is one, so the fingerprint of a single directory stays as it was.
        $directories = self::directories($settings);
        if (isset($directories[1])) {
            foreach (['host', 'security', 'port', 'bind_dn', 'base_dn', 'filter'] as $key) {
                $source['second'][$key] = trim((string) ($directories[1][$key] ?? ''));
            }
        }
        return hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
    }

    /**
     * Binds approval to the plan shown to the administrator. LDAP paging can
     * return the same entries in a different order between reads.
     *
     * @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool}
     */
    public static function reviewPlan(array $plan, array $existing, int $found, string $source, ?string $previousSource): array
    {
        usort($plan['insert'], static fn(array $a, array $b): int => strcmp($a['external_id'], $b['external_id']));
        usort($plan['update'], static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        sort($plan['delete'], SORT_NUMERIC);
        $deletions = count($plan['delete']);
        $sourceChanged = $previousSource !== null && $previousSource !== $source && $existing !== [];
        $bulkDelete = $deletions >= 50 || ($deletions >= 2 && $deletions * 5 >= count($existing));
        $names = array_column($existing, 'display_name', 'id');
        return [
            'approval' => hash('sha256', json_encode([$source, count($existing), $found, $plan], JSON_THROW_ON_ERROR)),
            'requires_approval' => $sourceChanged || $bulkDelete || ($previousSource === null && $deletions > 0),
            'found' => $found,
            'insert' => count($plan['insert']),
            'update' => count($plan['update']),
            'delete' => $deletions,
            'examples' => array_map(static fn(int $id): string => (string) ($names[$id] ?? ''), array_slice($plan['delete'], 0, 10)),
            'source_changed' => $sourceChanged,
        ];
    }

    /** Reconcile a complete LDAP snapshot supplied by fetch(). */
    public static function reconcile(PDO $db, array $incoming, string $source, ?string $previousSource, ?string $approval, bool $preview): array
    {
        $existing = self::existing($db);
        if ($incoming === [] && $existing !== []) {
            throw new RuntimeException('The directory returned no contacts; the phonebook was left as it is. Check the base DN and the filter.');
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
