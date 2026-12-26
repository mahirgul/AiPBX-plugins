<?php

declare(strict_types=1);

/**
 * /apps/helpdesk-bridge forms (the core has checked CSRF): open a ticket as the signed-in user,
 * or update the state of one of their own tickets. for=colleague opens it for the colleague of the
 * chat message or call, checked again here from the reference (HelpdeskRequester), never from the
 * form: when they cannot be confirmed the ticket is refused. With format=json the answer is JSON, for
 * scripts such as a chat "Open ticket" action.
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';
require_once dirname(__DIR__) . '/lib/HelpdeskRequester.php';

return static function (string $slug, array $settings, array $user): array {
    $action = (string) ($_POST['hb_action'] ?? '');
    if (!in_array($action, ['open', 'refresh'], true)) {
        return [];
    }
    $lang = function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en';
    $w = (require dirname(__DIR__) . '/lib/i18n.php')($lang);
    $json = ($_POST['format'] ?? '') === 'json';
    $uid = (int) ($user['id'] ?? 0);
    try {
        if ($action === 'refresh') {
            $t = HelpdeskBridge::refresh($uid, (string) ($_POST['key'] ?? ''), $settings);
            return $json ? ['json' => ['success' => true, 'ticket' => $t]] : [];
        }
        if (strtolower(trim((string) ($user['role'] ?? ''))) === 'read_only_admin') {
            throw new RuntimeException('Read-only accounts cannot open tickets.');
        }
        $source = (string) ($_POST['source'] ?? 'manual');
        $reference = (string) ($_POST['reference'] ?? '');
        $description = (string) ($_POST['description'] ?? '');
        $for = null;
        if (($_POST['for'] ?? '') === 'colleague') {
            $for = function_exists('getDB') ? HelpdeskRequester::colleague(getDB(), $user, $source, $reference,
                (string) ($_POST['number'] ?? '')) : null;
            if ($for === null) {
                throw new RuntimeException('The colleague could not be confirmed: open the ticket for yourself, or start again from the message or the call.');
            }
            // The helpdesk sees the colleague as requester; this line says who wrote the ticket.
            $description = HelpdeskRequester::withOpenerLine($description, $w['opened_for_line'], $user, $for);
        }
        $res = HelpdeskBridge::open($user, [
            'title' => (string) ($_POST['title'] ?? ''),
            'description' => $description,
            'priority' => (string) ($_POST['priority'] ?? 'normal'),
            'source' => $source,
            'reference' => $reference,
        ], $settings, null, $for);
        $text = sprintf($res['existing'] ? $w['existing'] : $w['created'], (string) $res['ticket']['number']);
        return $json
            ? ['json' => ['success' => true, 'existing' => $res['existing'], 'message' => $text, 'ticket' => $res['ticket']]]
            : ['message' => $text];
    } catch (Throwable $e) {
        $msg = mb_substr((require dirname(__DIR__) . '/lib/messages.php')($lang)($e->getMessage()), 0, 300);
        return $json ? ['json' => ['success' => false, 'error' => $msg]] : ['error' => $msg];
    }
};
