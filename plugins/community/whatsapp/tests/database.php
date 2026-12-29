<?php

declare(strict_types=1);

require_once __DIR__ . '/webhook_test.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';

$dsn = getenv('WA_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set WA_TEST_DSN to an empty disposable database.\n");
    exit(1);
}
$connect = static fn(): PDO => new PDO($dsn, getenv('WA_TEST_USER') ?: 'root', getenv('WA_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = $connect();
$db->exec("CREATE TABLE sys_users (id INT PRIMARY KEY, username VARCHAR(40), full_name VARCHAR(80),
    email VARCHAR(90), extension VARCHAR(32) DEFAULT '', is_active TINYINT, is_device TINYINT DEFAULT 0)");
$db->exec("INSERT INTO sys_users VALUES
    (1,'one','Agent One','one@example.test','1001',1,0),(2,'two','Agent Two','two@example.test','1002',1,0),
    (3,'three','Other Agent','three@example.test','1003',1,0)");
foreach (explode(';', (string) file_get_contents(dirname(__DIR__) . '/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$inbox = new WhatsAppInbox($db);
$inbox->saveNumber(0, ['phone_number_id' => '100', 'waba_id' => '101', 'display_number' => '+15551234567',
    'label' => 'Support', 'agents' => [1,2], 'enabled' => '1']);
$number = $inbox->numbers()[0];
$event = ['id' => 'wamid.original', 'from' => '15557654321', 'timestamp' => (string) time(),
    'type' => 'text', 'text' => ['body' => 'Hello']];
$payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '101', 'changes' => [['field' => 'messages',
    'value' => ['metadata' => ['phone_number_id' => '100'], 'messages' => [$event]]]]]]];
$inbox->webhook($payload, true);
$inbox->webhook($payload, true);
$initial = $inbox->poll(1, 0, 0, 0);
$id = (int) $initial['threads'][0]['id'];
waCheck((int) $initial['threads'][0]['unread_count'] === 1, 'duplicate not counted');
waCheck($inbox->poll(3, 0, $id, 0)['thread'] === null, 'outside agent cannot read');
waCheck(count($inbox->poll(1, 0, $id, 0)['messages']) === 1, 'incoming message persisted exactly once');

$children = [];
foreach ([1, 2] as $user) {
    $child = pcntl_fork();
    if ($child === 0) {
        try {
            (new WhatsAppInbox($connect()))->change($user, $id, 'claim', 0, '', false);
            exit(0);
        } catch (WhatsAppConflict) {
            exit(9);
        }
    }
    waCheck($child > 0, 'fork agent');
    $children[$user] = $child;
}
$results = [];
foreach ($children as $user => $child) {
    pcntl_waitpid($child, $status);
    $results[$user] = pcntl_wexitstatus($status);
}
waCheck(in_array(0, $results, true) && in_array(9, $results, true), 'exactly one claimant wins');
$winner = array_search(0, $results, true);
$recipient = $winner === 1 ? 2 : 1;
// Discard the parent connection inherited by the forked PHP processes.
$db = $connect();
$inbox = new WhatsAppInbox($db);
try {
    $inbox->change($winner, $id, 'transfer', 3, '', false);
    throw new RuntimeException('transfer outside queue accepted');
} catch (WhatsAppError) {
}
$inbox->change($winner, $id, 'transfer', $recipient, 'Note', true);
waCheck((int) $inbox->poll($recipient, $initial['cursor'], $id, $initial['cursor'])['thread']['assigned_user_id'] === $recipient, 'transfer reached delta poll');

$calls = 0;
$graph = new WhatsAppClient(['access_token' => 'fixture'], static function () use (&$calls): string {
    $calls++;
    return '{"messages":[{"id":"wamid.outbound"}]}';
});
$inbox->receipt((int) $number['id'], ['id' => 'wamid.outbound', 'status' => 'read']);
$input = ['type' => 'text', 'text' => 'A reply', 'request_id' => str_repeat('a', 32)];
$inbox->send($recipient, $id, $input, null, $graph);
$inbox->send($recipient, $id, $input, null, $graph);
waCheck($calls === 1, 'send nonce prevents duplicate Meta call');
$inbox->receipt((int) $number['id'], ['id' => 'wamid.outbound', 'status' => 'sent']);
$messages = $inbox->poll($recipient, 0, $id, 0)['messages'];
waCheck(end($messages)['wa_status'] === 'read', 'early and out-of-order receipts stay monotonic');

$db->exec('UPDATE plg_wa_conversations SET last_customer_msg_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR');
try {
    $inbox->send($recipient, $id, array_replace($input, ['request_id' => str_repeat('b', 32)]), null, $graph);
    throw new RuntimeException('expired free-form allowed');
} catch (WhatsAppConflict) {
}
$templateClient = new WhatsAppClient(['access_token' => 'fixture'], static function (string $url, $payload): string {
    if (str_contains($url, '/message_templates?')) {
        return json_encode(['data' => [
            ['name' => 'after_hours', 'language' => 'en_US', 'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']]],
            ['name' => 'pending', 'language' => 'en_US', 'status' => 'PENDING'],
        ]], JSON_THROW_ON_ERROR);
    }
    $message = json_decode($payload, true);
    waCheck($message['type'] === 'template' && $message['template']['components'][0]['parameters'][0]['text'] === 'Fixture',
        'approved template sent outside the reply window');
    return $message['to'] === '15557654321' ? '{"messages":[{"id":"wamid.template"}]}' : '{"messages":[{"id":"wamid.template.new"}]}';
});
waCheck($inbox->refreshTemplates($number, $templateClient) === 1, 'only approved templates were cached');
waCheck($inbox->templates(3, (int) $number['id']) === [], 'unauthorized user cannot list templates');
$template = ['type' => 'template', 'template' => 'after_hours', 'language' => 'en_US', 'variables' => ['body' => ['Fixture']]];
$inbox->send($recipient, $id, $template + ['request_id' => str_repeat('c', 32)], null, $templateClient);
try {
    $inbox->send($recipient, 0, $template + ['request_id' => str_repeat('d', 32), 'number_id' => $number['id'], 'peer' => '15557333333'],
        null, $templateClient);
    throw new RuntimeException('starting outside the chat without opt-in was allowed');
} catch (WhatsAppConflict) {
}
$conversation = $inbox->send($recipient, 0, $template + ['request_id' => str_repeat('d', 32), 'number_id' => $number['id'],
    'peer' => '15557333333', 'consent' => '1'], null, $templateClient);
waCheck($conversation !== $id, 'new template conversation after opt-in');

$inbox->change($recipient, $id, 'close', 0, '', false);
$closed = $inbox->poll($recipient, 0, $id, 0);
waCheck($closed['thread']['status'] === 'closed', 'resolve closes');
$inbox->inbound($number, $event, '', false);
waCheck($inbox->poll(1, 0, $id, 0)['thread']['status'] === 'closed', 'duplicate does not reopen');
$inbox->inbound($number, array_replace($event, ['id' => 'wamid.new']), '', false);
waCheck($inbox->poll(1, 0, $id, 0)['thread']['status'] === 'unassigned', 'new message reopens to queue');
$inbox->inbound($number, array_replace($event, ['id' => 'wamid.document', 'type' => 'document',
    'document' => ['id' => '999', 'filename' => 'fixture.pdf']]), '', false);
$messages = $inbox->poll(1, 0, $id, 0)['messages'];
$attachment = (int) end($messages)['id'];
$pdf = "%PDF-1.4\nfixture content";
$downloads = 0;
$media = new WhatsAppClient(['access_token' => 'fixture'], static function (string $url) use ($pdf, &$downloads): string {
    if (str_starts_with($url, 'https://graph.facebook.com/')) {
        return json_encode(['url' => 'https://lookaside.fbsbx.com/fixture', 'sha256' => base64_encode(hash('sha256', $pdf, true))]);
    }
    $downloads++;
    return $pdf;
});
try {
    $inbox->attachment(3, $attachment, $media);
    throw new RuntimeException('outside agent downloaded an attachment');
} catch (WhatsAppError) {
}
waCheck($inbox->attachment(1, $attachment, $media)['mime'] === 'application/pdf', 'Meta attachment validated');
waCheck($inbox->attachment(2, $attachment, $media)['data'] === $pdf && $downloads === 1, 'validated attachment cached');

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
$pushEvent = ['id' => 'wamid.push1', 'from' => '15557654321', 'timestamp' => (string) time(),
    'type' => 'text', 'text' => ['body' => 'Need help']];
$inbox->inbound($number, $pushEvent, 'Jane Doe', false, true);
$sentExts = array_column(PluginChat::$sent, 1);
sort($sentExts);
waCheck($sentExts === ['1001', '1002'], 'unassigned inbound notifies all number agents');
waCheck(PluginChat::$sent[0][0] === 'whatsapp' && PluginChat::$sent[0][2] === 'Jane Doe: Need help'
    && PluginChat::$sent[0][3] === (string) $id, 'notice payload carries sender, preview, and conversation focus');

PluginChat::$sent = [];
$inbox->inbound($number, $pushEvent, 'Jane Doe', false, true);
waCheck(PluginChat::$sent === [], 'duplicate webhook does not resend chat notice');

$inbox->change(1, $id, 'claim', 0, '', false, true);
PluginChat::$sent = [];
$inbox->inbound($number, array_replace($pushEvent, ['id' => 'wamid.push2', 'text' => ['body' => 'Follow up']]), 'Jane Doe', false, true);
waCheck(count(PluginChat::$sent) === 1 && PluginChat::$sent[0][1] === '1001', 'assigned thread notifies only owner agent');

PluginChat::$sent = [];
$inbox->change(1, $id, 'transfer', 2, 'Please take over', false, true);
waCheck(count(PluginChat::$sent) === 1 && PluginChat::$sent[0][1] === '1002'
    && str_contains(PluginChat::$sent[0][2], 'Transferred:') && str_contains(PluginChat::$sent[0][2], 'Please take over')
    && PluginChat::$sent[0][3] === (string) $id, 'transfer notifies only target agent with note');

PluginChat::$sent = [];
$inbox->inbound($number, array_replace($pushEvent, ['id' => 'wamid.push3']), 'Jane Doe', false, false);
waCheck(PluginChat::$sent === [], 'chatNotify=false suppresses chat notices');

PluginChat::$sent = [];
PluginChat::$refuse = true;
$inbox->inbound($number, array_replace($pushEvent, ['id' => 'wamid.push4', 'text' => ['body' => 'Still saved']]), 'Jane Doe', false, true);
PluginChat::$refuse = false;
$allMsgs = $inbox->poll(2, 0, $id, 0)['messages'];
waCheck(end($allMsgs)['body'] === 'Still saved', 'PluginChat exception never blocks message persistence');

echo "WhatsApp MySQL workflow tests passed.\n";
