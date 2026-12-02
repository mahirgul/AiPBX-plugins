<?php

declare(strict_types=1);

final class HubSpotRejected extends RuntimeException {}

final class HubSpotCalls
{
    private const API = 'https://api.hubapi.com';
    private const CONTACT_SEARCH = '/crm/v3/objects/contacts/search';

    public static function validateToken(string $token): void
    {
        if (!preg_match('/\A[A-Za-z0-9._~-]{12,512}\z/D', $token)) {
            throw new InvalidArgumentException('Save a valid HubSpot private app token first.');
        }
    }

    public static function request(string $token, string $path, ?array $payload = null): array
    {
        self::validateToken($token);
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f]/', $path)) {
            throw new InvalidArgumentException('Invalid HubSpot API path.');
        }

        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $body = '';
        $curl = curl_init(self::API . $path);
        if ($curl === false) {
            throw new RuntimeException('HubSpot HTTP client could not be initialized.');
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
            throw new RuntimeException('HubSpot did not return a complete response.');
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (in_array($status, [400, 401, 403, 404, 422, 429], true)) {
            throw new HubSpotRejected("HubSpot rejected request with HTTP {$status}.");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("HubSpot returned HTTP {$status}.");
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new RuntimeException('HubSpot returned an invalid response.');
        }
        return $json;
    }

    public static function testConnection(callable $request): void
    {
        $result = $request('/crm/v3/objects/contacts?limit=1&properties=phone');
        if (!is_array($result['results'] ?? null)) {
            throw new RuntimeException('HubSpot did not return a contact list.');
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

    private static function displayNumber(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (!preg_match('/\A\+?[0-9 ().-]{1,40}\z/D', $value)) {
            return '';
        }
        $digits = preg_replace('/\D/', '', $value);
        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    public static function prepare(array $data, string $instanceId): ?array
    {
        $direction = $data['direction'] ?? null;
        $outcome = $data['outcome'] ?? null;
        $linkedId = $data['linkedid'] ?? null;
        $started = is_string($data['started_at'] ?? null) ? strtotime($data['started_at']) : false;
        if (!in_array($direction, ['inbound', 'outbound'], true)
            || !in_array($outcome, ['answered', 'missed', 'abandoned'], true)
            || !is_string($linkedId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $linkedId)
            || strlen($instanceId) < 1 || strlen($instanceId) > 64
            || $started === false || $started <= 0) {
            return null;
        }

        $callerNum = is_array($data['caller'] ?? null) ? ($data['caller']['number'] ?? null) : null;
        $calleeNum = is_array($data['callee'] ?? null) ? ($data['callee']['number'] ?? null) : null;
        $from = self::displayNumber($callerNum);
        $to = self::displayNumber($calleeNum);
        $external = self::phone($direction === 'inbound' ? $callerNum : $calleeNum);
        if (strlen($external) < 7 || strlen($external) > 15) {
            return null;
        }

        return [
            'key' => hash('sha256', $instanceId . ':' . $linkedId . ':' . $started),
            'number' => $external,
            'raw_number' => trim((string) ($direction === 'inbound' ? $callerNum : $calleeNum)),
            'properties' => [
                'hs_timestamp' => gmdate('Y-m-d\TH:i:s\Z', $started),
                'hs_call_title' => 'AiPBX ' . $direction . ' call',
                'hs_call_direction' => strtoupper($direction),
                'hs_call_duration' => (string) (max(0, min(86400, (int) ($data['talk_seconds'] ?? 0))) * 1000),
                'hs_call_status' => $outcome === 'answered' ? 'COMPLETED' : 'NO_ANSWER',
                'hs_call_body' => 'AiPBX call outcome: ' . $outcome,
                'hs_call_from_number' => $from,
                'hs_call_to_number' => $to !== '' ? $to : self::displayNumber($data['did'] ?? null),
            ],
        ];
    }

    public static function findContact(callable $request, string $number, string $rawNumber): ?string
    {
        $searchDigits = strlen($number) > 7 ? substr($number, -7) : $number;
        $result = $request(self::CONTACT_SEARCH, [
            'query' => $searchDigits,
            'properties' => ['phone', 'mobilephone'],
            'limit' => 25,
        ]);
        if (!is_array($result['results'] ?? null)) {
            throw new RuntimeException('HubSpot did not return a search result.');
        }
        if (!empty($result['paging']['next'])) {
            return null;
        }

        $matches = [];
        foreach ($result['results'] as $contact) {
            $id = (string) ($contact['id'] ?? '');
            if (preg_match('/\A[1-9][0-9]{0,17}\z/D', $id) && in_array($number, [
                self::phone($contact['properties']['phone'] ?? null),
                self::phone($contact['properties']['mobilephone'] ?? null),
            ], true)) {
                $matches[] = $id;
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function deliver(PDO $db, callable $request, array $call): array
    {
        $existing = $db->prepare('SELECT 1 FROM plg_hubspot_deliveries WHERE call_key = ?');
        $existing->execute([$call['key']]);
        if ($existing->fetchColumn()) {
            return ['status' => 'duplicate'];
        }

        $contact = self::findContact($request, $call['number'], $call['raw_number']);
        if ($contact === null) {
            return ['status' => 'no_unique_match'];
        }

        // Claim the call before the remote write. A timeout can mean the call was created.
        // Keep ambiguous claims for review instead of sending a second write automatically.
        try {
            $db->prepare("INSERT INTO plg_hubspot_deliveries (call_key, status) VALUES (?, 'claimed')")
                ->execute([$call['key']]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                return ['status' => 'duplicate'];
            }
            throw $error;
        }

        try {
            $result = $request('/crm/v3/objects/calls', [
                'properties' => $call['properties'],
                'associations' => [[
                    'to' => ['id' => $contact],
                    'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 194]],
                ]],
            ]);
            $id = (string) ($result['id'] ?? '');
            if (!preg_match('/\A[0-9]{1,32}\z/D', $id)) {
                throw new RuntimeException('HubSpot did not return a call ID.');
            }
        } catch (HubSpotRejected $error) {
            $db->prepare('DELETE FROM plg_hubspot_deliveries WHERE call_key = ?')->execute([$call['key']]);
            throw $error;
        } catch (Throwable $error) {
            $db->prepare("UPDATE plg_hubspot_deliveries SET status = 'review' WHERE call_key = ?")
                ->execute([$call['key']]);
            throw $error;
        }

        $db->prepare("UPDATE plg_hubspot_deliveries SET status = 'sent', remote_id = ? WHERE call_key = ?")
            ->execute([$id, $call['key']]);
        return ['status' => 'sent', 'remote_id' => $id];
    }
}
