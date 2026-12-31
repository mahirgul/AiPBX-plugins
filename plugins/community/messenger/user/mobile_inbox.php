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
                    'last_message_at'  => PluginMobileInboxHelper::utcToLocal((string) ($t['last_message_at'] ?? '')),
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
            return [
                'thread' => [
                    'thread_id'        => (string) $t['id'],
                    'account_id'       => (string) ($t['page_row_id'] ?? ''),
                    'account_label'    => (string) ($t['label'] ?: ($t['page_name'] ?? '')),
                    'peer_id'          => $peerId,
                    'peer_name'        => (string) ($t['customer_name'] ?: ('Messenger ' . substr($peerId, -6))),
                    'status'           => (string) ($t['status'] ?? 'unassigned'),
                    'assigned_user_id' => $t['assigned_user_id'] ?? null,
                    'last_message_at'  => PluginMobileInboxHelper::utcToLocal((string) ($t['last_customer_msg_at'] ?? '')),
                    'last_preview'     => '',
                    'unread_count'     => 0,
                    'window_open'      => !empty($t['window_open']),
                    'agents'           => PluginMobileInboxHelper::projectAgents($t['agents'] ?? []),
                ],
                'messages' => PluginMobileInboxHelper::projectMessages($poll['messages'] ?? [], 'msg_status'),
                'events'   => PluginMobileInboxHelper::projectEvents($poll['events'] ?? []),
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
            $reqId = PluginMobileInboxHelper::ensureRequestId($params['request_id'] ?? '');
            $hasUpload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $tag = trim((string) ($params['tag'] ?? ''));
            $input = [
                'request_id' => $reqId,
                'type'       => $hasUpload ? 'media' : ($tag !== '' ? 'tag' : 'text'),
                'text'       => (string) ($params['text'] ?? ''),
                'tag'        => $tag,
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
