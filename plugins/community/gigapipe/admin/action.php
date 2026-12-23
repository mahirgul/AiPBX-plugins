<?php
declare(strict_types=1);

/**
 * Admin actions on /plugins/gigapipe:
 *   test_connection  check the log store and store the result
 *   download_setup   stream a zip with the stack (.env, compose, collector,
 *                    install script); makes a random password when none is set
 */

require_once dirname(__DIR__) . '/lib/Gigapipe.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['gp_action'])) {
        return [];
    }
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCSRFToken($csrf)) {
        return ['error' => 'Invalid security token. Reload the page and try again.'];
    }
    $action = (string) $_POST['gp_action'];

    if ($action === 'test_connection') {
        $s = \Gigapipe::settings();
        $st = \Gigapipe::status($s);
        \Gigapipe::remember($st, $s);
        return !empty($st['ok']) ? ['message' => (string) $st['message']] : ['error' => (string) $st['message']];
    }

    if ($action === 'download_setup') {
        try {
            $s = \Gigapipe::settings();
            $note = '';
            if ($s['password'] === '') {
                $generated = \Gigapipe::randomSecret(24);
                \PluginManager::setSetting(\Gigapipe::SLUG, 'password', $generated, true);
                $s = \Gigapipe::settings();
                $note = ' A random Gigapipe password was made and saved for you; it is inside the zip (.env).';
            }
            $chPassword = (string) \PluginManager::getSetting(\Gigapipe::SLUG, '_stack_clickhouse_password', '');
            if ($chPassword === '') {
                $chPassword = \Gigapipe::randomSecret(24);
                \PluginManager::setSetting(\Gigapipe::SLUG, '_stack_clickhouse_password', $chPassword, true);
            }
            $files = \Gigapipe::setupFiles($s, $chPassword);
            $tmp = tempnam(sys_get_temp_dir(), 'gpzip');
            if ($tmp === false || !class_exists('ZipArchive')) {
                return ['error' => 'The PHP zip extension is needed to build the setup file.'];
            }
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                @unlink($tmp);
                return ['error' => 'The setup zip could not be created.'];
            }
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="gigapipe-setup.zip"');
            header('Content-Length: ' . (string) filesize($tmp));
            header('X-Setup-Note: ' . rawurlencode($note));
            readfile($tmp);
            @unlink($tmp);
            exit;
        } catch (\Throwable $e) {
            return ['error' => 'The setup files could not be made: ' . $e->getMessage()];
        }
    }

    return ['error' => 'Unknown action.'];
};
