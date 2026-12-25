<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ExchangeEwsSync.php';

function assertSame(mixed $expected, mixed $actual, string $msg): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function assertThrows(callable $fn, string $msg): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }
    fwrite(STDERR, "FAIL (expected exception): {$msg}\n");
    exit(1);
}

// 1. URL validation
assertSame(
    'https://mail.example.local/EWS/Exchange.asmx',
    ExchangeEwsSync::validateUrl('https://mail.example.local/EWS/Exchange.asmx'),
    'valid https EWS URL'
);
assertThrows(static fn () => ExchangeEwsSync::validateUrl('http://mail.example.local/EWS/Exchange.asmx'), 'reject plain http EWS URL');
assertThrows(static fn () => ExchangeEwsSync::validateUrl('https://user:pass@mail.example.local/EWS/Exchange.asmx'), 'reject embedded creds');

// 2. SOAP FindItem & GetItem builders (IdOnly FindItem, AllProperties GetItem, Delegate vs Impersonation)
$delegateFindSoap = ExchangeEwsSync::buildFindItemSoap(0, 250, 'shared@example.local', false);
assertSame(true, str_contains($delegateFindSoap, '<t:BaseShape>IdOnly</t:BaseShape>'), 'FindItem uses IdOnly base shape');
assertSame(false, str_contains($delegateFindSoap, 'contacts:PhoneNumbers'), 'FindItem does not send invalid contacts:PhoneNumbers FieldURI');
assertSame(true, str_contains($delegateFindSoap, '<t:Mailbox><t:EmailAddress>shared@example.local</t:EmailAddress></t:Mailbox>'), 'delegate FindItem includes Mailbox element');
assertSame(false, str_contains($delegateFindSoap, 'ExchangeImpersonation'), 'delegate FindItem omits ExchangeImpersonation header');

$impFindSoap = ExchangeEwsSync::buildFindItemSoap(0, 250, 'target@example.local', true);
assertSame(true, str_contains($impFindSoap, '<t:ExchangeImpersonation><t:ConnectingSID><t:PrimarySmtpAddress>target@example.local</t:PrimarySmtpAddress></t:ConnectingSID></t:ExchangeImpersonation>'), 'impersonation FindItem sets ExchangeImpersonation header');
assertSame(true, str_contains($impFindSoap, '<t:DistinguishedFolderId Id="contacts"></t:DistinguishedFolderId>'), 'impersonation FindItem omits delegate Mailbox element');
assertThrows(static fn () => ExchangeEwsSync::buildFindItemSoap(0, 250, 'not-an-email'), 'reject invalid mailbox email');
assertThrows(static fn () => ExchangeEwsSync::buildFindItemSoap(0, 250, 'not-an-email', true), 'reject invalid impersonation email');

$getSoap = ExchangeEwsSync::buildGetItemSoap(['ID+1/=&"'], 'target@example.local');
assertSame(true, str_contains($getSoap, '<t:BaseShape>AllProperties</t:BaseShape><t:IncludeMimeContent>false</t:IncludeMimeContent><t:BodyType>Text</t:BodyType>'), 'GetItem keeps valid ItemResponseShapeType XSD order');
assertSame(true, str_contains($getSoap, '<t:ItemId Id="ID+1/=&amp;&quot;"/>'), 'GetItem XML-escapes ItemId');
assertSame(true, str_contains($getSoap, '<t:PrimarySmtpAddress>target@example.local</t:PrimarySmtpAddress>'), 'GetItem propagates ExchangeImpersonation header');
assertThrows(static fn () => ExchangeEwsSync::buildGetItemSoap([]), 'reject empty GetItem IDs');

// 3. Realistic 2-step paginated EWS sync (FindItem IdOnly -> GetItem AllProperties)
$findPage1 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="2" IncludesLastItemInRange="false"><t:Items>'
    . '<t:Contact><t:ItemId Id="AAMkAGE1" ChangeKey="CQAA1"/></t:Contact>'
    . '<t:DistributionList><t:ItemId Id="AAMkDIST1" ChangeKey="CQAAd"/></t:DistributionList>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$getPage1 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:GetItemResponse><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items>'
    . '<t:Contact>'
    . '<t:ItemId Id="AAMkAGE1"/>'
    . '<t:DisplayName>Grace Hopper</t:DisplayName>'
    . '<t:GivenName>Grace</t:GivenName>'
    . '<t:Surname>Hopper</t:Surname>'
    . '<t:CompanyName>US Navy</t:CompanyName>'
    . '<t:PhoneNumbers>'
    . '<t:Entry Key="BusinessPhone">+1 (202) 555-0101</t:Entry>'
    . '<t:Entry Key="MobilePhone">+1 202 555 0199</t:Entry>'
    . '<t:Entry Key="BusinessFax">+1 202 555 0999</t:Entry>'
    . '</t:PhoneNumbers>'
    . '<t:EmailAddresses><t:Entry Key="EmailAddress1">grace@example.local</t:Entry></t:EmailAddresses>'
    . '</t:Contact>'
    . '</m:Items></m:GetItemResponseMessage></m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';

$findPage2 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="5" IncludesLastItemInRange="true"><t:Items>'
    . '<t:Contact><t:ItemId Id="AAMkAGE2"/></t:Contact>'
    . '<t:Contact><t:ItemId Id="AAMkNO_PHONE"/></t:Contact>'
    . '<t:Contact><t:ItemId Id="AAMkDELETED"/></t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$getPage2 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:GetItemResponse><m:ResponseMessages>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
    . '<t:ItemId Id="AAMkAGE2"/>'
    . '<t:FileAs>Turing, Alan</t:FileAs>'
    . '<t:PhoneNumbers><t:Entry Key="PrimaryPhone">+44 1908 640404</t:Entry></t:PhoneNumbers>'
    . '</t:Contact></m:Items></m:GetItemResponseMessage>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
    . '<t:ItemId Id="AAMkNO_PHONE"/>'
    . '<t:DisplayName>No Phone Person</t:DisplayName>'
    . '</t:Contact></m:Items></m:GetItemResponseMessage>'
    . '<m:GetItemResponseMessage ResponseClass="Error">'
    . '<m:MessageText>The specified object was not found in the store.</m:MessageText>'
    . '<m:ResponseCode>ErrorItemNotFound</m:ResponseCode>'
    . '</m:GetItemResponseMessage>'
    . '</m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';

$ops = [];
$findCount = 0;
$getCount = 0;
$fetched = ExchangeEwsSync::fetchLocal(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'CORP\\pbx', 'password' => 'secret', 'auth_type' => 'ntlm'],
    100,
    false,
    static function (string $url, string $body, string $user, string $pass, int $authMask, bool $insecure, string $op = 'FindItem') use (&$ops, &$findCount, &$getCount, $findPage1, $getPage1, $findPage2, $getPage2): array {
        $ops[] = $op;
        assertSame(CURLAUTH_NTLM, $authMask, 'uses NTLM auth');
        if ($op === 'FindItem') {
            $findCount++;
            return [200, $findCount === 1 ? $findPage1 : $findPage2];
        }
        $getCount++;
        assertSame('GetItem', $op, 'uses GetItem SOAPAction');
        if ($getCount === 1) {
            assertSame(true, str_contains($body, 'AAMkAGE1'), 'GetItem page 1 requests Contact ID');
            assertSame(false, str_contains($body, 'AAMkDIST1'), 'GetItem skips DistributionList ID');
            return [200, $getPage1];
        }
        return [200, $getPage2];
    }
);

$id1 = ExchangeEwsSync::externalIdFor('AAMkAGE1');
$id2 = ExchangeEwsSync::externalIdFor('AAMkAGE2');
assertSame(['FindItem', 'GetItem', 'FindItem', 'GetItem'], $ops, 'executes FindItem + GetItem across 2 pages');
assertSame(2, count($fetched), 'parsed 2 contacts with phone numbers, skipped no-phone and deleted items');
assertSame('Grace Hopper', $fetched[$id1]['display_name'] ?? null, 'page 1 contact display name');
assertSame('+1 202 555 0101', $fetched[$id1]['phone_work'] ?? null, 'page 1 BusinessPhone punctuation cleaned');
assertSame('+1 202 555 0199', $fetched[$id1]['phone_mobile'] ?? null, 'page 1 MobilePhone');
assertSame('', $fetched[$id1]['phone_other'] ?? null, 'BusinessFax ignored');
assertSame('grace@example.local', $fetched[$id1]['email'] ?? null, 'page 1 email');
assertSame('Turing, Alan', $fetched[$id2]['display_name'] ?? null, 'page 2 falls back to FileAs when DisplayName missing');
assertSame('+44 1908 640404', $fetched[$id2]['phone_work'] ?? null, 'page 2 PrimaryPhone');

// 4. Auto Delegate -> EWS Impersonation fallback on ErrorFolderNotFound (and explicit modes)
$folderNotFoundXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Error">'
    . '<m:MessageText>The specified folder could not be found in the store.</m:MessageText>'
    . '<m:ResponseCode>ErrorFolderNotFound</m:ResponseCode>'
    . '</m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$singleFindXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="1" IncludesLastItemInRange="true"><t:Items>'
    . '<t:Contact><t:ItemId Id="AAMkIMP1"/></t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$singleGetXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:GetItemResponse><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
    . '<t:ItemId Id="AAMkIMP1"/><t:DisplayName>Impersonated Contact</t:DisplayName>'
    . '<t:PhoneNumbers><t:Entry Key="MobilePhone">+49 170 1234567</t:Entry></t:PhoneNumbers>'
    . '</t:Contact></m:Items></m:GetItemResponseMessage></m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';

$autoTrace = [];
$impFetched = ExchangeEwsSync::fetchLocal(
    [
        'ews_url'        => 'https://mail.example.local/EWS/Exchange.asmx',
        'username'       => 'CORP\\viewadmin',
        'password'       => 'secret',
        'mailbox_email'  => 'alice@example.local',
        'mailbox_access' => 'auto',
    ],
    100,
    false,
    static function (string $url, string $body, string $user, string $pass, int $authMask, bool $insecure, string $op = 'FindItem') use (&$autoTrace, $folderNotFoundXml, $singleFindXml, $singleGetXml): array {
        $hasImp = str_contains($body, '<t:ExchangeImpersonation>');
        $autoTrace[] = $op . ':' . ($hasImp ? 'impersonation' : 'delegate');
        if ($op === 'FindItem' && !$hasImp) {
            return [200, $folderNotFoundXml];
        }
        if ($op === 'FindItem' && $hasImp) {
            assertSame(true, str_contains($body, '<t:PrimarySmtpAddress>alice@example.local</t:PrimarySmtpAddress>'), 'auto fallback impersonates target SMTP');
            return [200, $singleFindXml];
        }
        assertSame(true, $hasImp, 'GetItem keeps ExchangeImpersonation header after auto fallback');
        return [200, $singleGetXml];
    }
);
assertSame(['FindItem:delegate', 'FindItem:impersonation', 'GetItem:impersonation'], $autoTrace, 'auto mode falls back from delegate to impersonation and keeps it for GetItem');
assertSame('+49 170 1234567', $impFetched[ExchangeEwsSync::externalIdFor('AAMkIMP1')]['phone_mobile'] ?? null, 'auto impersonation hydrated contact phone');

$explicitImpTrace = [];
ExchangeEwsSync::fetchLocal(
    [
        'ews_url'        => 'https://mail.example.local/EWS/Exchange.asmx',
        'username'       => 'CORP\\viewadmin',
        'password'       => 'secret',
        'mailbox_email'  => 'alice@example.local',
        'mailbox_access' => 'impersonation',
    ],
    100,
    false,
    static function (string $url, string $body, string $user, string $pass, int $authMask, bool $insecure, string $op = 'FindItem') use (&$explicitImpTrace, $singleFindXml, $singleGetXml): array {
        $explicitImpTrace[] = $op . ':' . (str_contains($body, '<t:ExchangeImpersonation>') ? 'impersonation' : 'delegate');
        return [200, $op === 'FindItem' ? $singleFindXml : $singleGetXml];
    }
);
assertSame(['FindItem:impersonation', 'GetItem:impersonation'], $explicitImpTrace, 'explicit impersonation skips delegate attempt');

$delegateOnlyCalls = 0;
assertThrows(
    static function () use (&$delegateOnlyCalls, $folderNotFoundXml): void {
        ExchangeEwsSync::fetchLocal(
            [
                'ews_url'        => 'https://mail.example.local/EWS/Exchange.asmx',
                'username'       => 'CORP\\viewadmin',
                'password'       => 'secret',
                'mailbox_email'  => 'alice@example.local',
                'mailbox_access' => 'delegate',
            ],
            100,
            false,
            static function () use (&$delegateOnlyCalls, $folderNotFoundXml): array {
                $delegateOnlyCalls++;
                return [200, $folderNotFoundXml];
            }
        );
    },
    'explicit delegate mode throws without retrying impersonation'
);
assertSame(1, $delegateOnlyCalls, 'explicit delegate mode makes only 1 call');

// 5. GetItem batching when a single FindItem page exceeds GET_ITEM_BATCH_SIZE (50)
$batchIdsXml = '';
for ($i = 1; $i <= 55; $i++) {
    $batchIdsXml .= '<t:Contact><t:ItemId Id="B' . $i . '"/></t:Contact>';
}
$find55 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="55" IncludesLastItemInRange="true"><t:Items>' . $batchIdsXml . '</t:Items></m:RootFolder>'
    . '</m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$getBatches = [];
$fetched55 = ExchangeEwsSync::fetchLocal(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
    200,
    false,
    static function (string $url, string $body, string $user, string $pass, int $authMask, bool $insecure, string $op = 'FindItem') use (&$getBatches, $find55): array {
        if ($op === 'FindItem') {
            return [200, $find55];
        }
        preg_match_all('/<t:ItemId Id="([^"]+)"\/>/', $body, $m);
        $ids = $m[1];
        $getBatches[] = count($ids);
        $msgs = '';
        foreach ($ids as $id) {
            $msgs .= '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
                . '<t:ItemId Id="' . $id . '"/><t:DisplayName>User ' . $id . '</t:DisplayName>'
                . '<t:PhoneNumbers><t:Entry Key="BusinessPhone">10' . substr($id, 1) . '</t:Entry></t:PhoneNumbers>'
                . '</t:Contact></m:Items></m:GetItemResponseMessage>';
        }
        return [200, '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"><s:Body><m:GetItemResponse><m:ResponseMessages>' . $msgs . '</m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>'];
    }
);
assertSame([50, 5], $getBatches, 'chunks 55 contacts into 50 + 5 GetItem batches');
assertSame(55, count($fetched55), 'hydrates all 55 batched contacts');

// 6. Error response handling
$errXml = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages"><s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Error"><m:MessageText>Access is denied.</m:MessageText><m:ResponseCode>ErrorAccessDenied</m:ResponseCode></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';
assertThrows(static fn () => ExchangeEwsSync::parseFindItemResponse($errXml), 'throws on EWS FindItem Error response');

$getErrXml = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages"><s:Body><m:GetItemResponse><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Error"><m:MessageText>Impersonation denied.</m:MessageText><m:ResponseCode>ErrorImpersonateUserDenied</m:ResponseCode></m:GetItemResponseMessage></m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';
assertThrows(static fn () => ExchangeEwsSync::parseGetItemResponse($getErrXml), 'throws on fatal EWS GetItem Error response');

// 7. SSRF guard (blocks loopback/link-local/IMDS/unspecified/multicast/IPv4-mapped IPv6, allows RFC 1918 LAN)
assertSame('https://10.0.0.10/EWS/Exchange.asmx', ExchangeEwsSync::validateUrl('https://10.0.0.10/EWS/Exchange.asmx'), 'allow 10/8 LAN');
assertSame('https://172.16.10.20/EWS/Exchange.asmx', ExchangeEwsSync::validateUrl('https://172.16.10.20/EWS/Exchange.asmx'), 'allow 172.16/12 LAN');
assertSame('https://192.168.10.20/EWS/Exchange.asmx', ExchangeEwsSync::validateUrl('https://192.168.10.20/EWS/Exchange.asmx'), 'allow 192.168/16 LAN');
foreach ([
    'https://localhost/EWS/Exchange.asmx',
    'https://mail.localhost/EWS/Exchange.asmx',
    'https://127.0.0.1/EWS/Exchange.asmx',
    'https://169.254.169.254/EWS/Exchange.asmx',
    'https://0.0.0.0/EWS/Exchange.asmx',
    'https://224.0.0.1/EWS/Exchange.asmx',
    'https://[::1]/EWS/Exchange.asmx',
    'https://[::]/EWS/Exchange.asmx',
    'https://[fe80::1]/EWS/Exchange.asmx',
    'https://[ff02::1]/EWS/Exchange.asmx',
    'https://[::ffff:127.0.0.1]/EWS/Exchange.asmx',
    'https://[::ffff:169.254.169.254]/EWS/Exchange.asmx',
] as $blockedUrl) {
    assertThrows(static fn () => ExchangeEwsSync::validateUrl($blockedUrl), "reject SSRF URL {$blockedUrl}");
}
$resolved = ExchangeEwsSync::resolveSafeTarget('https://mail.example.local/EWS/Exchange.asmx', static fn (string $h): array => ['10.1.2.3']);
assertSame('10.1.2.3', $resolved['ip'], 'resolveSafeTarget pins LAN IP');
assertThrows(
    static fn () => ExchangeEwsSync::resolveSafeTarget('https://rebind.example/EWS/Exchange.asmx', static fn (string $h): array => ['10.1.2.3', '127.0.0.1']),
    'resolveSafeTarget rejects if any resolved IP is blocked'
);

// 8. DTD / Billion Laughs XML rejection
$dtdXml = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol">]><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/">&lol;</s:Envelope>';
assertThrows(static fn () => ExchangeEwsSync::parseFindItemResponse($dtdXml), 'reject FindItem XML with DOCTYPE/ENTITY');
assertThrows(static fn () => ExchangeEwsSync::parseGetItemResponse($dtdXml), 'reject GetItem XML with DOCTYPE/ENTITY');

// 9. HTTP 500 surfaces actionable <soap:Fault> before falling back to generic HTTP 500 error
$faultXml = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault><faultcode>a:ErrorNonExistentMailbox</faultcode><faultstring>The SMTP address has no mailbox associated with it.</faultstring></s:Fault></s:Body></s:Envelope>';
$faultMsg = '';
try {
    ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        10,
        false,
        static fn (): array => [500, $faultXml]
    );
} catch (RuntimeException $e) {
    $faultMsg = $e->getMessage();
}
assertSame(true, str_contains($faultMsg, 'The SMTP address has no mailbox associated with it.'), 'HTTP 500 surfaces SOAP faultstring');

$htmlErrMsg = '';
try {
    ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        10,
        false,
        static fn (): array => [500, '<html><body>Server Error</body></html>']
    );
} catch (RuntimeException $e) {
    $htmlErrMsg = $e->getMessage();
}
assertSame(true, str_contains($htmlErrMsg, 'HTTP 500'), 'HTTP 500 non-SOAP body falls back to generic HTTP 500');

// 10. Truncation throws on !$preview (within a single page AND on 200-page cap exhaustion)
$twoFindXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="2" IncludesLastItemInRange="true"><t:Items>'
    . '<t:Contact><t:ItemId Id="ID1"/></t:Contact>'
    . '<t:Contact><t:ItemId Id="ID2"/></t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$twoGetXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:GetItemResponse><m:ResponseMessages>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact><t:ItemId Id="ID1"/><t:DisplayName>One</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">1001</t:Entry></t:PhoneNumbers></t:Contact></m:Items></m:GetItemResponseMessage>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact><t:ItemId Id="ID2"/><t:DisplayName>Two</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">1002</t:Entry></t:PhoneNumbers></t:Contact></m:Items></m:GetItemResponseMessage>'
    . '</m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';

$twoHandler = static fn (string $u, string $b, string $us, string $p, int $a, bool $i, string $op = 'FindItem'): array => [200, $op === 'FindItem' ? $twoFindXml : $twoGetXml];

assertThrows(
    static fn () => ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        1,
        false,
        $twoHandler
    ),
    'throws on within-page truncation when !$preview'
);
$prevTrunc = ExchangeEwsSync::fetchLocal(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
    1,
    true,
    $twoHandler
);
assertSame(1, count($prevTrunc), 'preview allows within-page truncation');

$pageIdx = 0;
$pageErr = '';
try {
    ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        1000,
        false,
        static function (string $u, string $b, string $us, string $p, int $a, bool $i, string $op = 'FindItem') use (&$pageIdx): array {
            if ($op === 'FindItem') {
                $pageIdx++;
                $xml = '<?xml version="1.0" encoding="utf-8"?>'
                    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
                    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
                    . '<m:RootFolder IndexedPagingOffset="' . $pageIdx . '" IncludesLastItemInRange="false"><t:Items>'
                    . '<t:Contact><t:ItemId Id="P' . $pageIdx . '"/></t:Contact>'
                    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';
                return [200, $xml];
            }
            $xml = '<?xml version="1.0" encoding="utf-8"?>'
                . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
                . '<s:Body><m:GetItemResponse><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items>'
                . '<t:Contact><t:ItemId Id="P' . $pageIdx . '"/><t:DisplayName>C' . $pageIdx . '</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">100' . $pageIdx . '</t:Entry></t:PhoneNumbers></t:Contact>'
                . '</m:Items></m:GetItemResponseMessage></m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';
            return [200, $xml];
        }
    );
} catch (RuntimeException $e) {
    $pageErr = $e->getMessage();
}
assertSame(200, $pageIdx, 'ran all 200 pages before throwing on has_more=true');
assertSame(true, str_contains($pageErr, '200 pages'), 'throws clear 200-page truncation error');

// 14. fetchLocalWithMeta reports total FindItem items and effective access mode (own / delegate / impersonation)
$metaRes = ExchangeEwsSync::fetchLocalWithMeta(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
    500,
    true,
    $twoHandler
);
assertSame(2, count($metaRes['rows']), 'fetchLocalWithMeta returns hydrated rows');
assertSame(2, $metaRes['total_items'], 'fetchLocalWithMeta reports FindItem total item count');
assertSame('own', $metaRes['access_mode'], 'fetchLocalWithMeta reports own mailbox when mailbox_email is empty');

$metaImpCalls = 0;
$metaImp = ExchangeEwsSync::fetchLocalWithMeta(
    [
        'ews_url'        => 'https://mail.example.local/EWS/Exchange.asmx',
        'username'       => 'svc@example.local',
        'password'       => 'p',
        'mailbox_email'  => 'shared@example.local',
        'mailbox_access' => 'auto',
    ],
    500,
    true,
    static function (string $u, string $b, string $us, string $p, int $a, bool $i, string $op = 'FindItem') use (&$metaImpCalls, $twoFindXml, $twoGetXml): array {
        $metaImpCalls++;
        if ($op === 'FindItem' && !str_contains($b, 'ExchangeImpersonation')) {
            return [200, '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages"><s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Error"><m:MessageText>The specified folder could not be found in the store.</m:MessageText><m:ResponseCode>ErrorFolderNotFound</m:ResponseCode></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>'];
        }
        return [200, $op === 'FindItem' ? $twoFindXml : $twoGetXml];
    }
);
assertSame('impersonation', $metaImp['access_mode'], 'fetchLocalWithMeta reports impersonation after auto fallback');
assertSame(3, $metaImpCalls, 'auto fallback executed delegate FindItem -> impersonation FindItem -> impersonation GetItem');

// 15. Case-only differing Base64 EWS ItemIds (copied contacts in same folder) do not collide in utf8mb4_general_ci
$caseA = 'AAMkAGFjMTE1OTUwLTA2NjgtNDk5ZS05MGMwLWM1MDk1NTU1NTU1NQBGAAAAAABBBBBCCCCCAbCd';
$caseB = 'AAMkAGFjMTE1OTUwLTA2NjgtNDk5ZS05MGMwLWM1MDk1NTU1NTU1NQBGAAAAAABBBBBCCCCCaBcD';
$caseGetXml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:GetItemResponse><m:ResponseMessages>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
    . '<t:ItemId Id="' . $caseA . '"/><t:DisplayName>Original Contact</t:DisplayName>'
    . '<t:PhoneNumbers><t:Entry Key="MobilePhone">+49 170 1111111</t:Entry></t:PhoneNumbers>'
    . '</t:Contact></m:Items></m:GetItemResponseMessage>'
    . '<m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Contact>'
    . '<t:ItemId Id="' . $caseB . '"/><t:DisplayName>Copied Contact</t:DisplayName>'
    . '<t:PhoneNumbers><t:Entry Key="MobilePhone">+49 170 2222222</t:Entry></t:PhoneNumbers>'
    . '</t:Contact></m:Items></m:GetItemResponseMessage>'
    . '</m:ResponseMessages></m:GetItemResponse></s:Body></s:Envelope>';
$caseRows = ExchangeEwsSync::parseGetItemResponse($caseGetXml)['rows'];
$hashA = ExchangeEwsSync::externalIdFor($caseA);
$hashB = ExchangeEwsSync::externalIdFor($caseB);
assertSame(2, count($caseRows), 'case-only differing Base64 ItemIds both survive parsing');
assertSame(true, $hashA !== $hashB && strtolower($hashA) !== strtolower($hashB), 'hashed external_ids remain distinct under case-insensitive collation');
assertSame(true, preg_match('/^ews-[0-9a-f]{64}$/', $hashA) === 1, 'externalIdFor produces 68-char lowercase ews-<sha256>');

// 16. Legacy raw Base64 external_id migrates in-place via UPDATE (0 deletes, no bulk-delete approval prompt)
$legacyExisting = [
    $hashA => [
        'id'           => 42,
        'external_id'  => $caseA,
        'display_name' => 'Original Contact',
        'first_name'   => '',
        'last_name'    => '',
        'company'      => '',
        'phone_work'   => '',
        'phone_mobile' => '+49 170 1111111',
        'phone_other'  => '',
        'email'        => '',
    ],
];
$migPlan = ExchangeEwsSync::plan($legacyExisting, $caseRows);
assertSame(0, count($migPlan['delete']), 'legacy Base64 external_id is not deleted on upgrade');
assertSame(1, count($migPlan['update']), 'legacy Base64 external_id upgrades in-place');
assertSame($hashA, $migPlan['update'][0]['external_id'], 'upgrade sets canonical lowercase hash');
assertSame(1, count($migPlan['insert']), 'copied contact inserts alongside upgraded original');

// 17. Live MariaDB utf8mb4_general_ci UNIQUE(source, external_id) regression test (when EWS_TEST_DSN is configured)
$dsn = (string) (getenv('EWS_TEST_DSN') ?: '');
if ($dsn !== '') {
    $db = new PDO($dsn, (string) (getenv('EWS_TEST_USER') ?: 'root'), (string) (getenv('EWS_TEST_PASSWORD') ?: ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $db->exec('CREATE TABLE IF NOT EXISTS phonebook_contacts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        source VARCHAR(40) NOT NULL DEFAULT "manual",
        external_id VARCHAR(191) NULL,
        display_name VARCHAR(150) NOT NULL DEFAULT "",
        first_name VARCHAR(80) NOT NULL DEFAULT "",
        last_name VARCHAR(80) NOT NULL DEFAULT "",
        company VARCHAR(120) NOT NULL DEFAULT "",
        phone_work VARCHAR(40) NOT NULL DEFAULT "",
        phone_mobile VARCHAR(40) NOT NULL DEFAULT "",
        phone_other VARCHAR(40) NOT NULL DEFAULT "",
        email VARCHAR(191) NOT NULL DEFAULT "",
        UNIQUE KEY source (source, external_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    $db->prepare('DELETE FROM phonebook_contacts WHERE source = ?')->execute([ExchangeEwsSync::SOURCE]);

    // Seed a legacy 0.1.2 raw Base64 row, then sync both $caseA and $caseB (case-only difference in Base64)
    $db->prepare('INSERT INTO phonebook_contacts (source, external_id, display_name, phone_mobile) VALUES (?, ?, ?, ?)')
        ->execute([ExchangeEwsSync::SOURCE, $caseA, 'Original Contact', '+49 170 1111111']);
    $res = ExchangeEwsSync::reconcile($db, $caseRows, 'fp1', 'fp1', null, false);
    assertSame(true, empty($res['preview']), 'reconcile applies cleanly without false bulk-delete preview');
    assertSame(1, $res['update'], 'MariaDB upgraded legacy row in-place');
    assertSame(1, $res['insert'], 'MariaDB inserted case-only-differing copied contact without 1062');
    assertSame(0, $res['delete'], 'MariaDB deleted 0 rows');
    assertSame(2, count(ExchangeEwsSync::existing($db)), 'both contacts stored distinctly in utf8mb4_general_ci table');

    // Defensive upsert: re-applying an insert plan for an already-present external_id must never throw 1062
    $upsertRes = ExchangeEwsSync::apply($db, ['insert' => array_values($caseRows), 'update' => [], 'delete' => []]);
    assertSame(2, $upsertRes['insert'], 'apply() upserts duplicate inserts cleanly without SQLSTATE 23000');
    $db->prepare('DELETE FROM phonebook_contacts WHERE source = ?')->execute([ExchangeEwsSync::SOURCE]);
}

echo "exchange-ews-sync: ALL TESTS PASSED\n";
