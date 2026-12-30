<?php

declare(strict_types=1);

/**
 * Asterisk Sync Hook for `visual-ivr` plugin.
 * Compiles all active published Visual IVR flows into
 * `/etc/asterisk/pbx/extensions_plugin_visual-ivr.conf` and reloads dialplan atomically.
 */
require_once dirname(__DIR__) . '/lib/CoreBridge.php';
require_once dirname(__DIR__) . '/lib/FlowRepository.php';
require_once dirname(__DIR__) . '/lib/FlowCompiler.php';

return static function (string $slug, array $settings): void {
    // Load core sync helpers reliably even when invoked outside full asterisk_sync.php.
    VisualIvrCoreBridge::load('asterisk_helper.php');
    VisualIvrCoreBridge::load('sync/ConfWriter.php');
    VisualIvrCoreBridge::load('sync/DialplanDestinationBuilder.php');

    // Ensure a dedicated 64-hex loopback token exists for Asterisk CURL runtime callbacks.
    $execToken = PluginManager::getSetting('visual-ivr', '_exec_token');
    if (!preg_match('/^[a-f0-9]{64}$/D', $execToken)) {
        $execToken = bin2hex(random_bytes(32));
        PluginManager::setSetting('visual-ivr', '_exec_token', $execToken, true);
    }

    $publishedRows = VisualIvrFlowRepository::listPublishedActive();
    $compileInput = [];
    foreach ($publishedRows as $r) {
        $flowId = (int) $r['id'];
        $verNum = (int) $r['published_version_num'];
        $prev = VisualIvrFlowRepository::previousPublishedVersion($flowId, $verNum);
        $compileInput[] = [
            'id' => $flowId,
            'name' => (string) $r['name'],
            'version_num' => $verNum,
            'flow' => VisualIvrFlowSchema::normalize((string) $r['published_json']),
            'previous_version' => $prev !== null
                ? ['version_num' => $prev['version_num'], 'flow' => VisualIvrFlowSchema::normalize($prev['flow_json'])]
                : null,
        ];
    }

    $conf = VisualIvrFlowCompiler::compileAll($compileInput, [
        'exec_token' => $execToken,
        'max_steps' => max(20, min(1000, (int) ($settings['max_flow_steps'] ?? 300))),
        'default_language' => (string) ($settings['default_language'] ?? 'tr'),
    ]);

    if (!function_exists('writeConfWithRollback')) {
        throw new \RuntimeException('Core ConfWriter helper is unavailable; queued for Apply.');
    }
    writeConfWithRollback('extensions_plugin_visual-ivr.conf', $conf, static function (): void {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], 'Visual IVR');
    }, 'Visual IVR');
};
