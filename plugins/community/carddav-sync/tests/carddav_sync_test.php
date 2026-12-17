<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/CardDavSync.php';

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
    'https://cloud.example.com/remote.php/dav/addressbooks/users/alice/contacts/',
    CardDavSync::validateUrl('https://cloud.example.com/remote.php/dav/addressbooks/users/alice/contacts/'),
    'valid https CardDAV URL'
);
assertThrows(static fn () => CardDavSync::validateUrl('file:///etc/passwd'), 'reject file:// URL');
assertThrows(static fn () => CardDavSync::validateUrl('https://user:pass@cloud.example.com/dav/'), 'reject embedded creds');
assertThrows(static fn () => CardDavSync::validateUrl('https://cloud.example.com/../secret'), 'reject traversal');

// 2. vCard parsing (folded lines, types, fax ignored, tel: URI)
$vcard = "BEGIN:VCARD\r\n"
    . "VERSION:3.0\r\n"
    . "UID:urn:uuid:abc-123\r\n"
    . "FN:Ada Love\r\n"
    . " lace\r\n"
    . "N:Lovelace;Ada;;;\r\n"
    . "ORG:Analytical Engines\\, Ltd.;R&D\r\n"
    . "TEL;TYPE=WORK,VOICE:+44 20 7946 0001\r\n"
    . "TEL;TYPE=CELL:tel:+447700900123\r\n"
    . "TEL;TYPE=WORK,FAX:+44 20 7946 9999\r\n"
    . "TEL;TYPE=HOME:+44 20 7946 0002\r\n"
    . "EMAIL;TYPE=WORK:ada@example.com\r\n"
    . "END:VCARD\r\n";

$row = CardDavSync::rowFromVcard($vcard);
assertSame('urn:uuid:abc-123', $row['external_id'] ?? null, 'UID extracted');
assertSame('Ada Lovelace', $row['display_name'] ?? null, 'folded FN unfolded');
assertSame('Ada', $row['first_name'] ?? null, 'N first name');
assertSame('Lovelace', $row['last_name'] ?? null, 'N last name');
assertSame('Analytical Engines, Ltd.', $row['company'] ?? null, 'ORG unescaped');
assertSame('+44 20 7946 0001', $row['phone_work'] ?? null, 'WORK phone');
assertSame('+447700900123', $row['phone_mobile'] ?? null, 'CELL phone with tel: stripped');
assertSame('+44 20 7946 0002', $row['phone_other'] ?? null, 'HOME phone, FAX ignored');
assertSame('ada@example.com', $row['email'] ?? null, 'email extracted');

// Contact without phone is skipped
assertSame(null, CardDavSync::rowFromVcard("BEGIN:VCARD\nUID:no-tel\nFN:No Phone\nEND:VCARD"), 'contact without phone skipped');

// 3. Multistatus XML parsing via fetchLocal mock
$xml = '<?xml version="1.0" encoding="utf-8"?>'
    . '<d:multistatus xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
    . '<d:response><d:href>/dav/ada.vcf</d:href><d:propstat><d:prop>'
    . '<card:address-data>' . htmlspecialchars($vcard, ENT_XML1) . '</card:address-data>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
    . '</d:multistatus>';

$fetched = CardDavSync::fetchLocal(
    ['addressbook_url' => 'https://cloud.example.com/dav/', 'username' => 'alice', 'password' => 'secret'],
    100,
    false,
    static function (string $method, string $url, array $headers, string $body, string $user, string $pass, bool $insecure) use ($xml): array {
        assertSame('REPORT', $method, 'uses REPORT');
        assertSame('alice', $user, 'passes username');
        return [207, $xml];
    }
);
assertSame(1, count($fetched), 'parsed 1 contact from multistatus');
assertSame('Ada Lovelace', $fetched['urn:uuid:abc-123']['display_name'] ?? null, 'multistatus contact name');

// 4. Plan & reviewPlan safety
$existing = [
    'id-1' => ['id' => 1, 'external_id' => 'id-1', 'display_name' => 'Old One', 'first_name' => '', 'last_name' => '', 'company' => '', 'phone_work' => '100', 'phone_mobile' => '', 'phone_other' => '', 'email' => ''],
    'id-2' => ['id' => 2, 'external_id' => 'id-2', 'display_name' => 'Old Two', 'first_name' => '', 'last_name' => '', 'company' => '', 'phone_work' => '200', 'phone_mobile' => '', 'phone_other' => '', 'email' => ''],
];
$plan = CardDavSync::plan($existing, $fetched);
$review = CardDavSync::reviewPlan($plan, $existing, count($fetched), 'src-a', 'src-a');
assertSame(1, $review['insert'], '1 insert planned');
assertSame(2, $review['delete'], '2 deletes planned');
assertSame(true, $review['requires_approval'], 'bulk delete requires approval');

// 5. SSRF guard (blocks loopback/link-local/IMDS/unspecified/multicast/IPv4-mapped IPv6, allows RFC 1918 LAN)
assertSame('https://10.0.0.5/dav/', CardDavSync::validateUrl('https://10.0.0.5/dav/'), 'allow 10/8 LAN');
assertSame('https://172.16.1.2/dav/', CardDavSync::validateUrl('https://172.16.1.2/dav/'), 'allow 172.16/12 LAN');
assertSame('https://192.168.1.50/dav/', CardDavSync::validateUrl('https://192.168.1.50/dav/'), 'allow 192.168/16 LAN');
foreach ([
    'https://localhost/dav/',
    'https://sub.localhost/dav/',
    'https://127.0.0.1/dav/',
    'https://127.1.2.3/dav/',
    'https://169.254.169.254/latest/meta-data/',
    'https://0.0.0.0/dav/',
    'https://224.0.0.1/dav/',
    'https://[::1]/dav/',
    'https://[::]/dav/',
    'https://[fe80::1]/dav/',
    'https://[ff02::1]/dav/',
    'https://[::ffff:127.0.0.1]/dav/',
    'https://[::ffff:169.254.169.254]/dav/',
] as $blockedUrl) {
    assertThrows(static fn () => CardDavSync::validateUrl($blockedUrl), "reject SSRF URL {$blockedUrl}");
}
$resolved = CardDavSync::resolveSafeTarget('https://dav.corp.local/books/', static fn (string $h): array => ['192.168.1.50']);
assertSame('192.168.1.50', $resolved['ip'], 'resolveSafeTarget pins LAN IP');
assertThrows(
    static fn () => CardDavSync::resolveSafeTarget('https://rebind.example/dav/', static fn (string $h): array => ['192.168.1.50', '169.254.169.254']),
    'resolveSafeTarget rejects if any DNS record is blocked'
);
assertThrows(
    static fn () => CardDavSync::resolveSafeTarget('https://rebind6.example/dav/', static fn (string $h): array => ['::ffff:127.0.0.1']),
    'resolveSafeTarget rejects IPv4-mapped loopback'
);

// 6. DTD / Billion Laughs XML rejection
$dtdXml = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol">]><d:multistatus xmlns:d="DAV:">&lol;</d:multistatus>';
assertThrows(static fn () => CardDavSync::parseMultistatusXml($dtdXml), 'reject XML with DOCTYPE/ENTITY');

// 7. Truncation throws on !$preview when (max + 1)th valid contact exists
$vcard2 = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:urn:uuid:def-456\r\nFN:Grace Hopper\r\nTEL:+1 202 555 0101\r\nEND:VCARD\r\n";
$xmlTwo = '<?xml version="1.0" encoding="utf-8"?>'
    . '<d:multistatus xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
    . '<d:response><d:href>/dav/1.vcf</d:href><d:propstat><d:prop><card:address-data>' . htmlspecialchars($vcard, ENT_XML1) . '</card:address-data></d:prop></d:propstat></d:response>'
    . '<d:response><d:href>/dav/2.vcf</d:href><d:propstat><d:prop><card:address-data>' . htmlspecialchars($vcard2, ENT_XML1) . '</card:address-data></d:prop></d:propstat></d:response>'
    . '</d:multistatus>';
assertThrows(
    static fn () => CardDavSync::fetchLocal(
        ['addressbook_url' => 'https://cloud.example.com/dav/'],
        1,
        false,
        static fn (): array => [207, $xmlTwo]
    ),
    'fetchLocal throws on non-preview truncation'
);
$previewOne = CardDavSync::fetchLocal(
    ['addressbook_url' => 'https://cloud.example.com/dav/'],
    1,
    true,
    static fn (): array => [207, $xmlTwo]
);
assertSame(1, count($previewOne), 'preview allows truncation to $max');

// 8. CHARSET / QUOTED-PRINTABLE UTF-8 conversion and single-pass unescaping + escaped semicolon splitting
$qpVcard = "BEGIN:VCARD\r\n"
    . "VERSION:2.1\r\n"
    . "UID:qp-1\r\n"
    . "FN;CHARSET=ISO-8859-1;ENCODING=QUOTED-PRINTABLE:Hans M=FCller\r\n"
    . "N;CHARSET=WINDOWS-1254;ENCODING=QUOTED-PRINTABLE:=D6zt=FCrk;=C7a=F0la;;;\r\n"
    . "ORG:Acme\\; Partners\\, Inc.;Sales\r\n"
    . "TEL:+49 30 123456\r\n"
    . "END:VCARD\r\n";
$qpRow = CardDavSync::rowFromVcard($qpVcard);
assertSame('Hans Müller', $qpRow['display_name'] ?? null, 'ISO-8859-1 quoted-printable FN decoded to UTF-8');
assertSame('Öztürk', $qpRow['last_name'] ?? null, 'WINDOWS-1254 quoted-printable surname decoded to UTF-8');
assertSame('Çağla', $qpRow['first_name'] ?? null, 'WINDOWS-1254 quoted-printable given name decoded to UTF-8');
assertSame('Acme; Partners, Inc.', $qpRow['company'] ?? null, 'escaped semicolon in ORG preserved');

$escVcard = "BEGIN:VCARD\r\n"
    . "VERSION:3.0\r\n"
    . "UID:esc-1\r\n"
    . "FN:Foo\\\\nBar\\nBaz\r\n"
    . "N:Doe\\;Sr.;Jane;;;\r\n"
    . "ORG:Backslash\\\\;Dept\r\n"
    . "TEL:+15550009999\r\n"
    . "END:VCARD\r\n";
$escRow = CardDavSync::rowFromVcard($escVcard);
assertSame('Foo\\nBar Baz', $escRow['display_name'] ?? null, 'single-pass unescape keeps literal \\n after escaped backslash');
assertSame('Doe;Sr.', $escRow['last_name'] ?? null, 'escaped semicolon in N surname preserved');
assertSame('Jane', $escRow['first_name'] ?? null, 'N first name after escaped semicolon');
assertSame('Backslash\\', $escRow['company'] ?? null, 'escaped backslash before ORG delimiter splits properly');

echo "carddav-sync: ALL TESTS PASSED\n";
