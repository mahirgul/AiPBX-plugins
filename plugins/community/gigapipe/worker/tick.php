<?php
declare(strict_types=1);

/**
 * Worker hook: checks the log store at most once a minute and stores the
 * result in the plugin KV store, so the page and the AI engineers can read a
 * recent state without a fresh HTTP call on every view. The check is one GET
 * to /ready with a short timeout and never changes the PBX.
 */

require_once dirname(__DIR__) . '/lib/Gigapipe.php';

return static function (string $slug, array $settings): void {
    try {
        $last = \PluginManager::kvGet($slug, 'state', 'last_check');
        $lastAt = (int) (is_array($last['value'] ?? null) ? ($last['value']['at'] ?? 0) : 0);
        if (time() - $lastAt < 60) {
            return;
        }
        \PluginManager::kvSet($slug, 'state', 'last_check', ['at' => time()]);
        $s = \Gigapipe::settings();
        $st = \Gigapipe::status($s);
        \Gigapipe::remember($st, $s);
    } catch (\Throwable $e) {
        // A failed check must never slow or stop the shared worker.
    }
};
