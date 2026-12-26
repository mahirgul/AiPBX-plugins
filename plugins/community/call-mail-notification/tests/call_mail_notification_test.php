<?php

declare(strict_types=1);

/**
 * Unit, security, and optional live MariaDB integration tests for Call Mail Notification.
 *
 * Pure checks always run without external dependencies:
 *   php plugins/community/call-mail-notification/tests/call_mail_notification_test.php
 *
 * Set CALL_MAIL_TEST_DSN / CALL_MAIL_TEST_USER / CALL_MAIL_TEST_PASSWORD to also run full
 * schema.sql + events/handler.php + worker/tick.php + retention cleanup tests on MariaDB.
 */

$pluginDir = dirname(__DIR__);
require_once $pluginDir . '/lib/Notification.php';
require_once $pluginDir . '/lib/SmtpClient.php';

$passed = 0;
$failed = 0;

function check(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function checkThrows(callable $fn, string $expectedClass, string $label): void
{
    try {
        $fn();
        check(false, $label . ' (did not throw)');
    } catch (Throwable $e) {
        check($e instanceof $expectedClass, $label . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

// ------------------------------------------------------------------ 1. Formatting & timezones

$utc = new DateTimeZone('UTC');
$berlin = new DateTimeZone('Europe/Berlin');
$istanbul = new DateTimeZone('Europe/Istanbul');

$inboundCall = [
    'linkedid' => '1766740502.42',
    'direction' => 'inbound',
    'did' => '+4930123456',
    'queue_name' => 'Support Queue',
    'agent_extension' => '1001',
    'caller' => ['number' => '+49170111222', 'name' => 'Alice Example'],
    'callee' => ['number' => '1001', 'name' => 'Bob Agent'],
    'started_at' => '2026-07-01T10:15:00Z',
    'answered_at' => '2026-07-01T10:15:25Z',
    'ended_at' => '2026-07-01T10:18:30Z',
    'talk_seconds' => 185,
    'wait_seconds' => 25,
    'outcome' => 'answered',
];

[$subStart, $bodyStart] = CallMailNotification::message($inboundCall, 'start', ['1001' => 'Bob Support'], $berlin);
check($subStart === 'incomingcall +49170111222 "Alice Example" 2026.07.01 12:15 to +4930123456 destination 1001 "Bob Support" id 1766740502.42', 'inbound start subject in Europe/Berlin');
check(str_contains($bodyStart, "Queue: Support Queue\n"), 'body includes queue name');
check(str_contains($bodyStart, "Extension name: Bob Support\n"), 'body includes resolved extension name');

[$subEnd, $bodyEnd] = CallMailNotification::message($inboundCall, 'end', ['1001' => 'Bob Support'], $istanbul);
check($subEnd === 'endcall +49170111222 "Alice Example" duration 3:05 wait 0:25 2026.07.01 13:15 to +4930123456 destination 1001 "Bob Support" id 1766740502.42', 'inbound end subject in Europe/Istanbul');
check(str_contains($bodyEnd, "Talk duration: 3:05\n"), 'talk duration formatted as M:SS');
check(str_contains($bodyEnd, "Waiting time before answer: 0:25\n"), 'wait duration formatted as M:SS');
check(str_contains($bodyEnd, "Total call duration: 3:30\n"), 'total call duration computed');

$missedCall = array_merge($inboundCall, ['outcome' => 'missed', 'talk_seconds' => 0, 'answered_at' => '']);
[$subMissed] = CallMailNotification::message($missedCall, 'end', ['1001' => 'Bob Support'], $utc);
check(str_starts_with($subMissed, 'endcalllost +49170111222 "Alice Example" duration 0:00 wait 0:25 2026.07.01 10:15 '), 'inbound missed subject uses endcalllost');

$outboundCall = [
    'linkedid' => '1766740600.99',
    'direction' => 'outbound',
    'did' => '+4930999000',
    'from_extension' => '1002',
    'caller' => ['number' => '1002', 'name' => 'Carol'],
    'callee' => ['number' => '+4989555666', 'name' => 'Vendor'],
    'started_at' => '2026-07-01T10:00:00Z',
    'ended_at' => '2026-07-01T10:01:05Z',
    'talk_seconds' => 65,
    'outcome' => 'answered',
];
[$subOut] = CallMailNotification::message($outboundCall, 'end', ['1002' => 'Carol Sales'], $utc);
check($subOut === 'endoutgoingcall +4989555666 "Vendor" duration 1:05 2026.07.01 10:00 from +4930999000 extension 1002 "Carol Sales" id 1766740600.99', 'outbound end subject');

$internalCall = [
    'linkedid' => '1766740700.11',
    'direction' => 'internal',
    'caller' => ['number' => '1001', 'name' => 'Bob'],
    'callee' => ['number' => '1002', 'name' => 'Carol'],
    'started_at' => '2026-07-01T10:05:00Z',
    'outcome' => 'no_answer',
    'talk_seconds' => 0,
];
[$subInt] = CallMailNotification::message($internalCall, 'end', ['1002' => 'Carol Sales'], $utc);
check($subInt === 'endinternalcalllost 1001 "Bob" duration 0:00 2026.07.01 10:05 to extension 1002 "Carol Sales" id 1766740700.11', 'internal missed subject');

// ------------------------------------------------------------------ 2. Timezone, email list & sender fallback

check(CallMailNotification::resolveTimezone(['timezone' => 'America/New_York'])->getName() === 'America/New_York', 'explicit valid timezone honored');
check(CallMailNotification::resolveTimezone(['timezone' => 'Not/A_Zone'])->getName() !== 'Not/A_Zone', 'invalid timezone falls back safely');

$admins = CallMailNotification::parseEmailList(' ops@example.com , ADMIN@example.com; ops@example.com , invalid-addr ');
check($admins === ['ops@example.com', 'ADMIN@example.com'], 'multi-admin email list deduplicated and filtered');

$many = implode(',', array_map(static fn(int $i): string => "u{$i}@example.com", range(1, 15)));
check(count(CallMailNotification::parseEmailList($many)) === CallMailNotification::MAX_ADMIN_RECIPIENTS, 'admin email list capped at 10');

if (!class_exists('MailTemplateService', false)) {
    eval('class MailTemplateService { public static function sender(string $ctx): array { return ["pbx@example.org", "AiPBX"]; } }');
}
check(CallMailNotification::resolveSender(['sender_email' => '']) === 'pbx@example.org', 'empty sender_email falls back to MailTemplateService::sender');
check(CallMailNotification::resolveSender(['sender_email' => 'custom@example.org']) === 'custom@example.org', 'explicit sender_email overrides fallback');

// ------------------------------------------------------------------ 3. Filters (direction, only_missed, min_talk_seconds)

$baseCfg = ['enabled_notifications' => '1', 'notify_start' => '1', 'notify_end' => '1', 'notify_inbound' => '1', 'notify_outbound' => '1', 'notify_internal' => '1'];
check(CallMailNotification::shouldNotify($inboundCall, 'start', $baseCfg), 'inbound start allowed by default');
check(!CallMailNotification::shouldNotify($outboundCall, 'end', array_merge($baseCfg, ['notify_outbound' => '0'])), 'notify_outbound=0 blocks outbound');
check(!CallMailNotification::shouldNotify($internalCall, 'start', array_merge($baseCfg, ['notify_internal' => '0'])), 'notify_internal=0 blocks internal');

$missedOnly = array_merge($baseCfg, ['only_missed' => '1']);
check(!CallMailNotification::shouldNotify($inboundCall, 'start', $missedOnly), 'only_missed suppresses start');
check(!CallMailNotification::shouldNotify($inboundCall, 'end', $missedOnly), 'only_missed suppresses answered end');
check(CallMailNotification::shouldNotify($missedCall, 'end', $missedOnly), 'only_missed allows missed end');

$minTalkCfg = array_merge($baseCfg, ['min_talk_seconds' => '30']);
check(!CallMailNotification::shouldNotify(array_merge($inboundCall, ['talk_seconds' => 10]), 'end', $minTalkCfg), 'min_talk_seconds skips short answered call');
check(CallMailNotification::shouldNotify($inboundCall, 'end', $minTalkCfg), 'min_talk_seconds allows long answered call');
check(CallMailNotification::shouldNotify($missedCall, 'end', $minTalkCfg), 'min_talk_seconds never skips missed calls');

// ------------------------------------------------------------------ 4. Settings validation

CallMailNotification::validateSettings([
    'admin_email' => 'a@example.com, b@example.com',
    'sender_email' => 'pbx@example.com',
    'timezone' => 'Europe/Istanbul',
    'min_talk_seconds' => '15',
    'retention_days' => '45',
]);
check(true, 'validateSettings accepts valid multi-admin settings');

checkThrows(static fn() => CallMailNotification::validateSettings(['admin_email' => 'bad email']), InvalidArgumentException::class, 'rejects invalid admin_email');
checkThrows(static fn() => CallMailNotification::validateSettings(['admin_email' => $many]), InvalidArgumentException::class, 'rejects >10 admin emails');
checkThrows(static fn() => CallMailNotification::validateSettings(['sender_email' => "a@b.com\r\nBcc:x@y.com"]), InvalidArgumentException::class, 'rejects CRLF sender_email');
checkThrows(static fn() => CallMailNotification::validateSettings(['timezone' => 'Mars/Olympus']), InvalidArgumentException::class, 'rejects invalid timezone');
checkThrows(static fn() => CallMailNotification::validateSettings(['min_talk_seconds' => '-1']), InvalidArgumentException::class, 'rejects negative min_talk_seconds');
checkThrows(static fn() => CallMailNotification::validateSettings(['retention_days' => '0']), InvalidArgumentException::class, 'rejects 0 retention_days');
checkThrows(static fn() => CallMailNotification::validateSettings(['retention_days' => '400']), InvalidArgumentException::class, 'rejects >365 retention_days');

// ------------------------------------------------------------------ 5. Long text, UTF-8 truncation & SMTP security

$hostileCall = [
    'linkedid' => 'call-utf8-1',
    'direction' => 'inbound',
    'did' => '+902120000000',
    'agent_extension' => '1001',
    'caller' => ['number' => '+905551112233', 'name' => str_repeat("Şehir\"\\\r\n", 120)],
    'callee' => ['number' => '1001', 'name' => 'Dest'],
    'started_at' => '2026-07-01T10:00:00Z',
    'outcome' => 'answered',
    'talk_seconds' => 10,
];
[$hostileSub, $hostileBody] = CallMailNotification::message($hostileCall, 'end', ['1001' => 'Agent'], $utc);
check(strlen($hostileSub) <= 255, 'subject capped at <=255 bytes');
check(mb_check_encoding($hostileSub, 'UTF-8'), 'truncated subject keeps valid UTF-8');
check(!preg_match('/[\r\n]/', $hostileSub), 'subject stripped of control chars');
$validatedHostile = CallMailSmtpClient::validatePayload([
    'to' => 'admin@example.com',
    'from' => 'pbx@example.com',
    'subject' => $hostileSub,
    'body' => $hostileBody,
]);
check($validatedHostile['subject'] === $hostileSub, 'long hostile call message passes RFC 5321 998-byte SMTP check');

checkThrows(static fn() => CallMailSmtpClient::validatePayload(['to' => "a@b.com\r\nRCPT TO:<evil@b.com>", 'from' => 'pbx@b.com', 'subject' => 'hi', 'body' => 'ok']), InvalidArgumentException::class, 'SMTP blocks CRLF in recipient');
checkThrows(static fn() => CallMailSmtpClient::validatePayload(['to' => 'a@b.com', 'from' => '<pbx@b.com>', 'subject' => 'hi', 'body' => 'ok']), InvalidArgumentException::class, 'SMTP blocks angle brackets in sender');
checkThrows(static fn() => CallMailSmtpClient::validatePayload(['to' => 'a@b.com', 'from' => 'pbx@b.com', 'subject' => "hi\nBcc: x@y.com", 'body' => 'ok']), InvalidArgumentException::class, 'SMTP blocks newline in subject');
checkThrows(static fn() => CallMailSmtpClient::validatePayload(['to' => 'a@b.com', 'from' => 'pbx@b.com', 'subject' => 'hi', 'body' => str_repeat('x', 1000)]), InvalidArgumentException::class, 'SMTP blocks >998-byte line');

// Runner hook contract
$runnerDef = require $pluginDir . '/service/runner.php';
check(is_callable($runnerDef['hooks']['sendMail'] ?? null), 'service/runner.php exposes sendMail hook');
$runnerBad = $runnerDef['hooks']['sendMail'](['to' => "bad\r\n@x.com", 'from' => 'pbx@example.com', 'subject' => 'x', 'body' => 'y']);
check($runnerBad['ok'] === false && str_contains((string) ($runnerBad['error'] ?? ''), 'Invalid email'), 'service/runner.php rejects hostile email');

// sendTestEmail via transport stub
$captured = [];
CallMailSmtpClient::$transport = static function (string $to, string $from, string $subject, string $body) use (&$captured): void {
    $captured[] = compact('to', 'from', 'subject', 'body');
};
try {
    $msg = CallMailNotification::sendTestEmail(['admin_email' => 'ops@example.com, second@example.com', 'sender_email' => '', 'timezone' => 'UTC']);
    check(str_contains($msg, 'ops@example.com'), 'sendTestEmail targets first configured admin');
    check(count($captured) === 1 && $captured[0]['from'] === 'pbx@example.org', 'sendTestEmail uses sender fallback');
} finally {
    CallMailSmtpClient::$transport = null;
}

// ------------------------------------------------------------------ 6. Optional live MariaDB integration

$dsn = getenv('CALL_MAIL_TEST_DSN') ?: '';
if ($dsn !== '') {
    $db = new PDO($dsn, getenv('CALL_MAIL_TEST_USER') ?: 'root', getenv('CALL_MAIL_TEST_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $GLOBALS['__call_mail_test_db'] = $db;
    if (!function_exists('getDB')) {
        eval('function getDB(): PDO { return $GLOBALS["__call_mail_test_db"]; }');
    }

    $db->exec('DROP TABLE IF EXISTS plg_call_mail_queue, plg_call_mail_calls, sys_users');
    $db->exec("CREATE TABLE sys_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        extension VARCHAR(32) NOT NULL,
        full_name VARCHAR(120) NOT NULL,
        email VARCHAR(254) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        is_device TINYINT(1) NOT NULL DEFAULT 0,
        extension_type VARCHAR(20) NOT NULL DEFAULT 'sip'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT INTO sys_users (extension, full_name, email) VALUES ('1001', 'Bob Support', 'bob@example.com'), ('1002', 'Carol Sales', 'carol@example.com')");

    $schemaSql = (string) file_get_contents($pluginDir . '/schema.sql');
    foreach (array_filter(array_map('trim', explode(';', $schemaSql))) as $stmt) {
        $db->exec($stmt);
    }

    $handler = require $pluginDir . '/events/handler.php';
    $tick = require $pluginDir . '/worker/tick.php';

    // Admin-only mode must still resolve Bob Support (not "unknown") and queue for both admin addresses!
    $adminOnlySettings = [
        'enabled_notifications' => '1',
        'admin_email' => 'ops@example.com, boss@example.com',
        'sender_email' => 'pbx@example.com',
        'timezone' => 'UTC',
        'notify_extensions' => '0',
        'notify_start' => '1',
        'notify_end' => '1',
        'notify_inbound' => '1',
        'notify_outbound' => '1',
        'notify_internal' => '1',
        'only_missed' => '0',
        'min_talk_seconds' => '0',
        'retention_days' => '30',
    ];
    $handler('call.ringing', ['data' => [
        'linkedid' => 'live-1',
        'direction' => 'inbound',
        'did' => '+4930123456',
        'agent_extension' => '1001',
        'caller' => ['number' => '+49170000111', 'name' => 'Customer'],
        'started_at' => '2026-07-01T10:00:00Z',
    ]], $adminOnlySettings);

    $rows = $db->query('SELECT recipient, subject, state FROM plg_call_mail_queue ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    check(count($rows) === 2, 'admin-only ringing queues for both admin recipients');
    check(str_contains((string) ($rows[0]['subject'] ?? ''), 'destination 1001 "Bob Support"'), 'admin-only ringing resolves real extension name instead of unknown');

    // Duplicate ringing must be deduplicated
    $handler('call.ringing', ['data' => ['linkedid' => 'live-1', 'direction' => 'inbound', 'agent_extension' => '1001']], $adminOnlySettings);
    $countAfterDup = (int) $db->query('SELECT COUNT(*) FROM plg_call_mail_queue')->fetchColumn();
    check($countAfterDup === 2, 'duplicate ringing does not duplicate queued emails');

    // Complete call -> 2 more end emails
    $handler('call.completed', ['data' => [
        'linkedid' => 'live-1',
        'ended_at' => '2026-07-01T10:02:00Z',
        'talk_seconds' => 110,
        'wait_seconds' => 10,
        'outcome' => 'answered',
    ]], $adminOnlySettings);
    $countAfterEnd = (int) $db->query('SELECT COUNT(*) FROM plg_call_mail_queue')->fetchColumn();
    check($countAfterEnd === 4, 'call.completed queues end notification for both admins');

    // Worker tick delivers all 4 via stub transport
    $delivered = [];
    CallMailSmtpClient::$transport = static function (string $to, string $from, string $subject, string $body) use (&$delivered): void {
        $delivered[] = $to;
    };
    try {
        $tick('call-mail-notification', $adminOnlySettings);
    } finally {
        CallMailSmtpClient::$transport = null;
    }
    check(count($delivered) === 4, 'worker tick delivered all 4 queued messages');
    $acceptedCount = (int) $db->query("SELECT COUNT(*) FROM plg_call_mail_queue WHERE state = 'accepted'")->fetchColumn();
    check($acceptedCount === 4, 'all 4 queued messages marked accepted');

    // Unreachable Postfix breaks early after first failure instead of stalling the worker
    $db->exec("INSERT INTO plg_call_mail_queue (dedup_key, recipient, sender, subject, body) VALUES
        ('" . hash('sha256', 'u1') . "', 'a@example.com', 'pbx@example.com', 's1', 'b1'),
        ('" . hash('sha256', 'u2') . "', 'b@example.com', 'pbx@example.com', 's2', 'b2')");
    $unreachableAttempts = 0;
    CallMailSmtpClient::$transport = static function () use (&$unreachableAttempts): void {
        $unreachableAttempts++;
        throw new RuntimeException('Postfix unreachable: 111');
    };
    try {
        $tick('call-mail-notification', $adminOnlySettings);
    } finally {
        CallMailSmtpClient::$transport = null;
    }
    check($unreachableAttempts === 1, 'worker breaks early on Postfix unreachable');

    // Retention pruning deletes old finished records and keeps recent ones
    $db->exec("UPDATE plg_call_mail_calls SET updated_at = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE linkedid = 'live-1'");
    $db->exec("UPDATE plg_call_mail_queue SET updated_at = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE state = 'accepted'");
    CallMailNotification::pruneOldRecords($db, 30);
    check((int) $db->query('SELECT COUNT(*) FROM plg_call_mail_calls')->fetchColumn() === 0, 'retention prunes old completed calls');
    check((int) $db->query("SELECT COUNT(*) FROM plg_call_mail_queue WHERE state = 'accepted'")->fetchColumn() === 0, 'retention prunes old accepted queue rows');
    check((int) $db->query("SELECT COUNT(*) FROM plg_call_mail_queue WHERE state = 'pending'")->fetchColumn() === 2, 'retention preserves pending queue rows');
}

if ($failed > 0) {
    fwrite(STDERR, "FAILED — {$passed} passed, {$failed} failed\n");
    exit(1);
}
echo "OK — {$passed} checks, 0 failures\n";
