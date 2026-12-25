<?php

declare(strict_types=1);

/**
 * Standalone DB-free unit and security tests for the HubSpot plugin.
 * Run: php plugins/community/hubspot/tests/hubspot_test.php
 */

require_once dirname(__DIR__) . '/lib/HubSpotCalls.php';

$checks = 0;
$assert = static function (bool $ok, string $msg) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};
$assertThrows = static function (callable $fn, string $class, string $msg) use ($assert): void {
    try {
        $fn();
        $assert(false, $msg);
    } catch (Throwable $e) {
        $assert($e instanceof $class, "{$msg} (got " . get_class($e) . ")");
    }
};

// 1. Token & path validation
HubSpotCalls::validateToken('pat-eu1-abcdef1234567890');
$assert(true, 'Valid private app token accepted');

foreach (['', 'short', "bad\r\ntoken12345", 'bad token with spaces', "tok\x00123456789012"] as $badToken) {
    $assertThrows(static fn() => HubSpotCalls::validateToken($badToken), InvalidArgumentException::class, "Reject bad token: {$badToken}");
}

foreach (['//evil.example/steal', 'https://evil.example/x', "/crm/v3/objects\r\nX-Evil: 1", "crm/v3/objects"] as $badPath) {
    $assertThrows(
        static fn() => HubSpotCalls::request('pat-eu1-abcdef1234567890', $badPath),
        InvalidArgumentException::class,
        "Reject unsafe HubSpot API path: {$badPath}"
    );
}

// 2. Call payload preparation & sanitization
$baseCall = [
    'direction' => 'inbound',
    'outcome' => 'answered',
    'linkedid' => '1700000000.42',
    'started_at' => '2026-12-01T10:00:00Z',
    'talk_seconds' => 95,
    'caller' => ['number' => '+1 (415) 555-0199'],
    'callee' => ['number' => '101'],
    'did' => '+14155550100',
];
$prepared = HubSpotCalls::prepare($baseCall, 'pbx-prod-1');
$assert($prepared !== null, 'Valid inbound call prepared');
$assert($prepared['number'] === '14155550199', 'External number normalized');
$assert($prepared['properties']['hs_call_duration'] === '95000', 'Duration converted to ms');
$assert($prepared['properties']['hs_call_status'] === 'COMPLETED', 'Answered call maps to COMPLETED');

$assert(HubSpotCalls::prepare(['direction' => 'internal'] + $baseCall, 'pbx-prod-1') === null, 'Internal calls skipped');
$assert(HubSpotCalls::prepare(['linkedid' => '../bad'] + $baseCall, 'pbx-prod-1') === null, 'Malformed linkedid skipped');
$assert(HubSpotCalls::prepare(['caller' => ['number' => '101']] + $baseCall, 'pbx-prod-1') === null, 'Short caller number skipped');
$assert(HubSpotCalls::prepare($baseCall, '') === null, 'Empty instance ID rejected');

// 3. Contact matching and reconciliation guards
$match = HubSpotCalls::findContact(
    static fn(string $p, array $body): array => ['results' => [['id' => '42', 'properties' => ['phone' => '+1-415-555-0199']]]],
    '14155550199',
    '+14155550199'
);
$assert($match === '42', 'Unique contact matched');

$ambiguous = HubSpotCalls::findContact(
    static fn(): array => ['results' => [
        ['id' => '42', 'properties' => ['phone' => '+14155550199']],
        ['id' => '43', 'properties' => ['mobilephone' => '0014155550199']],
    ]],
    '14155550199',
    '+14155550199'
);
$assert($ambiguous === null, 'Ambiguous match returns null');

$rec = HubSpotCalls::reconcile(
    static fn(): array => ['results' => [['id' => '999', 'properties' => ['hs_call_body' => "AiPBX call\nAiPBX reference: " . $prepared['key']]]]],
    $prepared['key'],
    '42',
    $prepared['properties']['hs_timestamp']
);
$assert($rec === ['status' => 'sent', 'remote_id' => '999'], 'Reconcile links exact reference');

// 4. Settings validator
$validate = require dirname(__DIR__) . '/admin/validate-settings.php';
$validate(['send_calls' => '0']);
$validate(['send_calls' => '1', 'access_token' => 'pat-eu1-abcdef1234567890']);
$assertThrows(static fn() => $validate(['send_calls' => '1', 'access_token' => '']), InvalidArgumentException::class, 'Empty token rejected when active');

echo "hubspot_test: {$checks} checks passed\n";
