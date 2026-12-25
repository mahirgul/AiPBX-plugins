<?php
declare(strict_types=1);

/**
 * Admin actions on /plugins/ai-engineer: hand the phones over, take them back,
 * mark notices read, add a test notice, save or upload the handover documents
 * (brief, systems map, engineer notes), start onboarding, add a log entry, and
 * fetch or remove the local Asterisk reference docs.
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['ai_action'])) {
        return [];
    }
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCSRFToken($csrf)) {
        return ['error' => 'Invalid security token.'];
    }
    $action = (string) $_POST['ai_action'];
    try {
        if ($action === 'handoff') {
            $change = \AiEngineerHandoff::handOff();
            return ['message' => sprintf('Phones handed from %s to %s (%s).', $change['from'], $change['to'], $change['reason'])];
        }
        if ($action === 'take_back') {
            $change = \AiEngineerHandoff::takeBack();
            return ['message' => sprintf('Phones handed from %s to %s (%s).', $change['from'], $change['to'], $change['reason'])];
        }
        if ($action === 'mark_read') {
            \AiEngineer::markAllRead();
            return ['message' => 'All notices are marked as read.'];
        }
        if ($action === 'test_notice') {
            $res = \AiEngineer::notify('info', 'Test notice', 'This is a test notice from the AI engineer. No health check failed.', 'test:' . time());
            if (!empty($res['skipped'])) {
                return ['error' => 'Enable the AI engineers first to add a test notice.'];
            }
            return ['message' => 'Test notice added.'];
        }
        if ($action === 'clear_chat') {
            \AiEngineer::clearHistory();
            return ['message' => 'This session conversation is cleared.'];
        }
        if ($action === 'save_doc') {
            $doc = (string) ($_POST['doc'] ?? '');
            \AiEngineerKnowledge::save($doc, (string) ($_POST['doc_text'] ?? ''), 'pasted');
            return ['message' => $doc === 'agents' ? 'Engineer notes saved.' : 'Handover document saved.'];
        }
        if ($action === 'upload_doc') {
            $doc = (string) ($_POST['doc'] ?? '');
            $file = is_array($_FILES['doc_file'] ?? null) ? $_FILES['doc_file'] : [];
            \AiEngineerKnowledge::saveUpload($doc, $file);
            return ['message' => 'Handover document uploaded.'];
        }
        if ($action === 'delete_doc') {
            $doc = (string) ($_POST['doc'] ?? '');
            \AiEngineerKnowledge::remove($doc);
            return ['message' => 'Document removed.'];
        }
        if ($action === 'add_note') {
            $title = trim((string) ($_POST['note_title'] ?? ''));
            $body = trim((string) ($_POST['note_body'] ?? ''));
            if ($title === '' && $body === '') {
                return ['error' => 'Add a title or a detail for the log entry.'];
            }
            \AiEngineerKnowledge::append($title !== '' ? $title : 'Note', $body !== '' ? [$body] : []);
            return ['message' => 'Log entry added.'];
        }
        if ($action === 'start_onboarding' || $action === 'continue_onboarding') {
            $prompt = \AiEngineerOnboarding::start();
            $hist = \AiEngineer::history();
            $last = $hist === [] ? null : $hist[array_key_last($hist)];
            if ($last === null || ($last['content'] ?? '') !== $prompt) {
                \AiEngineer::appendAssistantMessage($prompt);
            }
            return ['message' => 'Onboarding is ready. Open the chat page to answer the questions.'];
        }
        if ($action === 'sync_docs') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $res = \AiEngineerAsteriskDocs::sync();
            $msg = sprintf('Asterisk docs cached: %d saved, %d kept.', $res['saved'], $res['kept']);
            if ($res['failed'] !== []) {
                $msg .= ' Failed: ' . implode(', ', $res['failed']) . '.';
            }
            return ['message' => $msg];
        }
        if ($action === 'remove_docs') {
            \AiEngineerAsteriskDocs::remove();
            return ['message' => 'Cached Asterisk docs removed.'];
        }
        if ($action === 'apply_change') {
            $res = \AiEngineerChanges::apply((string) ($_POST['change_id'] ?? ''));
            if (empty($res['success'])) {
                return ['error' => (string) ($res['error'] ?? 'The change was not applied.')];
            }
            return ['message' => (string) ($res['message'] ?? 'Change applied.')];
        }
        if ($action === 'discard_change') {
            $res = \AiEngineerChanges::discard((string) ($_POST['change_id'] ?? ''));
            if (empty($res['success'])) {
                return ['error' => (string) ($res['error'] ?? 'The change was not discarded.')];
            }
            return ['message' => (string) ($res['message'] ?? 'Change discarded.')];
        }
        if ($action === 'undo_change') {
            $res = \AiEngineerChanges::undo((string) ($_POST['change_id'] ?? ''));
            if (empty($res['success'])) {
                return ['error' => (string) ($res['error'] ?? 'The change was not undone.')];
            }
            return ['message' => (string) ($res['message'] ?? 'Change undone.')];
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    return [];
};
