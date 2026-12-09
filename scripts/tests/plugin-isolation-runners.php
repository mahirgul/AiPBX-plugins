<?php

declare(strict_types=1);

/**
 * Boots AiPBX's isolated plugin Unix-socket runner against every isolated community plugin
 * and verifies /healthz, 401 auth rejection, and in-sandbox SSRF/input guardrails without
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
    'hubspot'      => 'outbound_public',
    'zendesk'      => 'outbound_public',
    'cnam'         => 'outbound',
    'ldap-sync'    => 'outbound',
    'sms'          => 'outbound_public',
    'whatsapp'     => 'outbound_public',
    'telegram'     => 'outbound_public',
    'voip-billing' => 'outbound_public',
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
        $cmd = sprintf(
            '%s %s --plugin=%s --entry=%s --socket=%s --token-file=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($runner),
            escapeshellarg($slug),
            escapeshellarg($entryPath),
            escapeshellarg($sockPath),
            escapeshellarg($tokenFile)
        );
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
            case 'sms':
                $r1 = $client->callHook($slug, 'httpRequest', ['method' => 'POST', 'url' => 'http://example.test/api', 'headers' => []]);
                $r2 = $client->callHook($slug, 'mediaDownload', ['provider' => ['id' => 'twilio', 'settings' => ['twilio_account_sid' => 'AC1', 'twilio_auth_token' => 'tok']], 'url' => 'https://127.0.0.1/test.png', 'limit' => 1024]);
                if (!$r1['ok'] || !empty($r1['json']['ok']) || !$r2['ok'] || !empty($r2['json']['ok'])) {
                    failIsolationCheck('sms runner failed HTTPS / public IP enforcement');
                }
                break;
            case 'whatsapp':
                $res = $client->callHook($slug, 'httpRequest', ['url' => 'https://127.0.0.1/steal', 'token' => 'valid_wa_token_123456', 'limit' => 4096]);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('whatsapp runner accepted non-Meta host');
                }
                break;
            case 'telegram':
                $res = $client->callHook($slug, 'httpRequest', ['token' => '123456:valid_telegram_token_1234567890', 'path' => '../evil?x=1', 'is_file' => false, 'limit' => 4096]);
                if ($res['ok'] || $res['status'] !== 500) {
                    failIsolationCheck('telegram runner accepted unsafe API path');
                }
                break;
            case 'voip-billing':
                $res = $client->callHook($slug, 'httpRequest', ['method' => 'POST', 'url' => 'https://127.0.0.1/api', 'headers' => []]);
                if (!$res['ok'] || !empty($res['json']['ok'])) {
                    failIsolationCheck('voip-billing runner accepted private IP');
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
