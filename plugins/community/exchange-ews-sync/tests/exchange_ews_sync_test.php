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

echo "exchange-ews-sync: ALL TESTS PASSED\n";
