<?php

declare(strict_types=1);

/**
 * Core Path & Service Bridge for the `visual-ivr` community plugin.
 *
 * Layer 2: Resolves AiPBX `<web>/src` reliably both when installed under
 * `/var/lib/aipbx/plugins/visual-ivr` (via `ReflectionClass('PluginManager')`)
 * and in standalone repo/test checkouts, and owns the shared External DB
 * saved-query runner so `FlowRuntime` never depends on UI `FlowSimulator`.
 */
final class VisualIvrCoreBridge
{
    private static ?string $cachedSrcDir = null;
    private static bool $resolved = false;

    /** Locate AiPBX core `<web>/src` directory, or null in standalone CLI tests. */
    public static function srcDir(): ?string
    {
        if (self::$resolved) {
            return self::$cachedSrcDir;
        }
        self::$resolved = true;

        if (class_exists('PluginManager', false)) {
            $pmFile = (new \ReflectionClass('PluginManager'))->getFileName();
            if (is_string($pmFile) && $pmFile !== '') {
                $dir = dirname($pmFile, 2); // <web>/src
                if (is_dir($dir) && is_file($dir . '/core/PluginManager.php')) {
                    self::$cachedSrcDir = $dir;
                    return $dir;
                }
            }
        }
        self::$cachedSrcDir = null;
        return null;
    }

    /** Require a file relative to AiPBX `<web>/src` (e.g. `services/WebhookService.php`). */
    public static function load(string $relativePath): bool
    {
        $src = self::srcDir();
        if ($src === null) {
            return false;
        }
        $clean = ltrim(str_replace(['..', '\\'], '', $relativePath), '/');
        $full = $src . '/' . $clean;
        if (is_file($full)) {
            require_once $full;
            return true;
        }
        return false;
    }

    /**
     * Execute a core Saved Public Read-Only Query for `db_query` nodes through `PluginData`,
     * enforcing both the `external_db.read` plugin scope and `public` read-only IVR safety.
     *
     * @param array<string, mixed> $vars
     * @return array{status: string, vars: array<string, string>, error: string}
     */
    public static function runSavedQuery(int $savedQueryId, array $vars): array
    {
        if ($savedQueryId <= 0) {
            return ['status' => 'error', 'vars' => [], 'error' => 'Missing saved query ID'];
        }
        try {
            self::load('core/PluginData.php');
            if (!class_exists('PluginData')) {
                return ['status' => 'error', 'vars' => [], 'error' => 'External DB service unavailable'];
            }
            $known = [
                'caller_id' => (string) ($vars['caller'] ?? ''),
                'did' => (string) ($vars['did'] ?? ''),
                'input' => (string) ($vars['dtmf'] ?? $vars['pin'] ?? $vars['caller'] ?? ''),
                'lang' => (string) ($vars['lang'] ?? 'tr'),
            ];
            foreach ($vars as $k => $v) {
                if (is_scalar($v) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', (string) $k) === 1) {
                    $known['var_' . $k] = (string) $v;
                }
            }
            $rows = PluginData::runSavedQuery('visual-ivr', $savedQueryId, $known, 'public');
            if ($rows === []) {
                return ['status' => 'not_found', 'vars' => [], 'error' => ''];
            }
            $first = is_array($rows[0] ?? null) ? $rows[0] : [];
            $firstVal = '';
            $outVars = [];
            foreach ($first as $col => $val) {
                $colStr = preg_replace('/[^A-Za-z0-9_]/', '', (string) $col) ?? '';
                $valStr = is_scalar($val) ? trim((string) $val) : '';
                if ($firstVal === '' && $valStr !== '') {
                    $firstVal = $valStr;
                }
                if ($colStr !== '') {
                    $outVars[strtolower($colStr)] = $valStr;
                    $outVars[$colStr] = $valStr;
                }
            }
            $outVars['db_value'] = $firstVal;
            return ['status' => 'found', 'vars' => $outVars, 'error' => ''];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'vars' => [], 'error' => $e->getMessage()];
        }
    }
}
