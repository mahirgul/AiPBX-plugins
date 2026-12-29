<?php

declare(strict_types=1);

/**
 * Shared L0 Meta Graph API client & webhook verification helpers for `messenger` and `whatsapp`.
 *
 * Symlinked into `plugins/community/{messenger,whatsapp}/lib/meta-inbox.php` so `build-catalog.php`
 * packages a physical file inside each archive (safe inside `DynamicUser=yes` isolated runners).
 * Never uses a `$settings[...]` variable name so `check_plugins.py` static settings checks stay
 * scoped to each plugin's own files.
 */
if (!class_exists('PluginMetaWebhook', false)) {
    final class PluginMetaWebhook
    {
        public const MAX_WEBHOOK_BYTES = 2 * 1024 * 1024;

        public static function challenge(array $query, string $token): ?string
        {
            $provided = $query['hub_verify_token'] ?? null;
            $challenge = $query['hub_challenge'] ?? null;
            return ($query['hub_mode'] ?? '') === 'subscribe' && $token !== '' && is_string($provided)
                && hash_equals($token, $provided) && is_string($challenge) && preg_match('/^[0-9]{1,128}$/D', $challenge)
                ? $challenge : null;
        }

        public static function verifies(string $body, string $signature, string $secret): bool
        {
            return $secret !== '' && preg_match('/^sha256=[0-9a-f]{64}$/D', $signature) === 1
                && hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $signature);
        }

        public static function baseUrl(): string
        {
            $host = function_exists('portalEnv') ? (string) portalEnv('PORTAL_DOMAIN', '') : '';
            return preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/D', $host) ? 'https://' . $host : '';
        }

        public static function normalizeTimestamp(mixed $ts): string
        {
            if (is_scalar($ts) && ctype_digit((string) $ts)) {
                $num = (int) $ts;
                if ($num > 9999999999) {
                    $num = intdiv($num, 1000);
                }
                if ($num > 0) {
                    return gmdate('Y-m-d H:i:s', min($num, time()));
                }
            }
            return gmdate('Y-m-d H:i:s');
        }

        /**
         * Pure, PDO-free Meta webhook verification and payload parsing.
         *
         * @param array<string, mixed> $input
         * @param callable(array<string, mixed>): list<array<string, mixed>> $extractBatches
         * @return array{ok: bool, status: int, body?: string, allow?: string, batches?: list<array<string, mixed>>}
         */
        public static function handleWebhook(array $input, callable $extractBatches): array
        {
            $method = strtoupper((string) ($input['method'] ?? ''));
            if ($method === 'GET') {
                $query = is_array($input['query'] ?? null) ? $input['query'] : [];
                $challenge = self::challenge($query, (string) ($input['verify_token'] ?? ''));
                if ($challenge === null) {
                    return ['ok' => false, 'status' => 403, 'body' => ''];
                }
                return ['ok' => true, 'status' => 200, 'body' => $challenge];
            }
            if ($method !== 'POST') {
                return ['ok' => false, 'status' => 405, 'body' => '', 'allow' => 'GET, POST'];
            }
            if (!empty($input['body_too_large'])) {
                return ['ok' => false, 'status' => 413, 'body' => ''];
            }
            $raw = null;
            if (isset($input['body_b64']) && is_string($input['body_b64'])) {
                $raw = base64_decode($input['body_b64'], true);
            } elseif (isset($input['body']) && is_string($input['body'])) {
                $raw = $input['body'];
            }
            if (!is_string($raw)) {
                return ['ok' => false, 'status' => 400, 'body' => ''];
            }
            if (strlen($raw) > self::MAX_WEBHOOK_BYTES) {
                return ['ok' => false, 'status' => 413, 'body' => ''];
            }
            $signature = (string) ($input['signature'] ?? ($input['headers']['x-hub-signature-256'] ?? ''));
            $secret = (string) ($input['app_secret'] ?? '');
            if (!self::verifies($raw, $signature, $secret)) {
                return ['ok' => false, 'status' => 403, 'body' => ''];
            }
            $payload = json_decode($raw, true, 64);
            if (!is_array($payload)) {
                return ['ok' => false, 'status' => 400, 'body' => ''];
            }
            return [
                'ok'      => true,
                'status'  => 200,
                'batches' => $extractBatches($payload),
            ];
        }

        /**
         * Serves static public inbox assets and the `/webhook` endpoint for Meta plugins.
         *
         * @param callable(array<string, mixed>): array<string, mixed> $localWebhookHandler
         * @param callable(list<array<string, mixed>>, bool, bool): void $ingestBatches
         */
        public static function servePublicEndpoint(
            string $slug,
            string $publicDir,
            string $path,
            string $verifyToken,
            string $appSecret,
            bool $emailNotify,
            bool $chatNotices,
            callable $localWebhookHandler,
            callable $ingestBatches
        ): void {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if (in_array($path, ['inbox.js', 'inbox_core.js', 'admin.js'], true) && $method === 'GET') {
                header('Content-Type: application/javascript; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                readfile($publicDir . '/' . $path);
                return;
            }
            if (in_array($path, ['inbox.css', 'inbox-lightbox.css'], true) && $method === 'GET') {
                header('Content-Type: text/css; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                readfile($publicDir . '/' . $path);
                return;
            }
            header('Content-Type: text/plain; charset=utf-8');
            if ($path !== 'webhook') {
                http_response_code(404);
                return;
            }
            if ($method !== 'GET' && $method !== 'POST') {
                http_response_code(405);
                header('Allow: GET, POST');
                return;
            }
            $body = '';
            if ($method === 'GET') {
                $challenge = self::challenge($_GET, $verifyToken);
                if ($challenge === null) {
                    http_response_code(403);
                    return;
                }
                echo $challenge;
                return;
            }
            $limit = self::MAX_WEBHOOK_BYTES;
            $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
            if (!is_string($raw) || strlen($raw) > $limit) {
                http_response_code(413);
                return;
            }
            $sig = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
            if (!self::verifies($raw, $sig, $appSecret)) {
                http_response_code(403);
                return;
            }
            $body = $raw;

            $ipcPayload = [
                'method'       => $method,
                'query'        => $_GET,
                'body_b64'     => base64_encode($body),
                'signature'    => $sig,
                'verify_token' => $verifyToken,
                'app_secret'   => $appSecret,
            ];
            try {
                if (class_exists('PluginManager', false)
                    && method_exists('PluginManager', 'isServiceEnforced')
                    && method_exists('PluginManager', 'callServiceHook')
                    && PluginManager::isServiceEnforced($slug)
                ) {
                    $parsed = PluginManager::callServiceHook($slug, 'parseWebhook', $ipcPayload, 5000);
                } else {
                    $parsed = $localWebhookHandler($ipcPayload);
                }
            } catch (Throwable $error) {
                // A public caller or transient sidecar failure cannot trigger core plugin Safe Mode.
                error_log($slug . ' webhook parse failed (' . get_class($error) . ')');
                http_response_code(503);
                return;
            }
            $status = (int) ($parsed['status'] ?? 500);
            if (empty($parsed['ok'])) {
                if ($status === 405) {
                    header('Allow: GET, POST');
                }
                http_response_code($status >= 400 ? $status : 500);
                return;
            }
            try {
                $batches = is_array($parsed['batches'] ?? null) ? $parsed['batches'] : [];
                $ingestBatches($batches, $emailNotify, $chatNotices);
                echo 'OK';
            } catch (Throwable $error) {
                error_log($slug . ' webhook delivery failed (' . get_class($error) . ')');
                http_response_code(500);
            }
        }
    }
}

if (!class_exists('PluginMetaClientHelper', false)) {
    final class PluginMetaClientHelper
    {
        public const MAX_MEDIA = 10 * 1024 * 1024;

        public static function validId(mixed $value): bool
        {
            return is_string($value) && preg_match('/^[0-9]{1,32}$/D', $value) === 1;
        }

        public static function validToken(mixed $token): bool
        {
            return is_string($token) && $token !== '' && preg_match('/^[A-Za-z0-9._|=-]{1,4096}$/D', $token) === 1;
        }

        public static function validGraphUrl(string $url): bool
        {
            if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
                return false;
            }
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
                && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
                && (!isset($parts['port']) || $parts['port'] === 443)
                && $host === 'graph.facebook.com';
        }

        /**
         * Canonicalizes libmagic MIME aliases for ISO BMFF audio-only voice notes (iOS `ftypM4A ` -> `audio/x-m4a`,
         * Android `MediaRecorder` `MPEG_4` audio-only `hdlr`/`soun` without `vide` -> `video/mp4`) to `audio/mp4`.
         */
        public static function normalizeMediaMime(string $rawMime, string $bytes): string
        {
            $mime = strtolower(trim(explode(';', $rawMime)[0]));
            if (in_array($mime, ['audio/x-m4a', 'audio/m4a', 'audio/mp4a-latm'], true)) {
                return 'audio/mp4';
            }
            if ($mime === 'video/mp4' && str_contains($bytes, 'hdlr') && str_contains($bytes, 'soun') && !str_contains($bytes, 'vide')) {
                return 'audio/mp4';
            }
            return $mime;
        }

        /**
         * @param array<string, array{0: string, 1: string}> $mediaMap
         * @return array{mime: string, type: string, extension: string}|null
         */
        public static function inspectMedia(string $bytes, array $mediaMap): ?array
        {
            if ($bytes === '' || strlen($bytes) > self::MAX_MEDIA) {
                return null;
            }
            $rawMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (!is_string($rawMime)) {
                return null;
            }
            $mime = self::normalizeMediaMime($rawMime, $bytes);
            if (!isset($mediaMap[$mime])) {
                return null;
            }
            [$type, $extension] = $mediaMap[$mime];
            if (str_starts_with($mime, 'image/') && strlen($bytes) > 5 * 1024 * 1024) {
                return null;
            }
            return ['mime' => $mime, 'type' => $type, 'extension' => $extension];
        }

        /**
         * @param class-string<Throwable> $errorClass
         */
        public static function buildGraphUrl(mixed $version, string $path, array $query, string $errorClass): string
        {
            $ver = $version ?? 'v26.0';
            if (!is_string($ver) || !preg_match('/^v(21|22|23|24|25|26)\.0$/D', $ver)) {
                throw new $errorClass('Select a supported Graph API version.');
            }
            $url = 'https://graph.facebook.com/' . $ver . '/' . $path;
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
            return $url;
        }

        /**
         * Executes an outbound HTTPS call to Meta Graph API or CDN hosts (safe inside DynamicUser runners).
         *
         * @param array{fields?: array<string, string>, files?: array<string, array{mime: string, name: string, data_b64: string}>}|null $multipart
         * @param array<string, mixed>|null $directPost
         * @param callable(string): bool $validMediaUrl
         * @param class-string<Throwable> $errorClass
         * @param class-string<Throwable> $unconfirmedClass
         * @return array{ok: bool, status: int, body: string}
         */
        public static function executeHttp(
            string $url,
            string $token,
            ?string $jsonBody,
            ?array $multipart,
            int $limit,
            ?array $directPost,
            callable $validMediaUrl,
            bool $requireTokenOnMedia,
            string $urlRefusedMsg,
            string $tokenMissingMsg,
            string $tmpPrefix,
            string $errorClass,
            string $unconfirmedClass
        ): array {
            if (!self::validGraphUrl($url) && !$validMediaUrl($url)) {
                throw new $errorClass($urlRefusedMsg);
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $sendToken = $host === 'graph.facebook.com' || $requireTokenOnMedia;
            if ($sendToken && !self::validToken($token)) {
                throw new $errorClass($tokenMissingMsg);
            }

            $boundedLimit = max(1024, min(self::MAX_MEDIA, $limit));
            $tmpFiles = [];
            try {
                $postFields = $jsonBody;
                $headers = $sendToken ? ['Authorization: Bearer ' . $token] : [];
                if ($directPost !== null) {
                    $postFields = $directPost;
                } elseif ($multipart !== null) {
                    $fields = [];
                    foreach ((array) ($multipart['fields'] ?? []) as $k => $v) {
                        $fields[(string) $k] = (string) $v;
                    }
                    foreach ((array) ($multipart['files'] ?? []) as $k => $fileSpec) {
                        if (!is_array($fileSpec)) {
                            continue;
                        }
                        $raw = base64_decode((string) ($fileSpec['data_b64'] ?? ''), true);
                        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_MEDIA) {
                            throw new $errorClass('Invalid attachment payload.');
                        }
                        $tmp = tempnam(sys_get_temp_dir(), $tmpPrefix);
                        if ($tmp === false || file_put_contents($tmp, $raw) !== strlen($raw)) {
                            throw new $unconfirmedClass('Failed to stage attachment upload.');
                        }
                        $tmpFiles[] = $tmp;
                        $fields[(string) $k] = new CURLFile(
                            $tmp,
                            (string) ($fileSpec['mime'] ?? 'application/octet-stream'),
                            (string) ($fileSpec['name'] ?? 'attachment')
                        );
                    }
                    $postFields = $fields;
                } elseif (is_string($jsonBody)) {
                    $headers[] = 'Content-Type: application/json';
                }

                $curl = curl_init($url);
                if ($curl === false) {
                    return ['ok' => false, 'status' => 0, 'body' => ''];
                }
                $response = '';
                $opts = [
                    CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROXY          => '',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$response, $boundedLimit): int {
                        if (strlen($response) + strlen($chunk) > $boundedLimit) {
                            return 0;
                        }
                        $response .= $chunk;
                        return strlen($chunk);
                    },
                ];
                if ($headers !== []) {
                    $opts[CURLOPT_HTTPHEADER] = $headers;
                }
                if ($postFields !== null) {
                    $opts[CURLOPT_POSTFIELDS] = $postFields;
                }
                curl_setopt_array($curl, $opts);
                $ok = curl_exec($curl);
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                return [
                    'ok'     => $ok !== false,
                    'status' => $status,
                    'body'   => $response,
                ];
            } finally {
                foreach ($tmpFiles as $tmp) {
                    @unlink($tmp);
                }
            }
        }

        /**
         * Dispatches a Meta Graph/CDN request via injected test transport, isolated service IPC, or local cURL.
         *
         * @param callable(string, string, ?string, ?array<string, mixed>, int, ?array<string, mixed>): array{ok: bool, status: int, body: string} $localExecute
         * @param class-string<Throwable> $errorClass
         * @param class-string<Throwable> $unconfirmedClass
         */
        public static function sendRequest(
            string $slug,
            string $url,
            mixed $rawToken,
            bool $requireTokenOnMedia,
            string $tokenMissingMsg,
            array|string|null $data,
            int $limit,
            ?Closure $transport,
            callable $localExecute,
            string $errorClass,
            string $unconfirmedClass
        ): string {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $needsToken = $host === 'graph.facebook.com' || $requireTokenOnMedia;
            if ($needsToken && !self::validToken($rawToken)) {
                throw new $errorClass($tokenMissingMsg);
            }
            $effectiveToken = $needsToken ? (string) $rawToken : '';
            if ($transport !== null) {
                return $transport($url, $data, $limit);
            }

            if (class_exists('PluginManager', false)
                && method_exists('PluginManager', 'isServiceEnforced')
                && method_exists('PluginManager', 'callServiceHook')
                && PluginManager::isServiceEnforced($slug)
            ) {
                $jsonBody = is_string($data) ? $data : null;
                $multipart = null;
                if (is_array($data)) {
                    $fields = [];
                    $files = [];
                    foreach ($data as $k => $v) {
                        if ($v instanceof CURLFile) {
                            $path = $v->getFilename();
                            $size = is_file($path) ? @filesize($path) : false;
                            if ($size === false || $size > self::MAX_MEDIA) {
                                throw new $errorClass('Attachment exceeds size limit.');
                            }
                            $raw = @file_get_contents($path);
                            if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_MEDIA) {
                                throw new $errorClass('Could not read attachment upload.');
                            }
                            $files[(string) $k] = [
                                'mime'     => $v->getMimeType(),
                                'name'     => $v->getPostFilename(),
                                'data_b64' => base64_encode($raw),
                            ];
                        } else {
                            $fields[(string) $k] = (string) $v;
                        }
                    }
                    $multipart = ['fields' => $fields, 'files' => $files];
                }
                $http = PluginManager::callServiceHook($slug, 'httpRequest', [
                    'url'       => $url,
                    'token'     => $effectiveToken,
                    'json_body' => $jsonBody,
                    'multipart' => $multipart,
                    'limit'     => $limit,
                ], 20000);
                $ok = !empty($http['ok']);
                $status = (int) ($http['status'] ?? 0);
                $response = isset($http['body_b64']) ? base64_decode((string) $http['body_b64'], true) : '';
                if (!is_string($response)) {
                    throw new $unconfirmedClass('Meta did not confirm the request. Check the timeline before retrying.');
                }
            } else {
                $http = $localExecute(
                    $url,
                    $effectiveToken,
                    is_string($data) ? $data : null,
                    null,
                    $limit,
                    is_array($data) ? $data : null
                );
                $ok = $http['ok'];
                $status = $http['status'];
                $response = $http['body'];
            }

            if ($ok === false || $status < 200 || $status >= 300) {
                $code = json_decode($response, true)['error']['code'] ?? null;
                if ($ok === false || $status >= 500) {
                    throw new $unconfirmedClass('Meta did not confirm the request. Check the timeline before retrying.');
                }
                throw new $errorClass('Meta refused the request (HTTP ' . $status . (is_int($code) ? ', code ' . $code : '') . ').');
            }
            return $response;
        }
    }
}
