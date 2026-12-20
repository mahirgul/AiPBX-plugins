<?php
/**
 * /api/plugins/operator-panel/<file>: only the page's own stylesheet and script, GET only.
 * This URL has no sign-in, so no call data is ever served here (that goes through
 * /apps/operator-panel, behind the session, the role check and CSRF).
 */
return static function (string $subPath, array $settings): void {
    $assets = ['operator-panel.css' => 'text/css', 'operator-panel.js' => 'application/javascript'];
    if (!isset($assets[$subPath]) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'not found';
        return;
    }
    header('Content-Type: ' . $assets[$subPath] . '; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400');
    readfile(__DIR__ . '/' . $subPath);
};
