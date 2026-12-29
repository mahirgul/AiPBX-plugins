<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings, array $user): array {
    $inbox = new WhatsAppInbox(getDB());
    $userId = (int) $user['id'];
    $id = (int) ($_POST['conversation'] ?? 0);
    $action = $_POST['wa_action'] ?? '';
    $client = new WhatsAppClient($settings);
    header('Cache-Control: no-store');
    // Release the PHP session before the network call or another tab’s poll stalls.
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
        if ($action === 'contact' && (string) ($settings['phonebook_match'] ?? '0') === '1') {
            $thread = $inbox->poll($userId, PHP_INT_MAX, $id, PHP_INT_MAX)['thread'];
            if (!$thread) {
                throw new WhatsAppError('Conversation not found.');
            }
            $service = dirname((string) (new ReflectionClass('PluginManager'))->getFileName(), 2) . '/services/PhonebookService.php';
            if (!class_exists('PhonebookService') && is_file($service)) {
                require_once $service;
            }
            $contact = class_exists('PhonebookService') ? PhonebookService::findByNumber('+' . $thread['customer_wa_id']) : null;
            return ['json' => ['success' => true, 'name' => (string) ($contact['display_name'] ?? ''),
                'calls' => hasModulePermission('cdr_reports.php', 'access') ? '/cdr-reports?search=' . rawurlencode($thread['customer_wa_id']) : '']];
        }
        if ($action === 'templates') {
            return ['json' => ['success' => true, 'templates' => $inbox->templates($userId, (int) ($_POST['number_id'] ?? 0))]];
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
        if (in_array($action, ['claim','transfer','release','close'], true)) {
            if ($isViewerOnly($user)) {
                http_response_code(403);
                return ['json' => ['success' => false, 'error' => 'Read-only accounts cannot modify conversations.']];
            }
            $inbox->change($userId, $id, $action, (int) ($_POST['target'] ?? 0),
                WhatsAppInbox::string($_POST['note'] ?? ''),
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
        throw new WhatsAppError('Unknown WhatsApp action.');
    } catch (WhatsAppConflict $error) {
        http_response_code(409);
        return ['json' => ['success' => false, 'error' => $error->getMessage()]];
    } catch (WhatsAppError $error) {
        http_response_code(400);
        return ['json' => ['success' => false, 'error' => $error->getMessage(), 'unconfirmed' => $error instanceof WhatsAppUnconfirmed]];
    } catch (Throwable $error) {
        error_log('whatsapp agent action failed (' . get_class($error) . ')');
        http_response_code(500);
        return ['json' => ['success' => false, 'error' => 'The WhatsApp action could not be completed.']];
    }
};
