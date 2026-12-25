<?php
/**
 * Messages page forms (the core has checked CSRF): send a message, and "poll" for the page's script
 * to see whether something new arrived.
 */
require_once dirname(__DIR__) . '/lib/Sms.php';

return static function (string $slug, array $settings, array $user): array {
    $numbers = [];
    foreach (Sms::numbersFor($user) as $n) {
        $numbers[(int) $n['id']] = $n;
    }
    $action = (string) ($_POST['sms_action'] ?? '');
    if ($action === 'poll') {
        return ['json' => ['last' => Sms::lastId(array_keys($numbers))]];
    }
    if ($action === 'media') {
        $media = Sms::mediaForUser((int) ($_POST['media_id'] ?? 0), array_keys($numbers));
        if ($media === null) {
            http_response_code(404);
            return ['error' => 'Attachment not found.'];
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $media['name'] ?: 'attachment') . '"');
        echo (string) $media['data'];
        exit;
    }
    $roles = function_exists('userRoles') ? userRoles() : [(string) ($user['role'] ?? '')];
    $isViewerOnly = in_array('read_only_admin', $roles, true) && !in_array('admin', $roles, true);
    $number = $numbers[(int) ($_POST['number_id'] ?? 0)] ?? null;
    if (!in_array($action, ['send', 'contact', 'mark_read'], true)) {
        return [];
    }
    if ($isViewerOnly) {
        http_response_code(403);
        return ['error' => 'Read-only accounts cannot modify or send SMS messages.'];
    }
    if ($number === null) {
        return ['error' => 'This number is not yours.'];
    }
    if ($action === 'mark_read') {
        $peer = SmsProvider::e164((string) ($_POST['peer'] ?? ''));
        if ($peer !== '') {
            Sms::markThreadRead((int) $number['id'], $peer);
        }
        return ['json' => ['ok' => true]];
    }
    if ($action === 'contact') {
        try {
            Sms::saveContact((int) $number['id'], (string) ($_POST['peer'] ?? ''), (string) ($_POST['name'] ?? ''));
            return ['message' => 'Name saved.'];
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('sms plugin contact save failed: ' . $e->getMessage());
            return ['error' => 'Could not save contact name.'];
        }
    }
    $files = [];
    $up = $_FILES['media'] ?? null;
    foreach (is_array($up['name'] ?? null) ? array_keys($up['name']) : [] as $i) {
        if ((int) $up['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ((int) $up['error'][$i] !== UPLOAD_ERR_OK) {
            return ['error' => 'A picture could not be uploaded (larger than the server allows?).'];
        }
        $files[] = ['name' => $up['name'][$i], 'tmp_name' => $up['tmp_name'][$i], 'size' => $up['size'][$i]];
    }
    try {
        Sms::send($number, (string) ($_POST['peer'] ?? ''), (string) ($_POST['text'] ?? ''), $files, (int) $user['id'], $settings);
        return ['message' => 'Sent.'];
    } catch (\InvalidArgumentException | SmsDeliveryUnconfirmed $e) {
        return ['error' => $e->getMessage()];
    } catch (\Throwable $e) {
        error_log('sms plugin send failed: ' . $e->getMessage());
        return ['error' => 'Could not send message.'];
    }
};
