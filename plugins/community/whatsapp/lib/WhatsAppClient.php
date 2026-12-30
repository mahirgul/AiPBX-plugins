<?php

declare(strict_types=1);

require_once __DIR__ . '/meta-inbox.php';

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
        'audio/aac' => ['audio', 'aac'], 'audio/wav' => ['audio', 'wav'],
        'audio/webm' => ['audio', 'webm'],
        'video/mp4' => ['video', 'mp4'], 'image/webp' => ['sticker', 'webp'],
    ];

    public function __construct(private array $settings, private ?Closure $transport = null)
    {
    }

    public static function validId(mixed $value): bool
    {
        return PluginMetaClientHelper::validId($value);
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
            && ($host === 'lookaside.fbsbx.com'
                || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+whatsapp\.net$/D', $host) === 1);
    }

    private function graph(string $path, array $query = [], array|string|null $data = null): array
    {
        $url = PluginMetaClientHelper::buildGraphUrl($this->settings['graph_version'] ?? 'v26.0', $path, $query, WhatsAppError::class);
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
        return PluginMetaClientHelper::executeHttp(
            $url,
            $token,
            $jsonBody,
            $multipart,
            $limit,
            $directPost,
            [self::class, 'validMediaUrl'],
            true,
            'Refused non-Meta WhatsApp URL.',
            'Configure the Meta access token first.',
            'aipbx-wa-',
            WhatsAppError::class,
            WhatsAppUnconfirmed::class
        );
    }

    private function request(string $url, array|string|null $data, int $limit): string
    {
        return PluginMetaClientHelper::sendRequest(
            'whatsapp',
            $url,
            $this->settings['access_token'] ?? '',
            true,
            'Configure the Meta access token first.',
            $data,
            $limit,
            $this->transport,
            [self::class, 'executeHttp'],
            WhatsAppError::class,
            WhatsAppUnconfirmed::class
        );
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
        return PluginMetaClientHelper::inspectMedia($bytes, self::MEDIA);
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
