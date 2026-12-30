<?php

declare(strict_types=1);

require_once __DIR__ . '/meta-inbox.php';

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
        'audio/aac'       => ['audio', 'aac'],
        'audio/wav'       => ['audio', 'wav'],
        'audio/webm'      => ['audio', 'webm'],
        'video/mp4'       => ['video', 'mp4'],
    ];

    public function __construct(private array $settings, private ?Closure $transport = null)
    {
    }

    public static function validId(mixed $value): bool
    {
        return PluginMetaClientHelper::validId($value);
    }

    public static function validMessageId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_.$=:+\/-]{1,240}$/D', $id) === 1;
    }

    public static function validGraphUrl(string $url): bool
    {
        return PluginMetaClientHelper::validGraphUrl($url);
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
        $url = PluginMetaClientHelper::buildGraphUrl($this->settings['graph_version'] ?? 'v26.0', $path, $query, MessengerError::class);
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
        return PluginMetaClientHelper::executeHttp(
            $url,
            $token,
            $jsonBody,
            $multipart,
            $limit,
            $directPost,
            [self::class, 'validMediaUrl'],
            false,
            'Refused non-Meta Messenger URL.',
            'Configure the Meta Page access token first.',
            'aipbx-msg-',
            MessengerError::class,
            MessengerUnconfirmed::class
        );
    }

    private function request(string $url, array|string|null $data, int $limit): string
    {
        return PluginMetaClientHelper::sendRequest(
            'messenger',
            $url,
            $this->settings['page_access_token'] ?? '',
            false,
            'Configure the Meta Page access token first.',
            $data,
            $limit,
            $this->transport,
            [self::class, 'executeHttp'],
            MessengerError::class,
            MessengerUnconfirmed::class
        );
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
        return PluginMetaClientHelper::inspectMedia($bytes, self::MEDIA);
    }

    public function download(string $url): string
    {
        if (!self::validMediaUrl($url)) {
            throw new MessengerError('Meta returned an unsupported attachment URL.');
        }
        return $this->request($url, null, self::MAX_MEDIA);
    }
}
