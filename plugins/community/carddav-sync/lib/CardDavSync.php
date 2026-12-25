<?php

declare(strict_types=1);

/**
 * Synchronizes contacts from a CardDAV address book (RFC 6352) into the AiPBX
 * shared phonebook (phonebook_contacts, source "carddav-sync"). Rows belonging
 * to other sources are never modified.
 */
final class CardDavSync
{
    public const SOURCE = 'carddav-sync';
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
            // ::/128 (unspecified), ::1/128 (loopback), AWS IPv6 IMDS (fd00:ec2::254)
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15) . "\x01"
                || $packed === @inet_pton('fd00:ec2::254')) {
                return true;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // fe80::/10 (link-local)
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return true;
            }
            // ff00::/8 (multicast)
            if ($b0 === 0xFF) {
                return true;
            }
            // NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16), Teredo (2001:0000::/32)
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
                || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
                || substr($packed, 0, 2) === "\x20\x02"
                || substr($packed, 0, 4) === "\x20\x01\x00\x00") {
                return true;
            }
            // IPv4-mapped (::ffff:0:0/96) or IPv4-compatible (::0.0.0.0/96)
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
        // 0.0.0.0/8 (unspecified), 127.0.0.0/8 (loopback)
        if ($first === 0 || $first === 127) {
            return true;
        }
        // 100.64.0.0/10 (CGNAT, includes Alibaba Cloud IMDS 100.100.100.200)
        if ($first === 100 && ($second & 0xC0) === 64) {
            return true;
        }
        // 169.254.0.0/16 (link-local / cloud metadata IMDS)
        if ($first === 169 && $second === 254) {
            return true;
        }
        // 224.0.0.0/4 (multicast) and 240.0.0.0/4 (reserved/broadcast)
        if ($first >= 224) {
            return true;
        }
        return false;
    }

    public static function validateUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            throw new InvalidArgumentException('Enter a valid CardDAV address book URL.');
        }
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (!is_array($p) || ($scheme !== 'https' && $scheme !== 'http')
            || $host === '' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || str_contains((string) ($p['path'] ?? ''), '..')) {
            throw new InvalidArgumentException('CardDAV URL must be an http(s) URL without embedded credentials.');
        }
        if (isset($p['port']) && ((int) $p['port'] < 1 || (int) $p['port'] > 65535)) {
            throw new InvalidArgumentException('CardDAV URL contains an invalid port.');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new InvalidArgumentException('CardDAV URL cannot point to localhost.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                throw new InvalidArgumentException('Blocked CardDAV server address.');
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $host)) {
            throw new InvalidArgumentException('Blocked CardDAV server address.');
        }
        return $url;
    }

    /**
     * Resolves and validates the target host against the SSRF blocklist so cURL
     * can pin the verified IP via CURLOPT_RESOLVE.
     *
     * @return array{host: string, port: int, ip: string, is_ip: bool}
     */
    public static function resolveSafeTarget(string $url, ?Closure $resolver = null): array
    {
        $url = self::validateUrl($url);
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? 'https'));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIpLiteral) {
            if (self::isBlockedIp($host)) {
                throw new RuntimeException('Blocked CardDAV server address.');
            }
            return ['host' => $host, 'port' => $port, 'ip' => $host, 'is_ip' => true];
        }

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
            throw new RuntimeException('CardDAV host could not be resolved.');
        }
        foreach ($addresses as $ip) {
            if (self::isBlockedIp($ip)) {
                throw new RuntimeException('Blocked CardDAV server address.');
            }
        }
        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0], 'is_ip' => false];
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
        $value = preg_replace('/^tel:/i', '', trim($value)) ?? '';
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
        $clean = trim(preg_replace('/[^0-9+*# ]/', '', $clean) ?? '');
        return mb_substr($clean, 0, self::LIMITS['phone_work']);
    }

    private static function unescapeVcard(string $value): string
    {
        return preg_replace_callback(
            '/\\\\([nN,;\\\\])/',
            static fn (array $m): string => match ($m[1]) {
                'n', 'N' => ' ',
                default  => $m[1],
            },
            $value
        ) ?? $value;
    }

    private static function ensureUtf8(string $value, string $charset = ''): string
    {
        $charset = trim($charset, " \t\"'");
        if ($charset !== '' && !in_array(strtoupper($charset), ['UTF-8', 'UTF8'], true)) {
            try {
                $converted = mb_convert_encoding($value, 'UTF-8', $charset);
                if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
                    return $converted;
                }
            } catch (ValueError) {
                // Unsupported charset name; fall through to UTF-8 check / fallback.
            }
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $detected = mb_detect_encoding($value, ['UTF-8', 'Windows-1252', 'ISO-8859-1', 'Windows-1254', 'ISO-8859-9'], true);
            try {
                $converted = mb_convert_encoding($value, 'UTF-8', $detected !== false ? $detected : 'ISO-8859-1');
                if (is_string($converted)) {
                    return $converted;
                }
            } catch (ValueError) {
                // Last-resort fallback
            }
        }
        return $value;
    }

    /**
     * Parses a single vCard (3.0 / 4.0) payload into a phonebook row, or null
     * when the card has no displayable name or no phone numbers.
     *
     * @return array<string, string>|null
     */
    public static function rowFromVcard(string $vcard, string $fallbackId = ''): ?array
    {
        // Unfold RFC 6350/2426 folded lines (CRLF/LF followed by a single space or tab).
        $normalized = str_replace("\r\n", "\n", $vcard);
        $normalized = str_replace("\r", "\n", $normalized);
        $unfolded = preg_replace("/\n[ \t]/", '', $normalized) ?? $normalized;

        $uid = '';
        $fn = '';
        $first = '';
        $last = '';
        $company = '';
        $work = '';
        $mobile = '';
        $other = '';
        $email = '';

        foreach (explode("\n", $unfolded) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$left, $rawVal] = explode(':', $line, 2);
            $parts = explode(';', $left);
            $prop = strtoupper(trim((string) array_shift($parts)));
            // Strip vCard group prefix (e.g. item1.TEL -> TEL).
            if (str_contains($prop, '.')) {
                $prop = substr($prop, strrpos($prop, '.') + 1);
            }
            $paramsRaw = strtoupper(implode(';', $parts));
            $charset = '';
            if (preg_match('/(?:^|;)CHARSET=([^;]+)/', $paramsRaw, $cm)) {
                $charset = trim($cm[1], " \t\"'");
            }
            if (str_contains($paramsRaw, 'ENCODING=QUOTED-PRINTABLE') || preg_match('/(?:^|;)QUOTED-PRINTABLE(?:;|$)/', $paramsRaw)) {
                $rawVal = quoted_printable_decode($rawVal);
            }
            $rawVal = self::ensureUtf8($rawVal, $charset);

            switch ($prop) {
                case 'UID':
                    $uid = self::cleanText(self::unescapeVcard($rawVal), 191);
                    break;
                case 'FN':
                    if ($fn === '') {
                        $fn = self::cleanText(self::unescapeVcard($rawVal), self::LIMITS['display_name']);
                    }
                    break;
                case 'N':
                    // N:Last;First;Additional;Prefix;Suffix
                    $nParts = preg_split('/(?<!\\\\)(?:\\\\\\\\)*\K;/', $rawVal) ?: [$rawVal];
                    if ($last === '' && isset($nParts[0])) {
                        $last = self::cleanText(self::unescapeVcard($nParts[0]), self::LIMITS['last_name']);
                    }
                    if ($first === '' && isset($nParts[1])) {
                        $first = self::cleanText(self::unescapeVcard($nParts[1]), self::LIMITS['first_name']);
                    }
                    break;
                case 'ORG':
                    if ($company === '') {
                        $orgParts = preg_split('/(?<!\\\\)(?:\\\\\\\\)*\K;/', $rawVal) ?: [$rawVal];
                        $company = self::cleanText(self::unescapeVcard($orgParts[0] ?? ''), self::LIMITS['company']);
                    }
                    break;
                case 'TEL':
                    if (str_contains($paramsRaw, 'FAX')) {
                        break;
                    }
                    $num = self::cleanPhone(self::unescapeVcard($rawVal));
                    if ($num === '') {
                        break;
                    }
                    if (str_contains($paramsRaw, 'CELL') || str_contains($paramsRaw, 'MOBILE')) {
                        if ($mobile === '') {
                            $mobile = $num;
                        } elseif ($other === '') {
                            $other = $num;
                        }
                    } elseif (str_contains($paramsRaw, 'WORK')) {
                        if ($work === '') {
                            $work = $num;
                        } elseif ($other === '') {
                            $other = $num;
                        }
                    } elseif (str_contains($paramsRaw, 'HOME')) {
                        if ($other === '') {
                            $other = $num;
                        } elseif ($work === '') {
                            $work = $num;
                        }
                    } else {
                        if ($work === '') {
                            $work = $num;
                        } elseif ($mobile === '') {
                            $mobile = $num;
                        } elseif ($other === '') {
                            $other = $num;
                        }
                    }
                    break;
                case 'EMAIL':
                    if ($email === '') {
                        $cand = self::cleanText(self::unescapeVcard($rawVal), self::LIMITS['email']);
                        if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                            $email = $cand;
                        }
                    }
                    break;
            }
        }

        $display = $fn !== '' ? $fn : (trim($first . ' ' . $last) ?: $company);
        if ($display === '' || ($work === '' && $mobile === '' && $other === '')) {
            return null;
        }
        $extId = $uid !== '' ? $uid : self::cleanText($fallbackId, 191);
        if ($extId === '') {
            $extId = 'vcard-' . hash('sha256', $display . '|' . $work . '|' . $mobile . '|' . $other);
        }

        return [
            'external_id'  => mb_substr($extId, 0, 191),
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
     * Parses a CardDAV WebDAV multistatus XML response containing <address-data> vCards.
     *
     * @return array<string, array<string, string>>
     */
    public static function parseMultistatusXml(string $xml, int $max = 20000, bool $throwOnTruncate = false): array
    {
        if (trim($xml) === '') {
            return [];
        }
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new RuntimeException('CardDAV XML must not contain a DOCTYPE or ENTITY declaration.');
        }
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new RuntimeException('CardDAV server returned invalid XML.');
        }
        if ($dom->doctype !== null) {
            throw new RuntimeException('CardDAV XML must not contain a DOCTYPE declaration.');
        }

        $xpath = new DOMXPath($dom);
        $responses = $xpath->query('//*[local-name()="response"]');
        if ($responses === false) {
            return [];
        }

        $out = [];
        foreach ($responses as $respNode) {
            $hrefNodes = $xpath->query('.//*[local-name()="href"]', $respNode);
            $href = ($hrefNodes && $hrefNodes->length > 0) ? trim((string) $hrefNodes->item(0)->textContent) : '';
            $dataNodes = $xpath->query('.//*[local-name()="address-data"]', $respNode);
            if (!$dataNodes || $dataNodes->length === 0) {
                continue;
            }
            $vcard = (string) $dataNodes->item(0)->textContent;
            $row = self::rowFromVcard($vcard, $href);
            if ($row !== null) {
                if (!isset($out[$row['external_id']]) && count($out) >= $max) {
                    if ($throwOnTruncate) {
                        throw new RuntimeException("The CardDAV address book has more than {$max} contacts with a number. Nothing was changed.");
                    }
                    break;
                }
                $out[$row['external_id']] = $row;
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
     * Fetches CardDAV contacts; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('carddav-sync')
        ) {
            $res = PluginManager::callServiceHook('carddav-sync', 'carddavFetch', [
                'config'  => $cfg,
                'max'     => $max,
                'preview' => $preview,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'CardDAV contact read failed.'));
            }
            return is_array($res['rows'] ?? null) ? $res['rows'] : [];
        }
        return self::fetchLocal($cfg, $max, $preview);
    }

    /**
     * Executes CardDAV REPORT addressbook-query against the configured address book URL.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetchLocal(array $cfg, int $max = 20000, bool $preview = false, ?Closure $http = null): array
    {
        $url = self::validateUrl((string) ($cfg['addressbook_url'] ?? ''));
        $username = trim((string) ($cfg['username'] ?? ''));
        $password = (string) ($cfg['password'] ?? '');
        $skipVerify = (string) ($cfg['skip_cert_check'] ?? '0') === '1';

        $reportBody = '<?xml version="1.0" encoding="utf-8"?>'
            . '<C:addressbook-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav">'
            . '<D:prop><D:getetag/><C:address-data/></D:prop>'
            . '</C:addressbook-query>';

        $headers = [
            'Depth: 1',
            'Content-Type: application/xml; charset=utf-8',
            'Accept: application/xml, text/xml',
        ];

        $transport = $http ?? static function (string $method, string $targetUrl, array $reqHeaders, string $body, string $user, string $pass, bool $insecure): array {
            $target = self::resolveSafeTarget($targetUrl);
            $scheme = strtolower((string) (parse_url($targetUrl, PHP_URL_SCHEME) ?? 'https'));
            if (($scheme === 'http' || $insecure) && !self::isPrivateLanIp($target['ip'])) {
                throw new RuntimeException('Plain HTTP or disabled TLS verification for CardDAV is only allowed on private LAN servers.');
            }
            $ch = curl_init($targetUrl);
            if ($ch === false) {
                throw new RuntimeException('Failed to initialize HTTP client.');
            }
            $resp = '';
            $maxBytes = 16 * 1024 * 1024;
            $curlOpts = [
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_HTTPHEADER     => $reqHeaders,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY          => '',
                CURLOPT_SSL_VERIFYPEER => !$insecure,
                CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$resp, $maxBytes): int {
                    if (strlen($resp) + strlen($chunk) > $maxBytes) {
                        return 0;
                    }
                    $resp .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (!$target['is_ip']) {
                $pinnedIp = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
                $curlOpts[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . $pinnedIp];
            }
            curl_setopt_array($ch, $curlOpts);
            if ($user !== '') {
                curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC | CURLAUTH_DIGEST);
                curl_setopt($ch, CURLOPT_USERPWD, $user . ':' . $pass);
            }
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            if ($ok === false) {
                throw new RuntimeException('CardDAV request failed: ' . ($err !== '' ? $err : 'connection error'));
            }
            return [$status, $resp];
        };

        [$code, $resp] = $transport('REPORT', $url, $headers, $reportBody, $username, $password, $skipVerify);
        if ($code === 401 || $code === 403) {
            throw new RuntimeException('CardDAV authentication failed (HTTP ' . $code . '). Check username and password.');
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('CardDAV REPORT failed (HTTP ' . $code . '). Verify the address book URL.');
        }

        return self::parseMultistatusXml($resp, $max, !$preview);
    }

    public static function sourceFingerprint(array $cfg): string
    {
        $source = [
            'addressbook_url' => strtolower(trim((string) ($cfg['addressbook_url'] ?? ''))),
            'username'        => strtolower(trim((string) ($cfg['username'] ?? ''))),
        ];
        return hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
    }

    /** @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool} */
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

    public static function reconcile(PDO $db, array $incoming, string $source, ?string $previousSource, ?string $approval, bool $preview): array
    {
        $existing = self::existing($db);
        if ($incoming === [] && $existing !== []) {
            throw new RuntimeException('The CardDAV address book returned no contacts with phone numbers; the phonebook was left as it is.');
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
