<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings): array {
    $action = $_POST['msg_admin'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $action === '') {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }
    $inbox = new MessengerInbox(getDB());
    try {
        $id = (int) ($_POST['msg_page'] ?? 0);
        if ($action === 'save_page') {
            $inbox->savePage($id, $_POST);
            return ['message' => 'Messenger page saved.'];
        }
        $page = $inbox->page($id);
        if (!$page) {
            return ['error' => 'Save a Messenger page first.'];
        }
        $client = new MessengerClient($settings);
        if ($action === 'test_token') {
            $response = $client->test($page['page_id']);
            return ['message' => 'Meta accepted the token for ' . (string) ($response['name'] ?? $page['page_id']) . '.'];
        }
    } catch (MessengerError | MessengerConflict $error) {
        return ['error' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log('messenger admin action failed (' . get_class($error) . ')');
        return ['error' => 'Could not save the page. Check for duplicate Page IDs.'];
    }
    return [];
};
