<?php

declare(strict_types=1);

/**
 * Boots AiPBX's isolated plugin Unix-socket runner against every isolated community plugin
 * and verifies /healthz, 401 auth rejection, and in-sandbox SSRF/webhook guardrails without
 * touching the internet or requiring MariaDB.
 */

$repoRoot = dirname(__DIR__, 2);
$coreDir = getenv('AIPBX_CORE_DIR') ?: (dirname($repoRoot) . '/AiPBX');
$runner = $coreDir . '/web/bin/plugin_service_runner.php';
$socketClientFile = $coreDir . '/web/src/core/PluginSocketClient.php';

if (!is_file($runner) || !is_file($socketClientFile)) {
    fwrite(STDERR, "AiPBX core files not found under {$coreDir}\n");
    exit(1);
}
require_once $socketClientFile;

function failIsolationCheck(string $msg): never
{
    throw new RuntimeException($msg);
}

$isolatedSlugs = [
    'auto-dialer'       => 'none',
    'hubspot'           => 'outbound_public',
    'zendesk'           => 'outbound_public',
    'zammad'            => 'outbound',
    'cnam'              => 'outbound',
    'ldap-sync'         => 'outbound',
    'outlook-sync'      => 'outbound_public',
    'google-workspace'  => 'outbound_public',
    'carddav-sync'      => 'outbound',
    'exchange-ews-sync' => 'outbound',
    'sms'               => 'outbound_public',
    'whatsapp'          => 'outbound_public',
    'telegram'          => 'outbound_public',
    'messenger'         => 'outbound_public',
    'voip-billing'      => 'outbound_public',
    'helpdesk-bridge'   => 'outbound',
    'call-mail-notification' => 'loopback',
];

$tmpRoot = sys_get_temp_dir() . '/aipbx-community-iso-' . bin2hex(random_bytes(6));
mkdir($tmpRoot, 0750, true);
$procs = [];
$checks = 0;

try {
    foreach ($isolatedSlugs as $slug => $expectedNetwork) {
        $pluginDir = $repoRoot . '/plugins/community/' . $slug;
        $manifest = json_decode((string) file_get_contents($pluginDir . '/plugin.json'), true);
        if (!is_array($manifest) || !is_array($manifest['service'] ?? null)) {
            failIsolationCheck("{$slug}: missing service block in plugin.json");
        }
        $svc = $manifest['service'];
        if (($svc['runtime'] ?? '') !== 'php' || ($svc['network'] ?? '') !== $expectedNetwork || ($svc['public_http'] ?? true) !== false) {
            failIsolationCheck("{$slug}: expected {$expectedNetwork} php service with public_http=false");
        }
        $entryPath = $pluginDir . '/' . ($svc['entry'] ?? '');
        if (!is_file($entryPath)) {
            failIsolationCheck("{$slug}: service entry not found at {$entryPath}");
        }

        $runDir = $tmpRoot . '/run';
        $tokDir = $tmpRoot . '/tok';
        $badDir = $tmpRoot . '/bad';
        @mkdir($runDir . '/' . $slug, 0750, true);
        @mkdir($tokDir . '/' . $slug, 0750, true);
        @mkdir($badDir . '/' . $slug, 0750, true);

        $tokenFile = $tokDir . '/' . $slug . '/api_token';
        $badFile = $badDir . '/' . $slug . '/api_token';
        file_put_contents($tokenFile, bin2hex(random_bytes(32)));
        file_put_contents($badFile, bin2hex(random_bytes(32)));

        $sockPath = $runDir . '/' . $slug . '/plugin.sock';
        // An argument list, not a shell string: proc_terminate() then stops the runner itself
        // instead of a /bin/sh parent, which left every runner running after the check.
        $cmd = [PHP_BINARY, $runner, '--plugin=' . $slug, '--entry=' . $entryPath, '--socket=' . $sockPath, '--token-file=' . $tokenFile];
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            failIsolationCheck("{$slug}: failed to start runner process");
        }
        $procs[] = $proc;
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }

        $deadline = microtime(true) + 4.0;
        while (microtime(true) < $deadline) {
            if (file_exists($sockPath)) {
                break;
            }
            usleep(40000);
        }
        if (!file_exists($sockPath)) {
            failIsolationCheck("{$slug}: Unix socket did not appear at {$sockPath}");
        }

        $client = new PluginSocketClient($runDir, $tokDir);
        $badClient = new PluginSocketClient($runDir, $badDir);

        $h = $client->health($slug);
        if (!$h['ok'] || ($h['json']['slug'] ?? null) !== $slug) {
            failIsolationCheck("{$slug}: /healthz failed ({$h['error']})");
        }
        $checks++;

        $unauth = $badClient->health($slug);
        if ($unauth['ok'] || $unauth['status'] !== 401) {
            failIsolationCheck("{$slug}: expected 401 for wrong token, got HTTP {$unauth['status']}");
        }
        $checks++;

        switch ($slug) {
            case 'auto-dialer':
                $okParse = $client->callHook($slug, 'parseNumbers', [
                    'raw_text' => "phone,name,notes\n+1 (555) 123-4567,Alice,VIP\n101,InternalExt,Skip\n*97,FeatureCode,Skip\n",
                ]);
                if (!$okParse['ok'] || empty($okParse['json']['ok'])
                    || count($okParse['json']['rows'] ?? []) !== 1
                    || ($okParse['json']['rows'][0]['phone'] ?? '') !== '+15551234567') {
                    failIsolationCheck('auto-dialer runner parseNumbers failed strict filtering: ' . json_encode($okParse));
                }
                $oversized = $client->callHook($slug, 'parseNumbers', ['raw_text' => str_repeat('1', 4 * 1024 * 1024 + 8)]);
                if ($oversized['ok']) {
                    failIsolationCheck('auto-dialer runner accepted >4MB number list');
                }
                break;

            case 'hubspot':
                $res = $client->callHook($slug, 'httpRequest', ['token' => 'valid-token-123456', 'path' => '//evil.example/steal']);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('hubspot runner accepted invalid protocol-relative path');
                }
                break;

            case 'zendesk':
                $res = $client->callHook($slug, 'httpRequest', ['subdomain' => 'evil.zendesk.com/x', 'token' => 'valid-token-123456', 'path' => '/api/v2/users/me.json']);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('zendesk runner accepted invalid subdomain');
                }
                break;

            case 'zammad':
                $bad = [
                    ['url' => 'file:///etc/passwd', 'allow_http' => true],
                    ['url' => 'https://zammad.example/api/v1/users/me', 'allow_http' => true],
                    ['url' => 'http://zammad.example/api/v1/cti/Abcdefghijklmnop1234', 'allow_http' => false],
                    ['url' => 'https://localhost/api/v1/cti/Abcdefghijklmnop1234', 'allow_http' => true],
                    ['url' => 'https://127.0.0.1/api/v1/cti/Abcdefghijklmnop1234', 'allow_http' => true],
                    ['url' => 'https://169.254.169.254/api/v1/cti/Abcdefghijklmnop1234', 'allow_http' => true],
                    ['url' => 'https://[::1]/api/v1/cti/Abcdefghijklmnop1234', 'allow_http' => true],
                ];
                foreach ($bad as $req) {
                    $res = $client->callHook($slug, 'httpRequest', $req + ['params' => ['event' => 'newCall']]);
                    // Refused either way: the hook failed, or (0.1.1) it answered "not sent" with the
                    // reason, which the PBX shows to the admin instead of "Internal plugin error".
                    $refused = $res['ok']
                        ? (($res['json']['complete'] ?? null) === false && ($res['json']['status'] ?? null) === 0
                            && is_string($res['json']['error'] ?? null) && $res['json']['error'] !== '')
                        : $res['status'] === 500;
                    if (!$refused) {
                        failIsolationCheck('zammad runner accepted ' . $req['url'] . ': ' . json_encode($res));
                    }
                }
                // Optional, outside CI: a reachable Zammad (ZAMMAD_TEST_ENDPOINT=http(s)://…/api/v1/cti/<token>).
                $live = getenv('ZAMMAD_TEST_ENDPOINT');
                if (is_string($live) && $live !== '') {
                    $res = $client->callHook($slug, 'httpRequest', ['url' => $live, 'allow_http' => str_starts_with($live, 'http:'),
                        'params' => ['event' => 'newCall', 'direction' => 'aipbx-test', 'from' => '0', 'to' => '0', 'callId' => 'aipbx-isolation-test']]);
                    if (!$res['ok'] || ($res['json']['status'] ?? 0) !== 422 || !str_contains((string) ($res['json']['body'] ?? ''), 'direction')) {
                        failIsolationCheck('zammad runner did not reach the test Zammad: ' . json_encode($res));
                    }
                }
                break;

            case 'helpdesk-bridge':
                $badHelpdesk = [
                    ['method' => 'GET', 'url' => 'file:///etc/passwd', 'allow_http' => true],
                    ['method' => 'GET', 'url' => 'http://helpdesk.example/api', 'allow_http' => false],
                    ['method' => 'GET', 'url' => 'https://localhost/api', 'allow_http' => true],
                    ['method' => 'GET', 'url' => 'https://127.0.0.1/api', 'allow_http' => true],
                    ['method' => 'GET', 'url' => 'https://169.254.169.254/latest/meta-data/', 'allow_http' => true],
                    ['method' => 'GET', 'url' => 'https://[::1]/api', 'allow_http' => true],
                    ['method' => 'DELETE', 'url' => 'https://helpdesk.example/api', 'allow_http' => false],
                ];
                foreach ($badHelpdesk as $req) {
                    $res = $client->callHook($slug, 'httpRequest', ['request' => $req]);
                    $refused = $res['ok']
                        ? (($res['json']['complete'] ?? null) === false && ($res['json']['status'] ?? null) === 0
                            && is_string($res['json']['error'] ?? null) && $res['json']['error'] !== '')
                        : $res['status'] === 500;
                    if (!$refused) {
                        failIsolationCheck('helpdesk-bridge runner accepted ' . $req['method'] . ' ' . $req['url'] . ': ' . json_encode($res));
                    }
                }
                break;

            case 'cnam':
                $res = $client->callHook($slug, 'httpRequest', ['method' => 'GET', 'url' => 'file:///etc/passwd', 'headers' => [], 'timeout_ms' => 500]);
                if (!$res['ok'] || !empty($res['json']['ok'])) {
                    failIsolationCheck('cnam runner did not reject non-HTTP(S) scheme');
                }
                break;

            case 'ldap-sync':
                $res = $client->callHook($slug, 'ldapFetch', ['config' => ['host' => ''], 'max' => 10, 'preview' => true]);
                if (!$res['ok'] || !empty($res['json']['ok'])) {
                    failIsolationCheck('ldap-sync runner did not cleanly fail on empty directory host');
                }
                break;

            case 'outlook-sync':
                $rEmpty = $client->callHook($slug, 'graphFetch', ['config' => ['tenant_id' => ''], 'max' => 10, 'preview' => true]);
                $rBadTok = $client->callHook($slug, 'graphFetch', [
                    'config'    => ['tenant_id' => 'contoso.onmicrosoft.com', 'client_id' => 'cid', 'client_secret' => 'sec', 'mailbox_upn' => 'u@contoso.com'],
                    'token_url' => 'https://127.0.0.1/tenant/oauth2/v2.0/token',
                ]);
                $rBadGraph = $client->callHook($slug, 'graphFetch', [
                    'config'    => ['tenant_id' => 'contoso.onmicrosoft.com', 'client_id' => 'cid', 'client_secret' => 'sec', 'mailbox_upn' => 'u@contoso.com'],
                    'graph_url' => 'https://evil.example/v1.0/users/u@contoso.com/contacts',
                ]);
                $rBadScope = $client->callHook($slug, 'graphFetch', [
                    'config'    => ['tenant_id' => 'contoso.onmicrosoft.com', 'client_id' => 'cid', 'client_secret' => 'sec', 'mailbox_upn' => 'u@contoso.com'],
                    'graph_url' => 'https://graph.microsoft.com/v1.0/me/messages',
                ]);
                if (!$rEmpty['ok'] || !empty($rEmpty['json']['ok'])
                    || !$rBadTok['ok'] || !empty($rBadTok['json']['ok'])
                    || !$rBadGraph['ok'] || !empty($rBadGraph['json']['ok'])
                    || !$rBadScope['ok'] || !empty($rBadScope['json']['ok'])) {
                    failIsolationCheck('outlook-sync runner failed SSRF/allowlist enforcement');
                }
                break;

            case 'google-workspace':
                $gEmpty = $client->callHook($slug, 'googleFetchContacts', ['config' => ['auth_mode' => 'service_account', 'service_account_json' => ''], 'max' => 10, 'preview' => true]);
                $gBadTok = $client->callHook($slug, 'googleFetchContacts', [
                    'config'    => ['auth_mode' => 'oauth_refresh', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'rt'],
                    'token_url' => 'https://127.0.0.1/token',
                ]);
                $gBadPeople = $client->callHook($slug, 'googleFetchContacts', [
                    'config'     => ['auth_mode' => 'oauth_refresh', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'rt'],
                    'people_url' => 'https://evil.example/v1/people/me/connections',
                ]);
                $gBadScope = $client->callHook($slug, 'googleFetchContacts', [
                    'config'     => ['auth_mode' => 'oauth_refresh', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'rt'],
                    'people_url' => 'https://people.googleapis.com/v1/otherContacts',
                ]);
                $gBadCal = $client->callHook($slug, 'googleCheckBusy', [
                    'config'       => ['auth_mode' => 'oauth_refresh', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'rt'],
                    'emails'       => ['alice@example.com'],
                    'freebusy_url' => 'https://169.254.169.254/calendar/v3/freeBusy',
                ]);
                $gBadCalPath = $client->callHook($slug, 'googleCheckBusy', [
                    'config'       => ['auth_mode' => 'oauth_refresh', 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'sec', 'oauth_refresh_token' => 'rt'],
                    'emails'       => ['alice@example.com'],
                    'freebusy_url' => 'https://www.googleapis.com/gmail/v1/users/me/messages',
                ]);
                if (!$gEmpty['ok'] || !empty($gEmpty['json']['ok'])
                    || !$gBadTok['ok'] || !empty($gBadTok['json']['ok'])
                    || !$gBadPeople['ok'] || !empty($gBadPeople['json']['ok'])
                    || !$gBadScope['ok'] || !empty($gBadScope['json']['ok'])
                    || !$gBadCal['ok'] || !empty($gBadCal['json']['ok'])
                    || !$gBadCalPath['ok'] || !empty($gBadCalPath['json']['ok'])) {
                    failIsolationCheck('google-workspace runner failed SSRF/allowlist enforcement');
                }
                break;

            case 'carddav-sync':
                $badCarddav = [
                    '',
                    'file:///etc/passwd',
                    'https://localhost/dav/',
                    'https://127.0.0.1/dav/',
                    'https://169.254.169.254/latest/meta-data/',
                    'https://[::1]/dav/',
                    'https://user:pass@cloud.example/dav/',
                ];
                foreach ($badCarddav as $badUrl) {
                    $res = $client->callHook($slug, 'carddavFetch', [
                        'config'  => ['addressbook_url' => $badUrl],
                        'max'     => 10,
                        'preview' => true,
                    ]);
                    if (!$res['ok'] || !empty($res['json']['ok']) || trim((string) ($res['json']['error'] ?? '')) === '') {
                        failIsolationCheck('carddav-sync runner accepted unsafe URL: ' . $badUrl);
                    }
                }
                break;

            case 'exchange-ews-sync':
                $badEws = [
                    ['ews_url' => '', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'http://mail.example/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'https://localhost/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'https://127.0.0.1/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'https://169.254.169.254/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'https://[::1]/EWS/Exchange.asmx', 'username' => 'u', 'password' => 'p'],
                    ['ews_url' => 'https://198.51.100.10/EWS/Exchange.asmx', 'username' => '', 'password' => ''],
                ];
                foreach ($badEws as $cfg) {
                    $res = $client->callHook($slug, 'ewsFetch', [
                        'config'  => $cfg,
                        'max'     => 10,
                        'preview' => true,
                    ]);
                    if (!$res['ok'] || !empty($res['json']['ok']) || trim((string) ($res['json']['error'] ?? '')) === '') {
                        failIsolationCheck('exchange-ews-sync runner accepted invalid/unsafe config: ' . json_encode($cfg));
                    }
                }
                break;

            case 'sms':
                $r1 = $client->callHook($slug, 'httpRequest', ['method' => 'POST', 'url' => 'http://example.test/api', 'headers' => []]);
                $r2 = $client->callHook($slug, 'mediaDownload', ['provider' => ['id' => 'twilio', 'settings' => ['twilio_account_sid' => 'AC1', 'twilio_auth_token' => 'tok']], 'url' => 'https://127.0.0.1/test.png', 'limit' => 1024]);
                if (!$r1['ok'] || !empty($r1['json']['ok']) || !$r2['ok'] || !empty($r2['json']['ok'])) {
                    failIsolationCheck('sms runner failed HTTPS / public IP enforcement');
                }
                $keys = sodium_crypto_sign_keypair();
                $smsCfg = ['telnyx_public_key' => base64_encode(sodium_crypto_sign_publickey($keys))];
                $ts = (string) time();
                $smsBody = '{"data":{"event_type":"message.received","id":"e1","payload":{"id":"m1","from":{"phone_number":"+15552223333"},"to":[{"phone_number":"+15550001111"}],"text":"hello-ipc","media":[]}}}';
                $smsSig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $smsBody, sodium_crypto_sign_secretkey($keys)));
                $wOk = $client->callHook($slug, 'parseWebhook', [
                    'provider' => 'telnyx',
                    'settings' => $smsCfg,
                    'method'   => 'POST',
                    'headers'  => ['telnyx-signature-ed25519' => $smsSig, 'telnyx-timestamp' => $ts, 'content-type' => 'application/json'],
                    'body_b64' => base64_encode($smsBody),
                ]);
                $wSig = $client->callHook($slug, 'parseWebhook', [
                    'provider' => 'telnyx',
                    'settings' => $smsCfg,
                    'method'   => 'POST',
                    'headers'  => ['telnyx-signature-ed25519' => base64_encode(str_repeat("\x00", 64)), 'telnyx-timestamp' => $ts],
                    'body_b64' => base64_encode($smsBody),
                ]);
                $badSms = '{not-json';
                $badSmsSig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $badSms, sodium_crypto_sign_secretkey($keys)));
                $wJson = $client->callHook($slug, 'parseWebhook', [
                    'provider' => 'telnyx',
                    'settings' => $smsCfg,
                    'method'   => 'POST',
                    'headers'  => ['telnyx-signature-ed25519' => $badSmsSig, 'telnyx-timestamp' => $ts, 'content-type' => 'application/json'],
                    'body_b64' => base64_encode($badSms),
                ]);
                $wBig = $client->callHook($slug, 'parseWebhook', [
                    'provider' => 'telnyx',
                    'settings' => $smsCfg,
                    'method'   => 'POST',
                    'body_b64' => base64_encode(str_repeat('a', 2 * 1024 * 1024 + 1)),
                ]);
                if (!$wOk['ok'] || ($wOk['json']['status'] ?? 0) !== 200 || empty($wOk['json']['verified']) || count($wOk['json']['messages'] ?? []) !== 1
                    || !$wSig['ok'] || ($wSig['json']['status'] ?? 0) !== 403 || !empty($wSig['json']['verified'])
                    || !$wJson['ok'] || ($wJson['json']['status'] ?? 0) !== 400
                    || !$wBig['ok'] || ($wBig['json']['status'] ?? 0) !== 413) {
                    failIsolationCheck('sms runner parseWebhook contract check failed');
                }
                break;

            case 'whatsapp':
                $res = $client->callHook($slug, 'httpRequest', ['url' => 'https://127.0.0.1/steal', 'token' => 'valid_wa_token_123456', 'limit' => 4096]);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('whatsapp runner accepted non-Meta host');
                }
                $waBody = '{"object":"whatsapp_business_account","entry":[{"id":"101","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"100"},"messages":[{"id":"wamid.1","from":"15557654321","timestamp":"1700000000","type":"text","text":{"body":"Hi"}}]}}]}]}';
                $wGet = $client->callHook($slug, 'parseWebhook', [
                    'method'       => 'GET',
                    'query'        => ['hub_mode' => 'subscribe', 'hub_challenge' => '12345', 'hub_verify_token' => 'wa_verify'],
                    'verify_token' => 'wa_verify',
                ]);
                $wOk = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($waBody),
                    'signature'  => 'sha256=' . hash_hmac('sha256', $waBody, 'wa_secret'),
                    'app_secret' => 'wa_secret',
                ]);
                $wSig = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($waBody),
                    'signature'  => 'sha256=' . str_repeat('0', 64),
                    'app_secret' => 'wa_secret',
                ]);
                $badWa = '{bad-json';
                $wJson = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($badWa),
                    'signature'  => 'sha256=' . hash_hmac('sha256', $badWa, 'wa_secret'),
                    'app_secret' => 'wa_secret',
                ]);
                $wBig = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode(str_repeat('a', 2 * 1024 * 1024 + 1)),
                    'signature'  => 'sha256=' . str_repeat('0', 64),
                    'app_secret' => 'wa_secret',
                ]);
                if (!$wGet['ok'] || ($wGet['json']['status'] ?? 0) !== 200 || ($wGet['json']['body'] ?? '') !== '12345'
                    || !$wOk['ok'] || ($wOk['json']['status'] ?? 0) !== 200 || count($wOk['json']['batches'] ?? []) !== 1
                    || !$wSig['ok'] || ($wSig['json']['status'] ?? 0) !== 403
                    || !$wJson['ok'] || ($wJson['json']['status'] ?? 0) !== 400
                    || !$wBig['ok'] || ($wBig['json']['status'] ?? 0) !== 413) {
                    failIsolationCheck('whatsapp runner parseWebhook contract check failed');
                }
                break;

            case 'telegram':
                $res = $client->callHook($slug, 'httpRequest', ['token' => '123456:valid_telegram_token_1234567890', 'path' => '../evil?x=1', 'is_file' => false, 'limit' => 4096]);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('telegram runner accepted unsafe API path');
                }
                $tgSecret = 'tg_webhook_secret_fixture_123456';
                $tgBody = '{"message":{"message_id":99,"chat":{"id":4503599627370490,"type":"private"},"from":{"id":4503599627370490,"first_name":"Ada","is_bot":false},"date":1700000000,"text":"Hello TG"}}';
                $wOk = $client->callHook($slug, 'parseWebhook', [
                    'method'         => 'POST',
                    'secret_header'  => $tgSecret,
                    'webhook_secret' => $tgSecret,
                    'body_b64'       => base64_encode($tgBody),
                ]);
                $wSig = $client->callHook($slug, 'parseWebhook', [
                    'method'         => 'POST',
                    'secret_header'  => 'wrong-secret',
                    'webhook_secret' => $tgSecret,
                    'body_b64'       => base64_encode($tgBody),
                ]);
                $wJson = $client->callHook($slug, 'parseWebhook', [
                    'method'         => 'POST',
                    'secret_header'  => $tgSecret,
                    'webhook_secret' => $tgSecret,
                    'body_b64'       => base64_encode('{bad-json'),
                ]);
                $wBig = $client->callHook($slug, 'parseWebhook', [
                    'method'         => 'POST',
                    'secret_header'  => $tgSecret,
                    'webhook_secret' => $tgSecret,
                    'body_b64'       => base64_encode(str_repeat('a', 2 * 1024 * 1024 + 1)),
                ]);
                if (!$wOk['ok'] || ($wOk['json']['status'] ?? 0) !== 200 || ($wOk['json']['message']['chat'] ?? '') !== '4503599627370490'
                    || !$wSig['ok'] || ($wSig['json']['status'] ?? 0) !== 403
                    || !$wJson['ok'] || ($wJson['json']['status'] ?? 0) !== 400
                    || !$wBig['ok'] || ($wBig['json']['status'] ?? 0) !== 413) {
                    failIsolationCheck('telegram runner parseWebhook contract check failed');
                }
                break;

            case 'messenger':
                $res = $client->callHook($slug, 'httpRequest', ['url' => 'https://127.0.0.1/steal', 'token' => 'valid_msg_token_123456', 'limit' => 4096]);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('messenger runner accepted non-Meta host');
                }
                $msgBody = '{"object":"page","entry":[{"id":"101","messaging":[{"sender":{"id":"999000111"},"recipient":{"id":"101"},"timestamp":1700000000000,"message":{"mid":"m_1","text":"Hi Messenger"}}]}]}';
                $wGet = $client->callHook($slug, 'parseWebhook', [
                    'method'       => 'GET',
                    'query'        => ['hub_mode' => 'subscribe', 'hub_challenge' => '54321', 'hub_verify_token' => 'msg_verify'],
                    'verify_token' => 'msg_verify',
                ]);
                $wOk = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($msgBody),
                    'signature'  => 'sha256=' . hash_hmac('sha256', $msgBody, 'msg_secret'),
                    'app_secret' => 'msg_secret',
                ]);
                $wSig = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($msgBody),
                    'signature'  => 'sha256=' . str_repeat('0', 64),
                    'app_secret' => 'msg_secret',
                ]);
                $badMsg = '{bad-json';
                $wJson = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode($badMsg),
                    'signature'  => 'sha256=' . hash_hmac('sha256', $badMsg, 'msg_secret'),
                    'app_secret' => 'msg_secret',
                ]);
                $wBig = $client->callHook($slug, 'parseWebhook', [
                    'method'     => 'POST',
                    'body_b64'   => base64_encode(str_repeat('a', 2 * 1024 * 1024 + 1)),
                    'signature'  => 'sha256=' . str_repeat('0', 64),
                    'app_secret' => 'msg_secret',
                ]);
                if (!$wGet['ok'] || ($wGet['json']['status'] ?? 0) !== 200 || ($wGet['json']['body'] ?? '') !== '54321'
                    || !$wOk['ok'] || ($wOk['json']['status'] ?? 0) !== 200 || count($wOk['json']['batches'] ?? []) !== 1
                    || !$wSig['ok'] || ($wSig['json']['status'] ?? 0) !== 403
                    || !$wJson['ok'] || ($wJson['json']['status'] ?? 0) !== 400
                    || !$wBig['ok'] || ($wBig['json']['status'] ?? 0) !== 413) {
                    failIsolationCheck('messenger runner parseWebhook contract check failed');
                }
                break;

            case 'voip-billing':
                $res = $client->callHook($slug, 'httpRequest', ['method' => 'POST', 'url' => 'https://127.0.0.1/api', 'headers' => []]);
                if (!$res['ok'] || !empty($res['json']['ok'])) {
                    failIsolationCheck('voip-billing runner accepted private IP');
                }
                break;

            case 'call-mail-notification':
                $badEmail = $client->callHook($slug, 'sendMail', [
                    'to'      => "victim@example.com\r\nRCPT TO:<evil@example.com>",
                    'from'    => 'pbx@example.com',
                    'subject' => 'test',
                    'body'    => 'hello',
                ]);
                $badSubject = $client->callHook($slug, 'sendMail', [
                    'to'      => 'ops@example.com',
                    'from'    => 'pbx@example.com',
                    'subject' => "test\nBcc: evil@example.com",
                    'body'    => 'hello',
                ]);
                $badLine = $client->callHook($slug, 'sendMail', [
                    'to'      => 'ops@example.com',
                    'from'    => 'pbx@example.com',
                    'subject' => 'test',
                    'body'    => str_repeat('A', 1000),
                ]);
                if (!$badEmail['ok'] || !empty($badEmail['json']['ok'])
                    || !$badSubject['ok'] || !empty($badSubject['json']['ok'])
                    || !$badLine['ok'] || !empty($badLine['json']['ok'])) {
                    failIsolationCheck('call-mail-notification runner accepted unsafe SMTP payload');
                }
                break;
        }
        $checks++;
    }
} finally {
    foreach ($procs as $proc) {
        if (is_resource($proc)) {
            @proc_terminate($proc, 15);
            @proc_close($proc);
        }
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($tmpRoot);
}

echo "OK: {$checks} isolation runner checks passed across " . count($isolatedSlugs) . " community plugins\n";
