<?php

declare(strict_types=1);

require_once __DIR__ . '/webhook_test.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';

$dsn = getenv('MSG_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set MSG_TEST_DSN to an empty disposable database.\n");
    exit(1);
}
$connect = static fn(): PDO => new PDO($dsn, getenv('MSG_TEST_USER') ?: 'root', getenv('MSG_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = $connect();
$db->exec("CREATE TABLE sys_users (id INT PRIMARY KEY, username VARCHAR(40), full_name VARCHAR(80),
    email VARCHAR(90), is_active TINYINT, is_device TINYINT DEFAULT 0)");
$db->exec("INSERT INTO sys_users VALUES
    (1,'one','Agent One','one@example.test',1,0),(2,'two','Agent Two','two@example.test',1,0),
    (3,'three','Other Agent','three@example.test',1,0)");
foreach (explode(';', (string) file_get_contents(dirname(__DIR__) . '/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}

$inbox = new MessengerInbox($db);
$inbox->savePage(0, ['page_id' => '101', 'page_name' => 'Support Page', 'label' => 'Support', 'agents' => [1, 2], 'enabled' => '1']);
$page = $inbox->pages()[0];

$ts = time() * 1000;
$payload = [
    'object' => 'page',
    'entry'  => [[
        'id'        => '101',
        'messaging' => [[
            'sender'    => ['id' => '999000111'],
            'recipient' => ['id' => '101'],
            'timestamp' => $ts,
            'message'   => ['mid' => 'm_original', 'text' => 'Hello'],
        ]],
    ]],
];
$inbox->webhook($payload, true);
$inbox->webhook($payload, true);
$initial = $inbox->poll(1, 0, 0, 0);
$id = (int) $initial['threads'][0]['id'];
msgCheck((int) $initial['threads'][0]['unread_count'] === 1, 'duplicate not counted');
msgCheck($inbox->poll(3, 0, $id, 0)['thread'] === null, 'outside agent cannot read');
msgCheck(count($inbox->poll(1, 0, $id, 0)['messages']) === 1, 'incoming message persisted exactly once');

$children = [];
foreach ([1, 2] as $user) {
    $child = pcntl_fork();
    if ($child === 0) {
        try {
            (new MessengerInbox($connect()))->change($user, $id, 'claim', 0, '', false);
            exit(0);
        } catch (MessengerConflict) {
            exit(9);
        }
    }
    msgCheck($child > 0, 'fork agent');
    $children[$user] = $child;
}
$results = [];
foreach ($children as $user => $child) {
    pcntl_waitpid($child, $status);
    $results[$user] = pcntl_wexitstatus($status);
}
msgCheck(in_array(0, $results, true) && in_array(9, $results, true), 'exactly one claimant wins');
$winner = array_search(0, $results, true);
$recipient = $winner === 1 ? 2 : 1;

$db = $connect();
$inbox = new MessengerInbox($db);
try {
    $inbox->change($winner, $id, 'transfer', 3, '', false);
    throw new RuntimeException('transfer outside queue accepted');
} catch (MessengerError) {
}
$inbox->change($winner, $id, 'transfer', $recipient, 'Note', true);
msgCheck((int) $inbox->poll($recipient, $initial['cursor'], $id, $initial['cursor'])['thread']['assigned_user_id'] === $recipient, 'transfer reached delta poll');

$calls = 0;
$graph = new MessengerClient(['page_access_token' => 'fixture'], static function () use (&$calls): string {
    $calls++;
    return '{"message_id":"m_outbound"}';
});
$input = ['type' => 'text', 'text' => 'A reply', 'request_id' => str_repeat('a', 32)];
$inbox->send($recipient, $id, $input, null, $graph);
$inbox->send($recipient, $id, $input, null, $graph);
msgCheck($calls === 1, 'send nonce prevents duplicate Meta call');

$inbox->receipt((int) $page['id'], ['kind' => 'read', 'psid' => '999000111', 'watermark' => gmdate('Y-m-d H:i:s', time() + 5)]);
$inbox->receipt((int) $page['id'], ['kind' => 'delivery', 'psid' => '999000111', 'mids' => ['m_outbound'], 'watermark' => gmdate('Y-m-d H:i:s', time() + 5)]);
$messages = $inbox->poll($recipient, 0, $id, 0)['messages'];
msgCheck(end($messages)['msg_status'] === 'read', 'read receipt stays monotonic over delivery');

$db->exec('UPDATE plg_msg_conversations SET last_customer_msg_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR');
try {
    $inbox->send($recipient, $id, array_replace($input, ['request_id' => str_repeat('b', 32)]), null, $graph);
    throw new RuntimeException('expired free-form allowed');
} catch (MessengerConflict) {
}

$tagClient = new MessengerClient(['page_access_token' => 'fixture'], static function (string $url, $payload): string {
    $msg = json_decode((string) $payload, true);
    msgCheck($msg['messaging_type'] === 'MESSAGE_TAG' && $msg['tag'] === 'HUMAN_AGENT', 'message tag sent outside 24h window');
    return '{"message_id":"m_tag_out"}';
});
$inbox->send($recipient, $id, ['type' => 'tag', 'tag' => 'HUMAN_AGENT', 'text' => 'Follow up', 'request_id' => str_repeat('c', 32)], null, $tagClient);

$inbox->change($recipient, $id, 'close', 0, '', false);
msgCheck($inbox->poll($recipient, 0, $id, 0)['thread']['status'] === 'closed', 'resolve closes');
$inbox->webhook($payload, false);
msgCheck($inbox->poll(1, 0, $id, 0)['thread']['status'] === 'closed', 'duplicate does not reopen');

$attachmentWebhook = [
    'object' => 'page',
    'entry'  => [[
        'id'        => '101',
        'messaging' => [[
            'sender'    => ['id' => '999000111'],
            'recipient' => ['id' => '101'],
            'timestamp' => time() * 1000,
            'message'   => [
                'mid'         => 'm_doc',
                'attachments' => [['type' => 'file', 'payload' => ['url' => 'https://lookaside.fbsbx.com/fixture.pdf']]],
            ],
        ]],
    ]],
];
$inbox->webhook($attachmentWebhook, false);
$open = $inbox->poll(1, 0, $id, 0);
msgCheck($open['thread']['status'] === 'unassigned', 'new message reopens to queue');
$attachment = (int) end($open['messages'])['id'];
$pdf = "%PDF-1.4\nfixture content";
$downloads = 0;
$media = new MessengerClient(['page_access_token' => 'fixture'], static function (string $url) use ($pdf, &$downloads): string {
    msgCheck(str_starts_with($url, 'https://lookaside.fbsbx.com/'), 'Meta CDN URL');
    $downloads++;
    return $pdf;
});
try {
    $inbox->attachment(3, $attachment, $media);
    throw new RuntimeException('outside agent downloaded attachment');
} catch (MessengerError) {
}
msgCheck($inbox->attachment(1, $attachment, $media)['mime'] === 'application/pdf', 'Meta attachment validated');
msgCheck($inbox->attachment(2, $attachment, $media)['data'] === $pdf && $downloads === 1, 'validated attachment cached');
echo "Messenger MySQL workflow tests passed.\n";
