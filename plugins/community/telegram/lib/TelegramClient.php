<?php

declare(strict_types=1);

require_once __DIR__ . '/inbox-common.php';

class TelegramError extends RuntimeException
{
}

final class TelegramUnconfirmed extends TelegramError
{
}

final class TelegramConflict extends TelegramError
{
}

final class TelegramClient
{
    public const MAX_FILE = 10 * 1024 * 1024;
    public const MAX_WEBHOOK_BYTES = 2 * 1024 * 1024;

    private const MIME = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/wav' => 'wav',
        'audio/webm' => 'webm', 'video/mp4' => 'mp4',
    ];

    public function __construct(private string $token, private ?Closure $transport = null)
    {
    }

    public static function secretValid(string $secret): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{16,256}$/D', $secret) === 1;
    }

    public static function acceptsWebhook(string $expected, string $actual): bool
    {
        return self::secretValid($expected) && hash_equals($expected, $actual);
    }

    /**
     * Pure normalization of a decoded Telegram update into a private incoming message record.
     *
     * @return array{chat: string, id: string, name: string, username: string, text: string, file: ?string, filename: string, time: string}|null
     */
    public static function parseUpdate(array $update): ?array
    {
        $message = $update['message'] ?? null;
        if (!is_array($message) || ($message['chat']['type'] ?? '') !== 'private'
            || ($message['from']['is_bot'] ?? true) !== false) {
            return null;
        }
        $chat = self::telegramId($message['chat']['id'] ?? null);
        $sender = self::telegramId($message['from']['id'] ?? null);
        $id = self::telegramId($message['message_id'] ?? null);
        if (!$id || !$chat || $chat !== $sender) {
            return null;
        }
        $first = is_string($message['from']['first_name'] ?? null) ? $message['from']['first_name'] : '';
        $last = is_string($message['from']['last_name'] ?? null) ? $message['from']['last_name'] : '';
        $handle = $message['from']['username'] ?? '';
        $handle = is_string($handle) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $handle) ? $handle : '';
        $text = $message['text'] ?? $message['caption'] ?? '';
        $file = $filename = null;
        foreach (['photo', 'document', 'voice', 'audio', 'video', 'sticker'] as $type) {
            if (!is_array($message[$type] ?? null)) {
                continue;
            }
            $item = $message[$type];
            if ($type === 'photo') {
                $item = end($item);
            }
            if (!is_array($item)) {
                break;
            }
            $idValue = self::fileId($item['file_id'] ?? null);
            if ($idValue && (int) ($item['file_size'] ?? 0) <= self::MAX_FILE) {
                $file = $idValue;
                $filename = is_string($item['file_name'] ?? null) ? $item['file_name'] : $type;
            }
            break;
        }
        $time = (int) ($message['date'] ?? 0);
        $time = $time > 0 ? min($time, time()) : time();
        return [
            'chat'     => $chat,
            'id'       => $id,
            'name'     => mb_substr(trim($first . ' ' . $last), 0, 160),
            'username' => $handle,
            'text'     => is_string($text) && $text !== '' ? mb_substr($text, 0, 4096) : ($file ? '' : 'Unsupported Telegram message.'),
            'file'     => $file,
            'filename' => mb_substr((string) $filename, 0, 180),
            'time'     => gmdate('Y-m-d H:i:s', $time),
        ];
    }

    /**
     * Pure, PDO-free Telegram webhook secret validation and update decoding.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, status: int, allow?: string, message?: ?array<string, mixed>}
     */
    public static function parseWebhook(array $input): array
    {
        $method = strtoupper((string) ($input['method'] ?? ''));
        if ($method !== 'POST') {
            return ['ok' => false, 'status' => 405, 'allow' => 'POST'];
        }
        $secret = (string) ($input['webhook_secret'] ?? '');
        $actual = (string) ($input['secret_header'] ?? ($input['headers']['x-telegram-bot-api-secret-token'] ?? ''));
        if (!self::acceptsWebhook($secret, $actual)) {
            return ['ok' => false, 'status' => 403];
        }
        if (!empty($input['body_too_large'])) {
            return ['ok' => false, 'status' => 413];
        }
        $raw = null;
        if (isset($input['body_b64']) && is_string($input['body_b64'])) {
            $raw = base64_decode($input['body_b64'], true);
        } elseif (isset($input['body']) && is_string($input['body'])) {
            $raw = $input['body'];
        }
        if (!is_string($raw)) {
            return ['ok' => false, 'status' => 400];
        }
        if (strlen($raw) > self::MAX_WEBHOOK_BYTES) {
            return ['ok' => false, 'status' => 413];
        }
        $update = json_decode($raw, true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($update)) {
            return ['ok' => false, 'status' => 400];
        }
        return [
            'ok'      => true,
            'status'  => 200,
            'message' => self::parseUpdate($update),
        ];
    }

    public static function telegramId(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $id = (string) $value;
        return preg_match('/^[1-9][0-9]{0,15}$/D', $id) && (int) $id <= 4503599627370495 ? $id : null;
    }

    public static function fileId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,512}$/D', $value) ? $value : null;
    }

    public static function origin(): string
    {
        $host = function_exists('portalEnv') ? (string) portalEnv('PORTAL_DOMAIN', '') : '';
        return preg_match('/^[a-zA-Z0-9.-]+$/D', $host) ? 'https://' . $host : '';
    }

    /**
     * Execute the raw outbound HTTPS call against api.telegram.org.
     * Safe to run inside the isolated systemd DynamicUser sandbox.
     *
     * @param array{fields?: array<string, string>, files?: array<string, array{mime: string, name: string, data_b64: string}>}|null $multipart
     * @param array<string, mixed>|null $directPost
     * @return array{ok: bool, status: int, body: string}
     */
    public static function executeHttp(
        string $token,
        string $path,
        bool $isFile,
        ?string $jsonBody,
        ?array $multipart,
        int $limit,
        ?array $directPost = null
    ): array {
        if (!preg_match('/^[0-9]{1,16}:[A-Za-z0-9_-]{20,128}$/D', $token)) {
            throw new TelegramError('Configure the BotFather token first.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*$/D', $path)) {
            throw new TelegramError('Invalid Telegram API path.');
        }
        $boundedLimit = max(1024, min(self::MAX_FILE, $limit));
        $url = 'https://api.telegram.org/' . ($isFile ? 'file/' : '') . 'bot' . $token . '/' . $path;
        $tmpFiles = [];
        try {
            $postFields = $jsonBody;
            $headers = [];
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
                    if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_FILE) {
                        throw new TelegramError('The attachment exceeds 10 MB or is empty.');
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'aipbx-tg-');
                    if ($tmp === false || file_put_contents($tmp, $raw) !== strlen($raw)) {
                        throw new TelegramUnconfirmed('Failed to stage attachment upload.');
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
            $body = '';
            $opts = [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $boundedLimit): int {
                    if (strlen($body) + strlen($chunk) > $boundedLimit) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if ($headers !== []) {
                $opts[CURLOPT_HTTPHEADER] = $headers;
            }
            if (!$isFile && $postFields !== null) {
                $opts[CURLOPT_POSTFIELDS] = $postFields;
            }
            curl_setopt_array($curl, $opts);
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            return [
                'ok'     => $ok !== false,
                'status' => $status,
                'body'   => $body,
            ];
        } finally {
            foreach ($tmpFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    private function request(string $path, array|string|null $data, int $limit): string
    {
        if (!preg_match('/^[0-9]{1,16}:[A-Za-z0-9_-]{20,128}$/D', $this->token)) {
            throw new TelegramError('Configure the BotFather token first.');
        }
        $isFile = $data === null;
        $url = 'https://api.telegram.org/' . ($isFile ? 'file/' : '') . 'bot' . $this->token . '/' . $path;
        if ($this->transport) {
            return ($this->transport)($url, $data, $limit);
        }

        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('telegram')
        ) {
            $jsonBody = is_string($data) ? $data : null;
            $multipart = null;
            if (is_array($data)) {
                $fields = [];
                $files = [];
                foreach ($data as $k => $v) {
                    if ($v instanceof CURLFile) {
                        $filePath = $v->getFilename();
                        $size = is_file($filePath) ? @filesize($filePath) : false;
                        if ($size === false || $size > self::MAX_FILE) {
                            throw new TelegramError('The attachment exceeds 10 MB or is empty.');
                        }
                        $raw = @file_get_contents($filePath);
                        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_FILE) {
                            throw new TelegramError('Could not read attachment upload.');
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
            $http = PluginManager::callServiceHook('telegram', 'httpRequest', [
                'token'     => $this->token,
                'path'      => $path,
                'is_file'   => $isFile,
                'json_body' => $jsonBody,
                'multipart' => $multipart,
                'limit'     => $limit,
            ], 20000);
            $ok = !empty($http['ok']);
            $status = (int) ($http['status'] ?? 0);
            $body = isset($http['body_b64']) ? base64_decode((string) $http['body_b64'], true) : '';
            if (!is_string($body)) {
                throw new TelegramUnconfirmed('Telegram did not confirm the request. Check the conversation before retrying.');
            }
        } else {
            $http = self::executeHttp(
                $this->token,
                $path,
                $isFile,
                is_string($data) ? $data : null,
                null,
                $limit,
                is_array($data) ? $data : null
            );
            $ok = $http['ok'];
            $status = $http['status'];
            $body = $http['body'];
        }

        // Curl diagnostics and Telegram descriptions can include the token or request.
        if ($ok === false || $status >= 500) {
            throw new TelegramUnconfirmed('Telegram did not confirm the request. Check the conversation before retrying.');
        }
        if ($status < 200 || $status >= 300) {
            throw new TelegramError('Telegram refused the request (HTTP ' . $status . ').');
        }
        return $body;
    }

    private function call(string $method, array $parameters = [], bool $multipart = false): mixed
    {
        $input = $multipart ? $parameters : json_encode($parameters ?: (object) [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $reply = json_decode($this->request($method, $input, 2 * 1024 * 1024), true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($reply) || !array_key_exists('ok', $reply)) {
            throw new TelegramUnconfirmed('Telegram returned an invalid response.');
        }
        if ($reply['ok'] !== true) {
            throw new TelegramError('Telegram refused the request.');
        }
        return $reply['result'] ?? null;
    }

    public function bot(): array
    {
        $bot = $this->call('getMe');
        $id = self::telegramId($bot['id'] ?? null);
        $name = $bot['username'] ?? null;
        if (!$id || ($bot['is_bot'] ?? false) !== true || !is_string($name) || !preg_match('/^[A-Za-z0-9_]{5,64}$/D', $name)) {
            throw new TelegramError('Telegram did not return a valid bot identity.');
        }
        return ['id' => $id, 'username' => $name];
    }

    public function register(string $secret): void
    {
        $base = self::origin();
        if ($base === '' || !self::secretValid($secret)) {
            throw new TelegramError('Configure the portal domain and a valid webhook secret.');
        }
        if ($this->call('setWebhook', ['url' => $base . '/api/plugins/telegram/webhook', 'secret_token' => $secret,
            'allowed_updates' => ['message'], 'max_connections' => 8, 'drop_pending_updates' => false]) !== true) {
            throw new TelegramUnconfirmed('Telegram did not confirm the webhook.');
        }
    }

    public function send(string $chat, string $text, ?array $upload = null): string
    {
        if ($upload) {
            $isVoice = ($upload['mime'] ?? '') === 'audio/ogg'
                && PluginInboxAudioHelper::isOggOpus((string) ($upload['data'] ?? ''));
            $field = $isVoice ? 'voice' : 'document';
            $method = $isVoice ? 'sendVoice' : 'sendDocument';
            $parameters = ['chat_id' => $chat, $field => new CURLFile($upload['path'], $upload['mime'], $upload['name'])];
            if ($text !== '') {
                $parameters['caption'] = $text;
            }
            $result = $this->call($method, $parameters, true);
        } else {
            $result = $this->call('sendMessage', ['chat_id' => $chat, 'text' => $text]);
        }
        return self::telegramId($result['message_id'] ?? null)
            ?? throw new TelegramUnconfirmed('Telegram did not return the sent message ID.');
    }

    public static function fileName(string $hint, string $extension): string
    {
        $stem = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(str_replace('\\', '/', $hint), PATHINFO_FILENAME)) ?: 'attachment';
        return substr($stem, 0, 120) . '.' . $extension;
    }

    public static function inspect(string $bytes, string $name): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_FILE) {
            throw new TelegramError('The attachment exceeds 10 MB or is empty.');
        }
        $rawMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $mime = is_string($rawMime) ? PluginInboxAudioHelper::normalizeMediaMime($rawMime, $bytes) : '';
        if (!isset(self::MIME[$mime])) {
            throw new TelegramError('Unsupported attachment format.');
        }
        return ['mime' => $mime, 'name' => self::fileName($name, self::MIME[$mime])];
    }

    public function download(string $id): string
    {
        if (!self::fileId($id)) {
            throw new TelegramError('Unknown attachment.');
        }
        $result = $this->call('getFile', ['file_id' => $id]);
        $path = $result['file_path'] ?? '';
        if (!is_string($path) || strlen($path) > 1024 || (int) ($result['file_size'] ?? 0) > self::MAX_FILE
            || !preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*$/D', $path)) {
            throw new TelegramError('Telegram did not return a supported attachment.');
        }
        return $this->request($path, null, self::MAX_FILE);
    }
}
