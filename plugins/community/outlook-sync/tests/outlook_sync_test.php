<?php

declare(strict_types=1);

/**
 * Unit and database tests for Outlook / Microsoft 365 contact sync.
 * Run with: php plugins/community/outlook-sync/tests/outlook_sync_test.php
 */
require_once dirname(__DIR__) . '/lib/OutlookSync.php';

$asserts = 0;
$assert = static function (bool $condition, string $msg) use (&$asserts): void {
    $asserts++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
};

// --- Contact mapping ---
$row = OutlookSync::rowFromGraphContact([
    'id'             => 'AAMk1',
    'displayName'    => 'Ayşe Yılmaz',
    'givenName'      => 'Ayşe',
    'surname'        => 'Yılmaz',
    'companyName'    => 'Acme',
    'businessPhones' => ['+90 (212) 555-00-01'],
    'mobilePhone'    => '+90 532 111 22 33',
    'homePhones'     => ['+90 212 444 00 00'],
    'emailAddresses' => [['address' => 'ayse@example.com']],
]);
$assert($row !== null && $row['display_name'] === 'Ayşe Yılmaz' && $row['phone_work'] === '+90 212 5550001', 'Graph contact maps work phone and name');
$assert($row['phone_mobile'] === '+90 532 111 22 33' && $row['phone_other'] === '+90 212 444 00 00', 'Graph contact maps mobile and home phones');
$assert($row['external_id'] === 'AAMk1' && $row['email'] === 'ayse@example.com', 'Graph contact maps id and email');

$fallback = OutlookSync::rowFromGraphContact([
    'id'             => 'AAMk2',
    'givenName'      => 'Kemal',
    'surname'        => 'Kaya',
    'mobilePhone'    => '0532 111 22 33',
    'emailAddresses' => [['address' => 'broken-email']],
]);
$assert($fallback !== null && $fallback['display_name'] === 'Kemal Kaya' && $fallback['email'] === '', 'display name falls back to givenName + surname and bad email is dropped');

$assert(OutlookSync::rowFromGraphContact(['id' => 'AAMk3', 'displayName' => 'No Number']) === null, 'contact without phone is skipped');
$assert(OutlookSync::rowFromGraphContact(['id' => 'AAMk4', 'businessPhones' => ['1234']]) === null, 'contact without name is skipped');
$assert(OutlookSync::rowFromGraphContact(['displayName' => 'No ID', 'businessPhones' => ['1234']]) === null, 'contact without ID is skipped');

// --- SSRF / URL allowlist validation ---
$assert(OutlookSync::validateTokenUrl('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token') !== '', 'valid Microsoft token URL accepted');
$assert(OutlookSync::validateGraphUrl('https://graph.microsoft.com/v1.0/users/shared%40example.com/contacts?$top=250') !== '', 'valid Microsoft Graph URL accepted');
foreach ([
    'http://login.microsoftonline.com/tenant/oauth2/v2.0/token',
    'https://127.0.0.1/tenant/oauth2/v2.0/token',
    'https://evil.example/tenant/oauth2/v2.0/token',
    'https://login.microsoftonline.com:8443/tenant/oauth2/v2.0/token',
    'https://login.microsoftonline.com/../oauth2/v2.0/token',
] as $badTokenUrl) {
    $rejected = false;
    try {
        OutlookSync::validateTokenUrl($badTokenUrl);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, "bad token URL refused: {$badTokenUrl}");
}
foreach ([
    'http://graph.microsoft.com/v1.0/users/u@example.com/contacts',
    'https://127.0.0.1/v1.0/users/u@example.com/contacts',
    'https://graph.microsoft.com/v1.0/me/messages',
    'https://graph.microsoft.com/v1.0/users/../messages/contacts',
    'https://user:pass@graph.microsoft.com/v1.0/users/u@example.com/contacts',
] as $badGraphUrl) {
    $rejected = false;
    try {
        OutlookSync::validateGraphUrl($badGraphUrl);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, "bad Graph URL refused: {$badGraphUrl}");
}

// --- Mocked OAuth2 + paginated Graph fetch ---
$cfg = [
    'enabled'          => '1',
    'tenant_id'        => 'contoso.onmicrosoft.com',
    'client_id'        => 'client-123',
    'client_secret'    => 'secret-xyz',
    'mailbox_upn'      => 'shared@contoso.com',
    'interval_minutes' => '60',
];
$requests = [];
$fetched = OutlookSync::fetchLocal($cfg, 100, false, static function (string $method, string $url, array $headers, ?string $body) use (&$requests): array {
    $requests[] = [$method, $url, $headers, $body];
    if (str_contains($url, 'login.microsoftonline.com')) {
        parse_str((string) $body, $form);
        if (($form['grant_type'] ?? '') !== 'client_credentials' || ($form['scope'] ?? '') !== 'https://graph.microsoft.com/.default') {
            return [400, '{"error":"invalid_request"}'];
        }
        return [200, '{"access_token":"tok_fixture_123"}'];
    }
    if (!in_array('Authorization: Bearer tok_fixture_123', $headers, true)) {
        return [401, '{"error":{"code":"InvalidAuthenticationToken"}}'];
    }
    if (!str_contains($url, 'page=2')) {
        return [200, json_encode([
            'value' => [
                ['id' => 'c1', 'displayName' => 'Alice', 'businessPhones' => ['+15550001']],
                ['id' => 'c_skip', 'displayName' => 'NoPhone'],
            ],
            '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users/shared%40contoso.com/contacts?page=2',
        ], JSON_THROW_ON_ERROR)];
    }
    return [200, json_encode([
        'value' => [
            ['id' => 'c2', 'displayName' => 'Bob', 'mobilePhone' => '+15550002'],
        ],
    ], JSON_THROW_ON_ERROR)];
});
$assert(count($requests) === 3 && count($fetched) === 2 && isset($fetched['c1'], $fetched['c2']), 'OAuth2 token exchange + 2-page Graph contacts fetch succeeds');

// Reject tampered @odata.nextLink SSRF
$ssrfRejected = false;
try {
    OutlookSync::fetchLocal($cfg, 100, false, static function (string $method, string $url): array {
        if (str_contains($url, 'login.microsoftonline.com')) {
            return [200, '{"access_token":"tok_fixture_123"}'];
        }
        return [200, json_encode([
            'value'           => [['id' => 'c1', 'displayName' => 'Alice', 'businessPhones' => ['+15550001']]],
            '@odata.nextLink' => 'https://169.254.169.254/latest/meta-data',
        ], JSON_THROW_ON_ERROR)];
    });
} catch (InvalidArgumentException) {
    $ssrfRejected = true;
}
$assert($ssrfRejected, 'malicious @odata.nextLink redirect is rejected');

// --- Plan & review ---
$a = OutlookSync::rowFromGraphContact(['id' => 'id-a', 'displayName' => 'A', 'businessPhones' => ['1']]);
$b = OutlookSync::rowFromGraphContact(['id' => 'id-b', 'displayName' => 'B', 'businessPhones' => ['2']]);
$c = OutlookSync::rowFromGraphContact(['id' => 'id-c', 'displayName' => 'C', 'businessPhones' => ['3']]);
$existing = ['id-a' => $a + ['id' => 1], 'id-b' => $b + ['id' => 2], 'id-gone' => $a + ['id' => 3, 'external_id' => 'id-gone']];
$b2 = ['phone_work' => '22'] + $b;
$plan = OutlookSync::plan($existing, ['id-a' => $a, 'id-b' => $b2, 'id-c' => $c]);
$assert(count($plan['insert']) === 1 && count($plan['update']) === 1 && $plan['delete'] === [3], 'plan computes insert/update/delete diffs');

$source = OutlookSync::sourceFingerprint($cfg);
$bulk = ['insert' => [], 'update' => [], 'delete' => range(11, 1000)];
$review = OutlookSync::reviewPlan($bulk, array_fill(0, 1000, $a), 10, $source, $source);
$assert($review['requires_approval'] && $review['delete'] === 990, 'bulk deletion requires approval');
$assert(!OutlookSync::reviewPlan($plan, $existing, 3, $source, $source)['requires_approval'], 'single deletion stays automatic');
$changedSource = OutlookSync::sourceFingerprint(['mailbox_upn' => 'other@contoso.com'] + $cfg);
$assert(OutlookSync::reviewPlan($plan, $existing, 3, $changedSource, $source)['requires_approval'], 'changed mailbox requires preview approval');

// --- Database reconciliation & collation safety ---
$dsn = getenv('OUTLOOK_TEST_DSN') ?: '';
if ($dsn !== '' && !preg_match('/dbname=[a-z0-9_]*_test(?:;|$)/D', $dsn)) {
    throw new RuntimeException('Supply an isolated *_test database in OUTLOOK_TEST_DSN.');
}
if ($dsn !== '' || extension_loaded('pdo_sqlite')) {
    $mysql = $dsn !== '';
    $pdo = $mysql ? new PDO($dsn, getenv('OUTLOOK_TEST_USER') ?: '', getenv('OUTLOOK_TEST_PASSWORD') ?: '') : new PDO('sqlite::memory:');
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

    $pdo->exec("INSERT INTO phonebook_contacts (source, external_id, display_name, phone_work) VALUES ('outlook-sync', 'GraphIdA', 'User A', '100')");
    $existingDb = OutlookSync::existing($pdo);
    $renamed = OutlookSync::rowFromGraphContact(['id' => 'graphida', 'displayName' => 'User A', 'businessPhones' => ['100']]);
    $counts = OutlookSync::apply($pdo, OutlookSync::plan($existingDb, ['graphida' => $renamed]));
    $assert($counts === ['insert' => 1, 'update' => 0, 'delete' => 1], 'apply deletes before inserting on case-only external_id change');

    $pdo->exec("INSERT INTO phonebook_contacts (source, external_id, display_name, phone_work) VALUES ('outlook-sync', 'id-b', 'B', '2'), ('outlook-sync', 'id-c', 'C', '3'), ('manual', 'manual', 'Manual', '4')");
    $preview = OutlookSync::reconcile($pdo, ['graphida' => $renamed], $source, $source, null, false);
    $assert(!empty($preview['preview']) && $preview['delete'] === 2 && count(OutlookSync::existing($pdo)) === 3, 'bulk deletion waits for approval');
    $applied = OutlookSync::reconcile($pdo, ['graphida' => $renamed], $source, $source, $preview['approval'], false);
    $assert($applied['delete'] === 2 && (int) $pdo->query('SELECT COUNT(*) FROM phonebook_contacts')->fetchColumn() === 2, 'approved reconciliation preserves manual contacts');
}

echo "\n{$asserts} assertions passed\n";
