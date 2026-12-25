<?php
declare(strict_types=1);

/**
 * Device registry and daemon sync helper for the wss-voice-bridge plugin.
 *
 * Stores only token SHA-256 hashes in plugin KV storage (never plaintext tokens).
 * Resolves live Asterisk PJSIP passwords from AiPBX sys_users + SIPHelper and
 * pushes them to the isolated loopback Python daemon over its Unix socket.
 */
final class WssBridgeStore
{
    public const SLUG = 'wss-voice-bridge';
    private const KV_NS = 'devices';
    private const KV_KEY = 'list';

    /** @return list<array<string, mixed>> */
    public static function listDevices(string $slug = self::SLUG): array
    {
        $row = PluginManager::kvGet($slug, self::KV_NS, self::KV_KEY);
        $val = $row['value'] ?? [];
        if (!is_array($val)) {
            return [];
        }
        $out = [];
        foreach ($val as $item) {
            if (is_array($item) && !empty($item['id']) && !empty($item['ext'])) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $devices */
    public static function saveDevices(array $devices, string $slug = self::SLUG): void
    {
        PluginManager::kvSet($slug, self::KV_NS, self::KV_KEY, array_values($devices));
    }

    private static function db(): ?PDO
    {
        if (function_exists('getDB')) {
            $db = getDB();
            return $db instanceof PDO ? $db : null;
        }
        global $pdo;
        return $pdo instanceof PDO ? $pdo : null;
    }

    /** @return list<array{extension: string, full_name: string}> */
    public static function listExtensions(): array
    {
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        $stmt = $pdo->query(
            "SELECT extension, COALESCE(full_name, username, extension) AS full_name
             FROM sys_users
             WHERE extension IS NOT NULL AND TRIM(extension) <> ''
             ORDER BY extension ASC"
        );
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return array{ext: string, sip_user: string, sip_pass: string}|null */
    public static function resolveExtensionCredentials(string $ext): ?array
    {
        $pdo = self::db();
        $ext = trim($ext);
        if ($ext === '' || $pdo === null) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT extension, sip_password FROM sys_users WHERE extension = ? LIMIT 1');
        $stmt->execute([$ext]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $sipMap = class_exists('SIPHelper') ? SIPHelper::getSettings($ext) : [];
        $secret = !empty($sipMap['secret']) ? (string) $sipMap['secret'] : (string) ($row['sip_password'] ?? '');
        if ($secret === '') {
            return null;
        }
        return [
            'ext'      => $ext,
            'sip_user' => $ext,
            'sip_pass' => $secret,
        ];
    }

    /**
     * Create a new WSS client pairing for an existing AiPBX extension.
     * Returns ['device' => ..., 'token' => plaintext_token_once].
     *
     * @return array{device: array<string, mixed>, token: string}
     */
    public static function addDevice(string $ext, string $label = '', string $slug = self::SLUG): array
    {
        $ext = trim($ext);
        $creds = self::resolveExtensionCredentials($ext);
        if ($creds === null) {
            throw new RuntimeException('Selected extension was not found or has no SIP password.');
        }
        $token = bin2hex(random_bytes(24));
        $device = [
            'id'           => bin2hex(random_bytes(8)),
            'ext'          => $ext,
            'label'        => trim(mb_substr($label, 0, 64)),
            'token_hash'   => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 8),
            'enabled'      => true,
            'created_at'   => time(),
        ];
        $devices = self::listDevices($slug);
        $devices[] = $device;
        self::saveDevices($devices, $slug);
        return ['device' => $device, 'token' => $token];
    }

    /** Rotate a device's token and return the new plaintext token once. */
    public static function rotateToken(string $id, string $slug = self::SLUG): string
    {
        $devices = self::listDevices($slug);
        $token = bin2hex(random_bytes(24));
        $found = false;
        foreach ($devices as &$d) {
            if (($d['id'] ?? '') === $id) {
                $d['token_hash'] = hash('sha256', $token);
                $d['token_prefix'] = substr($token, 0, 8);
                $found = true;
                break;
            }
        }
        unset($d);
        if (!$found) {
            throw new RuntimeException('Device not found.');
        }
        self::saveDevices($devices, $slug);
        return $token;
    }

    public static function toggleDevice(string $id, string $slug = self::SLUG): bool
    {
        $devices = self::listDevices($slug);
        $found = false;
        $newState = false;
        foreach ($devices as &$d) {
            if (($d['id'] ?? '') === $id) {
                $d['enabled'] = empty($d['enabled']);
                $newState = (bool) $d['enabled'];
                $found = true;
                break;
            }
        }
        unset($d);
        if (!$found) {
            throw new RuntimeException('Device not found.');
        }
        self::saveDevices($devices, $slug);
        return $newState;
    }

    public static function deleteDevice(string $id, string $slug = self::SLUG): void
    {
        $devices = array_values(array_filter(
            self::listDevices($slug),
            static fn(array $d): bool => ($d['id'] ?? '') !== $id
        ));
        self::saveDevices($devices, $slug);
    }

    /** Push all enabled device credentials to the isolated Python bridge over its Unix socket. */
    public static function syncToDaemon(string $slug = self::SLUG): array
    {
        if (!class_exists('PluginSocketClient')) {
            return ['ok' => false, 'error' => 'PluginSocketClient unavailable'];
        }
        $payload = [];
        foreach (self::listDevices($slug) as $d) {
            if (empty($d['enabled'])) {
                continue;
            }
            $creds = self::resolveExtensionCredentials((string) $d['ext']);
            if ($creds === null) {
                continue;
            }
            $payload[] = [
                'token_hash' => (string) $d['token_hash'],
                'ext'        => $creds['ext'],
                'sip_user'   => $creds['sip_user'],
                'sip_pass'   => $creds['sip_pass'],
                'sip_host'   => '127.0.0.1',
                'sip_port'   => 5060,
                'label'      => (string) ($d['label'] ?? ''),
                'enabled'    => true,
            ];
        }
        try {
            $client = new PluginSocketClient();
            $resp = $client->request($slug, 'POST', '/internal/sync-devices', ['devices' => $payload], 5000);
            $decoded = is_array($resp['json'] ?? null) ? $resp['json'] : json_decode((string) ($resp['body'] ?? ''), true);
            if (($resp['status'] ?? 0) === 200 && is_array($decoded) && !empty($decoded['ok'])) {
                return ['ok' => true, 'configured_devices' => (int) ($decoded['configured_devices'] ?? count($payload))];
            }
            $err = !empty($resp['error'])
                ? (string) $resp['error']
                : (is_array($decoded) && !empty($decoded['error'])
                    ? (string) $decoded['error']
                    : ('Daemon returned HTTP ' . (int) ($resp['status'] ?? 0)));
            return ['ok' => false, 'error' => $err];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** Query live connected devices from the isolated Python bridge daemon. */
    public static function fetchDaemonStatus(string $slug = self::SLUG): array
    {
        if (!class_exists('PluginSocketClient')) {
            return ['ok' => false, 'devices' => [], 'error' => 'PluginSocketClient unavailable'];
        }
        try {
            $client = new PluginSocketClient();
            $resp = $client->request($slug, 'GET', '/internal/status', null, 3000);
            $decoded = is_array($resp['json'] ?? null) ? $resp['json'] : json_decode((string) ($resp['body'] ?? ''), true);
            if (($resp['status'] ?? 0) === 200 && is_array($decoded) && !empty($decoded['ok'])) {
                return [
                    'ok'                 => true,
                    'configured_devices' => (int) ($decoded['configured_devices'] ?? 0),
                    'devices'            => is_array($decoded['devices'] ?? null) ? $decoded['devices'] : [],
                ];
            }
            $err = !empty($resp['error'])
                ? (string) $resp['error']
                : (is_array($decoded) && !empty($decoded['error'])
                    ? (string) $decoded['error']
                    : ('HTTP ' . (int) ($resp['status'] ?? 0)));
            return ['ok' => false, 'devices' => [], 'error' => $err];
        } catch (Throwable $e) {
            return ['ok' => false, 'devices' => [], 'error' => $e->getMessage()];
        }
    }

    public static function buildWssUrl(string $slug = self::SLUG): string
    {
        $host = function_exists('portalEnv') ? trim((string) portalEnv('PORTAL_DOMAIN', '')) : '';
        if ($host === '') {
            $raw = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if (preg_match('/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/D', $raw)) {
                $host = $raw;
            }
        }
        if ($host === '') {
            $host = gethostname() ?: 'pbx.local';
        }
        return 'wss://' . $host . '/api/plugins/' . $slug . '/ws';
    }
}
