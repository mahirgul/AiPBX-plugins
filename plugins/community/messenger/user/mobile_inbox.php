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
    $inbox = new MessengerInbox(getDB());
    $userId = (int) ($user['id'] ?? 0);
    $client = new MessengerClient($settings);

    try {
        if ($op === 'meta') {
            $accounts = [];
            foreach ($inbox->pages($userId) as $p) {
                $accounts[] = [
                    'id'      => (string) $p['id'],
                    'label'   => (string) ($p['label'] ?: ($p['page_name'] ?? 'Page')),
                    'address' => (string) ($p['page_name'] ?? ''),
                ];
            }
            return [
                'label'        => 'Messenger',
                'icon'         => 'messenger',
                'color'        => '#0084FF',
                'capabilities' => ['attachments', 'claim', 'transfer', 'release', 'close'],
                'accounts'     => $accounts,
            ];
        }

        if ($op === 'list') {
            $poll = $inbox->poll($userId, 0, 0, 0);
            $pageLabels = [];
            foreach ($poll['pages'] ?? [] as $p) {
                $pageLabels[(int) $p['id']] = (string) ($p['label'] ?: ($p['page_name'] ?? ''));
            }
            $threads = [];
            foreach ($poll['threads'] ?? [] as $t) {
                $peerId = (string) ($t['customer_psid'] ?? '');
                $threads[] = [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) ($t['page_row_id'] ?? ''),
                    'account_label'    => $pageLabels[(int) ($t['page_row_id'] ?? 0)] ?? '',
                    'peer_id'          => $peerId,
                    'peer_name'        => (string) ($t['customer_name'] ?: ('Messenger ' . substr($peerId, -6))),
                    'status'           => (string) ($t['status'] ?? 'unassigned'),
                    'assigned_user_id' => $t['assigned_user_id'] ?? null,
                    'last_message_at'  => (string) ($t['last_message_at'] ?? ''),
                    'last_preview'     => (string) ($t['last_preview'] ?? ''),
                    'unread_count'     => (int) ($t['unread_count'] ?? 0),
                    'window_open'      => true,
                ];
            }
            return ['threads' => $threads];
        }

        if ($op === 'thread') {
            $id = (int) ($params['thread_id'] ?? 0);
            $before = max(0, (int) ($params['before'] ?? 0));
            $poll = $inbox->poll($userId, PHP_INT_MAX, $id, 0, $before);
            $t = $poll['thread'] ?? null;
            if (!is_array($t)) {
                return ['_http_status' => 404, 'success' => false, 'error' => 'Conversation not found.'];
            }
            $peerId = (string) ($t['customer_psid'] ?? '');
            $messages = [];
            foreach ($poll['messages'] ?? [] as $m) {
                $hasMedia = !empty($m['has_media']);
                $messages[] = [
                    'id'           => (string) $m['id'],
                    'direction'    => (string) ($m['direction'] ?? 'in'),
                    'sender'       => (string) ($m['sender'] ?? ''),
                    'msg_type'     => (string) ($m['msg_type'] ?? 'text'),
                    'body'         => (string) ($m['body'] ?? ''),
                    'filename'     => (string) ($m['filename'] ?? ''),
                    'has_media'    => $hasMedia,
                    'media_id'     => $hasMedia ? (string) $m['id'] : '',
                    'status'       => (string) ($m['msg_status'] ?? 'sent'),
                    'error_detail' => (string) ($m['error_detail'] ?? ''),
                    'created_at'   => (string) ($m['created_at'] ?? ''),
                ];
            }
            $events = [];
            foreach ($poll['events'] ?? [] as $e) {
                $events[] = [
                    'id'         => (string) $e['id'],
                    'event_type' => (string) ($e['event_type'] ?? ''),
                    'actor'      => (string) ($e['actor'] ?? ''),
                    'target'     => (string) ($e['target'] ?? ''),
                    'note'       => (string) ($e['note'] ?? ''),
                    'created_at' => (string) ($e['created_at'] ?? ''),
                ];
            }
            $agents = [];
            foreach ($t['agents'] ?? [] as $ag) {
                $agents[] = ['id' => (int) ($ag['id'] ?? 0), 'name' => (string) ($ag['name'] ?? '')];
            }
            return [
                'thread' => [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) ($t['page_row_id'] ?? ''),
                    'account_label'    => (string) ($t['label'] ?: ($t['page_name'] ?? '')),
                    'peer_id'          => $peerId,
                    'peer_name'        => (string) ($t['customer_name'] ?: ('Messenger ' . substr($peerId, -6))),
                    'status'           => (string) ($t['status'] ?? 'unassigned'),
                    'assigned_user_id' => $t['assigned_user_id'] ?? null,
                    'last_message_at'  => (string) ($t['last_customer_msg_at'] ?? ''),
                    'last_preview'     => '',
                    'unread_count'     => 0,
                    'window_open'      => !empty($t['window_open']),
                    'agents'           => $agents,
                ],
                'messages' => $messages,
                'events'   => $events,
            ];
        }

        if ($op === 'templates') {
            return ['templates' => []];
        }

        if ($op === 'attachment') {
            $file = $inbox->attachment($userId, (int) ($params['media_id'] ?? 0), $client);
            return ['binary' => $file];
        }

        if ($op === 'action') {
            if ($isReadOnly) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'Read-only accounts cannot modify conversations.'];
            }
            $action = (string) ($params['action'] ?? '');
            if (!in_array($action, ['claim', 'transfer', 'release', 'close'], true)) {
                throw new MessengerError('Unknown Messenger action.');
            }
            $inbox->change(
                $userId,
                (int) ($params['thread_id'] ?? 0),
                $action,
                (int) ($params['target'] ?? 0),
                MessengerInbox::string($params['note'] ?? ''),
                (string) ($settings['email_notify'] ?? '0') === '1',
                (string) ($settings['chat_notices'] ?? '1') === '1'
            );
            return ['success' => true];
        }

        if ($op === 'send') {
            if ($isReadOnly) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'Read-only accounts cannot send messages.'];
            }
            $reqId = (string) ($params['request_id'] ?? '');
            if (!preg_match('/^[0-9a-f]{32}$/D', $reqId)) {
                $reqId = bin2hex(random_bytes(16));
            }
            $hasUpload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $input = [
                'request_id' => $reqId,
                'type'       => $hasUpload ? 'media' : 'text',
                'text'       => (string) ($params['text'] ?? ''),
            ];
            $convId = $inbox->send($userId, (int) ($params['thread_id'] ?? 0), $input, $hasUpload ? $upload : null, $client);
            return ['success' => true, 'thread_id' => (string) $convId];
        }

        return ['_http_status' => 400, 'success' => false, 'error' => 'Unknown operation.'];
    } catch (MessengerConflict $e) {
        return ['_http_status' => 409, 'success' => false, 'error' => $e->getMessage()];
    } catch (MessengerError $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage(), 'unconfirmed' => $e instanceof MessengerUnconfirmed];
    }
};
