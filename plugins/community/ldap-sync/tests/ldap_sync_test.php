<?php

declare(strict_types=1);

/**
 * Unit tests for the directory → phonebook mapping and the sync plan.
 * Run with: php plugins/community/ldap-sync/tests/ldap_sync_test.php
 */
require_once dirname(__DIR__) . '/lib/LdapSync.php';

$asserts = 0;
$assert = static function (bool $condition, string $msg) use (&$asserts): void {
    $asserts++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
};

$defaults = [];
foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/plugin.json'), true)['settings_schema'] as $f) {
    $defaults[$f['key']] = (string) $f['default'];
}
$map = LdapSync::attributeMap($defaults);
$assert(count($map) === 8 && $map['phone_work'] === 'telephonenumber', 'default attributes are mapped, lower-case');
$assert(!isset(LdapSync::attributeMap(['attr_name' => 'cn) (x'])['display_name']), 'an attribute name with filter characters is refused');
$assert(LdapSync::idAttribute($defaults) === 'objectguid', 'default id attribute is lower-case');
$idRejected = false;
try {
    LdapSync::idAttribute(['attr_id' => 'objectGUID)(']);
} catch (InvalidArgumentException) {
    $idRejected = true;
}
$assert($idRejected, 'an id attribute name with invalid characters is refused');

$entry = static fn(array $a, string $dn = 'CN=Ayse Yilmaz,OU=Staff,DC=example,DC=local'): array =>
    array_map(static fn($v) => is_array($v) ? $v : ['count' => 1, 0 => $v], $a) + ['dn' => $dn];

$row = LdapSync::rowFromEntry($entry(['displayname' => 'Ayşe Yılmaz', 'telephonenumber' => '+90 (212) 555-00-01',
    'mail' => 'ayse@example.com', 'company' => 'Acme', 'objectguid' => "\x01\x02\xff\xfe"]), $map, 'objectguid');
$assert($row !== null && $row['display_name'] === 'Ayşe Yılmaz', 'a person with a number becomes a contact');
$assert($row['phone_work'] === '+90 212 5550001', 'the number keeps digits, + and spaces only');
$assert($row['external_id'] === '0102fffe', 'a binary objectGUID is kept as hex');

$row = LdapSync::rowFromEntry($entry(['givenname' => 'Kemal', 'sn' => 'Kaya', 'mobile' => '0532 111 22 33', 'mail' => 'not-a-mail']), $map, 'objectguid');
$assert($row['display_name'] === 'Kemal Kaya', 'no display name: first and last name');
$assert($row['email'] === '', 'a broken e-mail address is dropped, not the contact');
$assert($row['external_id'] === 'cn=ayse yilmaz,ou=staff,dc=example,dc=local', 'no id attribute: the DN');

$assert(LdapSync::rowFromEntry($entry(['displayname' => 'No Number']), $map) === null, 'nobody without a number');
$assert(LdapSync::rowFromEntry($entry(['telephonenumber' => '1234']), $map) === null, 'nobody without a name');

$a = LdapSync::rowFromEntry($entry(['displayname' => 'A', 'telephonenumber' => '1'], 'cn=a'), $map);
$b = LdapSync::rowFromEntry($entry(['displayname' => 'B', 'telephonenumber' => '2'], 'cn=b'), $map);
$c = LdapSync::rowFromEntry($entry(['displayname' => 'C', 'telephonenumber' => '3'], 'cn=c'), $map);
$existing = ['cn=a' => $a + ['id' => 1], 'cn=b' => $b + ['id' => 2], 'cn=gone' => $a + ['id' => 3, 'external_id' => 'cn=gone']];
$b2 = ['phone_work' => '22'] + $b;
$plan = LdapSync::plan($existing, ['cn=a' => $a, 'cn=b' => $b2, 'cn=c' => $c]);
$assert(count($plan['insert']) === 1 && $plan['insert'][0]['display_name'] === 'C', 'a new person is added');
$assert(count($plan['update']) === 1 && $plan['update'][0]['id'] === 2 && $plan['update'][0]['phone_work'] === '22', 'a changed number is updated');
$assert($plan['delete'] === [3], 'a person who left the directory is removed');
$assert(LdapSync::plan($existing, ['cn=a' => $a]) === ['insert' => [], 'update' => [], 'delete' => [2, 3]], 'unchanged people are left alone');

$source = LdapSync::sourceFingerprint($defaults);
$bulk = ['insert' => [], 'update' => [], 'delete' => range(11, 1000)];
$review = LdapSync::reviewPlan($bulk, array_fill(0, 1000, $a), 10, $source, $source);
$assert($review['requires_approval'] && $review['delete'] === 990, 'a partial-looking bulk loss needs approval');
$assert(!LdapSync::reviewPlan($plan, $existing, 3, $source, $source)['requires_approval'], 'one normal departure stays automatic');
$changedSource = LdapSync::sourceFingerprint(['filter' => '(department=sales)'] + $defaults);
$assert(LdapSync::reviewPlan($plan, $existing, 3, $changedSource, $source)['requires_approval'], 'a changed search filter requires preview');
$assert(LdapSync::reviewPlan($bulk, array_fill(0, 1000, $a), 10, $changedSource, $source)['approval'] !== $review['approval'], 'approval belongs to one source');

// SSRF, LAN-only plaintext/skip_cert_check, and validate-settings checks
foreach (['127.0.0.1', '169.254.169.254', '100.100.100.200', '100.64.0.1', '::1', 'fe80::1', 'fd00:ec2::254', '64:ff9b::127.0.0.1', '2002:7f00:0001::1', '2001:0000::1', '224.0.0.1'] as $badIp) {
    $assert(LdapSync::isBlockedIp($badIp), "blocked IP rejected: {$badIp}");
}
foreach (['10.0.0.5', '172.16.0.10', '192.168.1.20', 'fd12:3456::10'] as $lanIp) {
    $assert(!LdapSync::isBlockedIp($lanIp) && LdapSync::isPrivateLanIp($lanIp), "LAN IP allowed: {$lanIp}");
}
$assert(!LdapSync::isPrivateLanIp('93.184.215.14') && !LdapSync::isPrivateLanIp('fd00:ec2::254'), 'public and IMDS IPv6 are not private LAN');

$lanTarget = LdapSync::validateTarget(['host' => 'dc1.corp.local', 'security' => 'none'], static fn(): array => ['192.168.1.10']);
$assert($lanTarget['port'] === 389 && $lanTarget['security'] === 'none', 'plaintext LDAP allowed on private LAN');

foreach ([
    ['host' => 'localhost', 'security' => 'ldaps'],
    ['host' => '127.0.0.1', 'security' => 'ldaps'],
    ['host' => '169.254.169.254', 'security' => 'ldaps'],
    ['host' => '93.184.215.14', 'security' => 'none'],
    ['host' => '93.184.215.14', 'security' => 'ldaps', 'skip_cert_check' => '1'],
    ['host' => '192.168.1.10', 'security' => 'invalid'],
    ['host' => '192.168.1.10', 'security' => 'ldaps', 'port' => '99999'],
] as $badTarget) {
    $rejected = false;
    try {
        LdapSync::validateTarget($badTarget);
    } catch (RuntimeException) {
        $rejected = true;
    }
    $assert($rejected, 'unsafe LDAP target rejected: ' . json_encode($badTarget));
}

$validator = require dirname(__DIR__) . '/admin/validate-settings.php';
$rejected = false;
try {
    $validator(['host' => '192.168.1.10', 'security' => 'ldaps', 'bind_dn' => 'cn=read', 'bind_password' => '']);
} catch (InvalidArgumentException) {
    $rejected = true;
}
$assert($rejected, 'validate-settings rejects bind_dn without bind_password');
$validator(['host' => '192.168.1.10', 'security' => 'ldaps', 'bind_dn' => 'cn=read', 'bind_password' => 'secret']);
$assert(true, 'validate-settings accepts valid LAN LDAPS config');

// Two directories (two Active Directory domains of one company)
$assert(count(LdapSync::directories($defaults)) === 1, 'one directory unless the second is turned on');
$assert(count(LdapSync::directories(['second_directory' => '1', 'host_2' => ''] + $defaults)) === 1, 'the second directory needs a server');
$two = ['host' => 'dc1.a.local', 'bind_dn' => 'reader@a.local', 'bind_password' => 'pa', 'base_dn' => 'DC=a,DC=local',
    'second_directory' => '1', 'host_2' => 'dc1.b.local', 'security_2' => 'starttls', 'bind_dn_2' => 'reader@b.local',
    'bind_password_2' => 'pb', 'base_dn_2' => 'DC=b,DC=local', 'filter_2' => ''] + $defaults;
$dirs = LdapSync::directories($two);
$assert(count($dirs) === 2 && $dirs[0]['host'] === 'dc1.a.local' && $dirs[0]['bind_password'] === 'pa', 'the first directory keeps its own connection');
$assert($dirs[1]['host'] === 'dc1.b.local' && $dirs[1]['security'] === 'starttls' && $dirs[1]['bind_dn'] === 'reader@b.local'
    && $dirs[1]['bind_password'] === 'pb' && $dirs[1]['base_dn'] === 'DC=b,DC=local', 'the second directory has its own connection, user and base');
$assert($dirs[1]['filter'] === $defaults['filter'] && LdapSync::attributeMap($dirs[1]) === $map, 'the second directory shares the filter (when empty) and the attributes');

$rowsA = ['ga1' => ['display_name' => 'Mario Rossi', 'email' => 'mario.rossi@a.example', 'phone_work' => '1001'] + $a,
    'ga2' => ['display_name' => 'Reception', 'email' => '', 'phone_work' => '1000'] + $a];
$rowsB = ['gb1' => ['display_name' => 'Marco Rossi', 'email' => 'marco.rossi@b.example', 'phone_work' => '2001'] + $a,
    'gb2' => ['display_name' => 'Mario Rossi (B)', 'email' => 'MARIO.ROSSI@a.example', 'phone_work' => '2002'] + $a,
    'gb3' => ['display_name' => 'Reception B', 'email' => '', 'phone_work' => '2000'] + $a];
$asked = [];
$merged = LdapSync::fetchAll($two, 20000, false, static function (array $d) use (&$asked, $rowsA, $rowsB): array {
    $asked[] = $d['host'];
    return $d['host'] === 'dc1.a.local' ? $rowsA : $rowsB;
});
$assert($asked === ['dc1.a.local', 'dc1.b.local'], 'both directories are read');
$assert(array_keys($merged) === ['ga1', 'ga2', 'gb1', 'gb3'], 'the people of both directories are joined');
$assert($merged['ga1']['phone_work'] === '1001', 'the same person in both (same e-mail address) is kept once, as the first directory has them');
$assert(count(LdapSync::merge([['x' => ['email' => 'same@x'] + $a, 'y' => ['email' => 'same@x'] + $a]])) === 2, 'inside one directory nothing is merged');
$failed = '';
try {
    LdapSync::fetchAll($two, 20000, false, static function (array $d) use ($rowsA): array {
        if ($d['host'] === 'dc1.b.local') {
            throw new RuntimeException('Sign-in to the directory failed: Invalid credentials');
        }
        return $rowsA;
    });
} catch (RuntimeException $e) {
    $failed = $e->getMessage();
}
$assert($failed === 'dc1.b.local: Sign-in to the directory failed: Invalid credentials', 'a directory that cannot be read stops the read, named by its server');
$assert(LdapSync::sourceFingerprint(['second_directory' => '0', 'host_2' => 'dc1.b.local'] + $defaults) === $source, 'one directory: the fingerprint is as before, so no new approval after the update');
$assert(LdapSync::sourceFingerprint($two) !== LdapSync::sourceFingerprint(['second_directory' => '0'] + $two), 'adding a second directory requires a preview');

$validate = require dirname(__DIR__) . '/admin/validate-settings.php';
$validateErr = static function (array $cfg) use ($validate): ?string {
    try {
        $validate($cfg);
        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
$assert($validateErr(['host' => '192.168.1.10', 'second_directory' => '1', 'host_2' => '']) !== null, 'a second directory without a server is refused');
$assert(str_starts_with((string) $validateErr(['host' => '192.168.1.10', 'second_directory' => '1', 'host_2' => '127.0.0.1']), 'Second directory:'), 'an unsafe second server is refused');
$assert(str_starts_with((string) $validateErr(['host' => '192.168.1.10', 'second_directory' => '1', 'host_2' => '93.184.215.14', 'security_2' => 'none']), 'Second directory:'), 'plaintext to a public second server is refused');
$assert($validateErr(['host' => '192.168.1.10', 'second_directory' => '1', 'host_2' => '192.168.2.10', 'bind_dn_2' => 'cn=r']) !== null, 'a second bind DN without password is refused');
$assert($validateErr(['host' => '192.168.1.10', 'second_directory' => '1', 'host_2' => '192.168.2.10', 'bind_dn_2' => 'cn=r', 'bind_password_2' => 'x']) === null, 'a valid second directory is accepted');

// Every language has every text, with the same placeholders.
$langDir = dirname(__DIR__) . '/lang';
$en = json_decode((string) file_get_contents($langDir . '/en.json'), true);
$codes = ['az', 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'fi', 'fr', 'hr', 'hu', 'it', 'nb', 'nl', 'pl', 'pt', 'ro', 'ru', 'sr', 'sv', 'tr', 'uk', 'zh'];
$schemaKeys = array_column(json_decode((string) file_get_contents(dirname(__DIR__) . '/plugin.json'), true)['settings_schema'], 'key');
foreach ($schemaKeys as $k) {
    $assert(isset($en['settings.' . $k . '.label']), "English label for {$k}");
}
$placeholders = static function (string $text): array {
    preg_match_all('/\{[a-z]+\}/', $text, $m);
    sort($m[0]);
    return $m[0];
};
foreach ($codes as $code) {
    $tr = json_decode((string) file_get_contents($langDir . '/' . $code . '.json'), true);
    $assert(is_array($tr) && array_keys($tr) == array_keys($en), "{$code}: every text, no extra one");
    foreach ($en as $k => $text) {
        if ($placeholders($text) !== $placeholders((string) $tr[$k])) {
            $assert(false, "{$code}: placeholders of {$k}");
        }
    }
}
$page = (require dirname(__DIR__) . '/lib/i18n.php')('it');
$assert(isset($page['btn_test']) && $page['btn_test'] !== $en['page.btn_test'], 'the page is shown in the user language');

$dsn = getenv('LDAP_TEST_DSN') ?: '';
if ($dsn !== '' && !preg_match('/dbname=[a-z0-9_]*_test(?:;|$)/D', $dsn)) {
    throw new RuntimeException('Supply an isolated *_test database in LDAP_TEST_DSN.');
}
if ($dsn !== '' || extension_loaded('pdo_sqlite')) {
    $mysql = $dsn !== '';
    $pdo = $mysql ? new PDO($dsn, getenv('LDAP_TEST_USER') ?: '', getenv('LDAP_TEST_PASSWORD') ?: '') : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $idColumn = $mysql ? 'INTEGER PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $externalId = $mysql ? 'VARCHAR(191) COLLATE utf8mb4_general_ci' : 'TEXT COLLATE NOCASE';
    $pdo->exec('CREATE TEMPORARY TABLE phonebook_contacts (
        id ' . $idColumn . ',
        source VARCHAR(32) NOT NULL,
        external_id ' . $externalId . ',
        display_name VARCHAR(150) NOT NULL DEFAULT "",
        first_name VARCHAR(80) NOT NULL DEFAULT "",
        last_name VARCHAR(80) NOT NULL DEFAULT "",
        company VARCHAR(120) NOT NULL DEFAULT "",
        phone_work VARCHAR(40) NOT NULL DEFAULT "",
        phone_mobile VARCHAR(40) NOT NULL DEFAULT "",
        phone_other VARCHAR(40) NOT NULL DEFAULT "",
        email VARCHAR(191) NOT NULL DEFAULT "",
        UNIQUE(source, external_id)
    )' . ($mysql ? ' DEFAULT CHARSET=utf8mb4' : ''));
    $pdo->exec("INSERT INTO phonebook_contacts (source, external_id, display_name, phone_work) VALUES ('ldap-sync', 'UserA', 'User A', '100')");
    $existingDb = LdapSync::existing($pdo);
    $renamed = LdapSync::rowFromEntry($entry(['displayname' => 'User A', 'telephonenumber' => '100', 'samaccountname' => 'usera']), $map, 'samaccountname');
    $counts = LdapSync::apply($pdo, LdapSync::plan($existingDb, ['usera' => $renamed]));
    $assert($counts === ['insert' => 1, 'update' => 0, 'delete' => 1], 'apply deletes before inserting on case-only external_id change');
    $after = LdapSync::existing($pdo);
    $assert(isset($after['usera']) && count($after) === 1, 'case-only external_id replacement leaves one row');
    $pdo->exec("INSERT INTO phonebook_contacts (source, external_id, display_name, phone_work) VALUES ('ldap-sync', 'cn=b', 'B', '2'), ('ldap-sync', 'cn=c', 'C', '3'), ('manual', 'manual', 'Manual', '4')");
    $preview = LdapSync::reconcile($pdo, ['usera' => $renamed], $source, $source, null, false);
    $assert($preview['preview'] && $preview['delete'] === 2 && count(LdapSync::existing($pdo)) === 3, 'bulk deletion leaves the directory contacts unchanged');
    $updated = LdapSync::reconcile($pdo, ['usera' => $renamed, 'cn=b' => $b], $source, $source, $preview['approval'], false);
    $assert($updated['preview'] && $updated['delete'] === 1 && count(LdapSync::existing($pdo)) === 3, 'stale approval blocks even a smaller changed plan');
    $applied = LdapSync::reconcile($pdo, ['usera' => $renamed], $source, $source, $preview['approval'], false);
    $assert($applied['delete'] === 2 && (int) $pdo->query('SELECT COUNT(*) FROM phonebook_contacts')->fetchColumn() === 2, 'matching approval applies only to LDAP contacts');
}

echo "\n{$asserts} assertions passed\n";
