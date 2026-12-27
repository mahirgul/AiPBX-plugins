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
check(is_array($versions) && ($versions[0]['version'] ?? 0) === 1 && ($versions[1]['version'] ?? 0) === 2, 'versions.json version 1 and 2 missing');
foreach ($versions as $verEntry) {
    foreach ($verEntry['steps'] as $step) {
        if ($step['operation'] === 'add_column') {
            $cols = $testDB->query("SHOW COLUMNS FROM `{$step['table']}`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array($step['name'], $cols, true)) {
                $colType = match ($step['type']) {
                    'boolean' => 'TINYINT(1)',
                    'integer' => 'INT',
                    'datetime' => 'DATETIME',
                    'text' => 'TEXT',
                    default => 'VARCHAR(255)',
                };
                $testDB->exec("ALTER TABLE `{$step['table']}` ADD COLUMN `{$step['name']}` {$colType} NULL");
            }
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

echo "OK: 1.3.6 -> 1.5.0 upgrade migration, text campaign preservation, SQL auto-mapping, unmatched warnings and writeback\n";

// --- 1.5.0 feature tests: schedule window, DNC & opt-out, Press-1 DTMF, CPM, CID pool, smart retries, fallback ---
$testDB->exec("UPDATE plg_autodial_campaigns SET status='paused'");
$capturedVars = [];
AutoDialerService::$originator = static function (string $ch, string $ctx, string $ex, string $aid, array $vars = []) use (&$capturedVars): string {
    $capturedVars[] = ['channel' => $ch, 'action_id' => $aid, 'vars' => $vars];
    return 'queued';
};

// 1) Pre-added DNC suppresses imported numbers immediately
check(AutoDialerService::addDnc('+1 (555) 777-0001', 'Regulatory DNC', 'manual'), 'addDnc failed');
check(AutoDialerService::isDnc('+15557770001'), 'isDnc missed added number');
check(AutoDialerService::countDnc() === 1, 'countDnc mismatch');

$v15 = AutoDialerService::createCampaign([
    'name' => 'V15 Full Campaign',
    'dest_type' => 'extension',
    'dest_id' => '101',
    'max_concurrent' => 5,
    'max_retries' => 2,
    'retry_interval_sec' => 300,
    'amd_enabled' => 1,
    'amd_machine_action' => 'hangup',
    'schedule_days' => ['1', '2', '3', '4', '5'],
    'schedule_start_time' => '09:00',
    'schedule_end_time' => '18:00',
    'max_cpm' => 2,
    'caller_id_pool' => "+18001110001\n+18001110002",
    'dtmf_enabled' => 1,
    'dtmf_sound' => 'promo_prompt',
    'dtmf_connect_digit' => '1',
    'dtmf_optout_digit' => '9',
    'dtmf_timeout_sec' => 10,
    'retry_busy_sec' => 120,
    'retry_noanswer_sec' => 1800,
    'retry_machine' => 1,
    'fallback_channel' => 'sms',
    'fallback_template' => 'Hi {name}, missed you ({result}): {notes}',
    'webhook' => 1,
    'numbers_bulk' => "+15557770001, Blocked DNC, Skip\n+15557770002, Alice One, VIP\n+15557770003, Bob Two, Renewal\n+15557770004, Carol Three, CPM Cap",
]);
check(str_contains($generatedDialplan, 'Read(AD_DTMF,custom/promo_prompt,1,,2,10)'), 'DTMF Read missing in dialplan');
check(str_contains($generatedDialplan, 'event=dtmf&digit=${URIENCODE(${AD_DTMF})}'), 'DTMF callback missing in dialplan');
check(str_contains($generatedDialplan, 'GotoIf($["${AD_DTMF}" = "9"]?ad_dtmf_end)'), 'DTMF opt-out branch missing');
check(str_contains($generatedDialplan, 'GotoIf($["${AD_DTMF}" = "1"]?ad_dtmf_connect:ad_dtmf_end)'), 'DTMF connect branch missing');
check(str_contains($generatedDialplan, 'FILTER(0-9+,${AUTODIAL_CID})'), 'Pooled Caller ID dialplan override missing');

$dncRow = $testDB->query("SELECT status, call_result FROM plg_autodial_numbers WHERE campaign_id={$v15} AND phone_number='+15557770001'")->fetch(PDO::FETCH_ASSOC);
check(($dncRow['status'] ?? '') === 'dnc' && ($dncRow['call_result'] ?? '') === 'DNC', 'Pre-existing DNC number was not marked dnc on import');

// 2) Outside calling window -> 0 calls originated, campaign remains running
AutoDialerService::setCampaignStatus($v15, 'running');
AutoDialerService::$nowProvider = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-27 12:00:00'); // Sunday
check(AutoDialerService::tickCampaigns() === 0, 'Dialer originated outside calling window');
check((AutoDialerService::getCampaign($v15)['status'] ?? '') === 'running', 'Campaign wrongly completed outside calling window');

// 3) Inside calling window -> CPM=2 caps origination to 2 of 3 pending numbers, rotating Caller IDs & sending contact vars
AutoDialerService::$nowProvider = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-28 11:00:00'); // Monday 11:00
check(AutoDialerService::tickCampaigns() === 2, 'CPM=2 did not cap originated calls to 2');
check(count($capturedVars) === 2, 'Expected 2 captured originates');
check(($capturedVars[0]['vars']['__AUTODIAL_CID'] ?? '') === '+18001110001', 'First pooled CID mismatch');
check(($capturedVars[1]['vars']['__AUTODIAL_CID'] ?? '') === '+18001110002', 'Second pooled CID rotation mismatch');
check(($capturedVars[0]['vars']['__AUTODIAL_CONTACT_NAME'] ?? '') === 'Alice One', 'Contact name channel variable missing');
check(($capturedVars[0]['vars']['__AUTODIAL_NOTES'] ?? '') === 'VIP', 'Contact notes channel variable missing');
check(count(AutoDialerService::listAttempts($v15)) === 2, 'Attempt history did not record 2 attempts');
check(AutoDialerService::tickCampaigns() === 0, 'CPM window allowed more than 2 calls in 60s');

// 4) Press-1 DTMF capture on Alice (#1) and DNC opt-out (9) on Bob (#2)
$aliceId = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v15} AND phone_number='+15557770002'")->fetchColumn();
$bobId   = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v15} AND phone_number='+15557770003'")->fetchColumn();
$carolId = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v15} AND phone_number='+15557770004'")->fetchColumn();

// Add Bob to another campaign too, to verify in-call opt-out suppresses across campaigns
$otherCamp = AutoDialerService::createCampaign(['name' => 'Other Camp', 'dest_type' => 'extension', 'dest_id' => '101', 'numbers_bulk' => '+15557770003']);

AutoDialerService::handleCallback(['num_id' => $aliceId, 'attempt' => 1, 'event' => 'answered', 'amd_status' => 'HUMAN']);
$dtmf1 = AutoDialerService::handleCallback(['num_id' => $aliceId, 'attempt' => 1, 'event' => 'dtmf', 'digit' => '1']);
check(($dtmf1['state'] ?? '') === 'dtmf_recorded', 'Press-1 DTMF callback failed');
AutoDialerService::handleCallback(['num_id' => $aliceId, 'attempt' => 1, 'event' => 'hangup', 'leg' => 'answered', 'duration' => 15, 'agent' => '101']);
$aliceRow = $testDB->query("SELECT status, call_result, dtmf_digit FROM plg_autodial_numbers WHERE id={$aliceId}")->fetch(PDO::FETCH_ASSOC);
check($aliceRow['status'] === 'completed' && $aliceRow['call_result'] === 'DTMF:1' && $aliceRow['dtmf_digit'] === '1', 'Alice Press-1 result not preserved on hangup');

AutoDialerService::handleCallback(['num_id' => $bobId, 'attempt' => 1, 'event' => 'answered', 'amd_status' => 'HUMAN']);
$dtmf9 = AutoDialerService::handleCallback(['num_id' => $bobId, 'attempt' => 1, 'event' => 'dtmf', 'digit' => '9']);
check(($dtmf9['state'] ?? '') === 'dnc_optout', 'DTMF opt-out did not trigger dnc_optout');
check(AutoDialerService::isDnc('+15557770003'), 'In-call DTMF opt-out did not insert into plg_autodial_dnc');
$otherBobStatus = (string)$testDB->query("SELECT status FROM plg_autodial_numbers WHERE campaign_id={$otherCamp} AND phone_number='+15557770003'")->fetchColumn();
check($otherBobStatus === 'dnc', 'In-call DNC opt-out did not suppress pending call in another campaign');
AutoDialerService::handleCallback(['num_id' => $bobId, 'attempt' => 1, 'event' => 'hangup', 'leg' => 'answered', 'duration' => 5]);

// 5) Smart retry on MACHINE hangup & disposition-aware BUSY retry + unreachable fallback payload
$testDB->exec("UPDATE plg_autodial_attempts SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE campaign_id={$v15}");
check(AutoDialerService::tickCampaigns() === 1, 'Carol not originated after CPM window expired');
AutoDialerService::handleCallback(['num_id' => $carolId, 'attempt' => 1, 'event' => 'answered', 'amd_status' => 'MACHINE']);
$machRes = AutoDialerService::handleCallback(['num_id' => $carolId, 'attempt' => 1, 'event' => 'hangup', 'leg' => 'answered', 'duration' => 2]);
check(($machRes['state'] ?? '') === 'machine_retry_scheduled', 'retry_machine did not reschedule MACHINE_HANGUP');
$carolRow = $testDB->query("SELECT status, call_result FROM plg_autodial_numbers WHERE id={$carolId}")->fetch(PDO::FETCH_ASSOC);
check($carolRow['status'] === 'pending' && $carolRow['call_result'] === 'MACHINE_HANGUP', 'Carol not pending after MACHINE retry');

// Exhaust Carol retries with BUSY -> check BUSY delay on attempt 2, then final failed + fallback webhook on attempt 3
$testDB->exec("UPDATE plg_autodial_numbers SET next_attempt_at = NOW() WHERE id={$carolId}");
$testDB->exec("UPDATE plg_autodial_attempts SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE campaign_id={$v15}");
check(AutoDialerService::tickCampaigns() === 1, 'Carol attempt 2 not originated');
AutoDialerService::handleCallback(['num_id' => $carolId, 'attempt' => 2, 'event' => 'dial_failed', 'dialstatus' => 'BUSY']);
$busyDelay = (int)$testDB->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) FROM plg_autodial_numbers WHERE id={$carolId}")->fetchColumn();
check($busyDelay >= 100 && $busyDelay <= 130, "BUSY retry delay expected ~120s, got {$busyDelay}s");

$testDB->exec("UPDATE plg_autodial_numbers SET next_attempt_at = NOW() WHERE id={$carolId}");
$testDB->exec("UPDATE plg_autodial_attempts SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE campaign_id={$v15}");
check(AutoDialerService::tickCampaigns() === 1, 'Carol attempt 3 not originated');
AutoDialerService::handleCallback(['num_id' => $carolId, 'attempt' => 3, 'event' => 'dial_failed', 'dialstatus' => 'NOANSWER']);
WebhookService::$sent = [];
AutoDialerService::reportResults(50);
$carolWebhook = null;
$aliceWebhook = null;
foreach (WebhookService::$sent as [$ev, $data]) {
    if ($ev === 'autodial.result' && ($data['number_id'] ?? 0) === $carolId) {
        $carolWebhook = $data;
    }
    if ($ev === 'autodial.result' && ($data['number_id'] ?? 0) === $aliceId) {
        $aliceWebhook = $data;
    }
}
check($carolWebhook !== null && ($carolWebhook['fallback']['channel'] ?? '') === 'sms' && str_contains((string)($carolWebhook['fallback']['message'] ?? ''), 'Carol Three'), 'Unreachable fallback payload missing on Carol webhook');
check($aliceWebhook === null || !isset($aliceWebhook['fallback']), 'Answered call must not emit unreachable fallback');

// --- 1.6.0 telemetry tests: Q.850/SIP cause classification, permanent INVALID_NUMBER, ring_sec, attempt timeline ---
$testDB->exec("UPDATE plg_autodial_campaigns SET status='paused'");
$v16 = AutoDialerService::createCampaign([
    'name' => 'V16 Telemetry Campaign',
    'dest_type' => 'extension',
    'dest_id' => '101',
    'max_concurrent' => 5,
    'max_retries' => 2,
    'retry_interval_sec' => 300,
    'retry_busy_sec' => 90,
    'amd_enabled' => 1,
    'webhook' => 1,
    'numbers_bulk' => "+15558880001, Rejected User, Test\n+15558880002, Invalid User, Test\n+15558880003, Answered User, Test",
]);
check(str_contains($generatedDialplan, 'Set(__AD_DIAL_START=${EPOCH})'), 'Outbound dialplan missing __AD_DIAL_START');
check(str_contains($generatedDialplan, 'Set(AD_HC=${FILTER(0-9,${HANGUPCAUSE})})'), 'Outbound dialplan missing filtered HANGUPCAUSE');
check(str_contains($generatedDialplan, 'hangup_cause=${AD_HC}&sip_code=${URIENCODE(${AD_SIP})}&ring_sec=${AD_RING_SEC}'), 'Outbound dial_failed callback missing Q.850/SIP/ring_sec');
check(str_contains($generatedDialplan, '&ring_sec=${AD_RING_SEC}&sip_code=200+OK&hangup_cause=16&uniqueid=${UNIQUEID}'), 'Answered callback missing ring_sec/SIP/Q.850');

AutoDialerService::setCampaignStatus($v16, 'running');
check(AutoDialerService::tickCampaigns() === 3, 'V16 campaign should originate all 3 test numbers');

$rejId = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v16} AND phone_number='+15558880001'")->fetchColumn();
$invId = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v16} AND phone_number='+15558880002'")->fetchColumn();
$ansId = (int)$testDB->query("SELECT id FROM plg_autodial_numbers WHERE campaign_id={$v16} AND phone_number='+15558880003'")->fetchColumn();

// 1) SIP 603 Decline (Q.850 21) with DIALSTATUS=BUSY -> classified as REJECTED (distinct from BUSY), retryable with retry_busy_sec
$rejRes = AutoDialerService::handleCallback([
    'num_id' => $rejId, 'attempt' => 1, 'event' => 'dial_failed',
    'dialstatus' => 'BUSY', 'hangup_cause' => '21', 'sip_code' => 'SIP 603 Decline', 'ring_sec' => '4', 'uniqueid' => '1700000101.1',
]);
check(($rejRes['result'] ?? '') === 'REJECTED' && empty($rejRes['permanent']), 'SIP 603 must classify as retryable REJECTED');
$rejRow = $testDB->query("SELECT status, call_result, hangup_cause, sip_code, ring_sec FROM plg_autodial_numbers WHERE id={$rejId}")->fetch(PDO::FETCH_ASSOC);
check($rejRow['status'] === 'pending' && $rejRow['call_result'] === 'REJECTED' && (int)$rejRow['hangup_cause'] === 21 && $rejRow['sip_code'] === '603 Decline' && (int)$rejRow['ring_sec'] === 4, 'REJECTED telemetry mismatch on plg_autodial_numbers');
$rejDelay = (int)$testDB->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) FROM plg_autodial_numbers WHERE id={$rejId}")->fetchColumn();
check($rejDelay >= 70 && $rejDelay <= 105, "REJECTED retry delay expected ~90s, got {$rejDelay}s");

// 2) SIP 404 Not Found (Q.850 1) -> permanently failed on attempt 1 (skips wasted retries) + emits telemetry in webhook
$invRes = AutoDialerService::handleCallback([
    'num_id' => $invId, 'attempt' => 1, 'event' => 'dial_failed',
    'dialstatus' => 'CHANUNAVAIL', 'hangup_cause' => '1', 'sip_code' => 'SIP 404 Not Found', 'ring_sec' => '1', 'uniqueid' => '1700000102.1',
]);
check(($invRes['result'] ?? '') === 'INVALID_NUMBER' && !empty($invRes['permanent']) && ($invRes['state'] ?? '') === 'permanent_failed', 'Q.850 1 / SIP 404 must permanently fail immediately');
$invRow = $testDB->query("SELECT status, call_result, hangup_cause, sip_code, ring_sec, next_attempt_at FROM plg_autodial_numbers WHERE id={$invId}")->fetch(PDO::FETCH_ASSOC);
check($invRow['status'] === 'failed' && $invRow['call_result'] === 'INVALID_NUMBER' && (int)$invRow['hangup_cause'] === 1 && $invRow['sip_code'] === '404 Not Found' && $invRow['next_attempt_at'] === null, 'INVALID_NUMBER row state mismatch');

// 3) Answered call records ring_sec, 200 OK, Q.850 16, uniqueid on attempts timeline
AutoDialerService::handleCallback([
    'num_id' => $ansId, 'attempt' => 1, 'event' => 'answered',
    'amd_status' => 'HUMAN', 'amd_cause' => 'HUMAN-1000-500', 'ring_sec' => '7', 'sip_code' => '200 OK', 'hangup_cause' => '16', 'uniqueid' => '1700000103.1',
]);
AutoDialerService::handleCallback([
    'num_id' => $ansId, 'attempt' => 1, 'event' => 'hangup', 'leg' => 'answered',
    'duration' => '34', 'hangup_cause' => '16', 'agent' => '101', 'uniqueid' => '1700000103.1',
]);
$grouped = AutoDialerService::attemptsGroupedByNumber($v16);
check(isset($grouped[$ansId]) && count($grouped[$ansId]) === 1, 'attemptsGroupedByNumber missing answered attempt');
$ansAtt = $grouped[$ansId][0];
check((int)$ansAtt['ring_sec'] === 7 && (int)$ansAtt['duration'] === 34 && (int)$ansAtt['hangup_cause'] === 16 && $ansAtt['sip_code'] === '200 OK' && $ansAtt['uniqueid'] === '1700000103.1', 'Answered attempt telemetry mismatch');
check(AutoDialerService::recordingMapForUniqueIds(['1700000103.1'], ['role' => 'user', 'can_listen_recordings' => 0]) === [], 'recordingMapForUniqueIds must deny non-permitted users');

WebhookService::$sent = [];
AutoDialerService::reportResults(50);
$invHook = null;
foreach (WebhookService::$sent as [$ev, $data]) {
    if ($ev === 'autodial.result' && ($data['number_id'] ?? 0) === $invId) {
        $invHook = $data;
    }
}
check($invHook !== null && ($invHook['hangup_cause'] ?? '') === '1' && ($invHook['sip_code'] ?? '') === '404 Not Found' && ($invHook['ring_sec'] ?? '') === '1', 'Webhook payload missing v1.6.0 telemetry fields');
AutoDialerService::$nowProvider = null;

echo "OK: 1.5.0 schedule window, DNC & opt-out, Press-1 DTMF, CPM pacing, Caller ID pool, smart retries, attempt history and fallback\n";
echo "OK: 1.6.0 Q.850 & SIP cause telemetry, permanent INVALID_NUMBER fast-fail, ring/talk duration and attempt timeline\n";
echo "OK: package bootstrap, real schema, campaign pacing, stale callbacks, hangup, endpoint access, campaign names and AI campaigns\n";
