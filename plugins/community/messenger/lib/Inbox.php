<?php

declare(strict_types=1);

require_once __DIR__ . '/MessengerClient.php';

final class MessengerConflict extends RuntimeException
{
}

final class MessengerInbox
{
    private const SLUG = 'messenger';
    private const MAX_PUSH_AGENTS = 25;

    public function __construct(private PDO $db)
    {
    }

    private function query(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    private function row(string $sql, array $parameters = []): ?array
    {
        return $this->query($sql, $parameters)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function rows(string $sql, array $parameters = []): array
    {
        return $this->query($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function transaction(Closure $operation): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                $result = $operation();
                $this->db->commit();
                return $result;
            } catch (Throwable $failure) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                if ($attempt >= 2 || !$failure instanceof PDOException
                    || !in_array((int) ($failure->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                    throw $failure;
                }
                usleep(random_int(1000, 10000));
            }
        }
    }

    private function revision(): int
    {
        $this->query('INSERT INTO plg_msg_clock VALUES (1, 1) ON DUPLICATE KEY UPDATE revision = revision + 1');
        return (int) $this->query('SELECT revision FROM plg_msg_clock WHERE id=1')->fetchColumn();
    }

    private ?bool $deviceColumn = null;
    private ?bool $extensionColumn = null;

    private function deviceFilter(string $alias = ''): string
    {
        $this->deviceColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'is_device'")->fetchColumn();
        return $this->deviceColumn ? ' AND ' . $alias . 'is_device=0' : '';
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
            "SELECT DISTINCT extension FROM sys_users WHERE id IN ({$placeholders}) AND is_active=1" . $this->deviceFilter(),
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
    private function sendChatNotices(array $userIds, string $text, int $conversationId): void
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
        $focus = $conversationId > 0 ? (string) $conversationId : '';
        foreach ($this->extensionsForUsers($userIds) as $ext) {
            try {
                PluginChat::notice(self::SLUG, $ext, $clean, $focus);
            } catch (Throwable) {
                // Missing chat.notice scope, stopped chat daemon, or muted user must never affect inbox writes.
            }
        }
    }

    public function users(): array
    {
        return $this->rows("SELECT id,COALESCE(NULLIF(full_name,''),username) AS name FROM sys_users
            WHERE is_active=1" . $this->deviceFilter() . ' ORDER BY name,id');
    }

    public function pages(int $userId = 0): array
    {
        if ($userId > 0) {
            return $this->rows('SELECT p.id,p.label,p.page_name,p.page_id FROM plg_msg_pages p
                JOIN plg_msg_access a ON a.page_row_id=p.id JOIN sys_users u ON u.id=a.user_id AND u.is_active=1
                WHERE a.user_id=? AND p.enabled=1' . $this->deviceFilter('u.') . ' ORDER BY p.label,p.id', [$userId]);
        }
        $pages = $this->rows('SELECT * FROM plg_msg_pages ORDER BY label,id');
        $agents = [];
        foreach ($this->rows('SELECT page_row_id,user_id FROM plg_msg_access') as $entry) {
            $agents[$entry['page_row_id']][] = (int) $entry['user_id'];
        }
        foreach ($pages as &$page) {
            $page['agents'] = $agents[$page['id']] ?? [];
        }
        return $pages;
    }

    public function page(int $id): ?array
    {
        return $this->row('SELECT * FROM plg_msg_pages WHERE id=?', [$id]);
    }

    public function savePage(int $id, array $input): void
    {
        $pageId = self::string($input['page_id'] ?? null);
        if (!MessengerClient::validId($pageId)) {
            throw new MessengerError('Enter the numeric Meta Facebook Page ID.');
        }
        $pageName = trim(self::string($input['page_name'] ?? ''));
        if (mb_strlen($pageName) > 120) {
            throw new MessengerError('Enter a Facebook Page name of up to 120 characters.');
        }
        $label = trim(self::string($input['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 100) {
            throw new MessengerError('Enter an inbox name of up to 100 characters.');
        }
        $ids = $input['agents'] ?? [];
        if (!is_array($ids)) {
            throw new MessengerError('Select valid agents.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, 'is_scalar')))));
        $valid = array_map('intval', array_column($this->users(), 'id'));
        if (array_diff($ids, $valid)) {
            throw new MessengerError('An agent is no longer available.');
        }
        $this->transaction(function () use ($id, $pageId, $pageName, $label, $ids, $input): void {
            $enabled = ($input['enabled'] ?? '') === '1' ? 1 : 0;
            if ($id === 0) {
                $this->query('INSERT INTO plg_msg_pages (page_id,page_name,label,enabled) VALUES (?,?,?,?)',
                    [$pageId, $pageName, $label, $enabled]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $old = $this->row('SELECT * FROM plg_msg_pages WHERE id=? FOR UPDATE', [$id]);
                if (!$old || $old['page_id'] !== $pageId) {
                    throw new MessengerError('Create a separate inbox to use a different Page ID.');
                }
                $this->query('UPDATE plg_msg_pages SET page_name=?,label=?,enabled=? WHERE id=?',
                    [$pageName, $label, $enabled, $id]);
            }
            $this->query('DELETE FROM plg_msg_access WHERE page_row_id=?', [$id]);
            foreach ($ids as $user) {
                $this->query('INSERT INTO plg_msg_access VALUES (?,?)', [$id, $user]);
            }
            $orphans = $this->rows("SELECT c.id FROM plg_msg_conversations c LEFT JOIN plg_msg_access a
                ON a.page_row_id=c.page_row_id AND a.user_id=c.assigned_user_id
                WHERE c.page_row_id=? AND c.status='assigned' AND a.user_id IS NULL ORDER BY c.id FOR UPDATE", [$id]);
            $revision = $this->revision();
            foreach ($orphans as $orphan) {
                $this->assign((int) $orphan['id'], null, null, 'released', '', $revision);
            }
        });
    }

    private function thread(int $user, int $id, bool $lock = false): ?array
    {
        if ($user <= 0 || $id <= 0) {
            return null;
        }
        return $this->row("SELECT c.*,p.page_id,p.label,p.page_name,
                (c.last_customer_msg_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS window_open
            FROM plg_msg_conversations c JOIN plg_msg_pages p ON p.id=c.page_row_id AND p.enabled=1
            JOIN plg_msg_access a ON a.page_row_id=p.id AND a.user_id=?
            WHERE c.id=?" . ($lock ? ' FOR UPDATE' : ''), [$user, $id]);
    }

    private function agents(int $pageRowId): array
    {
        return $this->rows("SELECT u.id,COALESCE(NULLIF(u.full_name,''),u.username) AS name
            FROM plg_msg_access a JOIN sys_users u ON u.id=a.user_id AND u.is_active=1" . $this->deviceFilter('u.') . '
            WHERE a.page_row_id=? ORDER BY name,u.id', [$pageRowId]);
    }

    private function pending(int $id): bool
    {
        return (bool) $this->query("SELECT 1 FROM plg_msg_messages WHERE conversation_id=?
            AND msg_status='queued' AND created_at>UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 1", [$id])->fetchColumn();
    }

    private function assign(int $id, ?int $actor, ?int $target, string $event, string $note, int $revision): void
    {
        $state = $event === 'closed' ? 'closed' : ($target === null ? 'unassigned' : 'assigned');
        $this->query("UPDATE plg_msg_conversations SET status=?,assigned_user_id=?,
            claimed_at=IF(? IS NULL,NULL,UTC_TIMESTAMP()),revision=?,
            unread_count=IF(? IN ('claimed','closed'),0,unread_count) WHERE id=?",
            [$state, $target, $target, $revision, $event, $id]);
        $this->query('INSERT INTO plg_msg_events (conversation_id,actor_user_id,event_type,target_user_id,note,created_at,revision)
            VALUES (?,?,?,?,?,UTC_TIMESTAMP(),?)', [$id, $actor, $event, $target, $note, $revision]);
    }

    public function change(int $user, int $id, string $action, int $target, string $note, bool $notify, bool $chatNotify = false): void
    {
        $pushInfo = null;
        $this->transaction(function () use ($user, $id, $action, $target, $note, $notify, $chatNotify, &$pushInfo): void {
            $thread = $this->thread($user, $id, true);
            if (!$thread) {
                throw new MessengerError('Conversation not found.');
            }
            if ($action === 'claim') {
                if ($thread['status'] !== 'unassigned') {
                    throw new MessengerConflict('Another agent already picked up this conversation.');
                }
                $this->assign($id, $user, $user, 'claimed', '', $this->revision());
                return;
            }
            if ($thread['status'] !== 'assigned' || (int) $thread['assigned_user_id'] !== $user || $this->pending($id)) {
                throw new MessengerConflict('You must own this conversation and wait for any active send.');
            }
            if ($action === 'transfer') {
                if ($target === $user || !in_array($target, array_map('intval', array_column($this->agents((int) $thread['page_row_id']), 'id')), true)) {
                    throw new MessengerError('Select another agent assigned to the page.');
                }
                $cleanNote = mb_substr($note, 0, 500);
                $this->assign($id, $user, $target, 'transferred', $cleanNote, $this->revision());
                if ($notify) {
                    $this->notice($id, $target);
                }
                if ($chatNotify) {
                    $sender = trim((string) ($thread['customer_name'] ?? ''));
                    if ($sender === '') {
                        $sender = 'Messenger #' . (string) ($thread['customer_psid'] ?? '');
                    }
                    $summary = 'Transferred: ' . $sender . ($cleanNote !== '' ? ' — ' . $cleanNote : '');
                    $pushInfo = ['users' => [$target], 'text' => $summary, 'id' => $id];
                }
                return;
            }
            if ($action === 'release' || $action === 'close') {
                $this->assign($id, $user, null, $action === 'close' ? 'closed' : 'released', '', $this->revision());
            }
        });
        if ($pushInfo !== null) {
            $this->sendChatNotices($pushInfo['users'], $pushInfo['text'], $pushInfo['id']);
        }
    }

    private function notice(int $conversation, int $user): void
    {
        $this->query('INSERT INTO plg_msg_notices (conversation_id,user_id,queued_at,sent_at)
            VALUES (?,?,UTC_TIMESTAMP(),NULL) ON DUPLICATE KEY UPDATE
            queued_at=IF(sent_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP(),queued_at),
            sent_at=IF(sent_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE,NULL,sent_at)', [$conversation, $user]);
    }

    public static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new MessengerError('Invalid input.');
        }
        return $value;
    }

    private function findOrCreate(int $pageRowId, string $psid): array
    {
        $this->query('INSERT INTO plg_msg_conversations (page_row_id,customer_psid) VALUES (?,?)
            ON DUPLICATE KEY UPDATE id=id', [$pageRowId, $psid]);
        return $this->row('SELECT * FROM plg_msg_conversations WHERE page_row_id=? AND customer_psid=? FOR UPDATE', [$pageRowId, $psid])
            ?? throw new MessengerError('Could not open the conversation.');
    }

    public function inbound(array $page, array $message, bool $notify, bool $chatNotify = false): void
    {
        $mid = $message['mid'] ?? '';
        $psid = $message['psid'] ?? '';
        if (!MessengerClient::validMessageId($mid) || !MessengerClient::validId($psid)) {
            return;
        }
        $type = is_string($message['type'] ?? null) ? $message['type'] : 'text';
        if (!in_array($type, ['text', 'image', 'audio', 'video', 'document', 'unsupported'], true)) {
            $type = 'unsupported';
        }
        $body = is_string($message['body'] ?? null) ? mb_substr($message['body'], 0, 4096) : '';
        $mediaUrl = is_string($message['media_url'] ?? null) && MessengerClient::validMediaUrl($message['media_url'])
            ? mb_substr($message['media_url'], 0, 1024) : null;
        $filename = is_string($message['filename'] ?? null) ? mb_substr($message['filename'], 0, 180) : '';
        $at = is_string($message['at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $message['at'])
            ? $message['at'] : gmdate('Y-m-d H:i:s');
        $name = is_string($message['name'] ?? null) ? mb_substr($message['name'], 0, 160) : '';
        $pageRowId = (int) $page['id'];

        $pushInfo = null;
        $this->transaction(function () use ($pageRowId, $psid, $mid, $type, $body, $mediaUrl, $filename, $name, $at, $notify, $chatNotify, &$pushInfo): void {
            if (!$this->row('SELECT id FROM plg_msg_pages WHERE id=? AND enabled=1 FOR UPDATE', [$pageRowId])
                || $this->row('SELECT id FROM plg_msg_messages WHERE msg_message_id=?', [$mid])) {
                return;
            }
            $thread = $this->findOrCreate($pageRowId, $psid);
            $id = (int) $thread['id'];
            $rev = $this->revision();
            $this->query("INSERT INTO plg_msg_messages (conversation_id,msg_message_id,direction,msg_type,body,media_url,filename,msg_status,created_at,revision)
                VALUES (?,?,'in',?,?,?,?,'delivered',?,?)",
                [$id, $mid, $type, $body, $mediaUrl, $filename, $at, $rev]);
            if ($thread['status'] === 'closed') {
                $this->assign($id, null, null, 'reopened', '', $rev);
            }
            $preview = mb_substr($body !== '' ? $body : ucfirst($type), 0, 240);
            $this->query("UPDATE plg_msg_conversations SET last_preview=IF(last_message_at IS NULL OR last_message_at<=?, ?, last_preview),
                last_message_at=GREATEST(COALESCE(last_message_at,?),?), last_customer_msg_at=GREATEST(COALESCE(last_customer_msg_at,?),?),
                customer_name=IF(?='',customer_name,?),unread_count=unread_count+1,revision=? WHERE id=?",
                [$at, $preview, $at, $at, $at, $at, $name, $name, $rev, $id]);
            $agents = null;
            if ($notify && $thread['status'] !== 'assigned') {
                $agents = $this->agents($pageRowId);
                foreach ($agents as $agent) {
                    $this->notice($id, (int) $agent['id']);
                }
            }
            if ($chatNotify) {
                if ($thread['status'] === 'assigned' && (int) ($thread['assigned_user_id'] ?? 0) > 0) {
                    $targets = [(int) $thread['assigned_user_id']];
                } else {
                    $agents ??= $this->agents($pageRowId);
                    $targets = array_map('intval', array_column($agents, 'id'));
                }
                $sender = trim($name !== '' ? $name : (string) ($thread['customer_name'] ?? ''));
                if ($sender === '') {
                    $sender = 'Messenger #' . $psid;
                }
                $textPreview = $body !== '' ? $body : '[' . ucfirst($type) . ']';
                $pushInfo = ['users' => $targets, 'text' => $sender . ': ' . $textPreview, 'id' => $id];
            }
        });
        if ($pushInfo !== null) {
            $this->sendChatNotices($pushInfo['users'], $pushInfo['text'], $pushInfo['id']);
        }
    }

    public function receipt(int $pageRowId, array $receipt): void
    {
        $kind = (string) ($receipt['kind'] ?? '');
        $psid = (string) ($receipt['psid'] ?? '');
        $watermark = is_string($receipt['watermark'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $receipt['watermark'])
            ? $receipt['watermark'] : gmdate('Y-m-d H:i:s');
        if (!in_array($kind, ['delivery', 'read'], true) || !MessengerClient::validId($psid)) {
            return;
        }
        $mids = array_values(array_filter(
            is_array($receipt['mids'] ?? null) ? $receipt['mids'] : [],
            static fn ($m): bool => MessengerClient::validMessageId($m)
        ));

        $this->transaction(function () use ($pageRowId, $psid, $kind, $watermark, $mids): void {
            if (!$this->row('SELECT id FROM plg_msg_pages WHERE id=? AND enabled=1 FOR UPDATE', [$pageRowId])) {
                return;
            }
            $thread = $this->row('SELECT id,delivery_watermark,read_watermark FROM plg_msg_conversations WHERE page_row_id=? AND customer_psid=? FOR UPDATE',
                [$pageRowId, $psid]);
            if (!$thread) {
                return;
            }
            $convId = (int) $thread['id'];
            $rev = $this->revision();
            $updated = 0;

            if ($kind === 'delivery') {
                $this->query('UPDATE plg_msg_conversations SET delivery_watermark=GREATEST(COALESCE(delivery_watermark,?),?) WHERE id=?',
                    [$watermark, $watermark, $convId]);
                if ($mids !== []) {
                    $placeholders = implode(',', array_fill(0, count($mids), '?'));
                    $stmt = $this->query(
                        "UPDATE plg_msg_messages SET msg_status='delivered',revision=?
                         WHERE conversation_id=? AND direction='out' AND msg_status='sent' AND msg_message_id IN ({$placeholders})",
                        [$rev, $convId, ...$mids]
                    );
                    $updated += $stmt->rowCount();
                }
                $stmt = $this->query(
                    "UPDATE plg_msg_messages SET msg_status='delivered',revision=?
                     WHERE conversation_id=? AND direction='out' AND msg_status='sent' AND created_at<=?",
                    [$rev, $convId, $watermark]
                );
                $updated += $stmt->rowCount();
            } else {
                $this->query('UPDATE plg_msg_conversations SET read_watermark=GREATEST(COALESCE(read_watermark,?),?) WHERE id=?',
                    [$watermark, $watermark, $convId]);
                $stmt = $this->query(
                    "UPDATE plg_msg_messages SET msg_status='read',revision=?
                     WHERE conversation_id=? AND direction='out' AND msg_status IN ('sent','delivered') AND created_at<=?",
                    [$rev, $convId, $watermark]
                );
                $updated += $stmt->rowCount();
            }

            if ($updated > 0) {
                $this->query('UPDATE plg_msg_conversations SET revision=? WHERE id=?', [$rev, $convId]);
            }
        });
    }

    public function ingestBatches(array $batches, bool $notify, bool $chatNotify = false): void
    {
        foreach ($batches as $batch) {
            if (!is_array($batch)) {
                continue;
            }
            $pageId = $batch['page_id'] ?? '';
            if (!MessengerClient::validId($pageId)) {
                continue;
            }
            $page = $this->row('SELECT * FROM plg_msg_pages WHERE page_id=? AND enabled=1', [$pageId]);
            if (!$page) {
                continue;
            }
            foreach (is_array($batch['messages'] ?? null) ? $batch['messages'] : [] as $msg) {
                if (is_array($msg)) {
                    $this->inbound($page, $msg, $notify, $chatNotify);
                }
            }
            foreach (is_array($batch['receipts'] ?? null) ? $batch['receipts'] : [] as $rcpt) {
                if (is_array($rcpt)) {
                    $this->receipt((int) $page['id'], $rcpt);
                }
            }
        }
    }

    public function webhook(array $payload, bool $notify, bool $chatNotify = false): void
    {
        if (!class_exists('MessengerWebhook', false)) {
            require_once __DIR__ . '/Webhook.php';
        }
        $this->ingestBatches(MessengerWebhook::extractBatches($payload), $notify, $chatNotify);
    }

    public function send(int $user, int $conversation, array $input, ?array $upload, MessengerClient $api): int
    {
        $request = self::string($input['request_id'] ?? null);
        if (!preg_match('/^[0-9a-f]{32}$/D', $request)) {
            throw new MessengerError('Invalid send request.');
        }
        $type = self::string($input['type'] ?? 'text');
        $text = trim(self::string($input['text'] ?? ''));
        $tag = null;
        $media = null;
        $mediaData = '';
        $filename = '';
        if ($type === 'text' && ($text === '' || mb_strlen($text) > 2000)) {
            throw new MessengerError('Enter a message of up to 2000 characters.');
        }
        if ($type === 'tag') {
            $tag = self::string($input['tag'] ?? '');
            if (!in_array($tag, MessengerClient::MESSAGE_TAGS, true)) {
                throw new MessengerError('Select a supported Meta message tag.');
            }
            if ($text === '' || mb_strlen($text) > 2000) {
                throw new MessengerError('Enter a message of up to 2000 characters.');
            }
        } elseif ($type === 'media') {
            if (!$upload || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')
                || (int) ($upload['size'] ?? 0) > MessengerClient::MAX_MEDIA) {
                throw new MessengerError('Select a supported attachment up to 10 MB.');
            }
            $data = file_get_contents($upload['tmp_name'], false, null, 0, MessengerClient::MAX_MEDIA + 1);
            $media = is_string($data) ? MessengerClient::inspect($data) : null;
            if (!$media || $media['type'] === 'sticker') {
                throw new MessengerError('Unsupported attachment.');
            }
            $mediaData = $data;
            $filename = self::filename((string) ($upload['name'] ?? ''), $media['extension']);
        } elseif ($type !== 'text') {
            throw new MessengerError('Unsupported message type.');
        }

        $job = $this->transaction(function () use ($user, $conversation, $request, $type, $text, $media, $mediaData, $filename, $tag): array {
            $prior = $this->row('SELECT conversation_id,sender_user_id FROM plg_msg_messages WHERE request_id=?', [$request]);
            if ($prior) {
                if ((int) $prior['sender_user_id'] !== $user || ($conversation && (int) $prior['conversation_id'] !== $conversation)
                    || !$this->thread($user, (int) $prior['conversation_id'])) {
                    throw new MessengerConflict('This send reference was already used.');
                }
                return ['duplicate' => true, 'conversation' => (int) $prior['conversation_id']];
            }

            $thread = $this->thread($user, $conversation, true);
            if (!$thread || $thread['status'] !== 'assigned' || (int) $thread['assigned_user_id'] !== $user) {
                throw new MessengerConflict('Claim the conversation before sending.');
            }
            $id = (int) $thread['id'];
            $reserved = $this->row('SELECT conversation_id,sender_user_id FROM plg_msg_messages WHERE request_id=? FOR UPDATE', [$request]);
            if ($reserved) {
                if ((int) $reserved['conversation_id'] === $id && (int) $reserved['sender_user_id'] === $user) {
                    return ['duplicate' => true, 'conversation' => $id];
                }
                throw new MessengerConflict('This send reference was already used.');
            }
            if ($this->pending($id)) {
                throw new MessengerConflict('Another send is in progress.');
            }
            if ($type !== 'tag' && empty($thread['window_open'])) {
                throw new MessengerConflict('The 24-hour reply window is closed. Select a Meta message tag.');
            }
            $preview = $type === 'tag' ? '[' . $tag . '] ' . $text : ($text !== '' ? $text : $filename);
            $rev = $this->revision();
            $now = gmdate('Y-m-d H:i:s');
            $this->query("INSERT INTO plg_msg_messages (conversation_id,request_id,direction,sender_user_id,msg_type,body,media_mime,media_data,filename,msg_status,created_at,revision)
                VALUES (?,?,'out',?,?,?,?,?,?,'queued',?,?)",
                [$id, $request, $user, $media['type'] ?? 'text', $text, $media['mime'] ?? '', $media ? $mediaData : null, $filename, $now, $rev]);
            $message = (int) $this->db->lastInsertId();
            $this->query('UPDATE plg_msg_conversations SET last_message_at=UTC_TIMESTAMP(),last_preview=?,unread_count=0,revision=? WHERE id=?',
                [mb_substr($preview, 0, 240), $rev, $id]);
            return [
                'duplicate'    => false,
                'conversation' => $id,
                'page_id'      => $thread['page_id'],
                'psid'         => $thread['customer_psid'],
                'message'      => $message,
                'created_at'   => $now,
                'tag'          => $tag,
            ];
        });
        if ($job['duplicate']) {
            return $job['conversation'];
        }

        $provider = null;
        $failure = null;
        $dispatchStarted = false;
        try {
            $current = $this->thread($user, $job['conversation']);
            if (!$current || $current['status'] !== 'assigned' || (int) $current['assigned_user_id'] !== $user) {
                throw new MessengerError('The conversation is no longer assigned to you.');
            }
            if ($type !== 'tag' && empty($current['window_open'])) {
                throw new MessengerError('The 24-hour reply window is closed. Select a Meta message tag.');
            }
            $dispatchStarted = true;
            if ($media) {
                $provider = $api->sendMedia($job['page_id'], $job['psid'], $upload['tmp_name'], $media, $filename, $job['tag']);
            } else {
                $provider = $api->sendText($job['page_id'], $job['psid'], $text, $job['tag']);
            }
        } catch (Throwable $e) {
            $failure = match (true) {
                !$dispatchStarted => new MessengerError($e instanceof MessengerError ? $e->getMessage() : 'The message could not be prepared.'),
                $e instanceof MessengerError => $e,
                default => new MessengerUnconfirmed('Meta did not confirm the send.'),
            };
        }

        $this->transaction(function () use ($job, $provider, $failure): void {
            $conv = $this->row('SELECT id,delivery_watermark,read_watermark FROM plg_msg_conversations WHERE id=? FOR UPDATE', [$job['conversation']]);
            $status = 'failed';
            $err = ($failure instanceof MessengerUnconfirmed ? '[unconfirmed] ' : '') . ($failure?->getMessage() ?? 'Request failed');
            if ($provider !== null) {
                $err = '';
                $status = 'sent';
                if ($conv && $conv['read_watermark'] !== null && $conv['read_watermark'] >= $job['created_at']) {
                    $status = 'read';
                } elseif ($conv && $conv['delivery_watermark'] !== null && $conv['delivery_watermark'] >= $job['created_at']) {
                    $status = 'delivered';
                }
            }
            $rev = $this->revision();
            $this->query('UPDATE plg_msg_messages SET msg_message_id=?,msg_status=?,error_detail=?,revision=? WHERE id=?',
                [$provider, $status, mb_substr($err, 0, 150), $rev, $job['message']]);
            $this->query('UPDATE plg_msg_conversations SET revision=? WHERE id=?', [$rev, $job['conversation']]);
        });
        if ($failure) {
            throw $failure;
        }
        return $job['conversation'];
    }

    public static function filename(string $hint, string $extension): string
    {
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(str_replace('\\', '/', $hint), PATHINFO_FILENAME)) ?: 'attachment';
        return substr($base, 0, 120) . '.' . $extension;
    }

    public function attachment(int $user, int $message, MessengerClient $api): array
    {
        $item = $this->row('SELECT m.id,m.filename,m.media_url,m.media_mime,m.media_data
            FROM plg_msg_messages m JOIN plg_msg_conversations c ON c.id=m.conversation_id
            JOIN plg_msg_pages p ON p.id=c.page_row_id AND p.enabled=1
            JOIN plg_msg_access a ON a.page_row_id=p.id AND a.user_id=? WHERE m.id=?', [$user, $message]);
        if (!$item) {
            throw new MessengerError('Attachment not found.');
        }
        if (is_string($item['media_data']) && $item['media_data'] !== '' && $item['media_mime'] !== '') {
            return ['mime' => $item['media_mime'], 'name' => $item['filename'] ?: 'attachment', 'data' => $item['media_data']];
        }
        $url = (string) ($item['media_url'] ?? '');
        if ($url === '' || !MessengerClient::validMediaUrl($url)) {
            throw new MessengerError('Attachment not found.');
        }
        $data = $api->download($url);
        $media = MessengerClient::inspect($data);
        if (!$media) {
            throw new MessengerError('The attachment is too large or uses an unsupported format.');
        }
        $name = self::filename((string) $item['filename'], $media['extension']);
        $this->query('UPDATE plg_msg_messages SET media_mime=?,filename=?,media_data=? WHERE id=?',
            [$media['mime'], $name, $data, $message]);
        return ['mime' => $media['mime'], 'name' => $name, 'data' => $data];
    }

    public function poll(int $user, int $since, int $conversation, int $threadSince, int $before = 0): array
    {
        $ceiling = (int) $this->query('SELECT revision FROM plg_msg_clock WHERE id=1')->fetchColumn();
        $threads = [];
        if ($since < $ceiling) {
            $threads = $this->rows("SELECT c.id,c.page_row_id,c.customer_psid,c.customer_name,c.status,c.assigned_user_id,
                c.last_message_at,c.last_preview,c.unread_count FROM plg_msg_conversations c
                JOIN plg_msg_pages p ON p.id=c.page_row_id AND p.enabled=1
                JOIN plg_msg_access a ON a.page_row_id=p.id AND a.user_id=?
                WHERE c.revision>? AND c.revision<=? ORDER BY c.last_message_at DESC,c.id DESC", [$user, $since, $ceiling]);
        }
        $thread = $this->thread($user, $conversation);
        $messages = $events = [];
        if ($thread && ($threadSince === 0 || $threadSince < $ceiling || $before > 0)) {
            $fields = "SELECT m.id,m.direction,m.msg_type,m.body,m.filename,
                (m.media_url IS NOT NULL OR m.media_data IS NOT NULL) AS has_media,
                m.msg_status,m.error_detail,m.created_at,COALESCE(NULLIF(u.full_name,''),u.username) AS sender
                FROM plg_msg_messages m LEFT JOIN sys_users u ON u.id=m.sender_user_id WHERE m.conversation_id=?";
            if ($threadSince === 0 || $before > 0) {
                $messages = array_reverse($this->rows($fields . ($before > 0 ? ' AND m.id<?' : '') . ' ORDER BY m.id DESC LIMIT 50',
                    $before > 0 ? [$conversation, $before] : [$conversation]));
            } else {
                $messages = $this->rows($fields . ' AND m.revision>? AND m.revision<=? ORDER BY m.id',
                    [$conversation, $threadSince, $ceiling]);
            }
            foreach ($messages as &$message) {
                $detail = (string) $message['error_detail'];
                if ($message['msg_status'] === 'failed' && (str_starts_with($detail, '[unconfirmed] ') || $detail === 'Delivery is unknown. Check before retrying.')) {
                    $message['msg_status'] = 'unconfirmed';
                    $message['error_detail'] = str_starts_with($detail, '[unconfirmed] ') ? substr($detail, 14) : $detail;
                }
            }
            unset($message);
            if (!$before) {
                $events = $this->rows("SELECT e.id,e.event_type,e.note,e.created_at,
                    COALESCE(NULLIF(a.full_name,''),a.username) AS actor,COALESCE(NULLIF(t.full_name,''),t.username) AS target
                    FROM plg_msg_events e LEFT JOIN sys_users a ON a.id=e.actor_user_id LEFT JOIN sys_users t ON t.id=e.target_user_id
                    WHERE e.conversation_id=? AND e.revision>? AND e.revision<=? ORDER BY e.id",
                    [$conversation, $threadSince, $ceiling]);
            }
        }
        if ($thread) {
            $thread = array_intersect_key($thread, array_flip(['id', 'page_row_id', 'label', 'page_name', 'customer_psid',
                'customer_name', 'status', 'assigned_user_id', 'window_open', 'last_customer_msg_at']));
            $thread['agents'] = $this->agents((int) $thread['page_row_id']);
        }
        return ['cursor' => $ceiling, 'threads' => $threads, 'thread' => $thread,
            'messages' => $messages, 'events' => $events, 'pages' => $this->pages($user)];
    }

    public function syncProfiles(MessengerClient $api, int $limit = 5): void
    {
        $rows = $this->rows("SELECT id,customer_psid FROM plg_msg_conversations
            WHERE profile_checked=0 AND customer_name='' ORDER BY id DESC LIMIT " . max(1, min(20, $limit)));
        foreach ($rows as $row) {
            $name = $api->profile((string) $row['customer_psid']);
            $rev = $this->revision();
            $this->query('UPDATE plg_msg_conversations SET profile_checked=1,customer_name=IF(?="",customer_name,?),revision=? WHERE id=?',
                [$name, $name, $rev, $row['id']]);
        }
    }

    public function maintain(int $hours): void
    {
        $stuck = $this->rows("SELECT id,conversation_id FROM plg_msg_messages WHERE msg_status='queued'
            AND created_at<UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 30");
        foreach ($stuck as $item) {
            $this->transaction(function () use ($item): void {
                $this->row('SELECT id FROM plg_msg_conversations WHERE id=? FOR UPDATE', [$item['conversation_id']]);
                $rev = $this->revision();
                if ($this->query("UPDATE plg_msg_messages SET msg_status='failed',error_detail='[unconfirmed] Delivery is unknown. Check before retrying.',revision=?
                    WHERE id=? AND msg_status='queued'", [$rev, $item['id']])->rowCount()) {
                    $this->query('UPDATE plg_msg_conversations SET revision=? WHERE id=?', [$rev, $item['conversation_id']]);
                }
            });
        }
        if ($hours > 0) {
            $stale = $this->rows("SELECT id FROM plg_msg_conversations WHERE status='assigned'
                AND GREATEST(claimed_at,COALESCE(last_message_at,claimed_at))<UTC_TIMESTAMP()-INTERVAL ? HOUR LIMIT 30", [$hours]);
            foreach ($stale as $row) {
                $id = (int) $row['id'];
                $this->transaction(function () use ($id, $hours): void {
                    $current = $this->row("SELECT id FROM plg_msg_conversations WHERE id=? AND status='assigned'
                        AND GREATEST(claimed_at,COALESCE(last_message_at,claimed_at))<UTC_TIMESTAMP()-INTERVAL ? HOUR FOR UPDATE", [$id, $hours]);
                    if ($current && !$this->pending($id)) {
                        $this->assign($id, null, null, 'released', 'Inactive conversation', $this->revision());
                    }
                });
            }
        }
    }

    public function takeNotice(): ?array
    {
        return $this->transaction(function (): ?array {
            $notice = $this->row("SELECT q.conversation_id,q.user_id,c.status,c.assigned_user_id,p.enabled,a.user_id AS allowed,u.email,
                p.label FROM plg_msg_notices q JOIN plg_msg_conversations c ON c.id=q.conversation_id
                JOIN plg_msg_pages p ON p.id=c.page_row_id LEFT JOIN plg_msg_access a ON a.page_row_id=p.id AND a.user_id=q.user_id
                LEFT JOIN sys_users u ON u.id=q.user_id AND u.is_active=1" . $this->deviceFilter('u.') . '
                WHERE q.sent_at IS NULL ORDER BY q.queued_at LIMIT 1 FOR UPDATE');
            if (!$notice) {
                return null;
            }
            $this->query('UPDATE plg_msg_notices SET sent_at=UTC_TIMESTAMP() WHERE conversation_id=? AND user_id=?',
                [$notice['conversation_id'], $notice['user_id']]);
            return !empty($notice['enabled']) && !empty($notice['allowed']) && filter_var($notice['email'], FILTER_VALIDATE_EMAIL)
                && ($notice['status'] === 'unassigned'
                    || $notice['status'] === 'assigned' && (int) $notice['assigned_user_id'] === (int) $notice['user_id']) ? $notice : null;
        });
    }
}
