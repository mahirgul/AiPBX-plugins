<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Inbox.php';

function checkTelegram(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dsn = getenv('TG_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set TG_TEST_DSN to an empty disposable database.\n");
    exit(1);
}
$connect = static fn(): PDO => new PDO($dsn, getenv('TG_TEST_USER') ?: 'root', getenv('TG_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = $connect();
$db->exec("CREATE TABLE sys_users (id INT PRIMARY KEY,username VARCHAR(50),full_name VARCHAR(80),
    email VARCHAR(90),extension VARCHAR(32) DEFAULT '',is_active TINYINT,is_device TINYINT DEFAULT 0)");
$db->exec("INSERT INTO sys_users VALUES
    (1,'one','Agent One','one@example.test','1001',1,0),(2,'two','Agent Two','two@example.test','1002',1,0),
    (3,'three','Outside','three@example.test','1003',1,0),(4,'device','Device','','1004',1,1)");
foreach (explode(';', (string) file_get_contents(dirname(__DIR__) . '/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$token = '100:fixture_token_only_abcdefghijklmnopqrstuvwxyz';
$secret = 'fixture-webhook-secret';
checkTelegram(TelegramClient::acceptsWebhook($secret, $secret), 'matching secret');
checkTelegram(!TelegramClient::acceptsWebhook($secret, 'wrong') && !TelegramClient::acceptsWebhook('', ''), 'invalid secrets refused');
$tgRaw = json_encode(['message' => ['message_id' => 9, 'chat' => ['id' => 41234567890, 'type' => 'private'],
    'from' => ['id' => 41234567890, 'first_name' => 'Pure', 'is_bot' => false], 'date' => time(), 'text' => 'Hi']], JSON_THROW_ON_ERROR);
$tgParsed = TelegramClient::parseWebhook([
    'method' => 'POST', 'secret_header' => $secret, 'webhook_secret' => $secret, 'body_b64' => base64_encode($tgRaw),
]);
checkTelegram($tgParsed['ok'] && $tgParsed['status'] === 200 && ($tgParsed['message']['text'] ?? '') === 'Hi', 'parseWebhook decodes signed update');
checkTelegram(TelegramClient::parseWebhook([
    'method' => 'POST', 'secret_header' => 'wrong', 'webhook_secret' => $secret, 'body_b64' => base64_encode($tgRaw),
])['status'] === 403, 'parseWebhook rejects tampered secret');
checkTelegram(TelegramClient::parseWebhook([
    'method' => 'POST', 'secret_header' => $secret, 'webhook_secret' => $secret, 'body_b64' => base64_encode('{bad-json'),
])['status'] === 400, 'parseWebhook rejects malformed JSON');
checkTelegram(TelegramClient::parseWebhook([
    'method' => 'POST', 'secret_header' => $secret, 'webhook_secret' => $secret, 'body_b64' => base64_encode(str_repeat('x', TelegramClient::MAX_WEBHOOK_BYTES + 1)),
])['status'] === 413, 'parseWebhook rejects oversized payload');
function portalEnv(string $name, string $fallback): string
{
    return $name === 'PORTAL_DOMAIN' ? 'pbx.example.test' : $fallback;
}

$registered = false;
$setup = new TelegramClient($token, static function (string $url, $payload) use ($secret, &$registered): string {
    if (str_ends_with($url, '/getMe')) {
        return '{"ok":true,"result":{"id":100,"username":"fixture_test_bot","is_bot":true}}';
    }
    checkTelegram(str_ends_with($url, '/setWebhook'), 'registration method');
    $data = json_decode($payload, true);
    checkTelegram($data['url'] === 'https://pbx.example.test/api/plugins/telegram/webhook'
        && $data['allowed_updates'] === ['message'] && $data['secret_token'] === $secret
        && $data['drop_pending_updates'] === false, 'webhook registration payload');
    $registered = true;
    return '{"ok":true,"result":true}';
});
checkTelegram($setup->bot()['id'] === '100', 'bot identity checked');
$setup->register($secret);
checkTelegram($registered, 'webhook registered through the Bot API');

$inbox = new TelegramInbox($db);
$inbox->saveAgents([1, 2]);
$inbox->bind(['id' => '100', 'username' => 'fixture_test_bot'], $token, $secret);
checkTelegram($inbox->activeBot($token, $secret)['id'] === '100', 'bot registered');
checkTelegram($inbox->activeBot($token, 'another-webhook-secret') === null, 'changed credentials require registration');

$update = ['message' => ['message_id'=>7, 'chat'=>['id'=>41234567890,'type'=>'private'],
    'from'=>['id'=>41234567890,'first_name'=>'Fixture','last_name'=>'Customer','is_bot'=>false],
    'date'=>time(),'text'=>'Hello']];
$group = $update;
$group['message']['chat']['type'] = 'group';
checkTelegram(TelegramInbox::incoming($group) === null, 'groups excluded');
$inbox->receive('100', $update, true);
$inbox->receive('100', $update, true);
$initial = $inbox->poll('100', 1, 0, 0, 0);
$id = (int) $initial['threads'][0]['id'];
checkTelegram(count($inbox->poll('100', 1, 0, $id, 0)['messages']) === 1, 'Telegram retries do not duplicate messages');
checkTelegram($inbox->poll('101', 1, 0, $id, 0)['thread'] === null, 'bot histories are isolated');
try {
    $inbox->poll('100', 3, 0, $id, 0);
    throw new RuntimeException('outside user got access');
} catch (TelegramError) {
}

$children = [];
foreach ([1, 2] as $user) {
    $child = pcntl_fork();
    if ($child === 0) {
        try {
            (new TelegramInbox($connect()))->change('100', $user, $id, 'claim', 0, '', false);
            exit(0);
        } catch (TelegramConflict) {
            exit(9);
        }
    }
    checkTelegram($child > 0, 'fork agent');
    $children[$user] = $child;
}
$results = [];
foreach ($children as $user => $child) {
    pcntl_waitpid($child, $status);
    $results[$user] = pcntl_wexitstatus($status);
}
checkTelegram(in_array(0, $results, true) && in_array(9, $results, true), 'one and only one agent claims');
$winner = array_search(0, $results, true);
$target = $winner === 1 ? 2 : 1;
$db = $connect();
$inbox = new TelegramInbox($db);
try {
    $inbox->change('100', $winner, $id, 'transfer', 3, '', false);
    throw new RuntimeException('invalid transfer target');
} catch (TelegramError) {
}
$inbox->change('100', $winner, $id, 'transfer', $target, 'Internal handoff', true);
$delta = $inbox->poll('100', $target, $initial['cursor'], $id, $initial['cursor']);
checkTelegram((int) $delta['thread']['owner_id'] === $target && end($delta['events'])['note'] === 'Internal handoff', 'assignment and note arrive as a delta');

$sent = 0;
$client = new TelegramClient($token, static function (string $url, $payload) use (&$sent): string {
    checkTelegram(str_ends_with($url, '/sendMessage'), 'send uses the expected method');
    $data = json_decode($payload, true);
    checkTelegram($data['chat_id'] === '41234567890' && $data['text'] === 'A reply', 'destination and text taken from owned conversation');
    $sent++;
    return '{"ok":true,"result":{"message_id":44}}';
});
$nonce = str_repeat('a', 32);
$inbox->send('100', $target, $id, $nonce, 'A reply', null, $client);
$inbox->send('100', $target, $id, $nonce, 'A reply', null, $client);
checkTelegram($sent === 1, 'same send request invokes Telegram once');
$inbox->change('100', $target, $id, 'resolve', 0, '', false);
$inbox->receive('100', $update, false);
checkTelegram($inbox->poll('100', 1, 0, $id, 0)['thread']['status'] === 'resolved', 'duplicate does not reopen');
$update['message']['message_id'] = 8;
unset($update['message']['text']);
$update['message']['document'] = ['file_id'=>'fixture-pdf','file_name'=>'invoice.pdf'];
$inbox->receive('100', $update, false);
$open = $inbox->poll('100', 1, 0, $id, 0);
checkTelegram($open['thread']['status'] === 'queued', 'new message reopens to queue');
$incomingFiles = array_values(array_filter($open['messages'], static fn($r) => $r['has_file']));
$attachment = (int) $incomingFiles[0]['id'];

$count = 0;
$media = new TelegramClient($token, static function (string $url, $payload) use (&$count): string {
    if (str_ends_with($url, '/getFile')) {
        return '{"ok":true,"result":{"file_path":"documents/fixture.pdf"}}';
    }
    checkTelegram(str_starts_with($url, 'https://api.telegram.org/file/bot'), 'file host pinned');
    $count++;
    return "%PDF-1.4\nFixture file";
});
try {
    $inbox->attachment('100', 3, $attachment, $media);
    throw new RuntimeException('outside user downloaded attachment');
} catch (TelegramError) {
}
checkTelegram($inbox->attachment('100', 1, $attachment, $media)['mime'] === 'application/pdf', 'content inspected');
$inbox->attachment('100', 2, $attachment, $media);
checkTelegram($count === 1, 'authenticated attachment cached');

if (!class_exists('PluginChat', false)) {
    final class PluginChat
    {
        /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
        public static array $sent = [];
        public static bool $refuse = false;

        public static function notice(string $slug, string $extension, string $text, string $focus = ''): bool
        {
            if (self::$refuse) {
                throw new RuntimeException('chat.notice refused');
            }
            self::$sent[] = [$slug, $extension, $text, $focus];
            return true;
        }
    }
}

// Chat & mobile push notices (PluginChat::notice, AiPBX 1.87+)
PluginChat::$sent = [];
$pushUpdate = ['message' => ['message_id' => 20, 'chat' => ['id' => 41234567890, 'type' => 'private'],
    'from' => ['id' => 41234567890, 'first_name' => 'Fixture', 'last_name' => 'Customer', 'is_bot' => false],
    'date' => time(), 'text' => 'Need callback']];
$inbox->receive('100', $pushUpdate, false, true);
$sentExts = array_column(PluginChat::$sent, 1);
sort($sentExts);
checkTelegram($sentExts === ['1001', '1002'], 'queued incoming notifies only active non-device agents');
checkTelegram(PluginChat::$sent[0][0] === 'telegram' && PluginChat::$sent[0][2] === 'Fixture Customer: Need callback'
    && PluginChat::$sent[0][3] === (string) $id, 'notice payload carries sender, preview, and thread focus');

PluginChat::$sent = [];
$inbox->receive('100', $pushUpdate, false, true);
checkTelegram(PluginChat::$sent === [], 'duplicate Telegram update does not resend chat notice');

$inbox->change('100', 1, $id, 'claim', 0, '', false, true);
PluginChat::$sent = [];
$pushUpdate['message']['message_id'] = 21;
$pushUpdate['message']['text'] = 'Assigned reply';
$inbox->receive('100', $pushUpdate, false, true);
checkTelegram(count(PluginChat::$sent) === 1 && PluginChat::$sent[0][1] === '1001', 'assigned thread notifies only owner');

PluginChat::$sent = [];
$inbox->change('100', 1, $id, 'transfer', 2, 'Handoff note', false, true);
checkTelegram(count(PluginChat::$sent) === 1 && PluginChat::$sent[0][1] === '1002'
    && str_contains(PluginChat::$sent[0][2], 'Transferred:') && str_contains(PluginChat::$sent[0][2], 'Handoff note')
    && PluginChat::$sent[0][3] === (string) $id, 'transfer notifies only target with note');

PluginChat::$sent = [];
$pushUpdate['message']['message_id'] = 22;
$inbox->receive('100', $pushUpdate, false, false);
checkTelegram(PluginChat::$sent === [], 'chatNotify=false suppresses chat notices');

PluginChat::$sent = [];
PluginChat::$refuse = true;
$pushUpdate['message']['message_id'] = 23;
$pushUpdate['message']['text'] = 'Persisted despite refusal';
$inbox->receive('100', $pushUpdate, false, true);
PluginChat::$refuse = false;
$afterRefusal = $inbox->poll('100', 2, 0, $id, 0)['messages'];
checkTelegram(end($afterRefusal)['body'] === 'Persisted despite refusal', 'PluginChat exception never blocks Telegram receipt');

echo "Telegram webhook, concurrency, bot isolation, delivery and attachment tests passed.\n";
