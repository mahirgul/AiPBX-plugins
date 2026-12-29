<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';
require_once __DIR__ . '/phonebook-sync.php';

/**
 * Synchronizes contacts from a CardDAV address book (RFC 6352) into the AiPBX
 * shared phonebook (phonebook_contacts, source "carddav-sync"). Rows belonging
 * to other sources are never modified.
 */
final class CardDavSync
{
    public const SOURCE = 'carddav-sync';
    public const APPROVAL_SECONDS = PluginPhonebookSync::APPROVAL_SECONDS;
    public const FIELDS = PluginPhonebookSync::FIELDS;
    private const LIMITS = PluginPhonebookSync::LIMITS;

    public static function isPrivateLanIp(string $ip): bool
    {
        return PluginNetGuard::isPrivateLanIp($ip);
    }

    public static function isBlockedIp(string $ip): bool
    {
        return PluginNetGuard::isBlockedIp($ip);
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
        $normHost = rtrim($host, '.');
        if ($normHost === 'localhost' || str_ends_with($normHost, '.localhost') || $normHost === 'localhost.localdomain') {
            throw new InvalidArgumentException('CardDAV URL cannot point to localhost.');
        }
        if (PluginNetGuard::isLocalhostOrMetadataHost($normHost) || PluginNetGuard::isNonCanonicalIpv4Host($normHost)) {
            throw new InvalidArgumentException('Blocked CardDAV server address.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && self::isBlockedIp($host)) {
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
        return PluginNetGuard::resolveTarget(
            $url,
            $resolver,
            'Blocked CardDAV server address.',
            'CardDAV host could not be resolved.'
        );
    }

    private static function cleanText(mixed $value, int $max): string
    {
        return PluginPhonebookSync::cleanText($value, $max);
    }

    private static function cleanPhone(mixed $value): string
    {
        return PluginPhonebookSync::cleanPhone($value, true);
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
        $xpath = PluginPhonebookSync::loadSafeXml(
            $xml,
            'CardDAV XML must not contain a DOCTYPE or ENTITY declaration.',
            'CardDAV server returned invalid XML.'
        );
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
     * Fetches CardDAV contacts; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @return array<string, array<string, string>>
     */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        return PluginPhonebookSync::fetchViaServiceIfEnforced(
            self::SOURCE,
            'carddavFetch',
            $cfg,
            $max,
            $preview,
            'CardDAV contact read failed.'
        ) ?? self::fetchLocal($cfg, $max, $preview);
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
            $opts = [
                'headers'            => $reqHeaders,
                'body'               => $body,
                'max_bytes'          => 16 * 1024 * 1024,
                'connect_timeout_ms' => 8000,
                'timeout_ms'         => 45000,
                'allow_http'         => true,
                'insecure_tls'       => $insecure,
                'target'             => $target,
            ];
            if ($user !== '') {
                $opts['http_auth'] = CURLAUTH_BASIC | CURLAUTH_DIGEST;
                $opts['userpwd'] = $user . ':' . $pass;
            }
            $res = PluginNetGuard::curlSend($method, $targetUrl, $opts);
            if (!$res['ok']) {
                throw new RuntimeException('CardDAV request failed: ' . ($res['error'] !== '' ? $res['error'] : 'connection error'));
            }
            return [$res['status'], $res['body']];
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
        return PluginPhonebookSync::reviewPlan($plan, $existing, $found, $source, $previousSource);
    }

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
            'The CardDAV address book returned no contacts with phone numbers; the phonebook was left as it is.'
        );
    }
}
