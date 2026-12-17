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

// 2. SOAP FindItem builder
$soap = ExchangeEwsSync::buildFindItemSoap(0, 250, 'shared@example.local');
assertSame(true, str_contains($soap, '<t:EmailAddress>shared@example.local</t:EmailAddress>'), 'includes shared mailbox email');
assertThrows(static fn () => ExchangeEwsSync::buildFindItemSoap(0, 250, 'not-an-email'), 'reject invalid mailbox email');

// 3. Paginated EWS SOAP response parsing via fetchLocal mock
$page1 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="1" IncludesLastItemInRange="false"><t:Items>'
    . '<t:Contact>'
    . '<t:ItemId Id="AAMkAGE1"/>'
    . '<t:DisplayName>Grace Hopper</t:DisplayName>'
    . '<t:GivenName>Grace</t:GivenName>'
    . '<t:Surname>Hopper</t:Surname>'
    . '<t:CompanyName>US Navy</t:CompanyName>'
    . '<t:PhoneNumbers>'
    . '<t:Entry Key="BusinessPhone">+1 202 555 0101</t:Entry>'
    . '<t:Entry Key="MobilePhone">+1 202 555 0199</t:Entry>'
    . '<t:Entry Key="BusinessFax">+1 202 555 0999</t:Entry>'
    . '</t:PhoneNumbers>'
    . '<t:EmailAddresses><t:Entry Key="EmailAddress1">grace@example.local</t:Entry></t:EmailAddresses>'
    . '</t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$page2 = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="2" IncludesLastItemInRange="true"><t:Items>'
    . '<t:Contact>'
    . '<t:ItemId Id="AAMkAGE2"/>'
    . '<t:DisplayName>Alan Turing</t:DisplayName>'
    . '<t:PhoneNumbers><t:Entry Key="PrimaryPhone">+44 1908 640404</t:Entry></t:PhoneNumbers>'
    . '</t:Contact>'
    . '<t:Contact>'
    . '<t:ItemId Id="AAMkNO_PHONE"/>'
    . '<t:DisplayName>No Phone Person</t:DisplayName>'
    . '</t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';

$calls = 0;
$fetched = ExchangeEwsSync::fetchLocal(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'CORP\\pbx', 'password' => 'secret', 'auth_type' => 'ntlm'],
    100,
    false,
    static function (string $url, string $body, string $user, string $pass, int $authMask, bool $insecure) use (&$calls, $page1, $page2): array {
        $calls++;
        assertSame(CURLAUTH_NTLM, $authMask, 'uses NTLM auth');
        return [200, $calls === 1 ? $page1 : $page2];
    }
);

assertSame(2, $calls, 'paginated across 2 pages');
assertSame(2, count($fetched), 'parsed 2 contacts with phone numbers and skipped no-phone contact');
assertSame('Grace Hopper', $fetched['AAMkAGE1']['display_name'] ?? null, 'page 1 contact display name');
assertSame('+1 202 555 0101', $fetched['AAMkAGE1']['phone_work'] ?? null, 'page 1 BusinessPhone');
assertSame('+1 202 555 0199', $fetched['AAMkAGE1']['phone_mobile'] ?? null, 'page 1 MobilePhone');
assertSame('', $fetched['AAMkAGE1']['phone_other'] ?? null, 'BusinessFax ignored');
assertSame('grace@example.local', $fetched['AAMkAGE1']['email'] ?? null, 'page 1 email');
assertSame('+44 1908 640404', $fetched['AAMkAGE2']['phone_work'] ?? null, 'page 2 PrimaryPhone');

// 4. Error response handling
$errXml = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages"><s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Error"><m:MessageText>Access is denied.</m:MessageText><m:ResponseCode>ErrorAccessDenied</m:ResponseCode></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';
assertThrows(static fn () => ExchangeEwsSync::parseFindItemResponse($errXml), 'throws on EWS Error response');

// 5. SSRF guard (blocks loopback/link-local/IMDS/unspecified/multicast/IPv4-mapped IPv6, allows RFC 1918 LAN)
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

// 6. DTD / Billion Laughs XML rejection
$dtdXml = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol">]><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/">&lol;</s:Envelope>';
assertThrows(static fn () => ExchangeEwsSync::parseFindItemResponse($dtdXml), 'reject XML with DOCTYPE/ENTITY');

// 7. HTTP 500 surfaces actionable <soap:Fault> before falling back to generic HTTP 500 error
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

// 8. Truncation throws on !$preview (within a single page AND on 200-page cap exhaustion)
$twoInOnePage = '<?xml version="1.0" encoding="utf-8"?>'
    . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
    . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
    . '<m:RootFolder IndexedPagingOffset="2" IncludesLastItemInRange="true"><t:Items>'
    . '<t:Contact><t:ItemId Id="ID1"/><t:DisplayName>One</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">1001</t:Entry></t:PhoneNumbers></t:Contact>'
    . '<t:Contact><t:ItemId Id="ID2"/><t:DisplayName>Two</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">1002</t:Entry></t:PhoneNumbers></t:Contact>'
    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';
assertThrows(
    static fn () => ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        1,
        false,
        static fn (): array => [200, $twoInOnePage]
    ),
    'throws on within-page truncation when !$preview'
);
$prevTrunc = ExchangeEwsSync::fetchLocal(
    ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
    1,
    true,
    static fn (): array => [200, $twoInOnePage]
);
assertSame(1, count($prevTrunc), 'preview allows within-page truncation');

$pageIdx = 0;
$pageErr = '';
try {
    ExchangeEwsSync::fetchLocal(
        ['ews_url' => 'https://mail.example.local/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
        1000,
        false,
        static function () use (&$pageIdx): array {
            $pageIdx++;
            $xml = '<?xml version="1.0" encoding="utf-8"?>'
                . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages" xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types">'
                . '<s:Body><m:FindItemResponse><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
                . '<m:RootFolder IndexedPagingOffset="' . $pageIdx . '" IncludesLastItemInRange="false"><t:Items>'
                . '<t:Contact><t:ItemId Id="P' . $pageIdx . '"/><t:DisplayName>C' . $pageIdx . '</t:DisplayName><t:PhoneNumbers><t:Entry Key="BusinessPhone">100' . $pageIdx . '</t:Entry></t:PhoneNumbers></t:Contact>'
                . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></m:FindItemResponse></s:Body></s:Envelope>';
            return [200, $xml];
        }
    );
} catch (RuntimeException $e) {
    $pageErr = $e->getMessage();
}
assertSame(200, $pageIdx, 'ran all 200 pages before throwing on has_more=true');
assertSame(true, str_contains($pageErr, '200 pages'), 'throws clear 200-page truncation error');

echo "exchange-ews-sync: ALL TESTS PASSED\n";
