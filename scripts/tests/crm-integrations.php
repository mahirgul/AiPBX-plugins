<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$core = getenv('AIPBX_CORE_DIR') ?: dirname($root) . '/AiPBX';
require_once $core . '/web/src/services/CallEventTracker.php';
$extractValidator = static function (string $file, string $method): ?callable {
    if (!is_file($file)) {
        return null;
    }
    $source = (string) file_get_contents($file);
    $pattern = '/public static function ' . preg_quote($method, '/') . '\(string \$rawSql\): array\s*\{(.*?)\n    \}/s';
    if (!preg_match($pattern, $source, $match) || str_contains($match[1], 'PluginSchemaValidator::')) {
        return null;
    }
    return eval('return static function (string $rawSql): array {' . $match[1] . "\n};");
};
$validateSchema = $extractValidator($core . '/web/src/core/PluginSchemaValidator.php', 'parseAndValidate')
    ?? $extractValidator($core . '/web/src/core/PluginManager.php', 'parseAndValidatePluginSchemaSql');
if ($validateSchema === null) {
    throw new RuntimeException('Could not locate self-contained plugin schema validator in ' . $core);
}
require_once $root . '/plugins/community/hubspot/lib/HubSpotDeliveryQueue.php';
require_once $root . '/plugins/community/zendesk/lib/ZendeskCalls.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$tracker = new CallEventTracker(['provider'], static fn(string $number): ?array => null);
$chan = ['Channel' => 'PJSIP/provider-00000001', 'Uniqueid' => '1700.1', 'Linkedid' => '1700.1'];
$tracker->handle(['Event' => 'Newchannel', 'CallerIDNum' => '+905321112233', 'Exten' => '902125550000'] + $chan, 1700000000);
$tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'support'] + $chan, 1700000002);
$tracker->handle(['Event' => 'QueueCallerAbandon', 'Queue' => 'support'] + $chan, 1700000045);
$events = $tracker->handle(['Event' => 'Hangup'] + $chan, 1700000046);
check(count($events) === 1 && $events[0][0] === 'call.completed', 'Expected the real tracker to close the call.');
$data = $events[0][1];

$hub = HubSpotCalls::prepare($data, 'pbx-a');
$zen = ZendeskCalls::prepare($data, 'pbx-a', 'example');
check($hub !== null && $zen !== null, 'Both plugins must accept a real abandoned-call payload.');
check($hub['number'] === '905321112233' && $zen['number'] === $hub['number'], 'External number must match the caller.');
check($hub['properties']['hs_call_status'] === 'NO_ANSWER', 'HubSpot must mark the activity as unanswered.');
check(ZendeskCalls::prepare(array_replace($data, ['outcome' => 'answered']), 'pbx-a', 'example') === null, 'Answered calls do not open Zendesk tickets.');
check(HubSpotCalls::prepare(array_replace($data, ['direction' => 'internal']), 'pbx-a') === null, 'Internal calls must stay on the PBX.');
check(HubSpotCalls::prepare($data, '') === null && ZendeskCalls::prepare($data, '', 'example') === null, 'An instance ID is required.');
$out = HubSpotCalls::prepare(array_replace($data, [
    'direction' => 'outbound',
    'outcome' => 'answered',
    'talk_seconds' => 17,
    'caller' => ['number' => '100'],
    'callee' => ['number' => '+1 (415) 555-0101'],
]), 'pbx-a');
check($out['number'] === '14155550101' && $out['properties']['hs_call_duration'] === '17000' && $out['properties']['hs_call_from_number'] === '100', 'Outbound calls use the callee, preserve short internal caller numbers and milliseconds.');
check(ZendeskCalls::prepare($data, 'pbx-b', 'example')['key'] !== $zen['key'], 'Two installations cannot share an idempotency key.');
check(ZendeskCalls::prepare($data, 'pbx-a', 'other')['key'] !== $zen['key'], 'Two Zendesk accounts cannot share an idempotency key.');
try {
    ZendeskCalls::subdomain('example.zendesk.com/path');
    throw new LogicException('A URL must not be accepted as a subdomain.');
} catch (InvalidArgumentException $expected) {
}

$dsn = getenv('CRM_TEST_DSN');
if (!$dsn) {
    throw new RuntimeException('Configure CRM_TEST_DSN for a disposable MySQL or MariaDB database.');
}
$db = new PDO($dsn, getenv('CRM_TEST_USER') ?: '', getenv('CRM_TEST_PASSWORD') ?: '');
foreach (['hubspot', 'zendesk'] as $slug) {
    $folder = $root . "/plugins/community/{$slug}";
    $schema = $validateSchema(file_get_contents($folder . '/schema.sql'));
    $expectedTables = $slug === 'hubspot' ? ['plg_hubspot_deliveries', 'plg_hubspot_queue'] : ['plg_zendesk_deliveries'];
    check(array_column($schema, 'table') === $expectedTables, 'The core must accept the plugin schema.');
    foreach ($schema as $table) {
        $db->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $table['sql']));
    }

    $validate = require $folder . '/admin/validate-settings.php';
    $validate(['send_calls' => '0']);
    $validate(['send_calls' => '1', 'access_token' => 'test-only-token', 'subdomain' => 'example']);
    try {
        $validate(['send_calls' => '1', 'subdomain' => 'example']);
        throw new LogicException('A plugin cannot be activated with an empty token.');
    } catch (InvalidArgumentException $expected) {
    }
}

$hubContact = ['id' => '500', 'properties' => ['phone' => '+90 (532) 111-2233']];
$zenUser = ['id' => 700, 'role' => 'end-user', 'phone' => '00905321112233', 'suspended' => false];
$hubWrites = $zenWrites = 0;
$hubRequest = static function (string $path, array $payload) use ($hubContact, &$hubWrites): array {
    if (str_ends_with($path, '/search')) {
        check(($payload['query'] ?? null) === '1112233', 'HubSpot search must query the trailing local digits.');
        return ['results' => [$hubContact]];
    }
    check($path === '/crm/v3/objects/calls' && $payload['associations'][0]['to']['id'] === '500', 'HubSpot calls must be linked to the matched contact.');
    ++$hubWrites;
    return ['id' => '900'];
};
$zenRequest = static function (string $path, ?array $payload = null, ?string $key = null) use ($zen, $zenUser, &$zenWrites): array {
    if (str_starts_with($path, '/api/v2/search.json?')) {
        check(str_contains($path, 'type%3Auser') && str_contains($path, 'role%3Aend-user') && str_contains($path, 'phone%3A%2A905321112233'), 'Zendesk search must target /api/v2/search.json with type:user role:end-user phone:*digits.');
        return ['results' => [$zenUser], 'count' => 1];
    }
    $ticket = $payload['ticket'];
    check($path === '/api/v2/tickets.json' && $ticket['requester_id'] === 700, 'Zendesk ticket must use the matched requester.');
    check($ticket['comment']['public'] === false && $key === $zen['key'], 'Zendesk must use private notes and the stable idempotency key.');
    ++$zenWrites;
    return ['ticket' => ['id' => 901]];
};

check(HubSpotCalls::findContact(static fn(): array => ['results' => [$hubContact, array_replace($hubContact, ['id' => '501'])]], $hub['number'], $hub['raw_number']) === null, 'HubSpot must skip ambiguous matches.');
check(ZendeskCalls::findRequester(static fn(): array => ['results' => [$zenUser], 'next_page' => 'page2'], $zen['number']) === null, 'Zendesk must skip partial result sets.');
check(ZendeskCalls::findRequester(static fn(): array => ['results' => [array_replace($zenUser, ['active' => false])], 'count' => 1], $zen['number']) === null, 'Zendesk must skip inactive users.');
check(ZendeskCalls::findRequester(static fn(): array => ['results' => [array_replace($zenUser, ['suspended' => true])], 'count' => 1], $zen['number']) === null, 'Zendesk must skip suspended users.');
try {
    HubSpotCalls::request('valid-token-123456', '//evil.example/steal');
    throw new LogicException('Protocol-relative path must be rejected.');
} catch (InvalidArgumentException $expected) {
}
try {
    ZendeskCalls::request('example', 'valid-token-123456', '/api/v2/tickets.json', ['a' => 1], "bad\r\nkey");
    throw new LogicException('Invalid idempotency key must be rejected.');
} catch (InvalidArgumentException $expected) {
}

check(ZendeskCalls::deliver($db, $zenRequest, $zen) === ['status' => 'sent', 'remote_id' => '901'], 'Zendesk delivery must persist the ticket ID.');
check(ZendeskCalls::deliver($db, $zenRequest, $zen)['status'] === 'duplicate' && $zenWrites === 1, 'Zendesk replay must not create another ticket.');

$credential = hash('sha256', 'test-credential');
$queue = new HubSpotDeliveryQueue($db, $hubRequest, $credential);
$enqueue = static fn(array $call): bool => HubSpotDeliveryQueue::enqueue($db, $call, $credential);
$makeCall = static fn(string $id): array => array_replace($hub, ['key' => hash('sha256', $id)]);
check($enqueue($hub) && !$enqueue($hub) && $hubWrites === 0, 'Event capture must queue once and perform no write.');
$otherWorker = new PDO($dsn, getenv('CRM_TEST_USER') ?: '', getenv('CRM_TEST_PASSWORD') ?: '');
$lock = "CONCAT('aipbx_hubspot_', LEFT(SHA2(DATABASE(), 256), 24))";
check((int) $otherWorker->query("SELECT GET_LOCK({$lock}, 0)")->fetchColumn() === 1, 'Second worker must hold the scheduler lock.');
try {
    check($queue->tick() === null && $hubWrites === 0, 'Overlapping workers must not dispatch the same call.');
} finally {
    $otherWorker->exec("DO RELEASE_LOCK({$lock})");
}
check($queue->tick() === ['status' => 'sent', 'remote_id' => '900'], 'HubSpot worker must persist the remote ID.');
check(!$enqueue($hub) && $queue->tick() === null && $hubWrites === 1, 'Replay must not create another call.');

$uncertain = $makeCall('timeout');
$referenceBody = '';
$searchResults = [];
$unknownWrites = 0;
$uncertainQueue = new HubSpotDeliveryQueue($db, static function (string $path, array $payload) use ($hubContact, &$referenceBody, &$searchResults, &$unknownWrites): array {
    if ($path === '/crm/v3/objects/contacts/search') {
        return ['results' => [$hubContact]];
    }
    if ($path === '/crm/v3/objects/calls/search') {
        check($payload['filterGroups'][0]['filters'][0]['value'] === '500', 'Review must look on the original contact.');
        return ['results' => $searchResults];
    }
    $unknownWrites++;
    $referenceBody = $payload['properties']['hs_call_body'];
    throw new RuntimeException('Response lost after create.');
}, $credential);
check($enqueue($uncertain) && $uncertainQueue->tick()['status'] === 'review', 'A timeout during a write must enter review.');
check(!$enqueue($uncertain) && $uncertainQueue->tick() === null && $unknownWrites === 1, 'Ambiguous writes must not be replayed.');
check($uncertainQueue->review($uncertain['key'])['status'] === 'review_no_match', 'No CRM match must persist without resending.');
$searchResults = [
    ['id' => '710', 'properties' => ['hs_call_body' => $referenceBody]],
    ['id' => '711', 'properties' => ['hs_call_body' => $referenceBody]],
];
check($uncertainQueue->review($uncertain['key'])['status'] === 'review_multiple', 'Review must leave multiple matches unresolved.');
$searchResults[1]['properties']['hs_call_body'] = 'Unrelated call';
check($uncertainQueue->review($uncertain['key']) === ['status' => 'sent', 'remote_id' => '710'], 'A unique exact reference should link the existing call.');
check($unknownWrites === 1, 'Review must never send a create request.');

$limited = $makeCall('rate-limit');
$rateQueue = new HubSpotDeliveryQueue($db, static function (string $path) use ($hubContact): array {
    if ($path === '/crm/v3/objects/contacts/search') {
        return ['results' => [$hubContact]];
    }
    throw new HubSpotRateLimited(120);
}, $credential);
check($enqueue($limited) && $rateQueue->tick()['status'] === 'rate_limited', 'A definitive 429 must defer the delivery.');
check($queue->tick() === null && $hubWrites === 1, 'The worker must wait for the account cooldown.');
$db->exec('UPDATE plg_hubspot_queue SET due_at = NOW() - INTERVAL 1 SECOND');
check($queue->tick()['status'] === 'sent' && $hubWrites === 2, 'The same delivery should run once the quota wait ends.');

$crashed = $makeCall('worker-crash');
check($enqueue($crashed), 'Crash fixture must be queued.');
$db->prepare("UPDATE plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
              SET d.status = 'claimed', q.claimed_at = NOW() - INTERVAL 2 MINUTE, q.contact_id = '500' WHERE d.call_key = ?")
   ->execute([$crashed['key']]);
check($queue->tick() === null && $hubWrites === 2, 'An interrupted worker must never resend its claim.');
$status = $db->prepare('SELECT status FROM plg_hubspot_deliveries WHERE call_key = ?');
$status->execute([$crashed['key']]);
check($status->fetchColumn() === 'review', 'A stale claim must become reviewable.');

$old = $makeCall('old-credential');
check(HubSpotDeliveryQueue::enqueue($db, $old, hash('sha256', 'old-credential')), 'Old credential fixture must be queued.');
check($queue->tick()['status'] === 'configuration_changed' && $hubWrites === 2, 'Queued calls must not cross HubSpot credentials.');

echo "CRM integrations OK\n";
