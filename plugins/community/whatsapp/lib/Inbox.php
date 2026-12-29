<?php

declare(strict_types=1);

require_once __DIR__ . '/WhatsAppClient.php';

final class WhatsAppConflict extends RuntimeException
{
}

final class WhatsAppInbox
{
    private const SLUG = 'whatsapp';
    private const RECEIPTS = [1 => 'sent', 2 => 'failed', 3 => 'delivered', 4 => 'read'];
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
                    || !in_array((int) ($failure->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $failure;
                }
                usleep(random_int(1000, 10000));
            }
        }
    }

    // Acquire the clock after the conversation lock, so the public revision cannot
    // skip a slower transaction that got an auto-increment ID before committing.
    private function revision(): int
    {
        $this->query('INSERT INTO plg_wa_clock VALUES (1, 1) ON DUPLICATE KEY UPDATE revision = revision + 1');
        return (int) $this->query('SELECT revision FROM plg_wa_clock WHERE id=1')->fetchColumn();
    }

    public static function peer(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\+?[1-9][0-9]{5,14}$/D', $value)) {
            throw new WhatsAppError('Enter an international WhatsApp number.');
        }
        return ltrim($value, '+');
    }

    public function numbers(int $userId = 0): array
    {
        if ($userId > 0) {
            return $this->rows('SELECT n.id,n.label,n.display_number FROM plg_wa_numbers n
                JOIN plg_wa_access a ON a.number_id=n.id JOIN sys_users u ON u.id=a.user_id AND u.is_active=1
                WHERE a.user_id=? AND n.enabled=1' . $this->deviceFilter('u.') . ' ORDER BY n.label,n.id', [$userId]);
        }
        $numbers = $this->rows('SELECT * FROM plg_wa_numbers ORDER BY label,id');
        $agents = [];
        foreach ($this->rows('SELECT number_id,user_id FROM plg_wa_access') as $entry) {
            $agents[$entry['number_id']][] = (int) $entry['user_id'];
        }
        foreach ($numbers as &$number) {
            $number['agents'] = $agents[$number['id']] ?? [];
        }
        return $numbers;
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
            WHERE is_active=1" . $this->deviceFilter() . " ORDER BY name,id");
    }

    public function number(int $id): ?array
    {
        return $this->row('SELECT * FROM plg_wa_numbers WHERE id=?', [$id]);
    }

    public function saveNumber(int $id, array $input): void
    {
        $meta = self::string($input['phone_number_id'] ?? null);
        $waba = self::string($input['waba_id'] ?? '');
        if (!WhatsAppClient::validId($meta) || ($waba !== '' && !WhatsAppClient::validId($waba))) {
            throw new WhatsAppError('Enter the Meta phone number ID and, for templates, the Business Account ID.');
        }
        $display = '+' . self::peer($input['display_number'] ?? null);
        $label = trim(self::string($input['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 100) {
            throw new WhatsAppError('Enter an inbox name of up to 100 characters.');
        }
        $ids = $input['agents'] ?? [];
        if (!is_array($ids)) {
            throw new WhatsAppError('Select valid agents.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, 'is_scalar')))));
        $valid = array_map('intval', array_column($this->users(), 'id'));
        if (array_diff($ids, $valid)) {
            throw new WhatsAppError('An agent is no longer available.');
        }
        $this->transaction(function () use ($id, $meta, $waba, $display, $label, $ids, $input): void {
            $enabled = ($input['enabled'] ?? '') === '1' ? 1 : 0;
            if ($id === 0) {
                $this->query('INSERT INTO plg_wa_numbers (phone_number_id,waba_id,display_number,label,enabled) VALUES (?,?,?,?,?)',
                    [$meta, $waba, $display, $label, $enabled]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $old = $this->row('SELECT * FROM plg_wa_numbers WHERE id=? FOR UPDATE', [$id]);
                if (!$old || $old['phone_number_id'] !== $meta) {
                    throw new WhatsAppError('Create a separate inbox to use a different phone number ID.');
                }
                $this->query('UPDATE plg_wa_numbers SET waba_id=?,display_number=?,label=?,enabled=? WHERE id=?',
                    [$waba, $display, $label, $enabled, $id]);
                if ($old['waba_id'] !== $waba) {
                    $this->query('DELETE FROM plg_wa_templates WHERE number_id=?', [$id]);
                }
            }
            $this->query('DELETE FROM plg_wa_access WHERE number_id=?', [$id]);
            foreach ($ids as $user) {
                $this->query('INSERT INTO plg_wa_access VALUES (?,?)', [$id, $user]);
            }
            // Revoked owners cannot send. Return their threads to the remaining team.
            $orphans = $this->rows("SELECT c.id FROM plg_wa_conversations c LEFT JOIN plg_wa_access a
                ON a.number_id=c.number_id AND a.user_id=c.assigned_user_id
                WHERE c.number_id=? AND c.status='assigned' AND a.user_id IS NULL ORDER BY c.id FOR UPDATE", [$id]);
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
        return $this->row("SELECT c.*,n.phone_number_id,n.label,
                (c.last_customer_msg_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS window_open
            FROM plg_wa_conversations c JOIN plg_wa_numbers n ON n.id=c.number_id AND n.enabled=1
            JOIN plg_wa_access a ON a.number_id=n.id AND a.user_id=?
            WHERE c.id=?" . ($lock ? ' FOR UPDATE' : ''), [$user, $id]);
    }

    private function agents(int $number): array
    {
        return $this->rows("SELECT u.id,COALESCE(NULLIF(u.full_name,''),u.username) AS name
            FROM plg_wa_access a JOIN sys_users u ON u.id=a.user_id AND u.is_active=1" . $this->deviceFilter('u.') . "
            WHERE a.number_id=? ORDER BY name,u.id", [$number]);
    }

    private function pending(int $id): bool
    {
        return (bool) $this->query("SELECT 1 FROM plg_wa_messages WHERE conversation_id=?
            AND wa_status='queued' AND created_at>UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 1", [$id])->fetchColumn();
    }

    private function assign(int $id, ?int $actor, ?int $target, string $event, string $note, int $revision): void
    {
        $state = $event === 'closed' ? 'closed' : ($target === null ? 'unassigned' : 'assigned');
        $this->query("UPDATE plg_wa_conversations SET status=?,assigned_user_id=?,
            claimed_at=IF(? IS NULL,NULL,UTC_TIMESTAMP()),revision=?,
            unread_count=IF(? IN ('claimed','closed'),0,unread_count) WHERE id=?",
            [$state, $target, $target, $revision, $event, $id]);
        $this->query('INSERT INTO plg_wa_events (conversation_id,actor_user_id,event_type,target_user_id,note,created_at,revision)
            VALUES (?,?,?,?,?,UTC_TIMESTAMP(),?)', [$id, $actor, $event, $target, $note, $revision]);
    }

    public function change(int $user, int $id, string $action, int $target, string $note, bool $notify, bool $chatNotify = false): void
    {
        $pushInfo = null;
        $this->transaction(function () use ($user, $id, $action, $target, $note, $notify, $chatNotify, &$pushInfo): void {
            $thread = $this->thread($user, $id, true);
            if (!$thread) {
                throw new WhatsAppError('Conversation not found.');
            }
            if ($action === 'claim') {
                if ($thread['status'] !== 'unassigned') {
                    throw new WhatsAppConflict('Another agent already picked up this conversation.');
                }
                $this->assign($id, $user, $user, 'claimed', '', $this->revision());
                return;
            }
            if ($thread['status'] !== 'assigned' || (int) $thread['assigned_user_id'] !== $user || $this->pending($id)) {
                throw new WhatsAppConflict('You must own this conversation and wait for any active send.');
            }
            if ($action === 'transfer') {
                if ($target === $user || !in_array($target, array_map('intval', array_column($this->agents((int) $thread['number_id']), 'id')), true)) {
                    throw new WhatsAppError('Select another agent assigned to the number.');
                }
                $cleanNote = mb_substr($note, 0, 500);
                $this->assign($id, $user, $target, 'transferred', $cleanNote, $this->revision());
                if ($notify) {
                    $this->notice($id, $target);
                }
                if ($chatNotify) {
                    $sender = trim((string) ($thread['customer_name'] ?? ''));
                    if ($sender === '') {
                        $sender = '+' . (string) ($thread['customer_wa_id'] ?? '');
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
        $this->query('INSERT INTO plg_wa_notices (conversation_id,user_id,queued_at,sent_at)
            VALUES (?,?,UTC_TIMESTAMP(),NULL) ON DUPLICATE KEY UPDATE
            queued_at=IF(sent_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP(),queued_at),
            sent_at=IF(sent_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE,NULL,sent_at)', [$conversation, $user]);
    }

    public static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new WhatsAppError('Invalid input.');
        }
        return $value;
    }

    private function findOrCreate(int $number, string $peer): array
    {
        $this->query('INSERT INTO plg_wa_conversations (number_id,customer_wa_id) VALUES (?,?)
            ON DUPLICATE KEY UPDATE id=id', [$number, $peer]);
        return $this->row('SELECT * FROM plg_wa_conversations WHERE number_id=? AND customer_wa_id=? FOR UPDATE', [$number, $peer])
            ?? throw new WhatsAppError('Could not open the conversation.');
    }

    public function inbound(array $number, array $message, string $name, bool $notify, bool $chatNotify = false): void
    {
        $providerId = $message['id'] ?? '';
        if (!WhatsAppClient::validMessageId($providerId)) {
            return;
        }
        try {
            $peer = self::peer($message['from'] ?? null);
        } catch (WhatsAppError) {
            return;
        }
        $type = is_string($message['type'] ?? null) ? $message['type'] : '';
        $media = null;
        $filename = '';
        if ($type === 'text') {
            $body = $message['text']['body'] ?? '';
        } elseif (in_array($type, ['image','document','audio','video','sticker'], true)) {
            $part = $message[$type] ?? [];
            $media = WhatsAppClient::validId($part['id'] ?? null) ? $part['id'] : null;
            $filename = is_string($part['filename'] ?? null) ? mb_substr($part['filename'], 0, 180) : '';
            $body = $part['caption'] ?? '';
        } else {
            $type = 'unsupported';
            $body = 'Unsupported WhatsApp message.';
        }
        $body = is_string($body) ? mb_substr($body, 0, 4096) : '';
        $stamp = $message['timestamp'] ?? null;
        $stamp = is_scalar($stamp) && ctype_digit((string) $stamp) && (int) $stamp > 0 ? min((int) $stamp, time()) : time();
        $at = gmdate('Y-m-d H:i:s', $stamp);
        $numberId = (int) $number['id'];
        $pushInfo = null;
        $this->transaction(function () use ($numberId, $peer, $providerId, $type, $body, $media, $filename, $name, $at, $notify, $chatNotify, &$pushInfo): void {
            if (!$this->row('SELECT id FROM plg_wa_numbers WHERE id=? AND enabled=1 FOR UPDATE', [$numberId])
                || $this->row('SELECT id FROM plg_wa_messages WHERE wa_message_id=?', [$providerId])) {
                return;
            }
            $thread = $this->findOrCreate($numberId, $peer);
            $id = (int) $thread['id'];
            $rev = $this->revision();
            $this->query("INSERT INTO plg_wa_messages (conversation_id,wa_message_id,direction,msg_type,body,media_id,filename,wa_status,created_at,revision)
                VALUES (?,?,'in',?,?,?,?,'delivered',?,?)", [$id, $providerId, $type, $body, $media, $filename, $at, $rev]);
            if ($thread['status'] === 'closed') {
                $this->assign($id, null, null, 'reopened', '', $rev);
            }
            $preview = mb_substr($body !== '' ? $body : ucfirst($type), 0, 240);
            $this->query("UPDATE plg_wa_conversations SET last_preview=IF(last_message_at IS NULL OR last_message_at<=?, ?, last_preview),
                last_message_at=GREATEST(COALESCE(last_message_at,?),?), last_customer_msg_at=GREATEST(COALESCE(last_customer_msg_at,?),?),
                customer_name=IF(?='',customer_name,?),unread_count=unread_count+1,revision=? WHERE id=?",
                [$at, $preview, $at, $at, $at, $at, $name, mb_substr($name, 0, 160), $rev, $id]);
            $agents = null;
            if ($notify && $thread['status'] !== 'assigned') {
                $agents = $this->agents($numberId);
                foreach ($agents as $agent) {
                    $this->notice($id, (int) $agent['id']);
                }
            }
            if ($chatNotify) {
                if ($thread['status'] === 'assigned' && (int) ($thread['assigned_user_id'] ?? 0) > 0) {
                    $targets = [(int) $thread['assigned_user_id']];
                } else {
                    $agents ??= $this->agents($numberId);
                    $targets = array_map('intval', array_column($agents, 'id'));
                }
                $sender = trim($name !== '' ? $name : (string) ($thread['customer_name'] ?? ''));
                if ($sender === '') {
                    $sender = '+' . $peer;
                }
                $textPreview = $body !== '' ? $body : '[' . ucfirst($type) . ']';
                $pushInfo = ['users' => $targets, 'text' => $sender . ': ' . $textPreview, 'id' => $id];
            }
        });
        if ($pushInfo !== null) {
            $this->sendChatNotices($pushInfo['users'], $pushInfo['text'], $pushInfo['id']);
        }
    }

    public function receipt(int $number, array $status): void
    {
        $id = $status['id'] ?? '';
        $rank = array_search($status['status'] ?? null, self::RECEIPTS, true);
        if (!WhatsAppClient::validMessageId($id) || !is_int($rank)) {
            return;
        }
        $code = $status['errors'][0]['code'] ?? null;
        $detail = $rank === 2 ? 'Meta delivery failed' . (is_int($code) ? ' (' . $code . ')' : '') : '';
        $this->query('INSERT INTO plg_wa_receipts (number_id,wa_message_id,rank_value,error_detail,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE error_detail=IF(VALUES(rank_value)>rank_value,VALUES(error_detail),error_detail),
            rank_value=GREATEST(rank_value,VALUES(rank_value))', [$number, $id, $rank, $detail]);
        $this->transaction(function () use ($number, $id): void {
            $current = $this->row("SELECT m.id,m.conversation_id,m.wa_status FROM plg_wa_messages m
                JOIN plg_wa_conversations c ON c.id=m.conversation_id WHERE c.number_id=? AND m.wa_message_id=? AND m.direction='out' FOR UPDATE",
                [$number, $id]);
            if (!$current) {
                return;
            }
            $latest = $this->receiptState($number, $id);
            if ($latest['status'] !== $current['wa_status']) {
                $revision = $this->revision();
                $this->query('UPDATE plg_wa_messages SET wa_status=?,error_detail=?,revision=? WHERE id=?',
                    [$latest['status'], $latest['error'], $revision, $current['id']]);
                $this->query('UPDATE plg_wa_conversations SET revision=? WHERE id=?', [$revision, $current['conversation_id']]);
            }
        });
    }

    private function receiptState(int $number, string $id): array
    {
        $receipt = $this->row('SELECT rank_value,error_detail FROM plg_wa_receipts WHERE number_id=? AND wa_message_id=? FOR UPDATE', [$number, $id]);
        return ['status' => self::RECEIPTS[(int) ($receipt['rank_value'] ?? 0)] ?? 'sent', 'error' => $receipt['error_detail'] ?? ''];
    }

    public function refreshTemplates(array $number, WhatsAppClient $meta): int
    {
        if (!WhatsAppClient::validId($number['waba_id'] ?? null)) {
            throw new WhatsAppError('Save a WhatsApp Business Account ID first.');
        }
        $items = $meta->approvedTemplates($number['waba_id']);
        return $this->transaction(function () use ($number, $items): int {
            $current = $this->row('SELECT waba_id FROM plg_wa_numbers WHERE id=? FOR UPDATE', [$number['id']]);
            if (($current['waba_id'] ?? '') !== $number['waba_id']) {
                throw new WhatsAppConflict('The Business Account changed. Refresh the templates again.');
            }
            $this->query('DELETE FROM plg_wa_templates WHERE number_id=?', [$number['id']]);
            foreach ($items as $item) {
                $this->query('INSERT INTO plg_wa_templates (number_id,name,language,body,header) VALUES (?,?,?,?,?)',
                    [$number['id'], $item['name'], $item['language'], $item['body'], $item['header']]);
            }
            return count($items);
        });
    }

    public function templates(int $user, int $number): array
    {
        return $this->rows('SELECT t.name,t.language,t.body,t.header FROM plg_wa_templates t
            JOIN plg_wa_numbers n ON n.id=t.number_id AND n.enabled=1
            JOIN plg_wa_access a ON a.number_id=n.id AND a.user_id=?
            WHERE t.number_id=? ORDER BY t.name,t.language', [$user, $number]);
    }

    public function send(int $user, int $conversation, array $input, ?array $upload, WhatsAppClient $api): int
    {
        $request = self::string($input['request_id'] ?? null);
        if (!preg_match('/^[0-9a-f]{32}$/D', $request)) {
            throw new WhatsAppError('Invalid send request.');
        }
        $type = self::string($input['type'] ?? 'text');
        $text = trim(self::string($input['text'] ?? ''));
        $media = null;
        $filename = '';
        if ($type === 'text' && ($text === '' || mb_strlen($text) > 4096)) {
            throw new WhatsAppError('Enter a message of up to 4096 characters.');
        }
        if ($type === 'media') {
            if (!$upload || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')
                || (int) ($upload['size'] ?? 0) > WhatsAppClient::MAX_MEDIA) {
                throw new WhatsAppError('Select a supported attachment up to 10 MB.');
            }
            $data = file_get_contents($upload['tmp_name'], false, null, 0, WhatsAppClient::MAX_MEDIA + 1);
            $media = is_string($data) ? WhatsAppClient::inspect($data) : null;
            if (!$media || mb_strlen($text) > 1024 || $media['type'] === 'sticker' || ($text !== '' && $media['type'] === 'audio')) {
                throw new WhatsAppError('Unsupported attachment or caption.');
            }
            $filename = self::filename((string) ($upload['name'] ?? ''), $media['extension']);
        }
        if (!in_array($type, ['text', 'media', 'template'], true)) {
            throw new WhatsAppError('Unsupported message type.');
        }

        $job = $this->transaction(function () use ($user, $conversation, $input, $request, $type, $text, $media, $filename): array {
            $prior = $this->row('SELECT conversation_id,sender_user_id FROM plg_wa_messages WHERE request_id=?', [$request]);
            if ($prior) {
                if ((int) $prior['sender_user_id'] !== $user || ($conversation && (int) $prior['conversation_id'] !== $conversation)
                    || !$this->thread($user, (int) $prior['conversation_id'])) {
                    throw new WhatsAppConflict('This send reference was already used.');
                }
                return ['duplicate' => true, 'conversation' => (int) $prior['conversation_id']];
            }

            $thread = $this->thread($user, $conversation, true);
            if ($conversation === 0 && $type === 'template' && ($input['consent'] ?? '') === '1') {
                $numberId = (int) ($input['number_id'] ?? 0);
                $number = $this->row('SELECT n.id FROM plg_wa_numbers n JOIN plg_wa_access a ON a.number_id=n.id
                    WHERE a.user_id=? AND n.id=? AND n.enabled=1 FOR UPDATE', [$user, $numberId]);
                if ($number) {
                    $existing = $this->findOrCreate($numberId, self::peer($input['peer'] ?? null));
                    $thread = $this->thread($user, (int) $existing['id'], true);
                    if ($thread && $thread['status'] !== 'assigned') {
                        $this->assign((int) $thread['id'], $user, $user, 'claimed', '', $this->revision());
                        $thread['assigned_user_id'] = $user;
                        $thread['status'] = 'assigned';
                    }
                }
            }
            if (!$thread || $thread['status'] !== 'assigned' || (int) $thread['assigned_user_id'] !== $user) {
                throw new WhatsAppConflict('Claim the conversation before sending.');
            }
            $id = (int) $thread['id'];
            $reserved = $this->row('SELECT conversation_id,sender_user_id FROM plg_wa_messages WHERE request_id=? FOR UPDATE', [$request]);
            if ($reserved) {
                if ((int) $reserved['conversation_id'] === $id && (int) $reserved['sender_user_id'] === $user) {
                    return ['duplicate' => true, 'conversation' => $id];
                }
                throw new WhatsAppConflict('This send reference was already used.');
            }
            if ($this->pending($id)) {
                throw new WhatsAppConflict('Another send is in progress.');
            }
            if ($type !== 'template' && empty($thread['window_open'])) {
                throw new WhatsAppConflict('The 24-hour window is closed. Select an approved template.');
            }
            $preview = $text;
            $payload = ['type' => 'text', 'text' => ['body' => $text]];
            if ($type === 'template') {
                $template = $this->row('SELECT name,language,body,header FROM plg_wa_templates WHERE number_id=? AND name=? AND language=?',
                    [$thread['number_id'], self::string($input['template'] ?? ''), self::string($input['language'] ?? '')]);
                if (!$template) {
                    throw new WhatsAppError('Select a currently approved template for this number.');
                }
                $components = $input['variables'] ?? [];
                $payload = WhatsAppClient::templatePayload($template, is_array($components) ? $components : []);
                $preview = 'Template: ' . $template['name'];
            }
            $rev = $this->revision();
            $this->query("INSERT INTO plg_wa_messages (conversation_id,request_id,direction,sender_user_id,msg_type,body,filename,wa_status,created_at,revision)
                VALUES (?,?,'out',?,?,?,?,'queued',UTC_TIMESTAMP(),?)",
                [$id, $request, $user, $media['type'] ?? $type, $preview, $filename, $rev]);
            $message = (int) $this->db->lastInsertId();
            $this->query('UPDATE plg_wa_conversations SET last_message_at=UTC_TIMESTAMP(),last_preview=?,unread_count=0,revision=? WHERE id=?',
                [mb_substr($preview ?: $filename, 0, 240), $rev, $id]);
            return ['duplicate' => false, 'conversation' => $id, 'number_id' => (int) $thread['number_id'], 'number' => $thread['phone_number_id'],
                'peer' => $thread['customer_wa_id'], 'payload' => $payload, 'message' => $message];
        });
        if ($job['duplicate']) {
            return $job['conversation'];
        }

        $mediaId = $provider = null;
        $failure = null;
        $dispatchStarted = false;
        try {
            $payload = $job['payload'];
            if ($media) {
                $mediaId = $api->upload($job['number'], $upload['tmp_name'], $media, $filename);
                $part = ['id' => $mediaId];
                if ($text !== '') {
                    $part['caption'] = $text;
                }
                if ($media['type'] === 'document') {
                    $part['filename'] = $filename;
                }
                $payload = ['type' => $media['type'], $media['type'] => $part];
            }
            $current = $this->thread($user, $job['conversation']);
            if (!$current || $current['status'] !== 'assigned' || (int) $current['assigned_user_id'] !== $user) {
                throw new WhatsAppError('The conversation is no longer assigned to you.');
            }
            if ($type !== 'template' && empty($current['window_open'])) {
                throw new WhatsAppError('The 24-hour window is closed. Select an approved template.');
            }
            $dispatchStarted = true;
            $provider = $api->send($job['number'], $job['peer'], $payload);
        } catch (Throwable $e) {
            $failure = match (true) {
                !$dispatchStarted => new WhatsAppError($e instanceof WhatsAppError ? $e->getMessage() : 'The message could not be prepared.'),
                $e instanceof WhatsAppError => $e,
                default => new WhatsAppUnconfirmed('Meta did not confirm the send.'),
            };
        }

        $this->transaction(function () use ($job, $provider, $mediaId, $failure): void {
            $this->row('SELECT id FROM plg_wa_conversations WHERE id=? FOR UPDATE', [$job['conversation']]);
            $receipt = $provider !== null ? $this->receiptState($job['number_id'], $provider)
                : ['status' => 'failed', 'error' => ($failure instanceof WhatsAppUnconfirmed ? '[unconfirmed] ' : '') . ($failure?->getMessage() ?? 'Request failed')];
            $rev = $this->revision();
            $this->query('UPDATE plg_wa_messages SET wa_message_id=?,wa_status=?,error_detail=?,media_id=?,revision=? WHERE id=?',
                [$provider, $receipt['status'], mb_substr($receipt['error'], 0, 150), $mediaId, $rev, $job['message']]);
            $this->query('UPDATE plg_wa_conversations SET revision=? WHERE id=?', [$rev, $job['conversation']]);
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

    public function attachment(int $user, int $message, WhatsAppClient $api): array
    {
        $item = $this->row('SELECT m.id,m.filename,m.media_id,n.phone_number_id
            FROM plg_wa_messages m JOIN plg_wa_conversations c ON c.id=m.conversation_id
            JOIN plg_wa_numbers n ON n.id=c.number_id AND n.enabled=1
            JOIN plg_wa_access a ON a.number_id=n.id AND a.user_id=? WHERE m.id=?', [$user, $message]);
        if (!$item || !WhatsAppClient::validId($item['media_id'] ?? null)) {
            throw new WhatsAppError('Attachment not found.');
        }
        $cached = $this->row('SELECT mime,name,data FROM plg_wa_media WHERE message_id=?', [$message]);
        if ($cached) {
            return $cached;
        }
        $data = $api->download($item['phone_number_id'], $item['media_id']);
        $media = WhatsAppClient::inspect($data);
        if (!$media) {
            throw new WhatsAppError('The attachment is too large or uses an unsupported format.');
        }
        $name = self::filename($item['filename'], $media['extension']);
        $this->query('INSERT INTO plg_wa_media (message_id,mime,name,data) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE message_id=message_id', [$message, $media['mime'], $name, $data]);
        return ['mime' => $media['mime'], 'name' => $name, 'data' => $data];
    }

    public function poll(int $user, int $since, int $conversation, int $threadSince, int $before = 0): array
    {
        $ceiling = (int) $this->query('SELECT revision FROM plg_wa_clock WHERE id=1')->fetchColumn();
        $threads = [];
        if ($since < $ceiling) {
            $threads = $this->rows("SELECT c.id,c.number_id,c.customer_wa_id,c.customer_name,c.status,c.assigned_user_id,
                c.last_message_at,c.last_preview,c.unread_count FROM plg_wa_conversations c
                JOIN plg_wa_numbers n ON n.id=c.number_id AND n.enabled=1
                JOIN plg_wa_access a ON a.number_id=n.id AND a.user_id=?
                WHERE c.revision>? AND c.revision<=? ORDER BY c.last_message_at DESC,c.id DESC", [$user, $since, $ceiling]);
        }
        $thread = $this->thread($user, $conversation);
        $messages = $events = [];
        if ($thread && ($threadSince === 0 || $threadSince < $ceiling || $before > 0)) {
            $fields = "SELECT m.id,m.direction,m.msg_type,m.body,m.filename,(m.media_id IS NOT NULL) AS has_media,
                m.wa_status,m.error_detail,m.created_at,COALESCE(NULLIF(u.full_name,''),u.username) AS sender
                FROM plg_wa_messages m LEFT JOIN sys_users u ON u.id=m.sender_user_id WHERE m.conversation_id=?";
            if ($threadSince === 0 || $before > 0) {
                $messages = array_reverse($this->rows($fields . ($before > 0 ? ' AND m.id<?' : '') . ' ORDER BY m.id DESC LIMIT 50',
                    $before > 0 ? [$conversation, $before] : [$conversation]));
            } else {
                $messages = $this->rows($fields . ' AND m.revision>? AND m.revision<=? ORDER BY m.id',
                    [$conversation, $threadSince, $ceiling]);
            }
            foreach ($messages as &$message) {
                $detail = (string) $message['error_detail'];
                if ($message['wa_status'] === 'failed' && (str_starts_with($detail, '[unconfirmed] ') || $detail === 'Delivery is unknown. Check before retrying.')) {
                    $message['wa_status'] = 'unconfirmed';
                    $message['error_detail'] = str_starts_with($detail, '[unconfirmed] ') ? substr($detail, 14) : $detail;
                }
            }
            unset($message);
            if (!$before) {
                $events = $this->rows("SELECT e.id,e.event_type,e.note,e.created_at,
                    COALESCE(NULLIF(a.full_name,''),a.username) AS actor,COALESCE(NULLIF(t.full_name,''),t.username) AS target
                    FROM plg_wa_events e LEFT JOIN sys_users a ON a.id=e.actor_user_id LEFT JOIN sys_users t ON t.id=e.target_user_id
                    WHERE e.conversation_id=? AND e.revision>? AND e.revision<=? ORDER BY e.id",
                    [$conversation, $threadSince, $ceiling]);
            }
        }
        if ($thread) {
            $thread = array_intersect_key($thread, array_flip(['id','number_id','label','customer_wa_id','customer_name','status',
                'assigned_user_id','window_open','last_customer_msg_at']));
            $thread['agents'] = $this->agents((int) $thread['number_id']);
        }
        return ['cursor' => $ceiling, 'threads' => $threads, 'thread' => $thread,
            'messages' => $messages, 'events' => $events, 'numbers' => $this->numbers($user)];
    }

    public function ingestBatches(array $batches, bool $notify, bool $chatNotify = false): void
    {
        foreach ($batches as $batch) {
            if (!is_array($batch)) {
                continue;
            }
            $id = $batch['phone_number_id'] ?? '';
            if (!WhatsAppClient::validId($id)) {
                continue;
            }
            $number = $this->row('SELECT * FROM plg_wa_numbers WHERE phone_number_id=? AND enabled=1', [$id]);
            if (!$number || ($number['waba_id'] !== '' && (string) ($batch['waba_id'] ?? '') !== $number['waba_id'])) {
                continue;
            }
            foreach (is_array($batch['messages'] ?? null) ? $batch['messages'] : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['message']) && is_array($item['message'])) {
                    $this->inbound($number, $item['message'], is_string($item['name'] ?? null) ? $item['name'] : '', $notify, $chatNotify);
                } else {
                    $this->inbound($number, $item, '', $notify, $chatNotify);
                }
            }
            foreach (is_array($batch['receipts'] ?? null) ? $batch['receipts'] : [] as $status) {
                if (is_array($status)) {
                    $this->receipt((int) $number['id'], $status);
                }
            }
        }
    }

    public function webhook(array $payload, bool $notify, bool $chatNotify = false): void
    {
        if (!class_exists('WhatsAppWebhook', false)) {
            require_once __DIR__ . '/Webhook.php';
        }
        $this->ingestBatches(WhatsAppWebhook::extractBatches($payload), $notify, $chatNotify);
    }

    public function maintain(int $hours): void
    {
        $stuck = $this->rows("SELECT id,conversation_id FROM plg_wa_messages WHERE wa_status='queued'
            AND created_at<UTC_TIMESTAMP()-INTERVAL 90 SECOND LIMIT 30");
        foreach ($stuck as $item) {
            $this->transaction(function () use ($item): void {
                $this->row('SELECT id FROM plg_wa_conversations WHERE id=? FOR UPDATE', [$item['conversation_id']]);
                $rev = $this->revision();
                if ($this->query("UPDATE plg_wa_messages SET wa_status='failed',error_detail='[unconfirmed] Delivery is unknown. Check before retrying.',revision=?
                    WHERE id=? AND wa_status='queued'", [$rev, $item['id']])->rowCount()) {
                    $this->query('UPDATE plg_wa_conversations SET revision=? WHERE id=?', [$rev, $item['conversation_id']]);
                }
            });
        }
        if ($hours > 0) {
            $stale = $this->rows("SELECT id FROM plg_wa_conversations WHERE status='assigned'
                AND GREATEST(claimed_at,COALESCE(last_message_at,claimed_at))<UTC_TIMESTAMP()-INTERVAL ? HOUR LIMIT 30", [$hours]);
            foreach ($stale as $row) {
                $id = (int) $row['id'];
                $this->transaction(function () use ($id, $hours): void {
                    $current = $this->row("SELECT id FROM plg_wa_conversations WHERE id=? AND status='assigned'
                        AND GREATEST(claimed_at,COALESCE(last_message_at,claimed_at))<UTC_TIMESTAMP()-INTERVAL ? HOUR FOR UPDATE", [$id, $hours]);
                    if ($current && !$this->pending($id)) {
                        $this->assign($id, null, null, 'released', 'Inactive conversation', $this->revision());
                    }
                });
            }
        }
        $this->query('DELETE FROM plg_wa_receipts WHERE created_at<UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 100');
    }

    public function takeNotice(): ?array
    {
        return $this->transaction(function (): ?array {
            $notice = $this->row("SELECT q.conversation_id,q.user_id,c.status,c.assigned_user_id,n.enabled,a.user_id AS allowed,u.email,
                n.label FROM plg_wa_notices q JOIN plg_wa_conversations c ON c.id=q.conversation_id
                JOIN plg_wa_numbers n ON n.id=c.number_id LEFT JOIN plg_wa_access a ON a.number_id=n.id AND a.user_id=q.user_id
                LEFT JOIN sys_users u ON u.id=q.user_id AND u.is_active=1" . $this->deviceFilter('u.') . "
                WHERE q.sent_at IS NULL ORDER BY q.queued_at LIMIT 1 FOR UPDATE");
            if (!$notice) {
                return null;
            }
            $this->query('UPDATE plg_wa_notices SET sent_at=UTC_TIMESTAMP() WHERE conversation_id=? AND user_id=?',
                [$notice['conversation_id'], $notice['user_id']]);
            return !empty($notice['enabled']) && !empty($notice['allowed']) && filter_var($notice['email'], FILTER_VALIDATE_EMAIL)
                && ($notice['status'] === 'unassigned'
                    || $notice['status'] === 'assigned' && (int) $notice['assigned_user_id'] === (int) $notice['user_id']) ? $notice : null;
        });
    }
}
