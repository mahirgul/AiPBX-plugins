<?php

declare(strict_types=1);

class WhatsAppError extends RuntimeException
{
}

final class WhatsAppUnconfirmed extends WhatsAppError
{
}

final class WhatsAppClient
{
    public const MAX_MEDIA = 10 * 1024 * 1024;

    private const MEDIA = [
        'image/jpeg' => ['image', 'jpg'], 'image/png' => ['image', 'png'],
        'application/pdf' => ['document', 'pdf'], 'audio/ogg' => ['audio', 'ogg'],
        'audio/mpeg' => ['audio', 'mp3'], 'audio/mp4' => ['audio', 'm4a'],
        'video/mp4' => ['video', 'mp4'], 'image/webp' => ['sticker', 'webp'],
    ];

    public function __construct(private array $settings, private ?Closure $transport = null)
    {
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{1,32}$/D', $value) === 1;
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
            && ($host === 'lookaside.fbsbx.com'
                || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+whatsapp\.net$/D', $host) === 1);
    }

    private function graph(string $path, array $query = [], array|string|null $data = null): array
    {
        $version = $this->settings['graph_version'] ?? 'v26.0';
        if (!is_string($version) || !preg_match('/^v(21|22|23|24|25|26)\.0$/D', $version)) {
            throw new WhatsAppError('Select a supported Graph API version.');
        }
        $url = 'https://graph.facebook.com/' . $version . '/' . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $reply = json_decode($this->request($url, $data, 2 * 1024 * 1024), true);
        if (!is_array($reply)) {
            throw new WhatsAppError('Meta returned an invalid response.');
        }
        return $reply;
    }

    /**
     * Execute the raw outbound HTTPS call to Meta WhatsApp Cloud API or CDN hosts.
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
            throw new WhatsAppError('Refused non-Meta WhatsApp URL.');
        }
        if ($token === '' || !preg_match('/^[A-Za-z0-9._|=-]{1,4096}$/D', $token)) {
            throw new WhatsAppError('Configure the Meta access token first.');
        }

        $boundedLimit = max(1024, min(self::MAX_MEDIA, $limit));
        $tmpFiles = [];
        try {
            $postFields = $jsonBody;
            $headers = ['Authorization: Bearer ' . $token];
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
                        throw new WhatsAppError('Invalid attachment payload.');
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'aipbx-wa-');
                    if ($tmp === false || file_put_contents($tmp, $raw) !== strlen($raw)) {
                        throw new WhatsAppUnconfirmed('Failed to stage attachment upload.');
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
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, $boundedLimit): int {
                    if (strlen($response) + strlen($chunk) > $boundedLimit) {
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($postFields !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $postFields);
            }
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
        $token = $this->settings['access_token'] ?? '';
        if (!is_string($token) || $token === '' || !preg_match('/^[A-Za-z0-9._|=-]{1,4096}$/D', $token)) {
            throw new WhatsAppError('Configure the Meta access token first.');
        }
        if ($this->transport) {
            return ($this->transport)($url, $data, $limit);
        }

        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('whatsapp')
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
                            throw new WhatsAppError('Attachment exceeds size limit.');
                        }
                        $raw = @file_get_contents($path);
                        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_MEDIA) {
                            throw new WhatsAppError('Could not read attachment upload.');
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
            $http = PluginManager::callServiceHook('whatsapp', 'httpRequest', [
                'url'       => $url,
                'token'     => $token,
                'json_body' => $jsonBody,
                'multipart' => $multipart,
                'limit'     => $limit,
            ], 20000);
            $ok = !empty($http['ok']);
            $status = (int) ($http['status'] ?? 0);
            $response = isset($http['body_b64']) ? base64_decode((string) $http['body_b64'], true) : '';
            if (!is_string($response)) {
                throw new WhatsAppUnconfirmed('Meta did not confirm the request. Check the timeline before retrying.');
            }
        } else {
            $http = self::executeHttp(
                $url,
                $token,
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
                throw new WhatsAppUnconfirmed('Meta did not confirm the request. Check the timeline before retrying.');
            }
            throw new WhatsAppError('Meta refused the request (HTTP ' . $status . (is_int($code) ? ', code ' . $code : '') . ').');
        }
        return $response;
    }

    public function test(string $number): array
    {
        return $this->graph($number, ['fields' => 'display_phone_number,verified_name']);
    }

    public function send(string $number, string $peer, array $payload): string
    {
        $response = $this->graph($number . '/messages', [], json_encode(
            ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $peer] + $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ));
        $id = $response['messages'][0]['id'] ?? '';
        if (!self::validMessageId($id)) {
            throw new WhatsAppUnconfirmed('Meta did not return a message ID. Check delivery before retrying.');
        }
        return $id;
    }

    public static function validMessageId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_.=:+\/-]{1,240}$/D', $id) === 1;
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

    public function upload(string $number, string $file, array $media, string $name): string
    {
        $result = $this->graph($number . '/media', [], [
            'messaging_product' => 'whatsapp',
            'type' => $media['mime'],
            'file' => new CURLFile($file, $media['mime'], $name),
        ]);
        $id = $result['id'] ?? '';
        if (!self::validId($id)) {
            throw new WhatsAppError('Meta did not accept the attachment.');
        }
        return $id;
    }

    public function download(string $number, string $id): string
    {
        $meta = $this->graph($id, ['phone_number_id' => $number]);
        $url = $meta['url'] ?? '';
        if (!is_string($url) || !self::validMediaUrl($url) || (int) ($meta['file_size'] ?? 0) > self::MAX_MEDIA) {
            throw new WhatsAppError('Meta returned an unsupported attachment.');
        }
        $bytes = $this->request($url, null, self::MAX_MEDIA);
        if (isset($meta['sha256'])) {
            $checksum = is_string($meta['sha256']) ? $meta['sha256'] : '';
            $computed = hash('sha256', $bytes, true);
            if (!hash_equals(bin2hex($computed), strtolower($checksum)) && !hash_equals(base64_encode($computed), $checksum)) {
                throw new WhatsAppError('The attachment did not match Meta’s checksum.');
            }
        }
        return $bytes;
    }

    public function approvedTemplates(string $waba): array
    {
        $query = ['fields' => 'name,language,status,components,parameter_format', 'limit' => 100];
        $rows = [];
        for ($page = 0; $page < 10; $page++) {
            $response = $this->graph($waba . '/message_templates', $query);
            if (!is_array($response['data'] ?? null)) {
                throw new WhatsAppError('Meta did not return a template list.');
            }
            foreach ($response['data'] as $entry) {
                if (!is_array($entry) || ($entry['status'] ?? '') !== 'APPROVED' || ($entry['parameter_format'] ?? '') === 'NAMED'
                    || !preg_match('/^[a-z0-9_]{1,128}$/D', $entry['name'] ?? '')
                    || !preg_match('/^[a-zA-Z_]{1,24}$/D', $entry['language'] ?? '')) {
                    continue;
                }
                $template = ['name' => $entry['name'], 'language' => $entry['language'], 'body' => '', 'header' => ''];
                foreach ($entry['components'] ?? [] as $component) {
                    $type = $component['type'] ?? '';
                    if ($type === 'BODY' || ($type === 'HEADER' && ($component['format'] ?? '') === 'TEXT')) {
                        $template[strtolower($type)] = (string) ($component['text'] ?? '');
                    } elseif ($type !== 'FOOTER' && $type !== 'BUTTONS') {
                        continue 2;
                    } elseif ($type === 'BUTTONS') {
                        foreach ($component['buttons'] ?? [] as $button) {
                            if (!in_array($button['type'] ?? '', ['URL', 'PHONE_NUMBER', 'QUICK_REPLY'], true)
                                || str_contains((string) ($button['url'] ?? ''), '{{')) {
                                continue 3;
                            }
                        }
                    }
                }
                if ($template['body'] !== '') {
                    $rows[] = $template;
                }
            }
            if (empty($response['paging']['next'])) {
                return $rows;
            }
            $cursor = $response['paging']['cursors']['after'] ?? '';
            if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 2048 || ($query['after'] ?? null) === $cursor) {
                break;
            }
            $query['after'] = $cursor;
        }
        throw new WhatsAppError('Meta returned an incomplete template list.');
    }

    public static function templatePayload(array $row, array $input): array
    {
        $template = ['name' => $row['name'], 'language' => ['code' => $row['language']]];
        foreach (['header', 'body'] as $component) {
            preg_match_all('/\{\{([1-9][0-9]?)\}\}/', $row[$component], $matches);
            $count = $matches[1] ? max(array_map('intval', $matches[1])) : 0;
            $values = $input[$component] ?? [];
            if (!is_array($values) || count($values) !== $count || $count > 20) {
                throw new WhatsAppError('Fill in every template variable.');
            }
            if ($count) {
                $parameters = [];
                foreach (array_values($values) as $value) {
                    if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 1024 || preg_match('/[\r\n\t]/', $value)) {
                        throw new WhatsAppError('Each template variable must be a single line of text.');
                    }
                    $parameters[] = ['type' => 'text', 'text' => $value];
                }
                $template['components'][] = ['type' => $component, 'parameters' => $parameters];
            }
        }
        return ['type' => 'template', 'template' => $template];
    }
}
