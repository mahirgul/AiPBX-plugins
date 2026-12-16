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

echo "carddav-sync: ALL TESTS PASSED\n";
