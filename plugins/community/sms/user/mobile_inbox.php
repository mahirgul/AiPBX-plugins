<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Sms.php';

return static function (
    string $slug,
    array $settings,
    array $user,
    string $op,
    array $params,
    ?array $upload,
    bool $isReadOnly
): array {
    $userId = (int) ($user['id'] ?? 0);
    $numbers = [];
    foreach (Sms::numbersFor($user) as $n) {
        $numbers[(int) $n['id']] = $n;
    }

    $parseThreadId = static function (string $tid): ?array {
        $pos = strpos($tid, ':');
        if ($pos === false) {
            return null;
        }
        $nid = (int) substr($tid, 0, $pos);
        $rawPeer = trim(substr($tid, $pos + 1));
        // Push deep-links strip '+' from E.164 peers ("1:4512345678"); restore '+' before
        // SmsProvider::e164() so 10-digit international numbers are not misread as US NANP +1.
        if (preg_match('/^[1-9][0-9]{3,15}$/D', $rawPeer) === 1) {
            $rawPeer = '+' . $rawPeer;
        }
        $peer = SmsProvider::e164($rawPeer);
        return ($nid > 0 && $peer !== '') ? [$nid, $peer] : null;
    };

    try {
        if ($op === 'meta') {
            $accounts = [];
            foreach ($numbers as $n) {
                $accounts[] = [
                    'id'      => (string) $n['id'],
                    'label'   => (string) ($n['label'] ?: $n['number']),
                    'address' => (string) ($n['number'] ?? ''),
                ];
            }
            return [
                'label'        => 'SMS',
                'icon'         => 'sms',
                'color'        => '#0EA5A4',
                'capabilities' => ['attachments', 'new_conversation'],
                'accounts'     => $accounts,
            ];
        }

        if ($op === 'list') {
            $contactsByNum = [];
            foreach (array_keys($numbers) as $nid) {
                $contactsByNum[$nid] = Sms::contacts($nid);
            }
            $threads = [];
            foreach (Sms::threads(array_keys($numbers)) as $r) {
                $nid = (int) $r['number_id'];
                $peer = (string) ($r['peer'] ?? '');
                $num = $numbers[$nid] ?? null;
                $threads[] = [
                    'thread_id'        => $nid . ':' . $peer,
                    'account_id'       => (string) $nid,
                    'account_label'    => $num ? (string) ($num['label'] ?: $num['number']) : '',
                    'peer_id'          => $peer,
                    'peer_name'        => (string) ($contactsByNum[$nid][$peer] ?? $peer),
                    'status'           => 'assigned',
                    'assigned_user_id' => $userId,
                    'last_message_at'  => (string) ($r['created_at'] ?? ''),
                    'last_preview'     => (string) ($r['body'] ?? ''),
                    'unread_count'     => (int) ($r['unread'] ?? 0),
                    'window_open'      => true,
                ];
            }
            return ['threads' => $threads];
        }

        if ($op === 'thread') {
            $parsed = $parseThreadId((string) ($params['thread_id'] ?? ''));
            if ($parsed === null || !isset($numbers[$parsed[0]])) {
                return ['_http_status' => 404, 'success' => false, 'error' => 'Conversation not found.'];
            }
            [$nid, $peer] = $parsed;
            $num = $numbers[$nid];
            $contacts = Sms::contacts($nid);
            $rows = Sms::thread($nid, $peer, true);
            $messages = [];
            foreach ($rows as $m) {
                $firstMedia = is_array($m['media'] ?? null) && !empty($m['media']) ? $m['media'][0] : null;
                $hasMedia = is_array($firstMedia);
                $messages[] = [
                    'id'           => (string) $m['id'],
                    'direction'    => (string) ($m['direction'] ?? 'in'),
                    'sender'       => '',
                    'msg_type'     => $hasMedia ? 'media' : 'text',
                    'body'         => (string) ($m['body'] ?? ''),
                    'filename'     => $hasMedia ? (string) ($firstMedia['name'] ?? '') : '',
                    'has_media'    => $hasMedia,
                    'media_id'     => $hasMedia ? (string) ($firstMedia['id'] ?? '') : '',
                    'status'       => (string) ($m['status'] ?? 'sent'),
                    'error_detail' => (string) ($m['error'] ?? ''),
                    'created_at'   => (string) ($m['created_at'] ?? ''),
                ];
            }
            return [
                'thread' => [
                    'thread_id'        => $nid . ':' . $peer,
                    'account_id'       => (string) $nid,
                    'account_label'    => (string) ($num['label'] ?: $num['number']),
                    'peer_id'          => $peer,
                    'peer_name'        => (string) ($contacts[$peer] ?? $peer),
                    'status'           => 'assigned',
                    'assigned_user_id' => $userId,
                    'last_message_at'  => !empty($rows) ? (string) ($rows[count($rows) - 1]['created_at'] ?? '') : '',
                    'last_preview'     => '',
                    'unread_count'     => 0,
                    'window_open'      => true,
                    'agents'           => [],
                ],
                'messages' => $messages,
                'events'   => [],
            ];
        }

        if ($op === 'templates') {
            return ['templates' => []];
        }

        if ($op === 'attachment') {
            $media = Sms::mediaForUser((int) ($params['media_id'] ?? 0), array_keys($numbers));
            if ($media === null) {
                return ['_http_status' => 404, 'success' => false, 'error' => 'Attachment not found.'];
            }
            return [
                'binary' => [
                    'mime' => (string) ($media['content_type'] ?: 'application/octet-stream'),
                    'name' => (string) ($media['name'] ?: 'attachment'),
                    'data' => (string) ($media['data'] ?? ''),
                ],
            ];
        }

        if ($op === 'action') {
            return ['_http_status' => 400, 'success' => false, 'error' => 'Queue actions are not applicable to SMS.'];
        }

        if ($op === 'send') {
            if ($isReadOnly) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'Read-only accounts cannot send SMS messages.'];
            }
            $tid = trim((string) ($params['thread_id'] ?? ''));
            if ($tid !== '') {
                $parsed = $parseThreadId($tid);
                if ($parsed === null) {
                    return ['_http_status' => 400, 'success' => false, 'error' => 'Invalid SMS thread.'];
                }
                [$nid, $peer] = $parsed;
            } else {
                $nid = (int) ($params['account_id'] ?? 0);
                $peer = SmsProvider::e164((string) ($params['peer'] ?? ''));
            }
            $number = $numbers[$nid] ?? null;
            if ($number === null) {
                return ['_http_status' => 403, 'success' => false, 'error' => 'This SMS number is not assigned to you.'];
            }
            $files = [];
            if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if (($upload['error'] ?? null) !== UPLOAD_ERR_OK) {
                    return ['_http_status' => 400, 'success' => false, 'error' => 'Attachment upload failed.'];
                }
                $files[] = [
                    'name'     => (string) ($upload['name'] ?? 'attachment'),
                    'tmp_name' => (string) ($upload['tmp_name'] ?? ''),
                    'size'     => (int) ($upload['size'] ?? 0),
                ];
            }
            Sms::send($number, $peer, (string) ($params['text'] ?? ''), $files, $userId, $settings);
            return ['success' => true, 'thread_id' => $nid . ':' . $peer];
        }

        return ['_http_status' => 400, 'success' => false, 'error' => 'Unknown operation.'];
    } catch (\InvalidArgumentException $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage()];
    } catch (SmsDeliveryUnconfirmed $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage(), 'unconfirmed' => true];
    } catch (\RuntimeException $e) {
        return ['_http_status' => 400, 'success' => false, 'error' => $e->getMessage()];
    }
};
