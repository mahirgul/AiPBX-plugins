<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$core = getenv('AIPBX_CORE_DIR') ?: dirname($root) . '/AiPBX';
require_once $core . '/web/src/services/CallEventTracker.php';
$pluginManagerSource = (string) file_get_contents($core . '/web/src/core/PluginManager.php');
if (!preg_match('/public static function parseAndValidatePluginSchemaSql\(string \$rawSql\): array\s*\{(.*?)\n    \}/s', $pluginManagerSource, $schemaMatch)) {
    throw new RuntimeException('Could not locate PluginManager::parseAndValidatePluginSchemaSql in ' . $core);
}
$validateSchema = eval('return static function (string $rawSql): array {' . $schemaMatch[1] . "\n};");
require_once $root . '/plugins/community/hubspot/lib/HubSpotCalls.php';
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
    check(count($schema) === 1 && $schema[0]['table'] === "plg_{$slug}_deliveries", 'The core must accept the plugin schema.');
    $db->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $schema[0]['sql']));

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

check(HubSpotCalls::deliver($db, $hubRequest, $hub) === ['status' => 'sent', 'remote_id' => '900'], 'HubSpot delivery must persist the remote ID.');
check(HubSpotCalls::deliver($db, $hubRequest, $hub)['status'] === 'duplicate' && $hubWrites === 1, 'HubSpot replay must not create another call.');
check(ZendeskCalls::deliver($db, $zenRequest, $zen) === ['status' => 'sent', 'remote_id' => '901'], 'Zendesk delivery must persist the ticket ID.');
check(ZendeskCalls::deliver($db, $zenRequest, $zen)['status'] === 'duplicate' && $zenWrites === 1, 'Zendesk replay must not create another ticket.');

$uncertain = array_replace($hub, ['key' => hash('sha256', 'timeout')]);
try {
    HubSpotCalls::deliver($db, static function (string $path) use ($hubContact): array {
        if (str_ends_with($path, '/search')) {
            return ['results' => [$hubContact]];
        }
        throw new RuntimeException('Response lost after create.');
    }, $uncertain);
    throw new LogicException('The transport error must surface.');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Response lost after create.', 'Unexpected delivery error.');
}
check(HubSpotCalls::deliver($db, $hubRequest, $uncertain)['status'] === 'duplicate' && $hubWrites === 1, 'An ambiguous remote write must not be repeated.');

$race = array_replace($hub, ['key' => hash('sha256', 'race')]);
$competingLookup = static function (string $path, array $payload) use ($db, $hubRequest, $race): array {
    check(str_ends_with($path, '/search'), 'The competing handler must stop before issuing a write.');
    check(HubSpotCalls::deliver($db, $hubRequest, $race)['status'] === 'sent', 'The competing delivery must claim and write the call.');
    return $hubRequest($path, $payload);
};
check(HubSpotCalls::deliver($db, $competingLookup, $race)['status'] === 'duplicate' && $hubWrites === 2, 'The unique claim must also handle overlapping lookups.');

$rejectedKey = hash('sha256', 'rejected-retry');
$rejectedCall = array_replace($hub, ['key' => $rejectedKey]);
try {
    HubSpotCalls::deliver($db, static function (string $path) use ($hubContact): array {
        if (str_ends_with($path, '/search')) {
            return ['results' => [$hubContact]];
        }
        throw new HubSpotRejected('HubSpot rejected request with HTTP 429.');
    }, $rejectedCall);
    throw new LogicException('Definite rejection must surface.');
} catch (HubSpotRejected $expected) {
}
$rowStatus = $db->prepare('SELECT status FROM plg_hubspot_deliveries WHERE call_key = ?');
$rowStatus->execute([$rejectedKey]);
check($rowStatus->fetchColumn() === false, 'Definite 4xx/429 rejection must clear the claimed row so a retry can succeed.');
check(HubSpotCalls::deliver($db, $hubRequest, $rejectedCall)['status'] === 'sent' && $hubWrites === 3, 'Retry after definite rejection must succeed.');

echo "CRM integrations OK\n";
