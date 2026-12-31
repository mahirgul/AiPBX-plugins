<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (
    string $slug,
    array $settings,
    array $user,
    string $op,
    array $params,
    ?array $upload,
    bool $isReadOnly
): array {
    $inbox = new TelegramInbox(getDB());
    $userId = (int) ($user['id'] ?? 0);
    $token = (string) ($settings['bot_token'] ?? '');

    try {
        $bot = $inbox->activeBot($token, (string) ($settings['webhook_secret'] ?? ''));
        if (!$bot) {
            if ($op === 'meta') {
                return ['label' => 'Telegram', 'icon' => 'telegram', 'color' => '#0088CC', 'capabilities' => [], 'accounts' => []];
            }
            if ($op === 'list') {
                return ['threads' => []];
            }
            throw new TelegramError('Ask an administrator to register the Telegram webhook.');
        }

        $botLabel = !empty($bot['username']) ? '@' . $bot['username'] : 'Telegram Bot';

        if ($op === 'meta') {
            return [
                'label'        => 'Telegram',
                'icon'         => 'telegram',
                'color'        => '#0088CC',
                'capabilities' => ['attachments', 'claim', 'transfer', 'release', 'close'],
                'accounts'     => [
                    ['id' => (string) $bot['id'], 'label' => $botLabel, 'address' => $botLabel],
                ],
            ];
        }

        if ($op === 'list') {
            $poll = $inbox->poll((string) $bot['id'], $userId, 0, 0, 0);
            $threads = [];
            foreach ($poll['threads'] ?? [] as $t) {
                $status = match ((string) ($t['status'] ?? 'queued')) {
                    'queued'   => 'unassigned',
                    'resolved' => 'closed',
                    default    => 'assigned',
                };
                $uname = trim((string) ($t['username'] ?? ''));
                $peerId = $uname !== '' ? '@' . ltrim($uname, '@') : ('#' . $t['id']);
                $peerName = trim((string) ($t['customer_name'] ?? ''));
                if ($peerName === '') {
                    $peerName = $peerId;
                }
                $threads[] = [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) $bot['id'],
                    'account_label'    => $botLabel,
                    'peer_id'          => $peerId,
                    'peer_name'        => $peerName,
                    'status'           => $status,
                    'assigned_user_id' => $t['owner_id'] ?? null,
                    'last_message_at'  => PluginMobileInboxHelper::utcToLocal((string) ($t['last_activity'] ?? '')),
                    'last_preview'     => (string) ($t['preview'] ?? ''),
                    'unread_count'     => $status === 'unassigned' ? 1 : 0,
                    'window_open'      => true,
                ];
            }
            return ['threads' => $threads];
        }

        if ($op === 'thread') {
            $id = (int) ($params['thread_id'] ?? 0);
            $before = max(0, (int) ($params['before'] ?? 0));
            $poll = $inbox->poll((string) $bot['id'], $userId, PHP_INT_MAX, $id, 0, $before);
            $t = $poll['thread'] ?? null;
            if (!is_array($t)) {
                return ['_http_status' => 404, 'success' => false, 'error' => 'Conversation not found.'];
            }
            $status = match ((string) ($t['status'] ?? 'queued')) {
                'queued'   => 'unassigned',
                'resolved' => 'closed',
                default    => 'assigned',
            };
            $uname = trim((string) ($t['username'] ?? ''));
            $peerId = $uname !== '' ? '@' . ltrim($uname, '@') : ('#' . $t['id']);
            $peerName = trim((string) ($t['customer_name'] ?? '')) ?: $peerId;

            $messages = [];
            foreach ($poll['messages'] ?? [] as $m) {
                $hasMedia = !empty($m['has_file']);
                $messages[] = [
                    'id'           => (string) $m['id'],
                    'direction'    => (string) ($m['direction'] ?? 'in'),
                    'sender'       => (string) ($m['sender'] ?? ''),
                    'msg_type'     => $hasMedia ? 'media' : 'text',
                    'body'         => (string) ($m['body'] ?? ''),
                    'filename'     => (string) ($m['file_name'] ?? ''),
                    'has_media'    => $hasMedia,
                    'media_id'     => $hasMedia ? (string) $m['id'] : '',
                    'status'       => (string) ($m['state'] ?? 'sent'),
                    'error_detail' => (string) ($m['error_message'] ?? ''),
                    'created_at'   => PluginMobileInboxHelper::utcToLocal((string) ($m['created_at'] ?? '')),
                ];
            }
            $events = [];
            foreach ($poll['events'] ?? [] as $e) {
                $evType = (string) ($e['action'] ?? '');
                if ($evType === 'resolved') {
                    $evType = 'closed';
                }
                $events[] = [
                    'id'         => (string) $e['id'],
                    'event_type' => $evType,
                    'actor'      => (string) ($e['actor'] ?? ''),
                    'target'     => (string) ($e['target'] ?? ''),
                    'note'       => (string) ($e['note'] ?? ''),
                    'created_at' => PluginMobileInboxHelper::utcToLocal((string) ($e['created_at'] ?? '')),
                ];
            }
            $agents = [];
            foreach ($inbox->users(true) as $ag) {
                $agents[] = ['id' => (int) ($ag['id'] ?? 0), 'name' => (string) ($ag['name'] ?? '')];
            }
            return [
                'thread' => [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) $bot['id'],
                    'account_label'    => $botLabel,
                    'peer_id'          => $peerId,
                    'peer_name'        => $peerName,
                    'status'           => $status,
                    'assigned_user_id' => $t['owner_id'] ?? null,
                    'last_message_at'  => '',
                    'last_preview'     => '',
                    'unread_count'     => 0,
                    'window_open'      => true,
                    'agents'           => $agents,
                ],
                'messages' => $messages,
                'events'   => $events,
            ];
        }

        if ($op === 'templates') {
            return ['templates' => []];
        }

        $client = new TelegramClient($token);

        if ($op === 'attachment') {
            $file = $inbox->attachment((string) $bot['id'], $userId, (int) ($params['media_id'] ?? 0), $client);
            return ['binary' => $file];
        }

        if ($op === 'action') {
            if ($isReadOnly) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'Read-only accounts cannot modify threads.'];
            }
            $action = (string) ($params['action'] ?? '');
            if ($action === 'close') {
                $action = 'resolve';
            }
            if (!in_array($action, ['claim', 'transfer', 'release', 'resolve'], true)) {
                throw new TelegramError('Unknown Telegram action.');
            }
            $note = TelegramInbox::validNote($params['note'] ?? '');
            $inbox->change(
                (string) $bot['id'],
                $userId,
                (int) ($params['thread_id'] ?? 0),
                $action,
                (int) ($params['target'] ?? 0),
                $note,
                (string) ($settings['email_notify'] ?? '0') === '1',
                (string) ($settings['chat_notices'] ?? '1') === '1'
            );
            return ['success' => true];
        }

        if ($op === 'send') {
            if ($isReadOnly) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'Read-only accounts cannot send messages.'];
            }
            $id = (int) ($params['thread_id'] ?? 0);
            $nonce = (string) ($params['request_id'] ?? '');
            if (!preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
                $nonce = bin2hex(random_bytes(16));
            }
            $text = trim((string) ($params['text'] ?? ''));
            $uploadInfo = null;
            if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $path = $upload['tmp_name'] ?? null;
                if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
                    || (int) ($upload['size'] ?? 0) > TelegramClient::MAX_FILE) {
                    throw new TelegramError('Select a supported attachment up to 10 MB.');
                }
                $data = file_get_contents($path, false, null, 0, TelegramClient::MAX_FILE + 1);
                if (!is_string($data)) {
                    throw new TelegramError('The upload could not be read.');
                }
                $uploadInfo = TelegramClient::inspect($data, (string) ($upload['name'] ?? '')) + ['data' => $data, 'path' => $path];
            }
            $inbox->send((string) $bot['id'], $userId, $id, $nonce, $text, $uploadInfo, $client);
            return ['success' => true, 'thread_id' => (string) $id];
        }

        return ['_http_status' => 400, 'success' => false, 'error' => 'Unknown operation.'];
    } catch (TelegramConflict $e) {
        return ['_http_status' => 409, 'success' => false, 'error' => $e->getMessage()];
    } catch (TelegramError $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage(), 'unconfirmed' => $e instanceof TelegramUnconfirmed];
    }
};
