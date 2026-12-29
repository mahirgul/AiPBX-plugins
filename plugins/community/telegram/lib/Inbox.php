<?php

declare(strict_types=1);

require_once __DIR__ . '/TelegramClient.php';

final class TelegramInbox
{
    private const SLUG = 'telegram';
    private const MAX_PUSH_AGENTS = 25;

    private ?bool $deviceColumn = null;
    private ?bool $extensionColumn = null;

    public function __construct(private PDO $db)
    {
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function row(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function rows(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function transaction(Closure $operation): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                $value = $operation();
                $this->db->commit();
                return $value;
            } catch (Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                if ($attempt >= 2 || !$error instanceof PDOException
                    || !in_array((int) ($error->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                    throw $error;
                }
                usleep(random_int(1000, 10000));
            }
        }
    }

    private function revision(): int
    {
        // Serialize revisions at the end of writes, after taking the thread lock.
        $this->query('INSERT INTO plg_tg_clock VALUES (1,1) ON DUPLICATE KEY UPDATE revision=revision+1');
        return (int) $this->query('SELECT revision FROM plg_tg_clock WHERE id=1')->fetchColumn();
    }

    private function activeUser(): string
    {
        // SIP-only device accounts were introduced after the minimum core version.
        $this->deviceColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'is_device'")->fetchColumn();
        return 'u.is_active=1' . ($this->deviceColumn ? ' AND u.is_device=0' : '');
    }

    private function hasExtensionColumn(): bool
    {
        $this->extensionColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'extension'")->fetchColumn();
        return $this->extensionColumn;
    }

    /**
     * @param list<int> $userIds
     * @return list<string>
     */
    private function extensionsForUsers(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $v): bool => $v > 0)));
        if ($ids === [] || !$this->hasExtensionColumn()) {
            return [];
        }
        $ids = array_slice($ids, 0, self::MAX_PUSH_AGENTS);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->rows(
            "SELECT DISTINCT u.extension FROM sys_users u WHERE u.id IN ({$placeholders}) AND " . $this->activeUser(),
            $ids
        );
        $exts = [];
        foreach ($rows as $row) {
            $ext = trim((string) ($row['extension'] ?? ''));
            if (preg_match('/^[0-9]{2,16}$/D', $ext) === 1) {
                $exts[] = $ext;
            }
        }
        return $exts;
    }

    /**
     * Best-effort chat & mobile push delivery via core PluginChat::notice() (AiPBX 1.87+).
     * Always called AFTER transaction commit; never throws into webhook/action handlers.
     *
     * @param list<int> $userIds
     */
    private function sendChatNotices(array $userIds, string $text, int $threadId): void
    {
        if (!class_exists('PluginChat') && class_exists('PluginManager', false)) {
            $coreChat = dirname((string) (new ReflectionClass('PluginManager'))->getFileName()) . '/PluginChat.php';
            if (is_file($coreChat)) {
                require_once $coreChat;
            }
        }
        if (!class_exists('PluginChat')) {
            return;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace("\0", '', $text)));
        if ($clean === '') {
            return;
        }
        $clean = mb_substr($clean, 0, 250);
        $focus = $threadId > 0 ? (string) $threadId : '';
        foreach ($this->extensionsForUsers($userIds) as $ext) {
            try {
                PluginChat::notice(self::SLUG, $ext, $clean, $focus);
            } catch (Throwable) {
                // Missing chat.notice scope, stopped chat daemon, or muted user must never affect inbox writes.
            }
        }
    }

    public function users(bool $agentsOnly = false): array
    {
        return $this->rows("SELECT u.id,COALESCE(NULLIF(u.full_name,''),u.username) AS name,
            (a.user_id IS NOT NULL) AS selected FROM sys_users u LEFT JOIN plg_tg_agents a ON a.user_id=u.id
            WHERE " . $this->activeUser() . ($agentsOnly ? ' AND a.user_id IS NOT NULL' : '') . ' ORDER BY name,u.id');
    }

    public function isAgent(int $user, bool $lock = false): bool
    {
        return $user > 0 && $this->row('SELECT a.user_id FROM plg_tg_agents a JOIN sys_users u ON u.id=a.user_id
            WHERE a.user_id=? AND ' . $this->activeUser() . ($lock ? ' FOR UPDATE' : ''), [$user]) !== null;
    }

    public function saveAgents(array $input): void
    {
        $agents = [];
        foreach ($input as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || (int) $id < 1) {
                throw new TelegramError('Choose valid agents.');
            }
            $agents[(int) $id] = (int) $id;
        }
        if (array_diff($agents, array_map('intval', array_column($this->users(), 'id')))) {
            throw new TelegramError('An agent is no longer available.');
        }
        $this->transaction(function () use ($agents): void {
            $this->query('DELETE FROM plg_tg_agents');
            foreach ($agents as $agent) {
                $this->query('INSERT INTO plg_tg_agents VALUES (?)', [$agent]);
            }
            $removed = $this->rows("SELECT t.id FROM plg_tg_threads t LEFT JOIN plg_tg_agents a ON a.user_id=t.owner_id
                WHERE t.status='assigned' AND a.user_id IS NULL ORDER BY t.id FOR UPDATE");
            if ($removed) {
                $revision = $this->revision();
                foreach ($removed as $thread) {
                    $this->assign((int) $thread['id'], null, null, 'released', '', $revision);
                }
            }
        });
    }

    public function bind(array $identity, string $token, string $secret): void
    {
        $this->query('INSERT INTO plg_tg_binding (id,bot_id,username,token_hash,secret_hash) VALUES (1,?,?,?,?)
            ON DUPLICATE KEY UPDATE bot_id=VALUES(bot_id),username=VALUES(username),token_hash=VALUES(token_hash),
            secret_hash=VALUES(secret_hash)', [$identity['id'], $identity['username'], hash('sha256', $token), hash('sha256', $secret)]);
    }

    public function activeBot(string $token, string $secret): ?array
    {
        $row = $this->row('SELECT bot_id,username,token_hash,secret_hash FROM plg_tg_binding WHERE id=1');
        if (!$row || $token === '' || !TelegramClient::secretValid($secret)
            || !hash_equals($row['token_hash'], hash('sha256', $token))
            || !hash_equals($row['secret_hash'], hash('sha256', $secret))) {
            return null;
        }
        return ['id' => (string) $row['bot_id'], 'username' => $row['username']];
    }

    public static function incoming(array $input): ?array
    {
        return TelegramClient::parseUpdate($input);
    }

    public function storeIncoming(string $bot, array $message, bool $notify, bool $chatNotify = false): void
    {
        $chat = TelegramClient::telegramId($message['chat'] ?? null);
        $id = TelegramClient::telegramId($message['id'] ?? null);
        if ($chat === null || $id === null) {
            return;
        }
        $name = is_string($message['name'] ?? null) ? mb_substr($message['name'], 0, 160) : '';
        $username = is_string($message['username'] ?? null) ? $message['username'] : '';
        $text = is_string($message['text'] ?? null) ? mb_substr($message['text'], 0, 4096) : '';
        $file = TelegramClient::fileId($message['file'] ?? null);
        $filename = is_string($message['filename'] ?? null) ? mb_substr($message['filename'], 0, 180) : '';
        $time = is_string($message['time'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $message['time'])
            ? $message['time'] : gmdate('Y-m-d H:i:s');
        $normalized = [
            'chat'     => $chat,
            'id'       => $id,
            'name'     => $name,
            'username' => $username,
            'text'     => $text,
            'file'     => $file,
            'filename' => $filename,
            'time'     => $time,
        ];
        $pushInfo = null;
        $this->transaction(function () use ($bot, $normalized, $notify, $chatNotify, &$pushInfo): void {
            $this->query('INSERT INTO plg_tg_threads (bot_id,chat_id,customer_name,username) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE id=id', [$bot, $normalized['chat'], $normalized['name'], $normalized['username']]);
            $thread = $this->row('SELECT * FROM plg_tg_threads WHERE bot_id=? AND chat_id=? FOR UPDATE', [$bot, $normalized['chat']]);
            $id = (int) $thread['id'];
            if ($this->row("SELECT id FROM plg_tg_messages WHERE thread_id=? AND direction='in' AND telegram_id=?", [$id, $normalized['id']])) {
                return;
            }
            $revision = $this->revision();
            $this->query("INSERT INTO plg_tg_messages (thread_id,telegram_id,direction,body,file_id,file_name,state,created_at,revision)
                VALUES (?,?,'in',?,?,?,'received',?,?)",
                [$id, $normalized['id'], $normalized['text'], $normalized['file'], $normalized['filename'], $normalized['time'], $revision]);
            if ($thread['status'] === 'resolved') {
                $this->assign($id, null, null, 'reopened', '', $revision);
            }
            $this->query('UPDATE plg_tg_threads SET preview=IF(last_activity IS NULL OR last_activity<=?,?,preview),
                last_activity=GREATEST(COALESCE(last_activity,?),?),customer_name=?,username=?,revision=? WHERE id=?',
                [$normalized['time'], mb_substr($normalized['text'] ?: $normalized['filename'], 0, 240), $normalized['time'], $normalized['time'],
                 $normalized['name'], $normalized['username'], $revision, $id]);
            $agents = null;
            if ($notify && $thread['status'] !== 'assigned') {
                $agents = $this->users(true);
                foreach ($agents as $agent) {
                    $this->notify($id, (int) $agent['id']);
                }
            }
            if ($chatNotify) {
                if ($thread['status'] === 'assigned' && (int) ($thread['owner_id'] ?? 0) > 0) {
                    $targets = [(int) $thread['owner_id']];
                } else {
                    $agents ??= $this->users(true);
                    $targets = array_map('intval', array_column($agents, 'id'));
                }
                $sender = trim($normalized['name'] !== '' ? $normalized['name'] : ($normalized['username'] !== '' ? '@' . ltrim($normalized['username'], '@') : $normalized['chat']));
                $preview = $normalized['text'] !== '' ? $normalized['text'] : ($normalized['filename'] !== '' ? '[' . $normalized['filename'] . ']' : '[Attachment]');
                $pushInfo = ['users' => $targets, 'text' => $sender . ': ' . $preview, 'id' => $id];
            }
        });
        if ($pushInfo !== null) {
            $this->sendChatNotices($pushInfo['users'], $pushInfo['text'], $pushInfo['id']);
        }
    }

    public function receive(string $bot, array $update, bool $notify, bool $chatNotify = false): void
    {
        $message = self::incoming($update);
        if (!$message) {
            return;
        }
        $this->storeIncoming($bot, $message, $notify, $chatNotify);
    }

    private function requireAgent(int $user, bool $lock = false): void
    {
        if (!$this->isAgent($user, $lock)) {
            throw new TelegramError('You are not assigned to the Telegram inbox.');
        }
    }

    private function thread(string $bot, int $id, bool $lock = false): ?array
    {
        return $id > 0 ? $this->row('SELECT * FROM plg_tg_threads WHERE bot_id=? AND id=?' . ($lock ? ' FOR UPDATE' : ''), [$bot, $id]) : null;
    }

    private function pending(int $id): bool
    {
        return $this->row("SELECT id FROM plg_tg_messages WHERE thread_id=? AND state='sending'
            AND created_at>UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 1", [$id]) !== null;
    }

    private function assign(int $id, ?int $actor, ?int $target, string $action, string $note, int $rev): void
    {
        $state = $action === 'resolved' ? 'resolved' : ($target ? 'assigned' : 'queued');
        $this->query('UPDATE plg_tg_threads SET status=?,owner_id=?,revision=? WHERE id=?', [$state, $target, $rev, $id]);
        $this->query('INSERT INTO plg_tg_events (thread_id,actor_id,target_id,action,note,created_at,revision)
            VALUES (?,?,?,?,?,UTC_TIMESTAMP(),?)', [$id, $actor, $target, $action, $note, $rev]);
    }

    private function notify(int $thread, int $user): void
    {
        $this->query('INSERT INTO plg_tg_notices VALUES (?,?,UTC_TIMESTAMP(),NULL) ON DUPLICATE KEY UPDATE
            queued_at=IF(notified_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP(),queued_at),
            notified_at=IF(notified_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE,NULL,notified_at)', [$thread, $user]);
    }

    public function change(string $bot, int $user, int $id, string $action, int $target, string $note, bool $notify, bool $chatNotify = false): void
    {
        $pushInfo = null;
        $this->transaction(function () use ($bot, $user, $id, $action, $target, $note, $notify, $chatNotify, &$pushInfo): void {
            $this->requireAgent($user, true);
            $thread = $this->thread($bot, $id, true);
            if (!$thread) {
                throw new TelegramError('Conversation not found.');
            }
            if ($action === 'claim') {
                if ($thread['status'] !== 'queued') {
                    throw new TelegramConflict('Another agent already picked up this conversation.');
                }
                $this->assign($id, $user, $user, 'claimed', '', $this->revision());
                return;
            }
            if ((int) $thread['owner_id'] !== $user || $this->pending($id)) {
                throw new TelegramConflict('Own the conversation and wait for any active send.');
            }
            if ($action === 'transfer') {
                if ($target === $user || !$this->isAgent($target, true)) {
                    throw new TelegramError('Choose another Telegram agent.');
                }
                $cleanNote = mb_substr($note, 0, 500);
                $this->assign($id, $user, $target, 'transferred', $cleanNote, $this->revision());
                if ($notify) {
                    $this->notify($id, $target);
                }
                if ($chatNotify) {
                    $sender = trim((string) ($thread['customer_name'] ?? ''));
                    if ($sender === '') {
                        $uName = trim((string) ($thread['username'] ?? ''));
                        $sender = $uName !== '' ? '@' . ltrim($uName, '@') : (string) ($thread['chat_id'] ?? '');
                    }
                    $summary = 'Transferred: ' . $sender . ($cleanNote !== '' ? ' — ' . $cleanNote : '');
                    $pushInfo = ['users' => [$target], 'text' => $summary, 'id' => $id];
                }
            } elseif ($action === 'release' || $action === 'resolve') {
                $this->assign($id, $user, null, $action === 'release' ? 'released' : 'resolved', '', $this->revision());
            }
        });
        if ($pushInfo !== null) {
            $this->sendChatNotices($pushInfo['users'], $pushInfo['text'], $pushInfo['id']);
        }
    }

    public function send(string $bot, int $user, int $id, string $nonce, string $text, ?array $upload, TelegramClient $client): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $nonce)
            || (trim($text) === '' && !$upload) || mb_strlen($text) > ($upload ? 1024 : 4096)) {
            throw new TelegramError('Enter a valid message or a caption of up to 1024 characters.');
        }
        $job = $this->transaction(function () use ($bot, $user, $id, $nonce, $text, $upload): ?array {
            $this->requireAgent($user, true);
            $thread = $this->thread($bot, $id, true);
            if (!$thread || (int) $thread['owner_id'] !== $user) {
                throw new TelegramConflict('Claim the conversation before sending.');
            }
            $prior = $this->row('SELECT thread_id,sender_user_id FROM plg_tg_messages WHERE request_id=? FOR UPDATE', [$nonce]);
            if ($prior) {
                if ((int) $prior['thread_id'] !== $id || (int) $prior['sender_user_id'] !== $user) {
                    throw new TelegramConflict('This send reference was already used.');
                }
                return null;
            }
            if ($this->pending($id)) {
                throw new TelegramConflict('Another send is in progress.');
            }
            $revision = $this->revision();
            $this->query("INSERT INTO plg_tg_messages (thread_id,request_id,direction,sender_user_id,body,file_name,state,created_at,revision)
                VALUES (?,?,'out',?,?,?,'sending',UTC_TIMESTAMP(),?)", [$id, $nonce, $user, $text, $upload['name'] ?? '', $revision]);
            $message = (int) $this->db->lastInsertId();
            $this->query('UPDATE plg_tg_threads SET preview=?,last_activity=UTC_TIMESTAMP(),revision=? WHERE id=?',
                [mb_substr($text ?: ($upload['name'] ?? ''), 0, 240), $revision, $id]);
            return ['message' => $message, 'chat' => (string) $thread['chat_id']];
        });
        if (!$job) {
            return;
        }
        $failure = $remoteId = null;
        try {
            $this->requireAgent($user);
            if ((int) ($this->thread($bot, $id)['owner_id'] ?? 0) !== $user) {
                throw new TelegramConflict('The conversation is no longer assigned to you.');
            }
            $remoteId = $client->send($job['chat'], $text, $upload);
        } catch (Throwable $error) {
            $failure = $error instanceof TelegramError ? $error : new TelegramUnconfirmed('Telegram did not confirm delivery.');
        }
        $this->transaction(function () use ($bot, $id, $job, $remoteId, $failure, $upload): void {
            $this->thread($bot, $id, true);
            $revision = $this->revision();
            $this->query('UPDATE plg_tg_messages SET telegram_id=?,state=?,error_message=?,revision=? WHERE id=?',
                [$remoteId, $failure ? 'failed' : 'sent', mb_substr(($failure instanceof TelegramUnconfirmed ? '[unconfirmed] ' : '') . ($failure?->getMessage() ?? ''), 0, 180), $revision, $job['message']]);
            if ($remoteId && $upload) {
                $this->query('INSERT INTO plg_tg_media VALUES (?,?,?,?)', [$job['message'], $upload['mime'], $upload['name'], $upload['data']]);
            }
            $this->query('UPDATE plg_tg_threads SET revision=? WHERE id=?', [$revision, $id]);
        });
        if ($failure) {
            throw $failure;
        }
    }

    public function attachment(string $bot, int $user, int $id, TelegramClient $client): array
    {
        $this->requireAgent($user);
        $item = $this->row('SELECT m.file_id,m.file_name FROM plg_tg_messages m JOIN plg_tg_threads t ON t.id=m.thread_id
            WHERE m.id=? AND t.bot_id=?', [$id, $bot]);
        if (!$item) {
            throw new TelegramError('Attachment not found.');
        }
        $cached = $this->row('SELECT mime,name,data FROM plg_tg_media WHERE message_id=?', [$id]);
        if ($cached) {
            return $cached;
        }
        if (!$item['file_id']) {
            throw new TelegramError('Attachment not found.');
        }
        $bytes = $client->download($item['file_id']);
        $data = TelegramClient::inspect($bytes, $item['file_name']);
        $this->query('INSERT INTO plg_tg_media VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE message_id=message_id',
            [$id, $data['mime'], $data['name'], $bytes]);
        return $data + ['data' => $bytes];
    }

    public function poll(string $bot, int $user, int $since, int $id, int $threadSince, int $before = 0): array
    {
        $this->requireAgent($user);
        $cursor = (int) $this->query('SELECT revision FROM plg_tg_clock WHERE id=1')->fetchColumn();
        $threads = $since < $cursor ? $this->rows('SELECT id,customer_name,username,status,owner_id,preview,last_activity
            FROM plg_tg_threads WHERE bot_id=? AND revision>? AND revision<=? ORDER BY last_activity DESC,id DESC',
            [$bot, $since, $cursor]) : [];
        $thread = $this->thread($bot, $id);
        $messages = $events = [];
        if ($thread && ($threadSince < $cursor || !$threadSince || $before > 0)) {
            $sql = "SELECT m.id,m.direction,m.body,m.file_name,(m.file_id IS NOT NULL OR (m.direction='out' AND
                m.file_name<>'' AND m.state='sent')) AS has_file,m.state,m.error_message,m.created_at,
                COALESCE(NULLIF(u.full_name,''),u.username) AS sender
                FROM plg_tg_messages m LEFT JOIN sys_users u ON u.id=m.sender_user_id WHERE m.thread_id=? AND m.revision<=?";
            if (!$threadSince || $before > 0) {
                $messages = array_reverse($this->rows($sql . ($before > 0 ? ' AND m.id<?' : '') . ' ORDER BY m.id DESC LIMIT 50',
                    $before > 0 ? [$id, $cursor, $before] : [$id, $cursor]));
            } else {
                $messages = $this->rows($sql . ' AND m.revision>? ORDER BY m.id', [$id, $cursor, $threadSince]);
            }
            foreach ($messages as &$message) {
                $detail = (string) $message['error_message'];
                if ($message['state'] === 'failed' && (str_starts_with($detail, '[unconfirmed] ') || $detail === 'Delivery unknown. Check before retrying.')) {
                    $message['state'] = 'unconfirmed';
                    $message['error_message'] = str_starts_with($detail, '[unconfirmed] ') ? substr($detail, 14) : $detail;
                }
            }
            unset($message);
            if (!$before) {
                $events = $this->rows("SELECT e.id,e.action,e.note,e.created_at,
                    COALESCE(NULLIF(a.full_name,''),a.username) AS actor,COALESCE(NULLIF(t.full_name,''),t.username) AS target
                    FROM plg_tg_events e LEFT JOIN sys_users a ON a.id=e.actor_id LEFT JOIN sys_users t ON t.id=e.target_id
                    WHERE e.thread_id=? AND e.revision>? AND e.revision<=? ORDER BY e.id", [$id, $threadSince, $cursor]);
            }
        }
        if ($thread) {
            $thread = array_intersect_key($thread, array_flip(['id','customer_name','username','status','owner_id']));
        }
        return ['cursor' => $cursor, 'threads' => $threads, 'thread' => $thread, 'messages' => $messages, 'events' => $events];
    }

    public function maintain(): void
    {
        foreach ($this->rows("SELECT m.id,m.thread_id,t.bot_id FROM plg_tg_messages m JOIN plg_tg_threads t ON t.id=m.thread_id
            WHERE m.state='sending' AND m.created_at<UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 20") as $item) {
            $this->transaction(function () use ($item): void {
                $this->thread((string) $item['bot_id'], (int) $item['thread_id'], true);
                $rev = $this->revision();
                if ($this->query("UPDATE plg_tg_messages SET state='failed',error_message='[unconfirmed] Delivery unknown. Check before retrying.',revision=?
                    WHERE id=? AND state='sending'", [$rev, $item['id']])->rowCount()) {
                    $this->query('UPDATE plg_tg_threads SET revision=? WHERE id=?', [$rev, $item['thread_id']]);
                }
            });
        }
    }

    public function takeNotice(string $bot): ?array
    {
        return $this->transaction(function () use ($bot): ?array {
            $row = $this->row('SELECT n.thread_id,n.user_id,t.status,t.owner_id,u.email,a.user_id AS allowed
                FROM plg_tg_notices n JOIN plg_tg_threads t ON t.id=n.thread_id AND t.bot_id=?
                LEFT JOIN sys_users u ON u.id=n.user_id AND ' . $this->activeUser() . '
                LEFT JOIN plg_tg_agents a ON a.user_id=n.user_id
                WHERE n.notified_at IS NULL ORDER BY n.queued_at LIMIT 1 FOR UPDATE', [$bot]);
            if (!$row) {
                return null;
            }
            $this->query('UPDATE plg_tg_notices SET notified_at=UTC_TIMESTAMP() WHERE thread_id=? AND user_id=?',
                [$row['thread_id'], $row['user_id']]);
            return $row['allowed'] && filter_var($row['email'], FILTER_VALIDATE_EMAIL)
                && ($row['status'] === 'queued' || $row['status'] === 'assigned' && (int) $row['owner_id'] === (int) $row['user_id'])
                ? $row : null;
        });
    }
}
