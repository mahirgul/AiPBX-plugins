<?php

declare(strict_types=1);

final class ZendeskRejected extends RuntimeException {}

final class ZendeskCalls
{
    public static function subdomain(string $value): string
    {
        $value = strtolower(trim($value));
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $value)) {
            throw new InvalidArgumentException('Save your Zendesk subdomain without .zendesk.com.');
        }
        return $value;
    }

    public static function validateToken(string $token): void
    {
        if (!preg_match('/\A[A-Za-z0-9._~+\/=\-]{12,512}\z/D', $token)) {
            throw new InvalidArgumentException('Save a valid Zendesk OAuth access token first.');
        }
    }

    public static function request(string $subdomain, string $token, string $path, ?array $payload = null, ?string $key = null): array
    {
        self::validateToken($token);
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f]/', $path)) {
            throw new InvalidArgumentException('Invalid Zendesk API path.');
        }

        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($key !== null) {
            if (!preg_match('/\A[A-Za-z0-9._-]{1,200}\z/D', $key)) {
                throw new InvalidArgumentException('Invalid Zendesk idempotency key.');
            }
            $headers[] = 'Idempotency-Key: aipbx-' . $key;
        }
        $body = '';
        $curl = curl_init('https://' . self::subdomain($subdomain) . '.zendesk.com' . $path);
        if ($curl === false) {
            throw new RuntimeException('Zendesk HTTP client could not be initialized.');
        }
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 256 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Zendesk did not return a complete response.');
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (in_array($status, [400, 401, 403, 404, 422, 429], true)) {
            throw new ZendeskRejected("Zendesk rejected request with HTTP {$status}.");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Zendesk returned HTTP {$status}.");
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new RuntimeException('Zendesk returned an invalid response.');
        }
        return $json;
    }

    public static function testConnection(callable $request): void
    {
        $result = $request('/api/v2/users/me.json');
        if (!in_array($result['user']['role'] ?? null, ['agent', 'admin'], true)) {
            throw new RuntimeException('Zendesk requires an agent or administrator account.');
        }
    }

    private static function phone(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (!preg_match('/\A\+?[0-9 ().-]{7,40}\z/D', $value)) {
            return '';
        }
        $digits = preg_replace('/\D/', '', $value);
        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    public static function prepare(array $data, string $instanceId, string $subdomain): ?array
    {
        $subdomain = self::subdomain($subdomain);
        $outcome = $data['outcome'] ?? null;
        $linkedId = $data['linkedid'] ?? null;
        $started = is_string($data['started_at'] ?? null) ? strtotime($data['started_at']) : false;
        if (($data['direction'] ?? null) !== 'inbound'
            || !in_array($outcome, ['missed', 'abandoned'], true)
            || !is_string($linkedId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $linkedId)
            || strlen($instanceId) < 1 || strlen($instanceId) > 64
            || $started === false || $started <= 0) {
            return null;
        }

        $callerNum = is_array($data['caller'] ?? null) ? ($data['caller']['number'] ?? null) : null;
        $number = self::phone($callerNum);
        if (strlen($number) < 7 || strlen($number) > 15) {
            return null;
        }
        return [
            'key' => hash('sha256', $subdomain . ':' . $instanceId . ':' . $linkedId . ':' . $started),
            'number' => $number,
            'description' => sprintf(
                "AiPBX outcome: %s\nStarted: %s UTC\nWait: %d seconds",
                $outcome,
                gmdate('Y-m-d H:i:s', $started),
                max(0, min(86400, (int) ($data['wait_seconds'] ?? 0)))
            ),
        ];
    }

    public static function findRequester(callable $request, string $number): ?string
    {
        $result = $request('/api/v2/search.json?' . http_build_query([
            'query' => 'type:user role:end-user phone:*' . $number,
            'per_page' => 25,
        ]));
        if (!is_array($result['results'] ?? null)) {
            throw new RuntimeException('Zendesk did not return a user list.');
        }
        if (!empty($result['next_page']) || (int) ($result['count'] ?? 0) > count($result['results'])) {
            return null;
        }

        $matches = [];
        foreach ($result['results'] as $user) {
            $id = (string) ($user['id'] ?? '');
            if (preg_match('/\A[1-9][0-9]{0,17}\z/D', $id) && ($user['role'] ?? null) === 'end-user'
                && ($user['active'] ?? true) === true && empty($user['suspended'])
                && self::phone($user['phone'] ?? null) === $number) {
                $matches[] = $id;
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function deliver(PDO $db, callable $request, array $call): array
    {
        $existing = $db->prepare('SELECT 1 FROM plg_zendesk_deliveries WHERE call_key = ?');
        $existing->execute([$call['key']]);
        if ($existing->fetchColumn()) {
            return ['status' => 'duplicate'];
        }

        $requester = self::findRequester($request, $call['number']);
        if ($requester === null) {
            return ['status' => 'no_unique_match'];
        }

        try {
            $db->prepare("INSERT INTO plg_zendesk_deliveries (call_key, status) VALUES (?, 'claimed')")
                ->execute([$call['key']]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                return ['status' => 'duplicate'];
            }
            throw $error;
        }

        try {
            $response = $request('/api/v2/tickets.json', ['ticket' => [
                'subject' => 'AiPBX missed call — callback requested',
                'requester_id' => (int) $requester,
                'comment' => ['body' => $call['description'], 'public' => false],
                'tags' => ['aipbx_missed_call'],
                'external_id' => 'aipbx-' . $call['key'],
            ]], $call['key']);
            $id = (string) ($response['ticket']['id'] ?? '');
            if (!preg_match('/\A[0-9]{1,32}\z/D', $id)) {
                throw new RuntimeException('Zendesk did not return a ticket ID.');
            }
        } catch (ZendeskRejected $error) {
            $db->prepare('DELETE FROM plg_zendesk_deliveries WHERE call_key = ?')->execute([$call['key']]);
            throw $error;
        } catch (Throwable $error) {
            $db->prepare("UPDATE plg_zendesk_deliveries SET status = 'review' WHERE call_key = ?")
                ->execute([$call['key']]);
            throw $error;
        }

        $db->prepare("UPDATE plg_zendesk_deliveries SET status = 'sent', remote_id = ? WHERE call_key = ?")
            ->execute([$id, $call['key']]);
        return ['status' => 'sent', 'remote_id' => $id];
    }
}
