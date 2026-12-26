<?php

declare(strict_types=1);

/**
 * Background check of the open tickets' states (hooks.worker). The webhook worker calls this
 * every ~2 s; HelpdeskBridge::tick() does a round at most every 5 minutes (longer after errors),
 * at most 20 tickets, 2 per tick (about two seconds at worst each time), and never throws. Requests to the helpdesk go
 * through the plugin's isolated service when the PBX runs one (HelpdeskHttp::send()).
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

return static function (string $slug, array $settings): void {
    HelpdeskBridge::tick($settings);
};
