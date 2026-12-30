<?php

declare(strict_types=1);

/**
 * Public Endpoint Handler (`/api/plugins/visual-ivr/<subPath>`):
 *   - GET visual-ivr.css / visual-ivr.js : static designer assets (public, cached)
 *   - POST exec                          : strict loopback-only Asterisk runtime helper
 */
require_once dirname(__DIR__) . '/lib/CoreBridge.php';
require_once dirname(__DIR__) . '/lib/FlowRuntime.php';

return static function (string $subPath, array $settings): void {
    $path = trim($subPath, '/');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

    // 1. Static CSS/JS assets for the Visual IVR Designer admin view
    $assets = [
        'visual-ivr.css' => 'text/css',
        'visual-ivr.js'  => 'application/javascript',
    ];
    if ($method === 'GET' && isset($assets[$path])) {
        $file = __DIR__ . '/' . $path;
        if (!is_file($file)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'not found';
            return;
        }
        header('Content-Type: ' . $assets[$path] . '; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');
        readfile($file);
        return;
    }

    // 2. Live Asterisk dialplan loopback runtime (`/api/plugins/visual-ivr/exec`)
    if ($path === 'exec' && $method === 'POST') {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        VisualIvrCoreBridge::load('core/LoopbackAuth.php');
        if (class_exists('LoopbackAuth') && method_exists('LoopbackAuth', 'isStrictLoopback')) {
            $isLoopback = LoopbackAuth::isStrictLoopback($_SERVER);
        } else {
            $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $hasProxyHeader = !empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_X_REAL_IP'])
                || !empty($_SERVER['HTTP_FORWARDED']) || !empty($_SERVER['HTTP_VIA']);
            $isLoopback = in_array($remoteAddr, ['127.0.0.1', '::1'], true) && !$hasProxyHeader;
        }
        if (!$isLoopback) {
            http_response_code(403);
            echo 'error';
            return;
        }

        $expected = PluginManager::getSetting('visual-ivr', '_exec_token');
        $provided = '';
        if (($_SERVER['PHP_AUTH_USER'] ?? '') === 'visualivr') {
            $provided = (string) ($_SERVER['PHP_AUTH_PW'] ?? '');
        } elseif (preg_match('/^Basic\s+(.+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
            $decoded = base64_decode($m[1], true);
            if (is_string($decoded) && str_starts_with($decoded, 'visualivr:')) {
                $provided = substr($decoded, 10);
            }
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $expected) || !hash_equals($expected, $provided)) {
            http_response_code(403);
            echo 'error';
            return;
        }

        echo VisualIvrFlowRuntime::handleExec($_POST, $settings);
        return;
    }

    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'not found';
};
