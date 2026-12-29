<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';
require_once __DIR__ . '/phonebook-sync.php';

/**
 * Reads people from a company LDAP / Active Directory and keeps them in the
 * AiPBX shared phonebook (phonebook_contacts, source "ldap-sync"). The desk
 * phones see them through the core LDAP phonebook; rows of other sources are
 * never touched.
 */
final class LdapSync
{
    public const SOURCE = 'ldap-sync';
    public const APPROVAL_SECONDS = PluginPhonebookSync::APPROVAL_SECONDS;
    public const FIELDS = PluginPhonebookSync::FIELDS;
    private const LIMITS = PluginPhonebookSync::LIMITS;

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
     * @param array<string, array<string, string>> $existing
     * @param array<string, array<string, string>> $incoming
     * @return array{insert: list<array>, update: list<array>, delete: list<int>}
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

    /** @return array<string, array<string, string>> external_id => row */
    public static function existing(PDO $db): array
    {
        return PluginPhonebookSync::existing($db, self::SOURCE);
    }

    // ---- the directory ----

    public static function isPrivateLanIp(string $ip): bool
    {
        return PluginNetGuard::isPrivateLanIp($ip);
    }

    public static function isBlockedIp(string $ip): bool
    {
        return PluginNetGuard::isBlockedIp($ip);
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
        if ($normHost === 'localhost' || str_ends_with($normHost, '.localhost') || $normHost === 'localhost.localdomain') {
            throw new RuntimeException('Directory server cannot point to localhost.');
        }
        if (PluginNetGuard::isLocalhostOrMetadataHost($normHost)) {
            throw new RuntimeException('Blocked directory server address.');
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
        } elseif (PluginNetGuard::isNonCanonicalIpv4Host($normHost)) {
            throw new RuntimeException('Blocked directory server address.');
        } elseif ($resolveDns) {
            $addresses = PluginNetGuard::resolveHostIps($host, $resolver);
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
        return PluginPhonebookSync::fetchViaServiceIfEnforced(
            self::SOURCE,
            'ldapFetch',
            $s,
            $max,
            $preview,
            'LDAP directory read failed.'
        ) ?? self::fetchLocal($s, $max, $preview);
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
     * @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool}
     */
    public static function reviewPlan(array $plan, array $existing, int $found, string $source, ?string $previousSource): array
    {
        return PluginPhonebookSync::reviewPlan($plan, $existing, $found, $source, $previousSource);
    }

    /** Reconcile a complete LDAP snapshot supplied by fetch(). */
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
            'The directory returned no contacts; the phonebook was left as it is. Check the base DN and the filter.'
        );
    }
}
