<?php

declare(strict_types=1);

/**
 * The "Open tickets" card on Call Center → Operator (core hook user_page.operator_summary, AiPBX 1.87+).
 * The signed-in user's tickets that are not closed, newest first, from what the plugin stored:
 * no call to the helpdesk here (the card asks every minute): the worker (worker/tick.php) asks the
 * helpdesk for the open tickets' states in the background, and opening a ticket asks again. The core cuts the texts and builds each link
 * (/apps/helpdesk-bridge?focus=<key>).
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

return static function (string $slug, array $settings, array $user): array {
    $lang = function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en';
    $w = (require dirname(__DIR__) . '/lib/i18n.php')($lang);
    $open = array_values(array_filter(
        HelpdeskBridge::ticketsOf((int) ($user['id'] ?? 0), 500),
        static fn(array $t): bool => empty($t['closed'])
    ));
    // Tickets from before the background check join it once (a KV write, never a helpdesk request).
    HelpdeskBridge::watchUnlisted($open);
    $items = [];
    foreach (array_slice($open, 0, 10) as $t) {
        $state = (string) ($t['state'] ?? '');
        $items[] = [
            'title' => '#' . (string) ($t['number'] ?? '') . ' ' . (string) ($t['title'] ?? ''),
            'subtitle' => ($w['st_' . strtolower($state)] ?? $state) . ' · ' . date('Y-m-d H:i', (int) ($t['created_at'] ?? 0)),
            'badge' => $w['src_' . (string) ($t['source'] ?? 'manual')] ?? '',
            'focus' => (string) ($t['key'] ?? ''),
        ];
    }
    return ['count' => count($open), 'items' => $items];
};
