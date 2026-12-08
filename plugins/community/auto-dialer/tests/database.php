<?php
/** Real MySQL tables; controlled core helpers and Asterisk transport. Never places calls. */
$dsn=getenv('AUTODIAL_TEST_DSN')?:'';
if (!preg_match('/dbname=([a-z0-9_]*_test)(?:;|$)/D',$dsn)) { throw new RuntimeException('Use an isolated *_test database'); }
$testDB=new PDO($dsn,getenv('AUTODIAL_TEST_USER')?:'',getenv('AUTODIAL_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
require __DIR__.'/host/core/PluginManager.php';
require dirname(__DIR__).'/AutoDialerService.php';
AutoDialerService::$originator=static function(string $ch,string $ctx,string $ex):string{AsteriskHelper::$commands[]="channel originate {$ch} extension {$ex}@{$ctx}";return 'queued';};
foreach (explode(';',preg_replace('/^--.*$/m','',file_get_contents(dirname(__DIR__).'/schema.sql'))) as $sql) {
    if(trim($sql)!=='') { $testDB->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$sql)); }
}
function check($ok,$why) { if(!$ok){throw new RuntimeException($why);} }
$id=AutoDialerService::createCampaign(['name'=>'Regression','dest_type'=>'extension','dest_id'=>'101','max_concurrent'=>1,'numbers_bulk'=>"15550001111\n15550002222"]);
check(str_contains($generatedDialplan,'__AUTODIAL_ATTEMPT'),'Attempt not inherited');
check(str_contains($generatedDialplan,'hangup_handler_push'),'Hangup handler missing');
AutoDialerService::setCampaignStatus($id,'running');
check(AutoDialerService::tickCampaigns()===1,'First call not originated');
$num=(int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE status='dialing'")->fetchColumn();
AutoDialerService::handleCallback(['num_id'=>$num,'attempt'=>1,'event'=>'answered','amd_status'=>'HUMAN']);
check(AutoDialerService::tickCampaigns()===0,'Live answered slot reused');
foreach (['answered','hangup','dial_failed'] as $event) {
    $r=AutoDialerService::handleCallback(['num_id'=>$num,'attempt'=>0,'event'=>$event]);
    check($r['state']==='stale_attempt','Old callback accepted');
}
AutoDialerService::handleCallback(['num_id'=>$num,'attempt'=>1,'event'=>'hangup','duration'=>3]);
check(AutoDialerService::tickCampaigns()===1,'Hangup did not release slot');
$handler=require dirname(__DIR__).'/public/handler.php';
$_SERVER['REMOTE_ADDR']='203.0.113.5';$_GET=[];$_POST=[];
ob_start();$handler('/callback',[]);$response=ob_get_clean();
check(http_response_code()===403,'External callback allowed');
check(str_contains($response,'Loopback access only'),'External callback did not reject');
$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_X_FORWARDED_FOR']='127.0.0.1';
$_GET=['num_id'=>$num,'attempt'=>1,'event'=>'hangup'];
foreach (['', 'wrong'] as $token) {
    $_SERVER['HTTP_X_AUTODIALER_TOKEN']=$token;
    ob_start();$handler('/callback',[]);ob_end_clean();
    check(http_response_code()===403,'Missing/wrong token accepted');
}
$token=PluginManager::getSetting('auto-dialer','_callback_token');
check(preg_match('/^[a-f0-9]{64}$/D',$token)===1,'Callback token not generated');
AutoDialerService::syncDialplan();check($token===PluginManager::getSetting('auto-dialer','_callback_token'),'Token changed during normal sync');
$_SERVER['HTTP_X_AUTODIALER_TOKEN']=$token;http_response_code(200);
ob_start();$handler('/callback',[]);$response=ob_get_clean();
check(!empty(json_decode($response,true)['success']),'Authenticated loopback request failed');
unset($_SERVER['HTTP_X_AUTODIALER_TOKEN']);
$_SERVER['HTTP_AUTHORIZATION']='Basic '.base64_encode('autodialer:'.$token);
ob_start();$handler('/callback',[]);$response=ob_get_clean();
check(!empty(json_decode($response,true)['success']),'Basic loopback authentication failed');
check(str_contains($generatedDialplan,'Set(CURLOPT(userpwd)=)'),'Callback credentials not cleared');
$named=AutoDialerService::createCampaign(['name'=>'Sale (Q4), 50% ${X}','dest_type'=>'extension','dest_id'=>'101','max_concurrent'=>1,'numbers_bulk'=>"15550003333"]);
AutoDialerService::syncDialplan();
check(str_contains($generatedDialplan,"NoOp(AutoDialer Campaign #{$named}: Sale Q4 50 X)\n"),'Campaign name not reduced to plain text in the dialplan');
// AI campaigns: the person called reaches the AI as the caller; what it understood is kept.
check(str_contains(end(AsteriskHelper::$commands),'extension route_'.$id.'_'),'route extension missing');
check(preg_match('/route_\d+_\d+_\d+_15550002222@aipbx-autodial-amd$/',end(AsteriskHelper::$commands))===1,'Phone not carried to the answered leg');
check(str_contains($generatedDialplan,'Set(__AUTODIAL_PHONE=${FILTER(0-9+,${CUT(EXTEN,_,5)})})'),'Answered leg does not know the phone');
check(!str_contains($generatedDialplan,'Set(CALLERID(num)=${AUTODIAL_PHONE})'),'Caller changed for a non-AI destination');
$ai=AutoDialerService::createCampaign(['name'=>'Confirm','dest_type'=>'ai_app','dest_id'=>'3','max_concurrent'=>1,'numbers_bulk'=>"15550004444"]);
AutoDialerService::syncDialplan();
check(str_contains($generatedDialplan,'ExecIf($["${AUTODIAL_PHONE}" != ""]?Set(CALLERID(num)=${AUTODIAL_PHONE}))'),'AI destination does not see the person called');
check(str_contains($generatedDialplan,'&ai=${FILTER(a-z0-9_-,${AI_INTENT})}'),'AI result not reported');
check(!in_array('ai_agent',AutoDialerService::ALLOWED_DEST_TYPES,true),'removed external agents are no campaign destination');
$testDB->exec("UPDATE plg_autodial_campaigns SET status='paused'");
AutoDialerService::setCampaignStatus($ai,'running');
AutoDialerService::tickCampaigns();
$an=(int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$ai}")->fetchColumn();
AutoDialerService::handleCallback(['num_id'=>$an,'attempt'=>1,'event'=>'answered','amd_status'=>'HUMAN']);
AutoDialerService::handleCallback(['num_id'=>$an,'attempt'=>1,'event'=>'hangup','duration'=>20]);          // the other leg first
AutoDialerService::handleCallback(['num_id'=>$an,'attempt'=>1,'event'=>'hangup','duration'=>20,'ai'=>'confirm']);
check($testDB->query("SELECT call_result FROM plg_autodial_numbers WHERE id={$an}")->fetchColumn()==='AI:confirm','AI result not stored');
AutoDialerService::handleCallback(['num_id'=>$an,'attempt'=>1,'event'=>'hangup','ai'=>'x;DROP']);
check($testDB->query("SELECT call_result FROM plg_autodial_numbers WHERE id={$an}")->fetchColumn()==='AI:confirm','Bad AI value stored');
$testDB->exec("UPDATE plg_autodial_campaigns SET status='paused'");
$uncertain = AutoDialerService::createCampaign([
    'name' => 'Lost AMI response', 'dest_type' => 'extension', 'dest_id' => '101',
    'max_concurrent' => 1, 'max_retries' => 2, 'numbers_bulk' => "15550005555",
]);
AutoDialerService::setCampaignStatus($uncertain, 'running');
$dispatches = [];
AutoDialerService::$originator = static function (string $channel, string $context, string $extension, string $actionId) use (&$dispatches): string {
    $dispatches[$actionId] = ($dispatches[$actionId] ?? 0) + 1;
    return 'unconfirmed';
};
check(AutoDialerService::tickCampaigns() === 0, 'Lost answer incorrectly counted as a definite AMI success');
$attemptRow = static fn (): array => $testDB->query("SELECT * FROM plg_autodial_numbers WHERE campaign_id={$uncertain}")->fetch(PDO::FETCH_ASSOC);
$row = $attemptRow();
$un = (int) $row['id'];
check($row['status'] === 'dialing' && $row['call_result'] === 'AMI_UNCONFIRMED', 'Uncertain originate did not reserve the attempt');
check(AutoDialerService::resetCampaignNumbers($uncertain, false) === 0, 'Reset released an in-flight call');
AutoDialerService::setCampaignStatus($uncertain, 'running');

AutoDialerService::$originator = static function (): never { throw new RuntimeException('Unexpected redispatch after worker restart'); };
$testDB->exec("UPDATE plg_autodial_numbers SET last_attempt_at = NOW() - INTERVAL 180 SECOND WHERE id={$un}");
AsteriskHelper::$channels = ['success'=>false, 'output'=>'Cannot connect'];
AutoDialerService::tickCampaigns();
check($attemptRow()['status'] === 'dialing', 'AMI uncertainty was discarded when channel state was unavailable');
AsteriskHelper::$channels = ['success'=>true, 'output'=>"Local/dial_{$un}_15550005555_{$uncertain}_1@aipbx-autodial-out-00000001;2!from-internal!s"];
AutoDialerService::tickCampaigns();
check($attemptRow()['call_result'] === 'AMI_ACTIVE', 'Asterisk did not reconcile the exact live attempt');
AsteriskHelper::$channels['output'] = str_replace('_1@', '_2@', AsteriskHelper::$channels['output']);
AutoDialerService::tickCampaigns();
check($attemptRow()['status'] === 'review', 'A different attempt kept the old result marked active');
check($attemptRow()['call_result'] === 'CALL_OUTCOME_UNCONFIRMED', 'A missing outcome was reported as an ordinary failure');
check($dispatches === ["autodial-{$un}-1" => 1], 'A second originate used the same attempt identity');
check(AutoDialerService::resetCampaignNumbers($uncertain, false) === 0, 'Bulk reset requeued an attempt awaiting review');
check(!AutoDialerService::closeAttemptReview($uncertain + 1, $un, 1), 'Wrong campaign closed the review');
check(!AutoDialerService::closeAttemptReview($uncertain, $un, 2), 'Wrong attempt closed the review');
check(AutoDialerService::closeAttemptReview($uncertain, $un, 1), 'Review could not be closed explicitly');
check(AutoDialerService::resetCampaignNumbers($uncertain, false) === 0 && $attemptRow()['status'] === 'reviewed', 'Review close was lost on reset');

$testDB->exec("UPDATE plg_autodial_numbers SET status = 'review', call_result = 'AMI_UNCONFIRMED' WHERE id={$un}");
AutoDialerService::handleCallback(['num_id'=>$un,'attempt'=>1,'event'=>'hangup','leg'=>'answered','duration'=>4]);
check($attemptRow()['status'] === 'completed' && $attemptRow()['call_result'] === 'ANSWERED', 'Late answered-leg final result did not resolve review');
$testDB->exec("UPDATE plg_autodial_numbers SET status = 'review', call_result = 'AMI_UNCONFIRMED' WHERE id={$un}");
AutoDialerService::handleCallback(['num_id'=>$un,'attempt'=>1,'event'=>'dial_failed','dialstatus'=>'BUSY']);
check($attemptRow()['status'] === 'pending' && $attemptRow()['call_result'] === 'BUSY', 'Verified busy result did not enable the normal retry path');

$testDB->exec("UPDATE plg_autodial_numbers SET next_attempt_at = NOW() WHERE id={$un}");
AutoDialerService::setCampaignStatus($uncertain, 'running');
AutoDialerService::$originator = static fn (): string => 'rejected';
AutoDialerService::tickCampaigns();
check($attemptRow()['status'] === 'pending' && $attemptRow()['call_result'] === 'ORIGINATE_FAILED', 'Explicit AMI rejection was treated as uncertain');
echo "OK: uncertain AMI dispatch, live-channel reconciliation, no duplicate, manual review and verified retry\n";

// --- 1.3.6 -> 1.4.1 upgrade migration test ---
$testDB->exec('DROP TEMPORARY TABLE `plg_autodial_campaign_ext`');
$testDB->exec("CREATE TEMPORARY TABLE `plg_autodial_campaign_ext` (
    `campaign_id` INT PRIMARY KEY,
    `owner_user_id` INT DEFAULT NULL,
    `manager_users` VARCHAR(500) NOT NULL DEFAULT '',
    `manager_roles` VARCHAR(500) NOT NULL DEFAULT '',
    `source_type` VARCHAR(10) NOT NULL DEFAULT 'text',
    `db_id` INT DEFAULT NULL,
    `query_sql` TEXT NULL,
    `refresh_min` INT NOT NULL DEFAULT 0,
    `last_refresh_at` DATETIME DEFAULT NULL,
    `last_error` VARCHAR(255) NOT NULL DEFAULT '',
    `webhook` TINYINT(1) NOT NULL DEFAULT 1,
    `writeback_db_id` INT DEFAULT NULL,
    `writeback_sql` TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Simulate upgraded rows from 1.3.6 before migration columns are added:
// 1) Text campaign ($id), 2) DB campaign whose SQL matches a Saved Query ($named),
// 3) DB + writeback campaign whose SQL has no matching Saved Query ($ai).
$testDB->prepare("INSERT INTO plg_autodial_campaign_ext (campaign_id, source_type, webhook) VALUES (?, 'text', 1)")->execute([$id]);
$testDB->prepare("INSERT INTO plg_autodial_campaign_ext (campaign_id, source_type, db_id, query_sql, refresh_min, webhook, writeback_db_id, writeback_sql) VALUES (?, 'db', 5, 'SELECT phone, name FROM leads WHERE campaign_id = :campaign;', 10, 1, 7, 'UPDATE leads SET result = :result WHERE id = :external_id')")->execute([$named]);
$testDB->prepare("INSERT INTO plg_autodial_campaign_ext (campaign_id, source_type, db_id, query_sql, refresh_min, webhook, writeback_db_id, writeback_sql) VALUES (?, 'db', 5, 'SELECT phone FROM custom_unmatched', 5, 1, 7, 'UPDATE custom_unmatched SET result = :result')")->execute([$ai]);

// Apply migrations/versions.json steps exactly as PluginSchemaMigrations does.
$versions = json_decode((string)file_get_contents(dirname(__DIR__) . '/migrations/versions.json'), true, 16, JSON_THROW_ON_ERROR);
check(is_array($versions) && ($versions[0]['version'] ?? 0) === 1, 'versions.json version 1 missing');
foreach ($versions[0]['steps'] as $step) {
    if ($step['operation'] === 'add_column') {
        $cols = $testDB->query("SHOW COLUMNS FROM `{$step['table']}`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($step['name'], $cols, true)) {
            $testDB->exec("ALTER TABLE `{$step['table']}` ADD COLUMN `{$step['name']}` VARCHAR(255) NULL");
        }
    }
}

// Configure matching Saved Queries on the stub host.
require_once __DIR__ . '/host/core/PluginData.php';
PluginData::$queries = [
    'leads_by_camp' => [
        'query_key' => 'leads_by_camp', 'description' => 'Matched leads query',
        'connection_name' => 'CRM RO', 'external_db_id' => 5, 'access_mode' => 'public', 'allow_write' => false,
        'query_sql' => "SELECT  phone, name\nFROM leads WHERE campaign_id = :campaign",
        'rows' => [['phone' => '15559990001', 'name' => 'Imported Lead', 'external_id' => 'ext-1']],
    ],
    'leads_wb' => [
        'query_key' => 'leads_wb', 'description' => 'Matched writeback',
        'connection_name' => 'CRM RW', 'external_db_id' => 7, 'access_mode' => 'write', 'allow_write' => true,
        'query_sql' => 'UPDATE leads SET result = :result WHERE id = :external_id;',
    ],
];
PluginData::$writes = [];

// Text campaign saves cleanly after upgrade without destroying table rows.
AutoDialerService::saveCampaignExt($id, ['source_type' => 'text', 'manager_users' => [1], 'webhook' => 1]);
$extText = AutoDialerService::campaignExt($id);
check($extText['source_type'] === 'text' && $extText['query_key'] === '' && $extText['manager_users'] === '1', 'Upgraded text campaign save failed');

// Matched DB campaign auto-maps both query_key and writeback_key and imports numbers.
$extMatched = AutoDialerService::campaignExt($named);
check($extMatched['query_key'] === 'leads_by_camp' && $extMatched['writeback_key'] === 'leads_wb', 'Legacy SQL did not auto-map to Saved Queries');
check(!$extMatched['legacy_read_unmatched'] && !$extMatched['legacy_write_unmatched'], 'Matched legacy SQL flagged unmatched');
check(AutoDialerService::importFromDb($named) === 1, 'Matched upgraded DB campaign failed to import');

// Unmatched DB campaign preserves original SQL and surfaces legacy_read_unmatched / legacy_write_unmatched.
$extUnmatched = AutoDialerService::campaignExt($ai);
check($extUnmatched['legacy_read_unmatched'] && $extUnmatched['legacy_write_unmatched'], 'Unmatched legacy SQL was not flagged');
check($extUnmatched['legacy_query_sql'] === 'SELECT phone FROM custom_unmatched', 'Legacy query_sql was not preserved');
check($extUnmatched['legacy_writeback_sql'] === 'UPDATE custom_unmatched SET result = :result', 'Legacy writeback_sql was not preserved');
AutoDialerService::saveCampaignExt($ai, ['source_type' => 'text', 'webhook' => 1]);
$extStillPreserved = AutoDialerService::campaignExt($ai);
check($extStillPreserved['legacy_writeback_sql'] === 'UPDATE custom_unmatched SET result = :result', 'saveCampaignExt wiped legacy columns');
check(array_key_exists($ai, AutoDialerService::legacyUnmatchedCampaigns([['id' => $ai, 'name' => 'Confirm']])), 'legacyUnmatchedCampaigns missed campaign');

// reportResults delivers auto-matched writeback AND records error for unmatched writeback.
$testDB->prepare("INSERT INTO plg_autodial_numbers (campaign_id, phone_number, contact_name, status, call_result) VALUES (?, '15559990001', 'Matched Finished', 'completed', 'ANSWERED')")->execute([$named]);
$matchedNumId = (int)$testDB->lastInsertId();
$testDB->prepare("INSERT INTO plg_autodial_number_ext (number_id, campaign_id, ext_key, external_id, reported) VALUES (?, ?, 'ext-1', 'ext-1', 0)")->execute([$matchedNumId, $named]);
$testDB->exec("UPDATE plg_autodial_number_ext SET reported = 0 WHERE number_id = {$an}");
AutoDialerService::reportResults(20);
check(count(PluginData::$writes) === 1 && PluginData::$writes[0]['key'] === 'leads_wb', 'Matched campaign writeback did not fire');
$unmatchedReportErr = (string)$testDB->query("SELECT report_error FROM plg_autodial_number_ext WHERE number_id = {$an}")->fetchColumn();
check(str_contains($unmatchedReportErr, 'Legacy 1.3.x write-back SQL'), 'Unmatched writeback did not record clear report_error');

echo "OK: 1.3.6 -> 1.4.1 upgrade migration, text campaign preservation, SQL auto-mapping, unmatched warnings and writeback\n";
echo "OK: package bootstrap, real schema, campaign pacing, stale callbacks, hangup, endpoint access, campaign names and AI campaigns\n";
