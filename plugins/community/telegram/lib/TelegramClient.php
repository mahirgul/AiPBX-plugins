<?php

declare(strict_types=1);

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

    private const MIME = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a', 'video/mp4' => 'mp4',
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
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$isFile) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
            if (is_string($data)) {
                curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            }
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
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
            $parameters = ['chat_id' => $chat, 'document' => new CURLFile($upload['path'], $upload['mime'], $upload['name'])];
            if ($text !== '') {
                $parameters['caption'] = $text;
            }
            $result = $this->call('sendDocument', $parameters, true);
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
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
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
