<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings): array {
    $action = $_POST['wa_admin'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $action === '') {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }
    $inbox = new WhatsAppInbox(getDB());
    try {
        $id = (int) ($_POST['wa_number'] ?? 0);
        if ($action === 'save_number') {
            $inbox->saveNumber($id, $_POST);
            return ['message' => 'WhatsApp inbox saved.'];
        }
        $number = $inbox->number($id);
        if (!$number) {
            return ['error' => 'Save a WhatsApp inbox first.'];
        }
        $client = new WhatsAppClient($settings);
        if ($action === 'test_token') {
            $response = $client->test($number['phone_number_id']);
            return ['message' => 'Meta accepted the token for ' . (string) ($response['display_phone_number'] ?? $number['display_number']) . '.'];
        }
        if ($action === 'refresh_templates') {
            return ['message' => 'Approved templates imported: ' . $inbox->refreshTemplates($number, $client)];
        }
    } catch (WhatsAppError | WhatsAppConflict $error) {
        return ['error' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log('whatsapp admin action failed (' . get_class($error) . ')');
        return ['error' => 'Could not save the inbox. Check for duplicate phone number IDs.'];
    }
    return [];
};
