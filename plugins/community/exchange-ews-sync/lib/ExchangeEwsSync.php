<?php

declare(strict_types=1);

require_once __DIR__ . '/net-guard.php';
require_once __DIR__ . '/phonebook-sync.php';

/**
 * Synchronizes contacts from an on-premises Microsoft Exchange server via
 * Exchange Web Services (EWS SOAP FindItem + GetItem) into the AiPBX shared
 * phonebook (phonebook_contacts, source "exchange-ews-sync"). Rows belonging
 * to other sources are never modified.
 */
final class ExchangeEwsSync
{
    public const SOURCE = 'exchange-ews-sync';
    public const APPROVAL_SECONDS = PluginPhonebookSync::APPROVAL_SECONDS;
    public const GET_ITEM_BATCH_SIZE = 50;
    public const FIELDS = PluginPhonebookSync::FIELDS;
    private const EWS_SOAP_ACTION_BASE = 'http://schemas.microsoft.com/exchange/services/2006/messages/';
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
        $normHost = rtrim($host, '.');
        if ($normHost === 'localhost' || str_ends_with($normHost, '.localhost') || $normHost === 'localhost.localdomain') {
            throw new InvalidArgumentException('Exchange EWS URL cannot point to localhost.');
        }
        if (PluginNetGuard::isLocalhostOrMetadataHost($normHost) || PluginNetGuard::isNonCanonicalIpv4Host($normHost)) {
            throw new InvalidArgumentException('Blocked Exchange EWS server address.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && self::isBlockedIp($host)) {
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
        return PluginNetGuard::resolveTarget(
            $url,
            $resolver,
            'Blocked Exchange EWS server address.',
            'Exchange EWS host could not be resolved.'
        );
    }

    private static function cleanText(mixed $value, int $max): string
    {
        return PluginPhonebookSync::cleanText($value, $max);
    }

    private static function cleanPhone(mixed $value): string
    {
        return PluginPhonebookSync::cleanPhone($value, false, true, true);
    }

    private static function validateMailboxEmail(string $mailboxEmail): string
    {
        $mailboxEmail = trim($mailboxEmail);
        if ($mailboxEmail !== '' && !filter_var($mailboxEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Shared / target mailbox must be a valid email address.');
        }
        return $mailboxEmail;
    }

    public static function normalizeMailboxAccess(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            'delegate'      => 'delegate',
            'impersonation' => 'impersonation',
            default         => 'auto',
        };
    }

    private static function buildSoapHeader(string $impersonateEmail = ''): string
    {
        $impersonateEmail = self::validateMailboxEmail($impersonateEmail);
        $impersonationXml = '';
        if ($impersonateEmail !== '') {
            $impersonationXml = '<t:ExchangeImpersonation>'
                . '<t:ConnectingSID>'
                . '<t:PrimarySmtpAddress>'
                . htmlspecialchars($impersonateEmail, ENT_XML1, 'UTF-8')
                . '</t:PrimarySmtpAddress>'
                . '</t:ConnectingSID>'
                . '</t:ExchangeImpersonation>';
        }
        return '<soap:Header>'
            . '<t:RequestServerVersion Version="Exchange2010_SP2"/>'
            . $impersonationXml
            . '</soap:Header>';
    }

    /**
     * Builds a SOAP FindItem envelope for paginated contact discovery (IdOnly).
     *
     * Microsoft Exchange EWS FindItem does not reliably hydrate dictionary
     * properties such as PhoneNumbers or EmailAddresses; callers fetch contact
     * IDs here and hydrate full fields in batches via buildGetItemSoap().
     *
     * When $impersonate is true and $mailboxEmail is set, the target mailbox is
     * selected via the SOAP ExchangeImpersonation header instead of delegate
     * folder syntax (<t:Mailbox>).
     */
    public static function buildFindItemSoap(
        int $offset = 0,
        int $pageSize = 250,
        string $mailboxEmail = '',
        bool $impersonate = false
    ): string {
        $offset = max(0, $offset);
        $pageSize = max(1, min(500, $pageSize));
        $mailboxEmail = self::validateMailboxEmail($mailboxEmail);

        $impersonateEmail = ($impersonate && $mailboxEmail !== '') ? $mailboxEmail : '';
        $mailboxXml = '';
        if (!$impersonate && $mailboxEmail !== '') {
            $mailboxXml = '<t:Mailbox><t:EmailAddress>'
                . htmlspecialchars($mailboxEmail, ENT_XML1, 'UTF-8')
                . '</t:EmailAddress></t:Mailbox>';
        }

        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"'
            . ' xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
            . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
            . self::buildSoapHeader($impersonateEmail)
            . '<soap:Body>'
            . '<m:FindItem Traversal="Shallow">'
            . '<m:ItemShape>'
            . '<t:BaseShape>IdOnly</t:BaseShape>'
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
     * Builds a SOAP GetItem envelope to hydrate full Contact properties
     * (including PhoneNumbers and EmailAddresses) for a batch of EWS ItemIds.
     *
     * @param list<string> $itemIds
     */
    public static function buildGetItemSoap(array $itemIds, string $impersonateEmail = ''): string
    {
        $idsXml = '';
        foreach ($itemIds as $rawId) {
            $id = trim((string) $rawId);
            if ($id === '') {
                continue;
            }
            $idsXml .= '<t:ItemId Id="' . htmlspecialchars($id, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/>';
        }
        if ($idsXml === '') {
            throw new InvalidArgumentException('At least one Exchange EWS ItemId is required for GetItem.');
        }

        // ItemResponseShapeType XSD sequence: BaseShape -> IncludeMimeContent -> BodyType.
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"'
            . ' xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
            . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
            . self::buildSoapHeader($impersonateEmail)
            . '<soap:Body>'
            . '<m:GetItem>'
            . '<m:ItemShape>'
            . '<t:BaseShape>AllProperties</t:BaseShape>'
            . '<t:IncludeMimeContent>false</t:IncludeMimeContent>'
            . '<t:BodyType>Text</t:BodyType>'
            . '</m:ItemShape>'
            . '<m:ItemIds>' . $idsXml . '</m:ItemIds>'
            . '</m:GetItem>'
            . '</soap:Body>'
            . '</soap:Envelope>';
    }

    private static function loadSoapDom(string $xml): DOMXPath
    {
        if (trim($xml) === '') {
            throw new RuntimeException('Exchange EWS returned an empty response.');
        }
        $xpath = PluginPhonebookSync::loadSafeXml(
            $xml,
            'Exchange EWS XML must not contain a DOCTYPE or ENTITY declaration.',
            'Exchange EWS returned invalid XML.'
        );

        // Surface SOAP faults clearly before inspecting response messages.
        $faults = $xpath->query('//*[local-name()="Fault"]/*[local-name()="faultstring"]');
        if ($faults && $faults->length > 0) {
            throw new RuntimeException('Exchange EWS SOAP fault: ' . self::cleanText($faults->item(0)->textContent, 200));
        }

        return $xpath;
    }

    /**
     * Deterministically hashes an EWS ItemId into a lowercase hex external_id
     * (`ews-<sha256>`, 68 chars). Exchange ItemIds are case-sensitive Base64
     * strings (~152 chars) that can collide under MariaDB's case-insensitive
     * `utf8mb4_general_ci` UNIQUE(source, external_id) index when contacts are
     * copied in the same folder; hashing eliminates both case collisions and
     * length truncation.
     */
    public static function externalIdFor(string $rawId): string
    {
        return 'ews-' . hash('sha256', trim($rawId));
    }

    private static function isCanonicalExternalId(string $externalId): bool
    {
        return preg_match('/^ews-[0-9a-f]{64}$/', $externalId) === 1;
    }

    /** @return array<string, string>|null */
    private static function extractContactRow(DOMXPath $xpath, DOMNode $node): ?array
    {
        $idNode = $xpath->query('.//*[local-name()="ItemId"]', $node);
        $rawId = ($idNode && $idNode->length > 0 && $idNode->item(0) instanceof DOMElement)
            ? trim($idNode->item(0)->getAttribute('Id'))
            : '';
        if ($rawId === '') {
            return null;
        }
        $extId = self::externalIdFor($rawId);

        $textOf = static function (string $local) use ($xpath, $node): string {
            $q = $xpath->query('.//*[local-name()="' . $local . '"]', $node);
            return ($q && $q->length > 0) ? (string) $q->item(0)->textContent : '';
        };

        $first = self::cleanText($textOf('GivenName'), self::LIMITS['first_name']);
        $last = self::cleanText($textOf('Surname'), self::LIMITS['last_name']);
        $company = self::cleanText($textOf('CompanyName'), self::LIMITS['company']);
        $display = self::cleanText($textOf('DisplayName'), self::LIMITS['display_name']);
        if ($display === '') {
            $display = self::cleanText($textOf('FileAs'), self::LIMITS['display_name']);
        }
        if ($display === '') {
            $display = self::cleanText(trim($first . ' ' . $last), self::LIMITS['display_name']);
        }
        if ($display === '') {
            $display = self::cleanText($textOf('FullName'), self::LIMITS['display_name']);
        }
        if ($display === '') {
            $display = $company ?: self::cleanText($textOf('Subject'), self::LIMITS['display_name']);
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
                    } elseif ($other === '') {
                        $other = $num;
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
            return null;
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

        return [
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

    /**
     * Parses one EWS FindItem SOAP XML response.
     *
     * @return array{item_ids: list<string>, rows: array<string, array<string, string>>, has_more: bool, next_offset: int}
     */
    public static function parseFindItemResponse(string $xml): array
    {
        $xpath = self::loadSoapDom($xml);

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

        $itemIds = [];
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
                $itemIds[] = $rawId;
                $row = self::extractContactRow($xpath, $node);
                if ($row !== null) {
                    $rows[$row['external_id']] = $row;
                }
            }
        }

        return [
            'item_ids'    => array_values(array_unique($itemIds)),
            'rows'        => $rows,
            'has_more'    => $hasMore,
            'next_offset' => $nextOffset,
        ];
    }

    /**
     * Parses one EWS GetItem SOAP XML response into normalized contact rows.
     *
     * @return array{rows: array<string, array<string, string>>}
     */
    public static function parseGetItemResponse(string $xml): array
    {
        $xpath = self::loadSoapDom($xml);

        $rows = [];
        $msgNodes = $xpath->query('//*[local-name()="GetItemResponseMessage"]');
        if ($msgNodes !== false && $msgNodes->length > 0) {
            foreach ($msgNodes as $msgEl) {
                if (!$msgEl instanceof DOMElement) {
                    continue;
                }
                if ($msgEl->getAttribute('ResponseClass') === 'Error') {
                    $errCodeNode = $xpath->query('.//*[local-name()="ResponseCode"]', $msgEl);
                    $errTextNode = $xpath->query('.//*[local-name()="MessageText"]', $msgEl);
                    $code = ($errCodeNode && $errCodeNode->length > 0) ? trim((string) $errCodeNode->item(0)->textContent) : '';
                    // Skip contacts deleted between FindItem and GetItem.
                    if ($code === 'ErrorItemNotFound') {
                        continue;
                    }
                    $detail = ($code !== '' ? $code . ': ' : '')
                        . ($errTextNode && $errTextNode->length > 0 ? (string) $errTextNode->item(0)->textContent : 'Unknown EWS error');
                    throw new RuntimeException('Exchange EWS error: ' . self::cleanText($detail, 220));
                }
                $contacts = $xpath->query('.//*[local-name()="Contact"]', $msgEl);
                if ($contacts !== false) {
                    foreach ($contacts as $node) {
                        $row = self::extractContactRow($xpath, $node);
                        if ($row !== null) {
                            $rows[$row['external_id']] = $row;
                        }
                    }
                }
            }
            return ['rows' => $rows];
        }

        // Fallback if a server wrapped contacts without individual GetItemResponseMessage nodes.
        $contacts = $xpath->query('//*[local-name()="Contact"]');
        if ($contacts !== false) {
            foreach ($contacts as $node) {
                $row = self::extractContactRow($xpath, $node);
                if ($row !== null) {
                    $rows[$row['external_id']] = $row;
                }
            }
        }

        return ['rows' => $rows];
    }

    private static function isDelegateFallbackError(string $message): bool
    {
        return stripos($message, 'ErrorFolderNotFound') !== false
            || stripos($message, 'ErrorAccessDenied') !== false
            || stripos($message, 'specified folder could not be found') !== false;
    }

    /**
     * @param array<string, array<string, mixed>> $existing
     * @param array<string, array<string, string>> $incoming
     * @return array{insert: list<array<string, mixed>>, update: list<array<string, mixed>>, delete: list<int>}
     */
    public static function plan(array $existing, array $incoming): array
    {
        return PluginPhonebookSync::plan($existing, $incoming, true);
    }

    /** @return array{insert: int, update: int, delete: int} */
    public static function apply(PDO $db, array $plan): array
    {
        return PluginPhonebookSync::apply($db, self::SOURCE, $plan, true);
    }

    /** @return array<string, array<string, mixed>> */
    public static function existing(PDO $db): array
    {
        return PluginPhonebookSync::existing(
            $db,
            self::SOURCE,
            static fn (string $raw): string => self::externalIdFor($raw),
            static fn (string $raw): bool => self::isCanonicalExternalId($raw)
        );
    }

    /** @return array<string, array<string, string>> */
    public static function fetch(array $cfg, int $max = 20000, bool $preview = false): array
    {
        return self::fetchWithMeta($cfg, $max, $preview)['rows'];
    }

    /**
     * Fetches contacts together with diagnostic metadata (total Contact items
     * discovered by FindItem and effective mailbox access mode).
     *
     * @return array{rows: array<string, array<string, string>>, total_items: int, access_mode: string}
     */
    public static function fetchWithMeta(array $cfg, int $max = 20000, bool $preview = false): array
    {
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('exchange-ews-sync')
        ) {
            $res = PluginManager::callServiceHook('exchange-ews-sync', 'ewsFetch', [
                'config'    => $cfg,
                'max'       => $max,
                'preview'   => $preview,
                'with_meta' => true,
            ], 65000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'Exchange EWS contact read failed.'));
            }
            $rows = is_array($res['rows'] ?? null) ? $res['rows'] : [];
            $meta = is_array($res['meta'] ?? null) ? $res['meta'] : [];
            return [
                'rows'        => $rows,
                'total_items' => (int) ($meta['total_items'] ?? count($rows)),
                'access_mode' => (string) ($meta['access_mode'] ?? 'own'),
            ];
        }
        return self::fetchLocalWithMeta($cfg, $max, $preview);
    }

    /** @return array<string, array<string, string>> */
    public static function fetchLocal(array $cfg, int $max = 20000, bool $preview = false, ?Closure $http = null): array
    {
        return self::fetchLocalWithMeta($cfg, $max, $preview, $http)['rows'];
    }

    /**
     * @return array{rows: array<string, array<string, string>>, total_items: int, access_mode: string}
     */
    public static function fetchLocalWithMeta(array $cfg, int $max = 20000, bool $preview = false, ?Closure $http = null): array
    {
        $url = self::validateUrl((string) ($cfg['ews_url'] ?? ''));
        $username = trim((string) ($cfg['username'] ?? ''));
        $password = (string) ($cfg['password'] ?? '');
        $authType = strtolower(trim((string) ($cfg['auth_type'] ?? 'ntlm')));
        $mailbox = self::validateMailboxEmail((string) ($cfg['mailbox_email'] ?? ''));
        $mailboxAccess = self::normalizeMailboxAccess((string) ($cfg['mailbox_access'] ?? 'auto'));
        $skipVerify = (string) ($cfg['skip_cert_check'] ?? '0') === '1';

        if ($username === '' || $password === '') {
            throw new RuntimeException('Enter the Exchange username and password first.');
        }

        $curlAuth = match ($authType) {
            'basic' => CURLAUTH_BASIC,
            'any'   => CURLAUTH_ANY,
            default => CURLAUTH_NTLM,
        };

        $transport = $http ?? static function (
            string $targetUrl,
            string $soapBody,
            string $user,
            string $pass,
            int $authMask,
            bool $insecure,
            string $operation = 'FindItem'
        ): array {
            $target = self::resolveSafeTarget($targetUrl);
            if ($insecure && !self::isPrivateLanIp($target['ip'])) {
                throw new RuntimeException('Disabled TLS verification for Exchange EWS is only allowed on private LAN servers.');
            }
            $soapAction = self::EWS_SOAP_ACTION_BASE . $operation;
            $res = PluginNetGuard::curlSend('POST', $targetUrl, [
                'headers'            => [
                    'Content-Type: text/xml; charset=utf-8',
                    'SOAPAction: "' . $soapAction . '"',
                ],
                'body'               => $soapBody,
                'http_auth'          => $authMask,
                'http_version'       => CURL_HTTP_VERSION_1_1,
                'userpwd'            => $user . ':' . $pass,
                'max_bytes'          => 8 * 1024 * 1024,
                'connect_timeout_ms' => 8000,
                'timeout_ms'         => 30000,
                'allow_http'         => false,
                'insecure_tls'       => $insecure,
                'target'             => $target,
            ]);
            if (!$res['ok']) {
                throw new RuntimeException('Exchange EWS request failed: ' . ($res['error'] !== '' ? $res['error'] : 'connection error'));
            }
            return [$res['status'], $res['body']];
        };

        $sendRequest = static function (string $soapBody, string $operation, callable $parser) use ($transport, $url, $username, $password, $curlAuth, $skipVerify): array {
            [$code, $resp] = $transport($url, $soapBody, $username, $password, $curlAuth, $skipVerify, $operation);
            if ($code === 401 || $code === 403) {
                throw new RuntimeException('Exchange EWS authentication failed (HTTP ' . $code . '). Check credentials and authentication mode (NTLM vs Basic).');
            }
            if ($code === 500 && trim($resp) !== '') {
                try {
                    $parser($resp);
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
            return $parser($resp);
        };

        $out = [];
        $totalItems = 0;
        $offset = 0;
        $pageSize = 250;
        $lastHasMore = false;
        $impersonate = ($mailbox !== '' && $mailboxAccess === 'impersonation');
        $effectiveMode = static function () use ($mailbox, &$impersonate): string {
            if ($mailbox === '') {
                return 'own';
            }
            return $impersonate ? 'impersonation' : 'delegate';
        };

        for ($page = 0; $page < 200; $page++) {
            $findSoap = self::buildFindItemSoap($offset, $pageSize, $mailbox, $impersonate);
            try {
                $parsed = $sendRequest($findSoap, 'FindItem', [self::class, 'parseFindItemResponse']);
            } catch (RuntimeException $delegateErr) {
                if ($page === 0
                    && $mailbox !== ''
                    && $mailboxAccess === 'auto'
                    && !$impersonate
                    && self::isDelegateFallbackError($delegateErr->getMessage())
                ) {
                    $impersonate = true;
                    $impersonateSoap = self::buildFindItemSoap($offset, $pageSize, $mailbox, true);
                    try {
                        $parsed = $sendRequest($impersonateSoap, 'FindItem', [self::class, 'parseFindItemResponse']);
                    } catch (RuntimeException $impersonateErr) {
                        throw new RuntimeException(
                            $delegateErr->getMessage()
                            . ' (Automatic EWS impersonation retry also failed: ' . $impersonateErr->getMessage() . ')',
                            0,
                            $impersonateErr
                        );
                    }
                } else {
                    throw $delegateErr;
                }
            }

            $lastHasMore = (bool) $parsed['has_more'];
            $truncatedInPage = false;

            $itemIds = $parsed['item_ids'];
            $totalItems += count($itemIds);
            if ($itemIds !== []) {
                foreach (array_chunk($itemIds, self::GET_ITEM_BATCH_SIZE) as $batch) {
                    $getSoap = self::buildGetItemSoap($batch, $impersonate ? $mailbox : '');
                    $hydrated = $sendRequest($getSoap, 'GetItem', [self::class, 'parseGetItemResponse']);
                    foreach ($hydrated['rows'] as $extId => $row) {
                        if (!isset($out[$extId]) && count($out) >= $max) {
                            $truncatedInPage = true;
                            break 2;
                        }
                        $out[$extId] = $row;
                    }
                    if ($preview && count($out) >= $max) {
                        return ['rows' => $out, 'total_items' => $totalItems, 'access_mode' => $effectiveMode()];
                    }
                }
            }

            if ($truncatedInPage || (count($out) >= $max && $lastHasMore)) {
                if (!$preview) {
                    throw new RuntimeException("The Exchange mailbox has more than {$max} contacts with a number. Nothing was changed.");
                }
                return ['rows' => $out, 'total_items' => $totalItems, 'access_mode' => $effectiveMode()];
            }
            if (count($out) >= $max) {
                return ['rows' => $out, 'total_items' => $totalItems, 'access_mode' => $effectiveMode()];
            }
            if (!$lastHasMore || $parsed['next_offset'] <= $offset) {
                if ($lastHasMore && !$preview) {
                    throw new RuntimeException('Exchange EWS pagination stalled before reading all contacts. Nothing was changed.');
                }
                return ['rows' => $out, 'total_items' => $totalItems, 'access_mode' => $effectiveMode()];
            }
            $offset = $parsed['next_offset'];
        }
        if ($lastHasMore && !$preview) {
            throw new RuntimeException('The Exchange mailbox exceeds the maximum supported pagination depth (200 pages). Nothing was changed.');
        }
        return ['rows' => $out, 'total_items' => $totalItems, 'access_mode' => $effectiveMode()];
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
            'The Exchange mailbox returned no contacts with phone numbers; the phonebook was left as it is.',
            true,
            static fn (string $raw): string => self::externalIdFor($raw),
            static fn (string $raw): bool => self::isCanonicalExternalId($raw)
        );
    }
}
