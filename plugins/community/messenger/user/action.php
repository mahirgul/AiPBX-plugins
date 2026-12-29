<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings, array $user): array {
    $inbox = new MessengerInbox(getDB());
    $userId = (int) $user['id'];
    $id = (int) ($_POST['conversation'] ?? 0);
    $action = $_POST['msg_action'] ?? '';
    $client = new MessengerClient($settings);
    header('Cache-Control: no-store');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $isViewerOnly = static function (array $u): bool {
        $roles = function_exists('userRoles') ? userRoles() : [(string) ($u['role'] ?? '')];
        return in_array('read_only_admin', $roles, true) && !in_array('admin', $roles, true);
    };
    try {
        if ($action === 'poll') {
            $payload = $inbox->poll($userId, max(0, (int) ($_POST['since'] ?? 0)), $id,
                max(0, (int) ($_POST['thread_since'] ?? 0)), max(0, (int) ($_POST['before'] ?? 0)));
            return ['json' => ['success' => true] + $payload];
        }
        if ($action === 'attachment') {
            $file = $inbox->attachment($userId, (int) ($_POST['message'] ?? 0), $client);
            header('Content-Type: ' . $file['mime']);
            header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            echo $file['data'];
            exit;
        }
        if (in_array($action, ['claim', 'transfer', 'release', 'close'], true)) {
            if ($isViewerOnly($user)) {
                http_response_code(403);
                return ['json' => ['success' => false, 'error' => 'Read-only accounts cannot modify conversations.']];
            }
            $inbox->change($userId, $id, $action, (int) ($_POST['target'] ?? 0),
                MessengerInbox::string($_POST['note'] ?? ''),
                (string) ($settings['email_notify'] ?? '0') === '1',
                (string) ($settings['chat_notices'] ?? '1') === '1');
            return ['json' => ['success' => true]];
        }
        if ($action === 'send') {
            if ($isViewerOnly($user)) {
                http_response_code(403);
                return ['json' => ['success' => false, 'error' => 'Read-only accounts cannot send messages.']];
            }
            $thread = $inbox->send($userId, $id, $_POST, $_FILES['attachment'] ?? null, $client);
            return ['json' => ['success' => true, 'conversation' => $thread]];
        }
        throw new MessengerError('Unknown Messenger action.');
    } catch (MessengerConflict $error) {
        http_response_code(409);
        return ['json' => ['success' => false, 'error' => $error->getMessage()]];
    } catch (MessengerError $error) {
        http_response_code(400);
        return ['json' => ['success' => false, 'error' => $error->getMessage(), 'unconfirmed' => $error instanceof MessengerUnconfirmed]];
    } catch (Throwable $error) {
        error_log('messenger agent action failed (' . get_class($error) . ')');
        http_response_code(500);
        return ['json' => ['success' => false, 'error' => 'The Messenger action could not be completed.']];
    }
};
