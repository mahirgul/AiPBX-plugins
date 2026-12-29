<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings, array $user): array {
    $inbox = new TelegramInbox(getDB());
    $userId = (int) $user['id'];
    $id = (int) ($_POST['thread'] ?? 0);
    $action = $_POST['tg_action'] ?? '';
    $token = (string) ($settings['bot_token'] ?? '');
    header('Cache-Control: no-store');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $isViewerOnly = static function (array $u): bool {
        $roles = function_exists('userRoles') ? userRoles() : [(string) ($u['role'] ?? '')];
        return in_array('read_only_admin', $roles, true) && !in_array('admin', $roles, true);
    };
    try {
        $bot = $inbox->activeBot($token, (string) ($settings['webhook_secret'] ?? ''));
        if (!$bot) {
            throw new TelegramError('Ask an administrator to register the Telegram webhook.');
        }
        if ($action === 'poll') {
            $since = max(0, (int) ($_POST['since'] ?? 0));
            $data = $inbox->poll($bot['id'], $userId, $since, $id,
                max(0, (int) ($_POST['thread_since'] ?? 0)), max(0, (int) ($_POST['before'] ?? 0)));
            if ($data['thread'] && (int) $data['thread']['owner_id'] === $userId) {
                $data['agents'] = $inbox->users(true);
            }
            return ['json' => ['success' => true, 'bot' => $bot['id']] + $data];
        }
        if (in_array($action, ['claim','transfer','release','resolve'], true)) {
            if ($isViewerOnly($user)) {
                http_response_code(403);
                return ['json' => ['success' => false, 'error' => 'Read-only accounts cannot modify threads.']];
            }
            $note = $_POST['note'] ?? '';
            if (!is_string($note)) {
                throw new TelegramError('Enter a valid team note.');
            }
            $inbox->change($bot['id'], $userId, $id, $action, (int) ($_POST['target'] ?? 0), $note,
                (string) ($settings['email_notify'] ?? '0') === '1',
                (string) ($settings['chat_notices'] ?? '1') === '1');
            return ['json' => ['success' => true]];
        }
        $client = new TelegramClient($token);
        if ($action === 'attachment') {
            $file = $inbox->attachment($bot['id'], $userId, (int) ($_POST['message'] ?? 0), $client);
            header('Content-Type: ' . $file['mime']);
            header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            echo $file['data'];
            exit;
        }
        if ($action === 'send') {
            if ($isViewerOnly($user)) {
                http_response_code(403);
                return ['json' => ['success' => false, 'error' => 'Read-only accounts cannot send messages.']];
            }
            $nonce = $_POST['request_id'] ?? '';
            $text = $_POST['text'] ?? '';
            if (!is_string($nonce) || !is_string($text)) {
                throw new TelegramError('Enter a valid message.');
            }
            $upload = null;
            $file = $_FILES['attachment'] ?? null;
            if ($file && ($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE) {
                $path = $file['tmp_name'] ?? null;
                if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
                    || (int) ($file['size'] ?? 0) > TelegramClient::MAX_FILE) {
                    throw new TelegramError('Select a supported attachment up to 10 MB.');
                }
                $data = file_get_contents($path, false, null, 0, TelegramClient::MAX_FILE + 1);
                if (!is_string($data)) {
                    throw new TelegramError('The upload could not be read.');
                }
                $upload = TelegramClient::inspect($data, (string) ($file['name'] ?? '')) + ['data' => $data, 'path' => $path];
            }
            $inbox->send($bot['id'], $userId, $id, $nonce, trim($text), $upload, $client);
            return ['json' => ['success' => true]];
        }
        throw new TelegramError('Unknown Telegram action.');
    } catch (TelegramError $error) {
        http_response_code($error instanceof TelegramConflict ? 409 : 400);
        return ['json' => ['success' => false, 'error' => $error->getMessage(), 'unconfirmed' => $error instanceof TelegramUnconfirmed]];
    } catch (Throwable $error) {
        error_log('telegram agent action failed (' . get_class($error) . ')');
        http_response_code(500);
        return ['json' => ['success' => false, 'error' => 'The Telegram action could not be completed.']];
    }
};
