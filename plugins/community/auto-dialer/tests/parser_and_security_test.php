<?php

declare(strict_types=1);

/**
 * DB-free unit and security regression tests for auto-dialer.
 * Run: php plugins/community/auto-dialer/tests/parser_and_security_test.php
 */

require_once dirname(__DIR__) . '/lib/NumberParser.php';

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

// 5. Dialplan safety assertions on AutoDialerService.php source
$svcSrc = (string) file_get_contents(dirname(__DIR__) . '/AutoDialerService.php');
$assert(str_contains($svcSrc, 'Set(__AUTODIAL_PHONE=${FILTER(0-9+,${CUT(EXTEN,_,3)})})'), 'Outbound leg filters AUTODIAL_PHONE');
$assert(str_contains($svcSrc, 'Set(__TRANSFER_CONTEXT=aipbx-transfer-denied)'), 'Outbound leg denies transfers');
$assert(str_contains($svcSrc, 'REGEX("^\\\\+?[0-9]{7,15}$" ${AUTODIAL_PHONE})'), 'Outbound leg enforces regex hangup guard');

echo "auto-dialer parser_and_security_test: {$checks} checks passed\n";
