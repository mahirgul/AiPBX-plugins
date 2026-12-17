<?php

declare(strict_types=1);

/**
 * Synchronizes contacts from an on-premises Microsoft Exchange server via
 * Exchange Web Services (EWS SOAP FindItem) into the AiPBX shared phonebook
 * (phonebook_contacts, source "exchange-ews-sync"). Rows belonging to other
 * sources are never modified.
 */
final class ExchangeEwsSync
{
    public const SOURCE = 'exchange-ews-sync';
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

    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            // ::/128 (unspecified) and ::1/128 (loopback)
            if ($packed === str_repeat("\x00", 16) || $packed === str_repeat("\x00", 15) . "\x01") {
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
        // 169.254.0.0/16 (link-local / cloud metadata IMDS)
        if ($first === 169 && $second === 254) {
            return true;
        }
        // 100.100.100.200 (Alibaba Cloud IMDS)
        if ($packed === "\x64\x64\x64\xc8") {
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
            throw new InvalidArgumentException('Enter a valid Exchange EWS URL (e.g. https://mail.example.local/EWS/Exchange.asmx).');
        }
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (!is_array($p) || $scheme !== 'https'
            || $host === '' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || str_contains((string) ($p['path'] ?? ''), '..')) {
            throw new InvalidArgumentException('Exchange EWS URL must use https:// without embedded credentials.');
        }
        if (isset($p['port']) && ((int) $p['port'] < 1 || (int) $p['port'] > 65535)) {
            throw new InvalidArgumentException('Exchange EWS URL contains an invalid port.');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new InvalidArgumentException('Exchange EWS URL cannot point to localhost.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                throw new InvalidArgumentException('Blocked Exchange EWS server address.');
            }
        } elseif (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $host)) {
            throw new InvalidArgumentException('Blocked Exchange EWS server address.');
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
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        $port = (int) ($p['port'] ?? 443);

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIpLiteral) {
            if (self::isBlockedIp($host)) {
                throw new RuntimeException('Blocked Exchange EWS server address.');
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
            throw new RuntimeException('Exchange EWS host could not be resolved.');
        }
        foreach ($addresses as $ip) {
            if (self::isBlockedIp($ip)) {
                throw new RuntimeException('Blocked Exchange EWS server address.');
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
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
        $clean = trim(preg_replace('/[^0-9+*# ]/', '', $clean) ?? '');
        return mb_substr($clean, 0, self::LIMITS['phone_work']);
    }

    /** Builds a SOAP FindItem envelope for paginated reading of the Exchange Contacts folder. */
    public static function buildFindItemSoap(int $offset = 0, int $pageSize = 250, string $mailboxEmail = ''): string
    {
        $offset = max(0, $offset);
        $pageSize = max(1, min(500, $pageSize));
        $mailboxXml = '';
        $mailboxEmail = trim($mailboxEmail);
        if ($mailboxEmail !== '') {
            if (!filter_var($mailboxEmail, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Shared / target mailbox must be a valid email address.');
            }
            $mailboxXml = '<t:Mailbox><t:EmailAddress>'
                . htmlspecialchars($mailboxEmail, ENT_XML1, 'UTF-8')
                . '</t:EmailAddress></t:Mailbox>';
        }

        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"'
            . ' xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
            . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
            . '<soap:Header><t:RequestServerVersion Version="Exchange2010_SP2"/></soap:Header>'
            . '<soap:Body>'
            . '<m:FindItem Traversal="Shallow">'
            . '<m:ItemShape>'
            . '<t:BaseShape>IdOnly</t:BaseShape>'
            . '<t:AdditionalProperties>'
            . '<t:FieldURI FieldURI="contacts:DisplayName"/>'
            . '<t:FieldURI FieldURI="contacts:GivenName"/>'
            . '<t:FieldURI FieldURI="contacts:Surname"/>'
            . '<t:FieldURI FieldURI="contacts:CompanyName"/>'
            . '<t:FieldURI FieldURI="contacts:PhoneNumbers"/>'
            . '<t:FieldURI FieldURI="contacts:EmailAddresses"/>'
            . '</t:AdditionalProperties>'
            . '</m:ItemShape>'
            . '<m:IndexedPageItemView MaxEntriesReturned="' . $pageSize . '" Offset="' . $offset . '" BasePoint="Beginning"/>'
            . '<m:ParentFolderIds>'
            . '<t:DistinguishedFolderId Id="contacts">' . $mailboxXml . '</t:DistinguishedFolderId>'
            . '</m:ParentFolderIds>'
            . '</m:FindItem>'
            . '</soap:Body>'
            . '</soap:Envelope>';
    }

    /**
     * Parses one EWS FindItem SOAP XML response.
     *
     * @return array{rows: array<string, array<string, string>>, has_more: bool, next_offset: int}
     */
    public static function parseFindItemResponse(string $xml): array
    {
        if (trim($xml) === '') {
            throw new RuntimeException('Exchange EWS returned an empty response.');
        }
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new RuntimeException('Exchange EWS XML must not contain a DOCTYPE or ENTITY declaration.');
        }
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new RuntimeException('Exchange EWS returned invalid XML.');
        }
        if ($dom->doctype !== null) {
            throw new RuntimeException('Exchange EWS XML must not contain a DOCTYPE declaration.');
        }

        $xpath = new DOMXPath($dom);

        // Surface SOAP faults or EWS ResponseClass="Error" clearly.
        $faults = $xpath->query('//*[local-name()="Fault"]/*[local-name()="faultstring"]');
        if ($faults && $faults->length > 0) {
            throw new RuntimeException('Exchange EWS SOAP fault: ' . self::cleanText($faults->item(0)->textContent, 200));
        }
        $msgNodes = $xpath->query('//*[local-name()="FindItemResponseMessage"]');
        if ($msgNodes && $msgNodes->length > 0) {
            $msgEl = $msgNodes->item(0);
            if ($msgEl instanceof DOMElement && $msgEl->getAttribute('ResponseClass') === 'Error') {
                $errText = $xpath->query('.//*[local-name()="MessageText"]', $msgEl);
                $errCode = $xpath->query('.//*[local-name()="ResponseCode"]', $msgEl);
                $detail = ($errCode && $errCode->length > 0 ? $errCode->item(0)->textContent . ': ' : '')
                    . ($errText && $errText->length > 0 ? $errText->item(0)->textContent : 'Unknown EWS error');
                throw new RuntimeException('Exchange EWS error: ' . self::cleanText($detail, 220));
            }
        }

        $hasMore = false;
        $nextOffset = 0;
        $rootFolders = $xpath->query('//*[local-name()="RootFolder"]');
        if ($rootFolders && $rootFolders->length > 0 && $rootFolders->item(0) instanceof DOMElement) {
            $rf = $rootFolders->item(0);
            $hasMore = strtolower($rf->getAttribute('IncludesLastItemInRange')) === 'false';
            $nextOffset = max(0, (int) $rf->getAttribute('IndexedPagingOffset'));
        }

        $rows = [];
        $contacts = $xpath->query('//*[local-name()="Contact"]');
        if ($contacts !== false) {
            foreach ($contacts as $node) {
                $idNode = $xpath->query('.//*[local-name()="ItemId"]', $node);
                $rawId = ($idNode && $idNode->length > 0 && $idNode->item(0) instanceof DOMElement)
                    ? trim($idNode->item(0)->getAttribute('Id'))
                    : '';
                if ($rawId === '') {
                    continue;
                }
                // EWS ItemId can exceed 191 chars; hash when needed for deterministic UNIQUE(source, external_id).
                $extId = strlen($rawId) <= 191 ? $rawId : ('ews-' . hash('sha256', $rawId));

                $textOf = static function (string $local) use ($xpath, $node): string {
                    $q = $xpath->query('.//*[local-name()="' . $local . '"]', $node);
                    return ($q && $q->length > 0) ? (string) $q->item(0)->textContent : '';
                };

                $first = self::cleanText($textOf('GivenName'), self::LIMITS['first_name']);
                $last = self::cleanText($textOf('Surname'), self::LIMITS['last_name']);
                $company = self::cleanText($textOf('CompanyName'), self::LIMITS['company']);
                $display = self::cleanText($textOf('DisplayName'), self::LIMITS['display_name']);
                if ($display === '') {
                    $display = trim($first . ' ' . $last) ?: $company;
                }

                $work = '';
                $mobile = '';
                $other = '';
                $phoneEntries = $xpath->query('.//*[local-name()="PhoneNumbers"]/*[local-name()="Entry"]', $node);
                if ($phoneEntries !== false) {
                    foreach ($phoneEntries as $pNode) {
                        if (!$pNode instanceof DOMElement) {
                            continue;
                        }
                        $key = $pNode->getAttribute('Key');
                        if (stripos($key, 'Fax') !== false) {
                            continue;
                        }
                        $num = self::cleanPhone($pNode->textContent);
                        if ($num === '') {
                            continue;
                        }
                        if ($key === 'MobilePhone') {
                            if ($mobile === '') {
                                $mobile = $num;
                            }
                        } elseif ($key === 'BusinessPhone' || $key === 'BusinessPhone2' || $key === 'CompanyMainPhone' || $key === 'PrimaryPhone') {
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
                            }
                        }
                    }
                }

                if ($display === '' || ($work === '' && $mobile === '' && $other === '')) {
                    continue;
                }

                $email = '';
                $emailEntries = $xpath->query('.//*[local-name()="EmailAddresses"]/*[local-name()="Entry"]', $node);
                if ($emailEntries !== false) {
                    foreach ($emailEntries as $eNode) {
                        $cand = self::cleanText($eNode->textContent, self::LIMITS['email']);
                        if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                            $email = $cand;
                            break;
                        }
                    }
                }

                $rows[$extId] = [
                    'external_id'  => $extId,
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
        }

        return ['rows' => $rows, 'has_more' => $hasMore, 'next_offset' => $nextOffset];
    }

    /**
     * @param array<string, array<string, mixed>> $existing
     * @param array<string, array<string, string>> $incoming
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

    /** @return array<string, array<string, mixed>> */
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

    /** @return array<string, array<string, string>> */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('exchange-ews-sync')
        ) {
            $res = PluginManager::callServiceHook('exchange-ews-sync', 'ewsFetch', [
                'config'  => $cfg,
                'max'     => $max,
                'preview' => $preview,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'Exchange EWS contact read failed.'));
            }
            return is_array($res['rows'] ?? null) ? $res['rows'] : [];
        }
        return self::fetchLocal($cfg, $max, $preview);
    }

    /** @return array<string, array<string, string>> */
    public static function fetchLocal(array $cfg, int $max = 20000, bool $preview = false, ?Closure $http = null): array
    {
        $url = self::validateUrl((string) ($cfg['ews_url'] ?? ''));
        $username = trim((string) ($cfg['username'] ?? ''));
        $password = (string) ($cfg['password'] ?? '');
        $authType = strtolower(trim((string) ($cfg['auth_type'] ?? 'ntlm')));
        $mailbox = trim((string) ($cfg['mailbox_email'] ?? ''));
        $skipVerify = (string) ($cfg['skip_cert_check'] ?? '0') === '1';

        if ($username === '' || $password === '') {
            throw new RuntimeException('Enter the Exchange username and password first.');
        }

        $curlAuth = match ($authType) {
            'basic' => CURLAUTH_BASIC,
            'any'   => CURLAUTH_ANY,
            default => CURLAUTH_NTLM,
        };

        $transport = $http ?? static function (string $targetUrl, string $soapBody, string $user, string $pass, int $authMask, bool $insecure): array {
            $target = self::resolveSafeTarget($targetUrl);
            $ch = curl_init($targetUrl);
            if ($ch === false) {
                throw new RuntimeException('Failed to initialize HTTP client.');
            }
            $resp = '';
            $maxBytes = 8 * 1024 * 1024;
            $curlOpts = [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: text/xml; charset=utf-8',
                    'SOAPAction: "http://schemas.microsoft.com/exchange/services/2006/messages/FindItem"',
                ],
                CURLOPT_POSTFIELDS     => $soapBody,
                CURLOPT_HTTPAUTH       => $authMask,
                CURLOPT_USERPWD        => $user . ':' . $pass,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY          => '',
                CURLOPT_SSL_VERIFYPEER => !$insecure,
                CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => 30,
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
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            if ($ok === false) {
                throw new RuntimeException('Exchange EWS request failed: ' . ($err !== '' ? $err : 'connection error'));
            }
            return [$status, $resp];
        };

        $out = [];
        $offset = 0;
        $pageSize = min(250, $max);
        $lastHasMore = false;
        for ($page = 0; $page < 200; $page++) {
            $soap = self::buildFindItemSoap($offset, $pageSize, $mailbox);
            [$code, $resp] = $transport($url, $soap, $username, $password, $curlAuth, $skipVerify);
            if ($code === 401 || $code === 403) {
                throw new RuntimeException('Exchange EWS authentication failed (HTTP ' . $code . '). Check credentials and authentication mode (NTLM vs Basic).');
            }
            if ($code === 500 && trim($resp) !== '') {
                try {
                    self::parseFindItemResponse($resp);
                } catch (RuntimeException $e) {
                    if (str_starts_with($e->getMessage(), 'Exchange EWS SOAP fault:')
                        || str_starts_with($e->getMessage(), 'Exchange EWS error:')
                        || str_contains($e->getMessage(), 'DOCTYPE')) {
                        throw $e;
                    }
                }
            }
            if ($code < 200 || $code >= 300) {
                throw new RuntimeException('Exchange EWS request failed (HTTP ' . $code . '). Verify the EWS URL.');
            }
            $parsed = self::parseFindItemResponse($resp);
            $lastHasMore = (bool) $parsed['has_more'];
            $truncatedInPage = false;
            foreach ($parsed['rows'] as $extId => $row) {
                if (!isset($out[$extId]) && count($out) >= $max) {
                    $truncatedInPage = true;
                    break;
                }
                $out[$extId] = $row;
            }
            if ($truncatedInPage || (count($out) >= $max && $lastHasMore)) {
                if (!$preview) {
                    throw new RuntimeException("The Exchange mailbox has more than {$max} contacts with a number. Nothing was changed.");
                }
                return $out;
            }
            if (count($out) >= $max) {
                return $out;
            }
            if (!$lastHasMore || $parsed['next_offset'] <= $offset) {
                if ($lastHasMore && !$preview) {
                    throw new RuntimeException('Exchange EWS pagination stalled before reading all contacts. Nothing was changed.');
                }
                return $out;
            }
            $offset = $parsed['next_offset'];
        }
        if ($lastHasMore && !$preview) {
            throw new RuntimeException('The Exchange mailbox exceeds the maximum supported pagination depth (200 pages). Nothing was changed.');
        }
        return $out;
    }

    public static function sourceFingerprint(array $cfg): string
    {
        $source = [
            'ews_url'       => strtolower(trim((string) ($cfg['ews_url'] ?? ''))),
            'username'      => strtolower(trim((string) ($cfg['username'] ?? ''))),
            'mailbox_email' => strtolower(trim((string) ($cfg['mailbox_email'] ?? ''))),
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
            throw new RuntimeException('The Exchange mailbox returned no contacts with phone numbers; the phonebook was left as it is.');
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
