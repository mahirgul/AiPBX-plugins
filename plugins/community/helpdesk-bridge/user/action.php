<?php

declare(strict_types=1);

/**
 * /apps/helpdesk-bridge forms (the core has checked CSRF): open a ticket as the signed-in user,
 * or update the state of one of their own tickets. With format=json the answer is JSON, for
 * scripts such as a chat "Open ticket" action.
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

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
        $res = HelpdeskBridge::open($user, [
            'title' => (string) ($_POST['title'] ?? ''),
            'description' => (string) ($_POST['description'] ?? ''),
            'priority' => (string) ($_POST['priority'] ?? 'normal'),
            'source' => (string) ($_POST['source'] ?? 'manual'),
            'reference' => (string) ($_POST['reference'] ?? ''),
        ], $settings);
        $text = sprintf($res['existing'] ? $w['existing'] : $w['created'], (string) $res['ticket']['number']);
        return $json
            ? ['json' => ['success' => true, 'existing' => $res['existing'], 'message' => $text, 'ticket' => $res['ticket']]]
            : ['message' => $text];
    } catch (Throwable $e) {
        $msg = mb_substr((require dirname(__DIR__) . '/lib/messages.php')($lang)($e->getMessage()), 0, 300);
        return $json ? ['json' => ['success' => false, 'error' => $msg]] : ['error' => $msg];
    }
};
