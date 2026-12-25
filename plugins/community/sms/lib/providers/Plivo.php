<?php

declare(strict_types=1);

/**
 * Plivo messaging. Webhook: the Plivo application's Message URL, method POST.
 * Proof: X-Plivo-Signature-V2, base64 HMAC-SHA256 of the URL followed by X-Plivo-Signature-V2-Nonce, keyed with the Auth Token.
 */
final class SmsPlivo extends SmsProvider
{
    public static function id(): string { return 'plivo'; }

    public static function label(): string { return 'Plivo'; }

    public function configured(): bool
    {
        return $this->setting('plivo_auth_id') !== '' && $this->setting('plivo_auth_token') !== '';
    }

    public function send(string $from, string $to, string $text, array $mediaUrls = []): string
    {
        $body = ['src' => ltrim($from, '+'), 'dst' => ltrim($to, '+'), 'text' => $text];
        if ($mediaUrls !== []) {
            $body += ['type' => 'mms', 'media_urls' => array_values($mediaUrls)];
        }
        $id = $this->setting('plivo_auth_id');
        $answer = $this->call('POST', 'https://api.plivo.com/v1/Account/' . rawurlencode($id) . '/Message/',
            [self::basic($id, $this->setting('plivo_auth_token')), 'Content-Type: application/json'], self::json($body));
        return (string) ($answer['message_uuid'][0] ?? '');
    }

    public function inbound(array $request): array
    {
        $p = $request['post'];
        if (!isset($p['From'], $p['To'], $p['MessageUUID'])) {
            return [];
        }
        $media = [];
        for ($i = 0; $i < 10 && !empty($p["Media{$i}"]); $i++) {
            $media[] = (string) $p["Media{$i}"];
        }
        return [['from' => self::e164((string) $p['From']), 'to' => self::e164((string) $p['To']), 'text' => (string) ($p['Text'] ?? ''), 'media' => $media, 'id' => (string) $p['MessageUUID']]];
    }

    public function verify(array $request): bool
    {
        $token = $this->setting('plivo_auth_token');
        if ($token === '') {
            return false;
        }
        $headers = $request['headers'] ?? [];
        $v3Sig = (string) ($headers['x-plivo-signature-v3'] ?? '');
        $v3Nonce = (string) ($headers['x-plivo-signature-v3-nonce'] ?? '');
        if ($v3Sig !== '' || $v3Nonce !== '') {
            return $this->verifyV3($request, $token, $v3Sig, $v3Nonce);
        }
        // Reject unsigned-body V2 signature downgrade unless explicitly opted in.
        if ($this->setting('plivo_allow_v2') !== '1') {
            return false;
        }
        $given = (string) ($headers['x-plivo-signature-v2'] ?? '');
        $nonce = (string) ($headers['x-plivo-signature-v2-nonce'] ?? '');
        if ($given === '' || $nonce === '') {
            return false;
        }
        return hash_equals(base64_encode(hash_hmac('sha256', $request['url'] . $nonce, $token, true)), $given);
    }

    private function verifyV3(array $request, string $token, string $givenHeader, string $nonce): bool
    {
        if ($givenHeader === '' || $nonce === '') {
            return false;
        }
        $p = parse_url((string) ($request['url'] ?? ''));
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return false;
        }
        $base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '');
        $queryParams = [];
        if (isset($p['query']) && $p['query'] !== '') {
            parse_str($p['query'], $queryParams);
        }
        if ($queryParams === [] && !empty($request['query']) && is_array($request['query'])) {
            $queryParams = $request['query'];
        }
        if ($queryParams !== []) {
            ksort($queryParams, SORT_STRING);
            $pairs = [];
            foreach ($queryParams as $k => $v) {
                $pairs[] = $k . '=' . (is_scalar($v) ? (string) $v : '');
            }
            $base .= '?' . implode('&', $pairs);
        }
        $post = is_array($request['post'] ?? null) ? $request['post'] : [];
        if (strtoupper((string) ($request['method'] ?? 'POST')) === 'POST' && $post !== []) {
            ksort($post, SORT_STRING);
            $base .= '.';
            foreach ($post as $k => $v) {
                $base .= $k . (is_scalar($v) ? (string) $v : '');
            }
        }
        $expected = base64_encode(hash_hmac('sha256', $base . '.' . $nonce, $token, true));
        $matched = false;
        foreach (explode(',', $givenHeader) as $candidate) {
            if (hash_equals($expected, trim($candidate))) {
                $matched = true;
            }
        }
        return $matched;
    }
}
