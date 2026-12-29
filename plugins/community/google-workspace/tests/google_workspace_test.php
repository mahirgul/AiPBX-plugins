<?php

declare(strict_types=1);

/**
 * Unit, security, mocked API, and database tests for Google Workspace plugin
 * (Contacts sync + Calendar FreeBusy Auto-DND).
 *
 * Run with: php plugins/community/google-workspace/tests/google_workspace_test.php
 */
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceClient.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceContacts.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceCalendar.php';

$asserts = 0;
$assert = static function (bool $condition, string $msg) use (&$asserts): void {
    $asserts++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
};

// --- 1. SSRF / URL allowlists ---
$assert(GoogleWorkspaceClient::validateTokenUrl('https://oauth2.googleapis.com/token') !== '', 'valid Google token URL accepted');
$assert(GoogleWorkspaceClient::validatePeopleUrl('https://people.googleapis.com/v1/people/me/connections?pageSize=100') !== '', 'valid People connections URL accepted');
$assert(GoogleWorkspaceClient::validatePeopleUrl('https://people.googleapis.com/v1/people:listDirectoryPeople?pageSize=100') !== '', 'valid People directory URL accepted');
$assert(GoogleWorkspaceClient::validateFreeBusyUrl('https://www.googleapis.com/calendar/v3/freeBusy') !== '', 'valid Calendar FreeBusy URL accepted');

foreach ([
    'http://oauth2.googleapis.com/token',
    'https://127.0.0.1/token',
    'https://169.254.169.254/latest/meta-data/',
    'https://oauth2.googleapis.com:8443/token',
    'https://oauth2.googleapis.com/token?x=1',
    'https://evil.example/token',
] as $badTok) {
    $rejected = false;
    try {
        GoogleWorkspaceClient::validateTokenUrl($badTok);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, "bad token URL refused: {$badTok}");
}

foreach ([
    'http://people.googleapis.com/v1/people/me/connections',
    'https://127.0.0.1/v1/people/me/connections',
    'https://people.googleapis.com/v1/otherContacts',
    'https://people.googleapis.com/v1/people/me/connections/../evil',
    'https://user:pass@people.googleapis.com/v1/people/me/connections',
] as $badPeople) {
    $rejected = false;
    try {
        GoogleWorkspaceClient::validatePeopleUrl($badPeople);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, "bad People URL refused: {$badPeople}");
}

foreach ([
    'http://www.googleapis.com/calendar/v3/freeBusy',
    'https://127.0.0.1/calendar/v3/freeBusy',
    'https://www.googleapis.com/calendar/v3/calendars/primary/events',
    'https://www.googleapis.com/gmail/v1/users/me/messages',
    'https://www.googleapis.com/calendar/v3/freeBusy?foo=bar',
] as $badCal) {
    $rejected = false;
    try {
        GoogleWorkspaceClient::validateFreeBusyUrl($badCal);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, "bad FreeBusy URL refused: {$badCal}");
}

// --- 2. Service Account JSON + RS256 JWT signing & verification ---
$rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$assert($rsaKey !== false, 'generated ephemeral RSA keypair for JWT test');
$pemPrivate = '';
openssl_pkey_export($rsaKey, $pemPrivate);
$pubDetails = openssl_pkey_get_details($rsaKey);
$pemPublic = (string) ($pubDetails['key'] ?? '');

$saJsonRaw = json_encode([
    'type'         => 'service_account',
    'client_email' => 'aipbx-sync@test-proj.iam.gserviceaccount.com',
    'private_key'  => $pemPrivate,
    'token_uri'    => 'https://oauth2.googleapis.com/token',
], JSON_THROW_ON_ERROR);

$saParsed = GoogleWorkspaceClient::parseServiceAccountJson($saJsonRaw);
$assert($saParsed['client_email'] === 'aipbx-sync@test-proj.iam.gserviceaccount.com', 'Service Account JSON parses client_email');

// Literal \n escaped single-line key also parses cleanly
$singleLinePem = str_replace("\n", '\\n', $pemPrivate);
$saSingle = GoogleWorkspaceClient::parseServiceAccountJson(json_encode([
    'client_email' => 'aipbx-sync@test-proj.iam.gserviceaccount.com',
    'private_key'  => $singleLinePem,
], JSON_THROW_ON_ERROR));
$assert(str_contains($saSingle['private_key'], "\n"), 'Service Account JSON expands literal \\n in private_key');

$jwt = GoogleWorkspaceClient::buildServiceAccountJwt(
    $saParsed,
    'pbxsync@example.com',
    [GoogleWorkspaceClient::SCOPE_DIRECTORY, GoogleWorkspaceClient::SCOPE_CONTACTS],
    1700000000
);
$parts = explode('.', $jwt);
$assert(count($parts) === 3, 'JWT assertion has 3 dot-separated segments');
$sigRaw = base64_decode(strtr($parts[2], '-_', '+/'), true);
$assert($sigRaw !== false && openssl_verify($parts[0] . '.' . $parts[1], $sigRaw, $pemPublic, OPENSSL_ALGO_SHA256) === 1, 'JWT RS256 signature verifies with public key');
$claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
$assert(
    is_array($claims)
    && $claims['iss'] === 'aipbx-sync@test-proj.iam.gserviceaccount.com'
    && $claims['sub'] === 'pbxsync@example.com'
    && $claims['aud'] === 'https://oauth2.googleapis.com/token'
    && $claims['iat'] === 1700000000
    && $claims['exp'] === 1700003600
    && str_contains((string) $claims['scope'], 'directory.readonly')
    && str_contains((string) $claims['scope'], 'contacts.readonly'),
    'JWT claims match Google Domain-Wide Delegation specification'
);

// --- 3. Google People API contact mapping ---
$mapped = GoogleWorkspaceContacts::rowFromGooglePerson([
    'resourceName'  => 'people/c12345',
    'names'         => [
        ['displayName' => 'Secondary Name'],
        ['displayName' => 'Ayşe Yılmaz', 'givenName' => 'Ayşe', 'familyName' => 'Yılmaz', 'metadata' => ['primary' => true]],
    ],
    'organizations' => [
        ['name' => 'Acme Corp', 'current' => true],
    ],
    'phoneNumbers'  => [
        ['value' => '+90 (212) 555-00-01', 'type' => 'work'],
        ['value' => '+90 532 111 22 33', 'type' => 'mobile'],
        ['value' => '+90 212 444 00 00', 'type' => 'home'],
    ],
    'emailAddresses' => [
        ['value' => 'not-an-email'],
        ['value' => 'ayse@example.com', 'metadata' => ['primary' => true]],
    ],
], 'con');
$assert($mapped !== null && $mapped['external_id'] === 'con:people/c12345', 'maps prefixed resourceName as external_id');
$assert($mapped['display_name'] === 'Ayşe Yılmaz' && $mapped['first_name'] === 'Ayşe' && $mapped['last_name'] === 'Yılmaz', 'prefers primary displayName and splits names');
$assert($mapped['company'] === 'Acme Corp' && $mapped['email'] === 'ayse@example.com', 'maps organization and valid primary email');
$assert($mapped['phone_work'] === '+90 212 5550001' && $mapped['phone_mobile'] === '+90 532 111 22 33' && $mapped['phone_other'] === '+90 212 444 00 00', 'maps work, mobile, and other phone types');

$assert(GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/c2', 'names' => [['displayName' => 'No Phone']]]) === null, 'skips contact without phone');
$assert(GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/c3', 'phoneNumbers' => [['value' => '1001']]]) === null, 'skips contact without name/company');
$assert(GoogleWorkspaceContacts::rowFromGooglePerson(['names' => [['displayName' => 'No ID']], 'phoneNumbers' => [['value' => '1001']]]) === null, 'skips contact without resourceName');

// --- 4. Mocked Service Account + Paginated People API (Directory + My Contacts) ---
$saCfg = [
    'auth_mode'            => 'service_account',
    'service_account_json' => $saJsonRaw,
    'impersonate_email'    => 'pbxsync@example.com',
    'contact_scope'        => 'both',
];
$seenCalls = [];
$fetched = GoogleWorkspaceContacts::fetchLocal($saCfg, 100, false, static function (string $method, string $url, array $headers, ?string $body) use (&$seenCalls): array {
    $seenCalls[] = [$method, $url];
    if ($url === GoogleWorkspaceClient::TOKEN_URL) {
        parse_str((string) $body, $form);
        if (($form['grant_type'] ?? '') !== 'urn:ietf:params:oauth:grant-type:jwt-bearer' || empty($form['assertion'])) {
            return [400, '{"error":"invalid_grant"}'];
        }
        return [200, '{"access_token":"ya29.test_sa_token"}'];
    }
    if (!in_array('Authorization: Bearer ya29.test_sa_token', $headers, true)) {
        return [401, '{"error":{"status":"UNAUTHENTICATED"}}'];
    }
    if (str_contains($url, 'listDirectoryPeople')) {
        if (!str_contains($url, 'pageToken=dir2')) {
            return [200, json_encode([
                'people' => [
                    ['resourceName' => 'people/d1', 'names' => [['displayName' => 'Alice Dir']], 'phoneNumbers' => [['value' => '+15550001', 'type' => 'work']]],
                ],
                'nextPageToken' => 'dir2',
            ], JSON_THROW_ON_ERROR)];
        }
        return [200, json_encode([
            'people' => [
                ['resourceName' => 'people/d2', 'names' => [['displayName' => 'Bob Dir']], 'phoneNumbers' => [['value' => '+15550002', 'type' => 'mobile']]],
            ],
        ], JSON_THROW_ON_ERROR)];
    }
    if (str_contains($url, '/people/me/connections')) {
        return [200, json_encode([
            'connections' => [
                ['resourceName' => 'people/c1', 'names' => [['displayName' => 'Carol Contact']], 'phoneNumbers' => [['value' => '+15550003', 'type' => 'work']]],
                ['resourceName' => 'people/c_empty', 'names' => [['displayName' => 'No Number']]],
            ],
        ], JSON_THROW_ON_ERROR)];
    }
    return [404, '{}'];
});
$assert(count($seenCalls) === 4 && count($fetched) === 3, 'Service Account JWT + paginated Directory + My Contacts fetch returns 3 contacts');
$assert(isset($fetched['dir:people/d1'], $fetched['dir:people/d2'], $fetched['con:people/c1']), 'Directory and personal contacts use distinct prefixes');

// Repeating pageToken loop is rejected
$loopRejected = false;
try {
    GoogleWorkspaceContacts::fetchLocal(['contact_scope' => 'personal'] + $saCfg, 100, false, static function (string $m, string $url): array {
        if ($url === GoogleWorkspaceClient::TOKEN_URL) {
            return [200, '{"access_token":"ya29.loop"}'];
        }
        return [200, json_encode(['connections' => [], 'nextPageToken' => 'same_tok'], JSON_THROW_ON_ERROR)];
    });
} catch (RuntimeException) {
    $loopRejected = true;
}
$assert($loopRejected, 'repeating nextPageToken pagination loop is rejected');

// --- 5. Mocked OAuth2 Refresh Token flow ---
$oauthCfg = [
    'auth_mode'           => 'oauth_refresh',
    'oauth_client_id'     => '12345.apps.googleusercontent.com',
    'oauth_client_secret' => 'GOCSPX-secret',
    'oauth_refresh_token' => '1//refresh_fixture',
    'contact_scope'       => 'personal',
];
$oauthFetched = GoogleWorkspaceContacts::fetchLocal($oauthCfg, 100, false, static function (string $m, string $url, array $headers, ?string $body): array {
    if ($url === GoogleWorkspaceClient::TOKEN_URL) {
        parse_str((string) $body, $form);
        if (($form['grant_type'] ?? '') !== 'refresh_token' || ($form['refresh_token'] ?? '') !== '1//refresh_fixture') {
            return [400, '{"error":"invalid_grant"}'];
        }
        return [200, '{"access_token":"ya29.refresh_ok"}'];
    }
    return [200, json_encode([
        'connections' => [
            ['resourceName' => 'people/r1', 'names' => [['displayName' => 'OAuth Contact']], 'phoneNumbers' => [['value' => '+15559999']]],
        ],
    ], JSON_THROW_ON_ERROR)];
});
$assert(count($oauthFetched) === 1 && isset($oauthFetched['con:people/r1']), 'OAuth2 refresh token mode fetches contacts cleanly');

// --- 6. Calendar FreeBusy logic (all-day filtering + batching) ---
$now = strtotime('2026-12-26T14:30:00Z');
$assert(GoogleWorkspaceCalendar::isBusyAt([
    ['start' => '2026-12-26T14:00:00Z', 'end' => '2026-12-26T15:00:00Z'],
], $now, true) === true, 'timed active meeting counts as busy');
$assert(GoogleWorkspaceCalendar::isBusyAt([
    ['start' => '2026-12-26T15:00:00Z', 'end' => '2026-12-26T16:00:00Z'],
], $now, true) === false, 'upcoming meeting is not busy yet');
$assert(GoogleWorkspaceCalendar::isBusyAt([
    ['start' => '2026-12-26T00:00:00Z', 'end' => '2026-12-27T00:00:00Z'],
], $now, true) === false, 'all-day 24h event is ignored when ignoreAllDay=true');
$assert(GoogleWorkspaceCalendar::isBusyAt([
    ['start' => '2026-12-26T00:00:00Z', 'end' => '2026-12-27T00:00:00Z'],
], $now, false) === true, 'all-day 24h event counts as busy when ignoreAllDay=false');

// 55 emails split into 2 FreeBusy API batches (50 + 5)
$manyEmails = [];
for ($i = 1; $i <= 55; $i++) {
    $manyEmails[] = "user{$i}@example.com";
}
$fbBatches = [];
$fbResult = GoogleWorkspaceClient::fetchFreeBusyLocal($saCfg, $manyEmails, $now, static function (string $m, string $url, array $h, ?string $body) use (&$fbBatches): array {
    if ($url === GoogleWorkspaceClient::TOKEN_URL) {
        return [200, '{"access_token":"ya29.cal_tok"}'];
    }
    $req = json_decode((string) $body, true);
    $fbBatches[] = count($req['items'] ?? []);
    $cals = [];
    foreach ($req['items'] ?? [] as $item) {
        $cals[$item['id']] = ['busy' => [], 'errors' => []];
    }
    return [200, json_encode(['calendars' => $cals], JSON_THROW_ON_ERROR)];
});
$assert($fbBatches === [50, 5] && count($fbResult) === 55, 'FreeBusy batches 55 emails into 50 + 5 requests');

// Filter email parser
$parsedFilter = GoogleWorkspaceCalendar::parseFilterEmails("Alice@Example.com, bad-email\nbob@example.com; alice@example.com");
$assert(array_keys($parsedFilter) === ['alice@example.com', 'bob@example.com'], 'parseFilterEmails normalizes, deduplicates, and drops invalid addresses');

// --- 7. Contact diff plan + review approval ---
$a = GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/a', 'names' => [['displayName' => 'A']], 'phoneNumbers' => [['value' => '100']]], 'dir');
$b = GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/b', 'names' => [['displayName' => 'B']], 'phoneNumbers' => [['value' => '200']]], 'dir');
$c = GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/c', 'names' => [['displayName' => 'C']], 'phoneNumbers' => [['value' => '300']]], 'dir');
$existing = ['dir:people/a' => $a + ['id' => 1], 'dir:people/b' => $b + ['id' => 2], 'dir:people/gone' => $a + ['id' => 3, 'external_id' => 'dir:people/gone']];
$b2 = ['phone_other' => '201'] + $b;
$plan = GoogleWorkspaceContacts::plan($existing, ['dir:people/a' => $a, 'dir:people/b' => $b2, 'dir:people/c' => $c]);
$assert(count($plan['insert']) === 1 && count($plan['update']) === 1 && $plan['delete'] === [3], 'contact plan computes insert/update/delete diffs');

$source = GoogleWorkspaceContacts::sourceFingerprint($saCfg);
$bulk = ['insert' => [], 'update' => [], 'delete' => range(11, 200)];
$assert(GoogleWorkspaceContacts::reviewPlan($bulk, array_fill(0, 200, $a), 10, $source, $source)['requires_approval'], 'bulk deletion requires approval');
$changedSource = GoogleWorkspaceContacts::sourceFingerprint(['contact_scope' => 'personal'] + $saCfg);
$assert(GoogleWorkspaceContacts::reviewPlan($plan, $existing, 3, $changedSource, $source)['requires_approval'], 'changing contact_scope requires approval');

// --- 8. Database reconciliation (Contacts + Safe Calendar Auto-DND) ---
$dsn = getenv('GOOGLE_WORKSPACE_TEST_DSN') ?: '';
if ($dsn !== '' && !preg_match('/dbname=[a-z0-9_]*_test(?:;|$)/D', $dsn)) {
    throw new RuntimeException('Supply an isolated *_test database in GOOGLE_WORKSPACE_TEST_DSN.');
}
if ($dsn !== '' || extension_loaded('pdo_sqlite')) {
    $mysql = $dsn !== '';
    $pdo = $mysql ? new PDO($dsn, getenv('GOOGLE_WORKSPACE_TEST_USER') ?: '', getenv('GOOGLE_WORKSPACE_TEST_PASSWORD') ?: '') : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $idCol = $mysql ? 'INTEGER PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $extCol = $mysql ? 'VARCHAR(191) COLLATE utf8mb4_general_ci' : 'TEXT COLLATE NOCASE';

    // 8a. Phonebook reconciliation
    $pdo->exec('CREATE TEMPORARY TABLE phonebook_contacts (
        id ' . $idCol . ',
        source VARCHAR(32) NOT NULL,
        external_id ' . $extCol . ',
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

    $pdo->exec("INSERT INTO phonebook_contacts (source, external_id, display_name, phone_work) VALUES
        ('google-workspace', 'dir:People/A', 'User A', '100'),
        ('google-workspace', 'dir:people/b', 'User B', '200'),
        ('google-workspace', 'dir:people/c', 'User C', '300'),
        ('manual', 'manual-1', 'Manual Contact', '999')");

    $renamed = GoogleWorkspaceContacts::rowFromGooglePerson(['resourceName' => 'people/a', 'names' => [['displayName' => 'User A']], 'phoneNumbers' => [['value' => '100', 'type' => 'work']]], 'dir');
    $preview = GoogleWorkspaceContacts::reconcile($pdo, ['dir:people/a' => $renamed], $source, $source, null, false);
    $assert(!empty($preview['preview']) && $preview['delete'] === 3 && count(GoogleWorkspaceContacts::existing($pdo)) === 3, 'bulk contact deletion waits for approval');
    $applied = GoogleWorkspaceContacts::reconcile($pdo, ['dir:people/a' => $renamed], $source, $source, $preview['approval'], false);
    $assert($applied['insert'] === 1 && $applied['delete'] === 3, 'approved contact reconciliation handles case-only external_id rename safely');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM phonebook_contacts WHERE source = 'manual'")->fetchColumn() === 1, 'manual phonebook contacts are untouched');

    // 8b. Calendar Auto-DND reconciliation (preserves manual DND and skips fax/device rows!)
    $pdo->exec("CREATE TEMPORARY TABLE sys_users (
        id {$idCol},
        extension VARCHAR(20) DEFAULT NULL,
        full_name VARCHAR(100) DEFAULT NULL,
        email VARCHAR(191) DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        is_device TINYINT(1) NOT NULL DEFAULT 0,
        extension_type VARCHAR(16) NOT NULL DEFAULT 'sip',
        dnd_enabled TINYINT(1) DEFAULT 0
    )");
    $pdo->exec("INSERT INTO sys_users (id, extension, full_name, email, is_active, is_device, extension_type, dnd_enabled) VALUES
        (1, '101', 'Alice', 'alice@example.com', 1, 0, 'sip', 0),
        (2, '102', 'Bob Manual', 'bob@example.com', 1, 0, 'sip', 1),
        (3, '103', 'Carol Private', 'carol@example.com', 1, 0, 'sip', 0),
        (4, '104', 'Inactive User', 'inactive@example.com', 0, 0, 'sip', 0),
        (5, '105', 'Office Fax', 'alice@example.com', 1, 0, 'fax', 0),
        (6, '106', 'Desk Device', 'bob@example.com', 1, 1, 'sip', 0)");

    $eligible = GoogleWorkspaceCalendar::eligibleUsers($pdo);
    $assert(count($eligible) === 3, 'eligibleUsers loads active SIP users and skips inactive, fax, and device rows');

    $meetingSlot = [['start' => '2026-12-26T14:00:00Z', 'end' => '2026-12-26T15:00:00Z']];
    $tick1 = GoogleWorkspaceCalendar::reconcile($pdo, $eligible, [
        'alice@example.com' => ['busy' => $meetingSlot, 'errors' => []],
        'bob@example.com'   => ['busy' => $meetingSlot, 'errors' => []],
        'carol@example.com' => ['busy' => [], 'errors' => ['notFound']],
    ], [], $now, true);
    $assert($tick1['enabled'] === 1 && $tick1['disabled'] === 0 && $tick1['busy_now'] === 2 && $tick1['calendar_errors'] === 1 && $tick1['changed'] === true, 'tick1 enables DND for Alice, keeps manual DND for Bob, notes Carol error');
    $assert(isset($tick1['managed']['1']) && !isset($tick1['managed']['2']), 'managed map tracks only plugin-enabled Alice (not manual Bob)');
    $assert((int) $pdo->query('SELECT dnd_enabled FROM sys_users WHERE id = 1')->fetchColumn() === 1, 'Alice dnd_enabled=1 in DB');

    // Tick 2: meetings end for both Alice and Bob -> Alice returns to 0, manual Bob stays 1!
    $eligible2 = GoogleWorkspaceCalendar::eligibleUsers($pdo);
    $tick2 = GoogleWorkspaceCalendar::reconcile($pdo, $eligible2, [
        'alice@example.com' => ['busy' => [], 'errors' => []],
        'bob@example.com'   => ['busy' => [], 'errors' => []],
        'carol@example.com' => ['busy' => [], 'errors' => []],
    ], $tick1['managed'], $now + 3600, true);
    $assert($tick2['enabled'] === 0 && $tick2['disabled'] === 1 && $tick2['managed'] === [] && $tick2['changed'] === true, 'tick2 clears Alice DND and leaves managed map empty');
    $assert((int) $pdo->query('SELECT dnd_enabled FROM sys_users WHERE id = 1')->fetchColumn() === 0, 'Alice dnd_enabled=0 after meeting ends');
    $assert((int) $pdo->query('SELECT dnd_enabled FROM sys_users WHERE id = 2')->fetchColumn() === 1, 'Bob manual dnd_enabled=1 is never overwritten');

    // Tick 3: Alice busy again, then releaseAll() frees Alice while preserving Bob
    $tick3 = GoogleWorkspaceCalendar::reconcile($pdo, GoogleWorkspaceCalendar::eligibleUsers($pdo), [
        'alice@example.com' => ['busy' => $meetingSlot, 'errors' => []],
        'bob@example.com'   => ['busy' => [], 'errors' => []],
        'carol@example.com' => ['busy' => [], 'errors' => []],
    ], [], $now, true);
    $rel = GoogleWorkspaceCalendar::releaseAll($pdo, $tick3['managed']);
    $assert($rel['released'] === 1 && $rel['changed'] === true && $rel['managed'] === [], 'releaseAll clears calendar-managed DND');
    $assert((int) $pdo->query('SELECT dnd_enabled FROM sys_users WHERE id = 1')->fetchColumn() === 0, 'Alice released to dnd_enabled=0');
    $assert((int) $pdo->query('SELECT dnd_enabled FROM sys_users WHERE id = 2')->fetchColumn() === 1, 'Bob manual DND survives releaseAll');
}

// Dialplan sync callback check
$syncCalled = false;
$assert(GoogleWorkspaceCalendar::applyDialplanSync(static function () use (&$syncCalled): bool {
    $syncCalled = true;
    return true;
}) === true && $syncCalled, 'applyDialplanSync invokes dialplan refresh callback');

echo "\n{$asserts} assertions passed\n";
