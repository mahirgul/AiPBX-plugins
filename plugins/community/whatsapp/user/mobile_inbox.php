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
    $inbox = new WhatsAppInbox(getDB());
    $userId = (int) ($user['id'] ?? 0);
    $client = new WhatsAppClient($settings);

    try {
        if ($op === 'meta') {
            $accounts = [];
            foreach ($inbox->numbers($userId) as $n) {
                $accounts[] = [
                    'id'      => (string) $n['id'],
                    'label'   => (string) ($n['label'] ?: $n['display_number']),
                    'address' => (string) ($n['display_number'] ?? ''),
                ];
            }
            return [
                'label'        => 'WhatsApp',
                'icon'         => 'whatsapp',
                'color'        => '#25D366',
                'capabilities' => ['attachments', 'templates', 'new_conversation', 'claim', 'transfer', 'release', 'close'],
                'accounts'     => $accounts,
            ];
        }

        if ($op === 'list') {
            $poll = $inbox->poll($userId, 0, 0, 0);
            $numLabels = [];
            foreach ($poll['numbers'] ?? [] as $n) {
                $numLabels[(int) $n['id']] = (string) ($n['label'] ?: $n['display_number']);
            }
            $threads = [];
            foreach ($poll['threads'] ?? [] as $t) {
                $peer = '+' . ltrim((string) ($t['customer_wa_id'] ?? ''), '+');
                $threads[] = [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) ($t['number_id'] ?? ''),
                    'account_label'    => $numLabels[(int) ($t['number_id'] ?? 0)] ?? '',
                    'peer_id'          => $peer,
                    'peer_name'        => (string) ($t['customer_name'] ?: $peer),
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
            $peer = '+' . ltrim((string) ($t['customer_wa_id'] ?? ''), '+');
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
                    'status'       => (string) ($m['wa_status'] ?? 'sent'),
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
                    'account_id'       => (string) ($t['number_id'] ?? ''),
                    'account_label'    => (string) ($t['label'] ?? ''),
                    'peer_id'          => $peer,
                    'peer_name'        => (string) ($t['customer_name'] ?: $peer),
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
            $accountId = (int) ($params['account_id'] ?? 0);
            return ['templates' => $inbox->templates($userId, $accountId)];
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
                throw new WhatsAppError('Unknown WhatsApp action.');
            }
            $inbox->change(
                $userId,
                (int) ($params['thread_id'] ?? 0),
                $action,
                (int) ($params['target'] ?? 0),
                WhatsAppInbox::string($params['note'] ?? ''),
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
            $template = trim((string) ($params['template'] ?? ''));
            $hasUpload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $type = $template !== '' ? 'template' : ($hasUpload ? 'media' : 'text');
            $vars = $params['variables'] ?? [];
            if (is_string($vars) && $vars !== '') {
                $decoded = json_decode($vars, true);
                $vars = is_array($decoded) ? $decoded : [];
            }
            $input = [
                'request_id' => $reqId,
                'type'       => $type,
                'text'       => (string) ($params['text'] ?? ''),
                'number_id'  => (int) ($params['account_id'] ?? 0),
                'peer'       => (string) ($params['peer'] ?? ''),
                'template'   => $template,
                'language'   => (string) ($params['language'] ?? ''),
                'variables'  => is_array($vars) ? $vars : [],
                'consent'    => (string) ($params['consent'] ?? '1'),
            ];
            $convId = $inbox->send($userId, (int) ($params['thread_id'] ?? 0), $input, $hasUpload ? $upload : null, $client);
            return ['success' => true, 'thread_id' => (string) $convId];
        }

        return ['_http_status' => 400, 'success' => false, 'error' => 'Unknown operation.'];
    } catch (WhatsAppConflict $e) {
        return ['_http_status' => 409, 'success' => false, 'error' => $e->getMessage()];
    } catch (WhatsAppError $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage(), 'unconfirmed' => $e instanceof WhatsAppUnconfirmed];
    }
};
