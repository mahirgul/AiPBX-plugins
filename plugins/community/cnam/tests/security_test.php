<?php
/** Isolated endpoint attack tests: no server, credentials, database or paid API. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/Cnam.php';
class PluginManager {
    public static string $token = '';
    public static function getSetting(string $slug, string $key): string { return self::$token; }
    public static function setSetting(string $slug, string $key, string $value, bool $secret): void {
        if (!$secret) { throw new RuntimeException('Token must be stored encrypted'); }
        self::$token = $value;
    }
}
class TestStatement extends PDOStatement {
    public function __construct(private mixed $value) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchColumn(int $column = 0): mixed { return $this->value; }
}
class TestDB extends PDO {
    public array $queries = [];
    public mixed $userName = false;
    public mixed $smsName = false;
    public mixed $phonebookName = false;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->queries[] = $query;
        if (str_contains($query, 'FROM sys_users')) { return new TestStatement($this->userName); }
        if (str_contains($query, 'FROM phonebook_numbers')) { return new TestStatement($this->phonebookName); }
        if (str_contains($query, 'FROM plg_sms_contacts WHERE phone =')) { return new TestStatement($this->smsName); }
        throw new RuntimeException('Unexpected query: ' . $query);
    }
}
class PhonebookService {
    public static function matchKey(string $number): string { return CnamProvider::digits($number); }
}
$db = new TestDB();
function getDB(): PDO { return $GLOBALS['db']; }
$count = 0;
function check(bool $condition, string $message): void {
    global $count;
    if (!$condition) { throw new RuntimeException($message); }
    $count++;
}
$handler = require dirname(__DIR__) . '/public/handler.php';
$calls = 0;
CnamProvider::$http = function($method, $url, $headers, $body, $timeout) use (&$calls): array {
    check($timeout === 1000, 'Provider must finish before dialplan timeout');
    $calls++;
    return [200, '{"cnam":"TEST NAME"}'];
};
PluginManager::$token = str_repeat('a', 64);
$settings = ['provider'=>'bulkvs', 'bulkvs_api_key'=>'fake', 'check_phonebook'=>'0', 'cache_days'=>'0'];
$_GET = ['num'=>'12125550123'];
foreach ([['203.0.113.10',''], ['203.0.113.10',PluginManager::$token], ['127.0.0.1',''], ['::1','wrong']] as [$ip,$token]) {
    $_SERVER = ['REMOTE_ADDR'=>$ip, 'REQUEST_METHOD'=>'GET', 'HTTP_X_CNAM_TOKEN'=>$token, 'HTTP_X_FORWARDED_FOR'=>'127.0.0.1'];
    http_response_code(200);
    ob_start(); $handler('lookup',$settings); $out=ob_get_clean();
    check(http_response_code()===403 && $out==='' && $calls===0, 'Unauthorised request reached provider');
}
foreach (['127.0.0.1','::1'] as $ip) {
    $_SERVER=['REMOTE_ADDR'=>$ip,'REQUEST_METHOD'=>'GET','HTTP_X_CNAM_TOKEN'=>PluginManager::$token];
    http_response_code(200);
    ob_start();$handler('lookup',$settings);$out=ob_get_clean();
    check(http_response_code()===200 && $out==='TEST NAME','Authenticated loopback lookup failed');
}
$_SERVER=['REMOTE_ADDR'=>'127.0.0.1','REQUEST_METHOD'=>'GET','HTTP_AUTHORIZATION'=>'Basic '.base64_encode('cnam:'.PluginManager::$token)];
ob_start();$handler('lookup',$settings);$out=ob_get_clean();
check($out==='TEST NAME','Basic loopback authentication failed');
$db->userName='Local Person';
check(Cnam::lookupLocal($db,'1001')==='Local Person','Active user lookup failed');
$db->userName=false;$db->smsName='SMS Person';
check(Cnam::lookupLocal($db,'+12125550123')==='SMS Person','SMS phone column lookup failed');
$before=$calls;
$db->phonebookName='Phonebook Person';
$localSettings = array_replace($settings, ['check_phonebook' => '1']);
check(Cnam::resolve($db, $localSettings, '+12125550123')['name'] === 'Phonebook Person' && $calls === $before, 'The shared phonebook takes precedence over SMS and external lookups');
$db->phonebookName=false;
$_GET['format']='json';
CnamProvider::$http = static fn(): array => [503, 'unavailable'];
ob_start();$handler('lookup',$settings);$out=ob_get_clean();
check((json_decode($out, true)['status'] ?? '') === 'provider_error', 'JSON lookup exposes provider failure');
unset($_GET['format']);
ob_start();$handler('lookup',$settings);$out=ob_get_clean();
check($out === '', 'Dialplan still receives an empty response on provider failure');
check(Cnam::resolve($db,$settings,'bad input')['name']===null && $calls===$before,'Invalid number triggered billing');
$conf='';
function writePBXConf(string $file, string $content): void { $GLOBALS['conf']=$content; }
class AsteriskHelper { public static function reloadDialplan(): void {} }
$sync=require dirname(__DIR__).'/sync/Sync.php';
PluginManager::$token='';$sync('cnam',[]);
check(strlen(PluginManager::$token)===64,'Missing generated token');
$token=PluginManager::$token;$sync('cnam',[]);
check(PluginManager::$token===$token,'Apply unexpectedly rotated token');
check(str_contains($conf,'CURLOPT(userpwd)=cnam:'.$token),'Dialplan token missing');
check(str_contains($conf,'Set(CURLOPT(userpwd)=)'), 'Token header must be cleared after lookup');

// SSRF protection on CnamProvider::curlLocal and provider endpoint validators
foreach ([
    'http://127.0.0.1/test',
    'http://127.0.1.1/test',
    'http://0.0.0.0/test',
    'http://[::1]/test',
    'http://[::]/test',
    'http://[::ffff:127.0.0.1]/test',
    'http://169.254.169.254/latest/meta-data/',
    'http://[fe80::1]/test',
    'http://[fd00:ec2::254]/latest/meta-data/',
    'http://[64:ff9b::169.254.169.254]/test',
    'http://[2002:7f00:0001::1]/test',
    'http://[2001:0000::1]/test',
    'http://100.100.100.200/latest/meta-data/',
    'http://100.64.0.1/test',
    'http://224.0.0.1/test',
    'http://93.184.215.14/plain-public',
    'https://user:pass@cnam.bulkvs.com/',
    "https://cnam.bulkvs.com/\r\nX-Inject: 1",
    'file:///etc/passwd',
] as $badUrl) {
    $blocked = false;
    try {
        CnamProvider::curlLocal('GET', $badUrl, [], null, 200);
    } catch (RuntimeException $e) {
        $blocked = true;
    }
    check($blocked, "curlLocal failed to reject unsafe URL: {$badUrl}");
}
check(CnamProvider::sanitizeName("Acme <Corp>\x00\x07;\"Inc") === 'Acme CorpInc', 'sanitizeName strips control chars, angle brackets, quotes, and semicolons');
check(str_contains($conf, 'URIENCODE(${LOCAL(cnum)})'), 'Sync dialplan URL-encodes caller number');
$cnamValidator = require dirname(__DIR__) . '/admin/validate-settings.php';
$expectValidatorReject = static function (array $cfg, string $msg) use ($cnamValidator): void {
    $threw = false;
    try {
        $cnamValidator($cfg);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, $msg);
};
$expectValidatorReject(['provider' => 'custom', 'custom_url' => 'http://93.184.215.14/cnam'], 'validate-settings rejects plain HTTP public custom URL');
$cnamValidator(['provider' => 'custom', 'custom_url' => 'http://192.168.1.50/cnam?n={number}']);
check(true, 'validate-settings allows LAN HTTP custom URL');
$expectValidatorReject(['provider' => 'custom', 'custom_url' => 'https://[fd00:ec2::254]/latest'], 'validate-settings rejects AWS IPv6 IMDS');
foreach (['10.0.0.5', '172.16.0.10', '192.168.1.50', '93.184.215.14'] as $allowedIp) {
    check(!CnamProvider::isBlockedIp($allowedIp), "RFC1918/public IP unexpectedly blocked for Custom CNAM: {$allowedIp}");
}
$swBad = new CnamSignalwire(['signalwire_space' => '169.254.169.254/latest', 'signalwire_project_id' => 'p', 'signalwire_token' => 't']);
check($swBad->lookupResult('+12125551234')['status'] === 'provider_error', 'SignalWire endpoint validator blocked unsafe space');
$bvBad = new CnamBulkvs(['bulkvs_api_key' => 'k', 'bulkvs_endpoint' => 'https://169.254.169.254']);
check($bvBad->lookupResult('+12125551234')['status'] === 'provider_error', 'BulkVS endpoint validator blocked unsafe endpoint');

echo "Passed $count CNAM security/integration checks\n";
