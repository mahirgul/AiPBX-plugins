<?php
/**
 * Public endpoints, no sign-in:
 *   /api/plugins/sms/<provider>/<key>   a provider's webhook; the key is the plugin's secret, and the
 *                                       provider's own signature is checked too where it has one.
 *   /api/plugins/sms/media/<id>/<token> a stored picture (providers fetch outgoing MMS from here).
 * Nothing here throws: the core turns five errors in a row into Safe Mode, and a stranger must not
 * be able to switch the plugin off with bad requests.
 */
require_once dirname(__DIR__) . '/lib/Sms.php';

return static function (string $subPath, array $settings): void {
    $parts = explode('/', trim($subPath, '/'));
    $answer = static function (int $code, string $type, string $body): void {
        http_response_code($code);
        header('Content-Type: ' . $type);
        echo $body;
    };
    $assets = ['inbox.css' => 'text/css', 'inbox.js' => 'application/javascript'];
    if (isset($assets[$subPath]) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        header('Content-Type: ' . $assets[$subPath] . '; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        readfile(__DIR__ . '/' . $subPath);
        return;
    }
    try {
        if ($parts[0] === 'media' && count($parts) === 3 && ctype_digit($parts[1]) && preg_match('/^[a-f0-9]{32}$/D', $parts[2])) {
            // Public unauthenticated fetch is strictly limited to recently sent outbound MMS
            // so external carriers can retrieve the attachment during delivery.
            $q = getDB()->prepare(
                "SELECT m.content_type, m.name, m.data, m.token
                 FROM plg_sms_media m
                 JOIN plg_sms_messages s ON s.id = m.message_id
                 WHERE m.id = ? AND s.direction = 'out' AND s.created_at > NOW() - INTERVAL 1 HOUR"
            );
            $q->execute([(int) $parts[1]]);
            $m = $q->fetch(PDO::FETCH_ASSOC);
            if (!$m || !hash_equals((string) $m['token'], $parts[2])) {
                $answer(404, 'text/plain', 'not found');
                return;
            }
            $inline = preg_match('#^(?:image/(?:png|jpeg|gif|webp)|audio/(?:mpeg|ogg|mp4)|video/mp4)$#D', (string) $m['content_type']) === 1;
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $m['name'] ?: 'file') . '"');
            $answer(200, $inline ? (string) $m['content_type'] : 'application/octet-stream', (string) $m['data']);
            return;
        }

        $provider = count($parts) === 2 ? Sms::provider($parts[0], $settings) : null;
        $webhookKey = Sms::webhookKey(false);
        if ($provider === null || $webhookKey === '' || !hash_equals($webhookKey, $parts[1])) {
            $answer(404, 'text/plain', 'not found');
            return;
        }
        $limit = Sms::MAX_WEBHOOK_BYTES;
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) {
            $answer(413, 'text/plain', 'payload too large');
            return;
        }
        $headers = [];
        foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }
        $ipcPayload = [
            'provider' => $parts[0],
            'settings' => $settings,
            'url'      => Sms::baseUrl() . ($_SERVER['REQUEST_URI'] ?? ''),
            'method'   => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'headers'  => $headers,
            'body_b64' => base64_encode($raw),
            'post'     => $_POST,
            'query'    => $_GET,
        ];
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('sms')
        ) {
            try {
                $parsed = PluginManager::callServiceHook('sms', 'parseWebhook', $ipcPayload, 5000);
            } catch (\Throwable $ipcErr) {
                error_log('sms plugin parseWebhook IPC failed: ' . $ipcErr->getMessage());
                $answer(503, 'text/plain', 'service unavailable');
                return;
            }
        } else {
            $parsed = Sms::parseWebhookLocal($ipcPayload);
        }
        $status = (int) ($parsed['status'] ?? 500);
        $reply = is_array($parsed['reply'] ?? null) && count($parsed['reply']) >= 2
            ? [(string) $parsed['reply'][0], (string) $parsed['reply'][1]]
            : ['text/plain; charset=utf-8', 'error'];
        if ($status !== 200 || empty($parsed['verified'])) {
            $answer($status >= 400 ? $status : 403, $reply[0], $reply[1]);
            return;
        }
        $messages = is_array($parsed['messages'] ?? null) ? $parsed['messages'] : [];
        Sms::receiveMessages($provider, $messages, $settings);
        $answer(200, $reply[0], $reply[1]);
    } catch (\Throwable $e) {
        error_log('sms plugin: ' . $e->getMessage());
        $answer(500, 'text/plain', 'error');
    }
};
