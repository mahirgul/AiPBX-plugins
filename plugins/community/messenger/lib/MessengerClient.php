<?php

declare(strict_types=1);

class MessengerError extends RuntimeException
{
}

final class MessengerUnconfirmed extends MessengerError
{
}

final class MessengerClient
{
    public const MAX_MEDIA = 10 * 1024 * 1024;
    public const MESSAGE_TAGS = [
        'HUMAN_AGENT',
        'CONFIRMED_EVENT_UPDATE',
        'POST_PURCHASE_UPDATE',
        'ACCOUNT_UPDATE',
    ];

    private const MEDIA = [
        'image/jpeg'      => ['image', 'jpg'],
        'image/png'       => ['image', 'png'],
        'image/gif'       => ['image', 'gif'],
        'image/webp'      => ['image', 'webp'],
        'application/pdf' => ['document', 'pdf'],
        'audio/ogg'       => ['audio', 'ogg'],
        'audio/mpeg'      => ['audio', 'mp3'],
        'audio/mp4'       => ['audio', 'm4a'],
        'video/mp4'       => ['video', 'mp4'],
    ];

    public function __construct(private array $settings, private ?Closure $transport = null)
    {
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{1,32}$/D', $value) === 1;
    }

    public static function validMessageId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_.$=:+\/-]{1,240}$/D', $id) === 1;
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

    public static function validMediaUrl(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443)
            && (in_array($host, ['lookaside.fbsbx.com', 'cdn.fbsbx.com'], true)
                || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:fbsbx\.com|fbcdn\.net)$/D', $host) === 1);
    }

    private function graph(string $path, array $query = [], array|string|null $data = null): array
    {
        $version = $this->settings['graph_version'] ?? 'v26.0';
        if (!is_string($version) || !preg_match('/^v(21|22|23|24|25|26)\.0$/D', $version)) {
            throw new MessengerError('Select a supported Graph API version.');
        }
        $url = 'https://graph.facebook.com/' . $version . '/' . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $reply = json_decode($this->request($url, $data, 2 * 1024 * 1024), true);
        if (!is_array($reply)) {
            throw new MessengerError('Meta returned an invalid response.');
        }
        return $reply;
    }

    /**
     * Execute the raw outbound HTTPS call to Meta Graph API or Messenger CDN hosts.
     * Safe to run inside the isolated systemd DynamicUser sandbox.
     *
     * @param array{fields?: array<string, string>, files?: array<string, array{mime: string, name: string, data_b64: string}>}|null $multipart
     * @param array<string, mixed>|null $directPost
     * @return array{ok: bool, status: int, body: string}
     */
    public static function executeHttp(
        string $url,
        string $token,
        ?string $jsonBody,
        ?array $multipart,
        int $limit,
        ?array $directPost = null
    ): array {
        if (!self::validGraphUrl($url) && !self::validMediaUrl($url)) {
            throw new MessengerError('Refused non-Meta Messenger URL.');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isGraph = $host === 'graph.facebook.com';
        if ($isGraph && ($token === '' || !preg_match('/^[A-Za-z0-9._|=-]{1,4096}$/D', $token))) {
            throw new MessengerError('Configure the Meta Page access token first.');
        }

        $boundedLimit = max(1024, min(self::MAX_MEDIA, $limit));
        $tmpFiles = [];
        try {
            $postFields = $jsonBody;
            $headers = $isGraph ? ['Authorization: Bearer ' . $token] : [];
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
                        throw new MessengerError('Invalid attachment payload.');
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'aipbx-msg-');
                    if ($tmp === false || file_put_contents($tmp, $raw) !== strlen($raw)) {
                        throw new MessengerUnconfirmed('Failed to stage attachment upload.');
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

    private function request(string $url, array|string|null $data, int $limit): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $token = (string) ($this->settings['page_access_token'] ?? '');
        if ($host === 'graph.facebook.com' && ($token === '' || !preg_match('/^[A-Za-z0-9._|=-]{1,4096}$/D', $token))) {
            throw new MessengerError('Configure the Meta Page access token first.');
        }
        if ($this->transport) {
            return ($this->transport)($url, $data, $limit);
        }

        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('messenger')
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
                            throw new MessengerError('Attachment exceeds size limit.');
                        }
                        $raw = @file_get_contents($path);
                        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_MEDIA) {
                            throw new MessengerError('Could not read attachment upload.');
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
            $http = PluginManager::callServiceHook('messenger', 'httpRequest', [
                'url'       => $url,
                'token'     => $host === 'graph.facebook.com' ? $token : '',
                'json_body' => $jsonBody,
                'multipart' => $multipart,
                'limit'     => $limit,
            ], 20000);
            $ok = !empty($http['ok']);
            $status = (int) ($http['status'] ?? 0);
            $response = isset($http['body_b64']) ? base64_decode((string) $http['body_b64'], true) : '';
            if (!is_string($response)) {
                throw new MessengerUnconfirmed('Meta did not confirm the request. Check the timeline before retrying.');
            }
        } else {
            $http = self::executeHttp(
                $url,
                $host === 'graph.facebook.com' ? $token : '',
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
                throw new MessengerUnconfirmed('Meta did not confirm the request. Check the timeline before retrying.');
            }
            throw new MessengerError('Meta refused the request (HTTP ' . $status . (is_int($code) ? ', code ' . $code : '') . ').');
        }
        return $response;
    }

    public function test(string $pageId): array
    {
        return $this->graph($pageId, ['fields' => 'id,name']);
    }

    public function profile(string $psid): string
    {
        try {
            $data = $this->graph($psid, ['fields' => 'name,first_name,last_name']);
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            if ($name === '') {
                $name = trim((string) ($data['first_name'] ?? '') . ' ' . (string) ($data['last_name'] ?? ''));
            }
            return mb_substr($name, 0, 160);
        } catch (Throwable) {
            return '';
        }
    }

    public function sendText(string $pageId, string $psid, string $text, ?string $tag = null): string
    {
        $payload = [
            'recipient'      => ['id' => $psid],
            'messaging_type' => $tag !== null ? 'MESSAGE_TAG' : 'RESPONSE',
            'message'        => ['text' => $text],
        ];
        if ($tag !== null) {
            $payload['tag'] = $tag;
        }
        $response = $this->graph($pageId . '/messages', [], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $id = $response['message_id'] ?? '';
        if (!self::validMessageId($id)) {
            throw new MessengerUnconfirmed('Meta did not return a message ID. Check delivery before retrying.');
        }
        return $id;
    }

    public function sendMedia(string $pageId, string $psid, string $file, array $media, string $name, ?string $tag = null): string
    {
        $attType = $media['type'] === 'document' ? 'file' : $media['type'];
        $fields = [
            'recipient'      => json_encode(['id' => $psid], JSON_THROW_ON_ERROR),
            'messaging_type' => $tag !== null ? 'MESSAGE_TAG' : 'RESPONSE',
            'message'        => json_encode(['attachment' => ['type' => $attType, 'payload' => ['is_reusable' => false]]], JSON_THROW_ON_ERROR),
            'filedata'       => new CURLFile($file, $media['mime'], $name),
        ];
        if ($tag !== null) {
            $fields['tag'] = $tag;
        }
        $response = $this->graph($pageId . '/messages', [], $fields);
        $id = $response['message_id'] ?? '';
        if (!self::validMessageId($id)) {
            throw new MessengerUnconfirmed('Meta did not return a message ID. Check delivery before retrying.');
        }
        return $id;
    }

    public static function inspect(string $bytes): ?array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_MEDIA) {
            return null;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset(self::MEDIA[$mime])) {
            return null;
        }
        [$type, $extension] = self::MEDIA[$mime];
        if (str_starts_with($mime, 'image/') && strlen($bytes) > 5 * 1024 * 1024) {
            return null;
        }
        return ['mime' => $mime, 'type' => $type, 'extension' => $extension];
    }

    public function download(string $url): string
    {
        if (!self::validMediaUrl($url)) {
            throw new MessengerError('Meta returned an unsupported attachment URL.');
        }
        return $this->request($url, null, self::MAX_MEDIA);
    }
}
