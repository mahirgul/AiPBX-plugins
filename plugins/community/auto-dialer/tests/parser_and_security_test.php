<?php

declare(strict_types=1);

/**
 * DB-free unit and security regression tests for auto-dialer.
 * Run: php plugins/community/auto-dialer/tests/parser_and_security_test.php
 */

require_once dirname(__DIR__) . '/lib/NumberParser.php';
require_once dirname(__DIR__) . '/lib/CampaignPolicy.php';

$checks = 0;
$assert = static function (bool $ok, string $msg) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

// 1. Strict external phone number validation
$assert(AutoDialerNumberParser::normalizeDialablePhone('+1 (555) 123-4567') === '+15551234567', 'Valid E.164 formatted number normalized');
$assert(AutoDialerNumberParser::normalizeDialablePhone('0090 532 111 22 33') === '00905321112233', 'Valid international 00-prefix number accepted');
$assert(AutoDialerNumberParser::normalizeDialablePhone('1234567') === '1234567', '7-digit external number accepted');

foreach ([
    '101',            // short internal extension
    '999999',         // 6 digits (< 7)
    '*97',            // feature code
    '#1234567',       // hash prefix
    '+1+5551234567',  // duplicate plus
    '1555*123456',    // embedded star
    '1555123456789012', // > 15 digits
    'sip:100@pbx',    // SIP URI
    '',               // empty
] as $badPhone) {
    $assert(AutoDialerNumberParser::normalizeDialablePhone($badPhone) === '', "Rejected non-dialable phone: {$badPhone}");
}

$parsed = AutoDialerNumberParser::parseText(
    "phone,name,notes\n"
    . "+1 (555) 123-4567,Alice,VIP\n"
    . "101,Internal Ext,Must be skipped\n"
    . "*97,Voicemail,Must be skipped\n"
    . "905321112233;Bob;Trial\n"
);
$assert(count($parsed) === 2, 'parseText keeps only valid external numbers');
$assert($parsed[0]['phone'] === '+15551234567' && $parsed[0]['name'] === 'Alice', 'Comma CSV row parsed');
$assert($parsed[1]['phone'] === '905321112233' && $parsed[1]['name'] === 'Bob', 'Semicolon CSV row parsed');

// 2. Oversized input rejected before line splitting
$oversizedRejected = false;
try {
    AutoDialerNumberParser::parseText(str_repeat('1', AutoDialerNumberParser::MAX_INPUT_BYTES + 1));
} catch (InvalidArgumentException) {
    $oversizedRejected = true;
}
$assert($oversizedRejected, 'Oversized number text rejected');

// 3. Public callback handler rejects unknown subPaths with 404 before auth
require_once __DIR__ . '/host/core/PluginManager.php';
$handler = require dirname(__DIR__) . '/public/handler.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
http_response_code(200);
ob_start();
$handler('unexpected/path', []);
$out = ob_get_clean();
$assert(http_response_code() === 404 && str_contains((string) $out, 'Not found'), 'Unknown public subPath returns 404');

// 4. Admin action RBAC: delete_campaign & reset_numbers require plugins:delete on admin route
$GLOBALS['mockPerm'] = ['edit' => true, 'delete' => false];
function verifyCSRFToken(string $t): bool { return $t === 'ok'; }
function t(string $k, string $d = ''): string { return $d !== '' ? $d : $k; }
function hasModulePermission(string $mod, string $act): bool { return !empty($GLOBALS['mockPerm'][$act]); }

$adminAction = require dirname(__DIR__) . '/admin/action.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => 'ok', 'autodial_action' => 'delete_campaign', 'campaign_id' => '1'];
$res = $adminAction('auto-dialer', []);
$assert(str_contains((string) ($res['error'] ?? ''), 'Permission denied'), 'delete_campaign denied without plugins:delete');

$_POST = ['csrf_token' => 'ok', 'autodial_action' => 'reset_numbers', 'campaign_id' => '1'];
$res = $adminAction('auto-dialer', []);
$assert(str_contains((string) ($res['error'] ?? ''), 'Permission denied'), 'reset_numbers on admin route denied without plugins:delete');

$_POST = ['csrf_token' => 'ok', 'autodial_action' => 'delete_dnc', 'dnc_id' => '1'];
$res = $adminAction('auto-dialer', []);
$assert(str_contains((string) ($res['error'] ?? ''), 'Permission denied'), 'delete_dnc on admin route denied without plugins:delete');

foreach (['add_dnc', 'import_dnc', 'delete_dnc'] as $dncAct) {
    $_POST = ['csrf_token' => 'ok', 'autodial_action' => $dncAct, 'dnc_phone' => '+15551234567', 'dnc_id' => '1'];
    $res = $adminAction('auto-dialer', [], true);
    $assert(str_contains((string) ($res['error'] ?? ''), 'Permission denied'), "{$dncAct} blocked on user app route");
}

// 5. Dialplan safety assertions on AutoDialerService.php source
$svcSrc = (string) file_get_contents(dirname(__DIR__) . '/AutoDialerService.php');
$assert(str_contains($svcSrc, 'Set(__AUTODIAL_PHONE=${FILTER(0-9+,${CUT(EXTEN,_,3)})})'), 'Outbound leg filters AUTODIAL_PHONE');
$assert(str_contains($svcSrc, 'Set(__TRANSFER_CONTEXT=aipbx-transfer-denied)'), 'Outbound leg denies transfers');
$assert(str_contains($svcSrc, 'REGEX("^\\\\+?[0-9]{7,15}$" ${AUTODIAL_PHONE})'), 'Outbound leg enforces regex hangup guard');
$assert(str_contains($svcSrc, 'FILTER(0-9+,${AUTODIAL_CID})'), 'Outbound leg filters pooled AUTODIAL_CID');
$assert(str_contains($svcSrc, 'FILTER(0-9*#,${AD_DTMF})'), 'Answered leg strictly filters AD_DTMF');

// 6. CampaignPolicy unit tests: calling window, CID pool, DTMF validation, smart retry, fallback, sanitization
$monMorning = new DateTimeImmutable('2026-12-28 10:30:00'); // Monday
$monEarly   = new DateTimeImmutable('2026-12-28 08:15:00');
$sunNoon    = new DateTimeImmutable('2026-12-27 12:00:00'); // Sunday
$sched = [
    'schedule_days' => '1,2,3,4,5',
    'schedule_start_time' => '09:00',
    'schedule_end_time' => '18:00',
    'schedule_start_date' => '2026-12-28',
    'schedule_end_date' => '2026-12-31',
];
$assert(AutoDialerCampaignPolicy::isWithinSchedule($sched, $monMorning), 'Monday 10:30 inside Mon-Fri 09:00-18:00');
$assert(!AutoDialerCampaignPolicy::isWithinSchedule($sched, $monEarly), 'Monday 08:15 outside 09:00-18:00');
$assert(!AutoDialerCampaignPolicy::isWithinSchedule($sched, $sunNoon), 'Sunday outside Mon-Fri & before start_date');
$assert(!AutoDialerCampaignPolicy::isWithinSchedule($sched, new DateTimeImmutable('2027-01-04 10:00:00')), 'After end_date rejected');
$assert(AutoDialerCampaignPolicy::isWithinSchedule([], $sunNoon), 'Empty schedule allows 24/7');

$overnight = ['schedule_start_time' => '22:00', 'schedule_end_time' => '06:00'];
$assert(AutoDialerCampaignPolicy::isWithinSchedule($overnight, new DateTimeImmutable('2026-12-28 23:30:00')), 'Overnight 23:30 inside');
$assert(AutoDialerCampaignPolicy::isWithinSchedule($overnight, new DateTimeImmutable('2026-12-29 05:00:00')), 'Overnight 05:00 inside');
$assert(!AutoDialerCampaignPolicy::isWithinSchedule($overnight, new DateTimeImmutable('2026-12-28 14:00:00')), 'Overnight 14:00 outside');

$assert(AutoDialerCampaignPolicy::normalizeDays(['5', '1', '9', '1', '0']) === '1,5', 'normalizeDays sorts & filters 1..7');
$assert(AutoDialerCampaignPolicy::normalizeTime('09:05') === '09:05' && AutoDialerCampaignPolicy::normalizeTime('25:99') === '', 'normalizeTime validates HH:MM');
$assert(AutoDialerCampaignPolicy::normalizeDate('2026-02-28') === '2026-02-28' && AutoDialerCampaignPolicy::normalizeDate('2026-02-30') === '', 'normalizeDate rejects invalid calendar dates');

$pool = AutoDialerCampaignPolicy::parseCallerIdPool("+90 850 111 11 11, +908502222222;\n+908501111111\ninvalid\n12");
$assert($pool === ['+908501111111', '+908502222222'], 'parseCallerIdPool deduplicates & strips invalid entries');
$assert(AutoDialerCampaignPolicy::pickCallerId($pool, 0) === '+908501111111', 'pickCallerId index 0');
$assert(AutoDialerCampaignPolicy::pickCallerId($pool, 1) === '+908502222222', 'pickCallerId index 1');
$assert(AutoDialerCampaignPolicy::pickCallerId($pool, 2) === '+908501111111', 'pickCallerId wraps round-robin');
$assert(AutoDialerCampaignPolicy::pickCallerId([], 0, '+15551110000', '+15559990000') === '+15551110000', 'pickCallerId falls back to campaign CID');
$assert(AutoDialerCampaignPolicy::pickCallerId([], 0, '', '+15559990000') === '+15559990000', 'pickCallerId falls back to global default CID');

$assert(AutoDialerCampaignPolicy::normalizeDigit('1') === '1' && AutoDialerCampaignPolicy::normalizeDigit('*') === '*', 'normalizeDigit accepts single DTMF');
$assert(AutoDialerCampaignPolicy::normalizeDigit('12') === '' && AutoDialerCampaignPolicy::normalizeDigit('1;Hangup') === '', 'normalizeDigit rejects injection');

$retryExt = ['retry_busy_sec' => 120, 'retry_noanswer_sec' => 1800];
$assert(AutoDialerCampaignPolicy::resolveRetryInterval('BUSY', 300, $retryExt) === 120, 'BUSY uses retry_busy_sec');
$assert(AutoDialerCampaignPolicy::resolveRetryInterval('NOANSWER', 300, $retryExt) === 1800, 'NOANSWER uses retry_noanswer_sec');
$assert(AutoDialerCampaignPolicy::resolveRetryInterval('CONGESTION', 300, $retryExt) === 300, 'Other dispositions use default interval');

$assert(AutoDialerCampaignPolicy::isUnreachableResult('NOANSWER', 'failed'), 'NOANSWER is unreachable');
$assert(AutoDialerCampaignPolicy::isUnreachableResult('MACHINE_HANGUP', 'completed'), 'MACHINE_HANGUP is unreachable');
$assert(!AutoDialerCampaignPolicy::isUnreachableResult('ANSWERED', 'completed'), 'ANSWERED is reachable');
$assert(!AutoDialerCampaignPolicy::isUnreachableResult('DNC', 'dnc'), 'DNC never triggers fallback');
$assert(!AutoDialerCampaignPolicy::isUnreachableResult('DNC_OPTOUT', 'completed'), 'DNC_OPTOUT never triggers fallback');

$rendered = AutoDialerCampaignPolicy::renderFallbackTemplate('Hi {name}, missed call ({result}) — {notes}', [
    'name' => 'Alice', 'result' => 'NOANSWER', 'notes' => 'Invoice #42',
]);
$assert($rendered === 'Hi Alice, missed call (NOANSWER) — Invoice #42', 'renderFallbackTemplate substitutes variables');
$assert(AutoDialerCampaignPolicy::sanitizeDialplanVar("Alice\r\nAction: Logoff \${ENV(PATH)}", 40) === 'Alice Action Logoff ENV PATH', 'sanitizeDialplanVar strips CRLF and Asterisk syntax');

echo "auto-dialer parser_and_security_test: {$checks} checks passed\n";
