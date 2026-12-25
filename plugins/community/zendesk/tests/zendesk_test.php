<?php

declare(strict_types=1);

/**
 * Standalone DB-free unit and security tests for the Zendesk plugin.
 * Run: php plugins/community/zendesk/tests/zendesk_test.php
 */

require_once dirname(__DIR__) . '/lib/ZendeskCalls.php';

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

// 1. Subdomain, token, path, and idempotency key validation
$assert(ZendeskCalls::subdomain('Acme-Support') === 'acme-support', 'Valid subdomain normalized');
foreach (['', 'acme.zendesk.com', 'evil/path', '-leading', 'trailing-', "sub\r\nevil"] as $badSub) {
    $assertThrows(static fn() => ZendeskCalls::subdomain($badSub), InvalidArgumentException::class, "Reject bad subdomain: {$badSub}");
}
foreach (['', 'short', "bad\r\ntoken123456", 'bad token 123456'] as $badTok) {
    $assertThrows(static fn() => ZendeskCalls::validateToken($badTok), InvalidArgumentException::class, "Reject bad token: {$badTok}");
}
$assertThrows(
    static fn() => ZendeskCalls::request('acme', 'valid_token_123456', '//evil.example/api'),
    InvalidArgumentException::class,
    'Reject protocol-relative API path'
);
$assertThrows(
    static fn() => ZendeskCalls::request('acme', 'valid_token_123456', '/api/v2/tickets.json', ['a' => 1], "bad\r\nkey"),
    InvalidArgumentException::class,
    'Reject CRLF idempotency key'
);

// 2. Routing JSON validation
$routes = ZendeskCalls::routing(json_encode([
    'queue:Support' => ['group_id' => 12, 'priority' => 'high', 'tags' => ['vip_caller']],
    'did:+15550001234' => ['priority' => 'urgent', 'tags' => ['hotline']],
], JSON_THROW_ON_ERROR));
$assert(($routes['queue:support']['group_id'] ?? 0) === 12, 'Queue route normalized');
$assert(in_array('aipbx_missed_call', $routes['queue:support']['tags'] ?? [], true), 'Default tag added');
$assert(($routes['did:15550001234']['priority'] ?? '') === 'urgent', 'DID route normalized');

foreach ([
    'not-json',
    '{"unknown:1":{"priority":"high"}}',
    '{"queue:q":{"priority":"critical"}}',
    '{"queue:q":{"extra":1}}',
    '{"queue:q":{"tags":["BAD TAG"]}}',
] as $badRoute) {
    $assertThrows(static fn() => ZendeskCalls::routing($badRoute), InvalidArgumentException::class, "Reject bad routing: {$badRoute}");
}

// 3. Call preparation
$call = ZendeskCalls::prepare([
    'direction' => 'inbound',
    'outcome' => 'missed',
    'linkedid' => '1700000123.7',
    'started_at' => '2026-12-01T11:30:00Z',
    'wait_seconds' => 42,
    'caller' => ['number' => '+44 20 7946 0001'],
    'did' => '+15550001234',
    'queue' => 'Support',
], 'pbx-1', 'acme', $routes, 15);
$assert($call !== null, 'Missed inbound call prepared');
$assert($call['number'] === '442079460001', 'Caller number normalized');
$assert(($call['routing']['group_id'] ?? 0) === 12, 'Queue route selected');
$assert(is_string($call['merge_key']) && strlen($call['merge_key']) === 64, 'Merge window key generated');
$assert(ZendeskCalls::prepare(['direction' => 'outbound', 'outcome' => 'missed', 'linkedid' => '1', 'started_at' => '2026-12-01T11:30:00Z', 'caller' => ['number' => '+442079460001']], 'pbx-1', 'acme') === null, 'Outbound call skipped');

// 4. Event handler must catch ZendeskRateLimited without rethrowing into Safe Mode
$handlerSrc = (string) file_get_contents(dirname(__DIR__) . '/events/handler.php');
$assert(str_contains($handlerSrc, 'catch (ZendeskRateLimited') && str_contains($handlerSrc, "'rate_limited'"), 'Event handler catches ZendeskRateLimited cleanly');

// 5. Settings validator
$validate = require dirname(__DIR__) . '/admin/validate-settings.php';
$validate(['send_calls' => '0']);
$validate(['send_calls' => '1', 'subdomain' => 'acme', 'access_token' => 'valid_token_123456']);
$assertThrows(static fn() => $validate(['send_calls' => '1', 'subdomain' => 'bad.host', 'access_token' => 'valid_token_123456']), InvalidArgumentException::class, 'Bad subdomain rejected in settings validator');

echo "zendesk_test: {$checks} checks passed\n";
