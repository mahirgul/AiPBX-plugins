<?php

declare(strict_types=1);

// php tests/validate.php: checks every template, and that the checks themselves refuse bad ones.
require dirname(__DIR__) . '/lib/Templates.php';

$failed = 0;
$check = static function (bool $ok, string $what) use (&$failed): void {
    if (!$ok) {
        echo "FAIL {$what}\n";
        $failed++;
    }
};

foreach (glob(dirname(__DIR__) . '/templates/*.json') ?: [] as $path) {
    $problems = ProviderTemplates::problems(json_decode((string) file_get_contents($path), true));
    $check($problems === [], basename($path) . ': ' . implode('; ', $problems));
    $check(preg_match('/^_?[a-z0-9-]{1,60}\.json$/D', basename($path)) === 1, basename($path) . ': file name must be lowercase letters, digits and -');
}

$good = json_decode((string) file_get_contents(dirname(__DIR__) . '/templates/_example.json'), true);
$bad = [
    'custom parameters' => ['trunk' => ['custom_pjsip_params' => 'outbound_proxy=sip:attacker.example']],
    'line break in a value' => ['trunk' => ['codecs' => "ulaw\nallow=all"]],
    'line break in the host' => ['host' => "sip.example.com\nbad=1"],
    'password' => ['auth_password' => 'secret'],
    'unknown key' => ['extra' => 1],
    'plain http documentation' => ['docs_url' => 'http://example.com'],
    'script in the name' => ['name' => '<script>x</script>'],
    'unknown source' => ['source' => 'a zip I found'],
    'bad tested' => ['tested' => ['by' => 'x']],
    'proxy with an extra option' => ['trunk' => ['outbound_proxy' => "sip:proxy.example.com\nallow=all"]],
    'number instead of text' => ['trunk' => ['port' => 5060]],
    'out-of-range SIP port' => ['trunk' => ['port' => '65536']],
    'unsupported SIP transport' => ['trunk' => ['transport' => 'http']],
    'invalid match_hosts IP' => ['trunk' => ['match_hosts' => '999.999.999.999/32']],
    'overlong codecs list' => ['trunk' => ['codecs' => str_repeat('ulaw,', 30) . 'alaw']],
];
foreach ($bad as $what => $over) {
    $check(ProviderTemplates::problems(array_replace($good, $over)) !== [], "must be refused: {$what}");
}

$data = ProviderTemplates::trunkData(
    ['name' => 'X', 'send_e164' => true, 'trunk' => ['codecs' => 'ulaw', 'custom_pjsip_params' => 'x=1']],
    ['trunk_name' => 't', 'host' => 'h.example.com', 'country_code' => '+1', 'auth_username' => 'u', 'auth_password' => 'p', 'cid_prepend' => '+1', 'cid_keep_last' => '10'],
);
$check(!isset($data['custom_pjsip_params']), 'trunkData must drop fields that are not allowed');
$check($data['carrier_e164_country'] === '1', 'trunkData must keep digits of the country code');
$check($data['cid_keep_last'] === 10 && $data['codecs'] === 'ulaw', 'trunkData must carry the values');

$dir = sys_get_temp_dir() . '/provider-template-test-' . bin2hex(random_bytes(6));
mkdir($dir);
$fixtures = [
    'valid.json' => json_encode($good, JSON_THROW_ON_ERROR),
    'broken.json' => '{"schema":',
    'wrong-port.json' => json_encode(array_replace($good, ['trunk' => ['port' => '65536']]), JSON_THROW_ON_ERROR),
    'Uppercase.json' => '{}',
    '_example.json' => '{}',
];
try {
    foreach ($fixtures as $file => $json) {
        file_put_contents($dir . '/' . $file, $json);
    }
    $catalog = ProviderTemplates::scan($dir);
    $check(array_keys($catalog['templates']) === ['valid'], 'Only valid templates can be selected');
    $check(str_contains($catalog['errors']['broken.json'][0] ?? '', 'Invalid JSON'), 'Syntax error must identify its file');
    $check(str_contains($catalog['errors']['wrong-port.json'][0] ?? '', '65535'), 'Invalid port must have a specific reason');
    $check(isset($catalog['errors']['Uppercase.json']) && !isset($catalog['errors']['_example.json']), 'Report invalid names and skip example files');
} finally {
    foreach (array_keys($fixtures) as $file) {
        unlink($dir . '/' . $file);
    }
    rmdir($dir);
}

class TrunkService {
    public static array $saved = [];
    public static function saveTrunk(array $data): array {
        self::$saved[] = $data;
        return ['success' => true];
    }
}
class DialplanRuleService {}
class AdvancedPjsipService {
    public static array $saved = [];
    public static bool $failEndpoint = false;
    public static function save(array $data): array {
        if (self::$failEndpoint && $data['object_type'] === 'endpoint') {
            return ['success' => false, 'error' => 'Simulated endpoint conflict'];
        }
        self::$saved[] = $data;
        return ['success' => true];
    }
}
function trunkE164Plan(string $country): ?array {
    return $country === '43' ? ['cc' => '43', 'trunk' => '0', 'intl' => '00'] : null;
}
function getDB(): object
{
    static $db;
    return $db ??= new class {
        private ?array $before = null;
        public function beginTransaction(): void { $this->before = [TrunkService::$saved, AdvancedPjsipService::$saved]; }
        public function commit(): void { $this->before = null; }
        public function inTransaction(): bool { return $this->before !== null; }
        public function rollBack(): void {
            [TrunkService::$saved, AdvancedPjsipService::$saved] = $this->before;
            $this->before = null;
        }
    };
}
function verifyCSRFToken(string $token): bool { return $token === 'test-csrf-token'; }
function t(string $key): string { return $key; }

$action = require dirname(__DIR__) . '/admin/action.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION = [];
$base = [
    'csrf_token' => 'test-csrf-token',
    'provider_template' => 'a1-at',
    'trunk_name' => 'a1-office',
    'host' => 'account.example.test',
    'from_domain' => 'domain.example.test',
    'auth_username' => '+43 (650) 1234567',
    'country_code' => '+43',
    'outbound_caller_id' => '+43 (650) 9876543',
    'cid_keep_last' => '10',
];
$run = static function (string $operation, array $fields = []) use ($action, $base): array {
    $_POST = ['provider_action' => $operation] + $fields + $base;
    return $action('provider-templates', []);
};
$check(isset($run('create', ['auth_password' => 'test-password'])['error']), 'Create without preview must be refused');
$check($run('preview') === [] && TrunkService::$saved === [], 'Preview must not write a trunk');
$template = ProviderTemplates::scan(dirname(__DIR__) . '/templates')['templates']['a1-at'];
$rows = ProviderTemplates::previewRows($template, ProviderTemplates::trunkData($template, $base + ['auth_password' => 'test-password']));
$check($rows['from_domain'] === ['siptrunk.a1.net', 'domain.example.test'], 'Preview shows the template domain and the operator override');
$check($rows['ip_address'] === ['siptrunk.a1.net', 'account.example.test'], 'Preview shows the host override');
$check($rows['carrier_e164_country'][1] === '43' && $rows['outbound_caller_id'][1] === '+436509876543', 'Preview shows normalized Austrian settings');
$check($rows['registration / endpoint contact_user'][1] === '+436501234567' && !array_key_exists('auth_password', $rows), 'Preview shows contact user without exposing the password');
$check(isset($run('create', ['host' => 'changed.example.test', 'auth_password' => 'test-password'])['error']) && TrunkService::$saved === [], 'Changing reviewed values must require a fresh preview');
$check(isset($run('create')['error']) && TrunkService::$saved === [], 'Password must be entered to confirm a registered trunk');
AdvancedPjsipService::$failEndpoint = true;
$check(isset($run('create', ['auth_password' => 'test-password'])['error']), 'A failed PJSIP write must surface');
$check(TrunkService::$saved === [] && AdvancedPjsipService::$saved === [], 'A partial save must roll back');
AdvancedPjsipService::$failEndpoint = false;
$check(isset($run('create', ['auth_password' => 'test-password'])['message']), 'Confirmed preview must create the trunk');
$check(count(TrunkService::$saved) === 1 && TrunkService::$saved[0]['trunk_id'] === 0 && TrunkService::$saved[0]['from_domain'] === 'domain.example.test', 'Confirmation inserts a new trunk using the displayed settings');
$check(count(AdvancedPjsipService::$saved) === 2 && AdvancedPjsipService::$saved[0]['options'] === 'contact_user=+436501234567', 'The registration and endpoint receive the displayed contact user');
$check(isset($run('create', ['auth_password' => 'test-password'])['error']) && count(TrunkService::$saved) === 1, 'Confirmation cannot be replayed after success');

if ($failed > 0) {
    echo "{$failed} problem(s)\n";
    exit(1);
}
echo "OK\n";
