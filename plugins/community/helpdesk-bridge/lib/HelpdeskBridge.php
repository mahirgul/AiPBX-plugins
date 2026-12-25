<?php

declare(strict_types=1);

require_once __DIR__ . '/HelpdeskHttp.php';
require_once __DIR__ . '/HelpdeskConnector.php';
require_once __DIR__ . '/connectors/Glpi.php';
require_once __DIR__ . '/connectors/Zammad.php';
require_once __DIR__ . '/connectors/OsTicket.php';
require_once __DIR__ . '/connectors/Redmine.php';
require_once __DIR__ . '/connectors/CustomHttp.php';
require_once __DIR__ . '/connectors/Email.php';

/**
 * Opens tickets on the configured helpdesk for signed-in PBX users and remembers them
 * (sys_plugin_kv): collection "tickets" (one per ticket), "refs" (dedup of the same chat
 * message / call) and "log" (every attempt, for the administrator).
 */
final class HelpdeskBridge
{
    public const SLUG = 'helpdesk-bridge';
    public const CONNECTORS = [
        'glpi' => HelpdeskGlpi::class,
        'zammad' => HelpdeskZammad::class,
        'osticket' => HelpdeskOsTicket::class,
        'redmine' => HelpdeskRedmine::class,
        'custom' => HelpdeskCustomHttp::class,
        'email' => HelpdeskEmail::class,
    ];
    public const PRIORITIES = ['low', 'normal', 'high'];
    private const MAX_TITLE = 200;
    private const MAX_DESCRIPTION = 20000;

    /** @return class-string<HelpdeskConnector> */
    public static function connector(array $settings): string
    {
        $key = (string) ($settings['connector'] ?? '');
        if (!isset(self::CONNECTORS[$key])) {
            throw new InvalidArgumentException('Choose a helpdesk in the settings.');
        }
        return self::CONNECTORS[$key];
    }

    /**
     * The settings a connector reads, trimmed; base_url checked.
     *
     * @return array<string, string>
     */
    public static function config(array $settings): array
    {
        $cfg = array_map(static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $settings);
        $key = (string) ($cfg['connector'] ?? '');
        if (in_array($key, ['glpi', 'zammad', 'osticket', 'redmine'], true)) {
            $cfg['base_url'] = HelpdeskHttp::baseUrl($cfg['base_url'] ?? '', ($cfg['allow_http'] ?? '') === '1');
        }
        return $cfg;
    }

    /** Called when the administrator saves the settings. */
    public static function validateSettings(array $settings): void
    {
        if (($settings['enabled'] ?? '') !== '1' && trim((string) ($settings['connector'] ?? '')) === '') {
            return;
        }
        $cfg = self::config($settings);
        $class = self::connector($settings);
        if ($class === HelpdeskCustomHttp::class) {
            HelpdeskCustomHttp::validate($cfg);
        } elseif ($class === HelpdeskEmail::class) {
            HelpdeskEmail::test($cfg, static fn(array $r): array => []);
        } elseif ($class === HelpdeskRedmine::class && trim($cfg['redmine_project'] ?? '') === '') {
            throw new InvalidArgumentException('Redmine: set the project identifier.');
        }
    }

    /**
     * The ticket for a user's form or chat/call action.
     *
     * @param array<string, mixed> $user sys_users row (id, username, full_name, email, extension)
     * @param array<string, mixed> $input title, description, priority, source, reference
     * @return array<string, mixed>
     */
    public static function buildTicket(array $user, array $input): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($input['title'] ?? '')) ?? '');
        $description = trim(str_replace("\r\n", "\n", (string) ($input['description'] ?? '')));
        if ($title === '' && $description !== '') {
            $title = mb_substr(trim(strtok($description, "\n") ?: ''), 0, 80);
        }
        if ($title === '') {
            throw new InvalidArgumentException('Write a title or a description.');
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            $title = mb_substr($title, 0, self::MAX_TITLE - 1) . '…';
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new InvalidArgumentException('The description is too long.');
        }
        $priority = (string) ($input['priority'] ?? 'normal');
        $source = (string) ($input['source'] ?? 'manual');
        $reference = (string) ($input['reference'] ?? '');
        if (!preg_match('/^[A-Za-z0-9:._-]{0,100}$/', $reference)) {
            throw new InvalidArgumentException('Invalid reference.');
        }
        return [
            'title' => $title,
            'description' => $description !== '' ? $description : $title,
            'priority' => in_array($priority, self::PRIORITIES, true) ? $priority : 'normal',
            'source' => in_array($source, ['chat', 'call', 'manual'], true) ? $source : 'manual',
            'reference' => $reference,
            'requester' => [
                'name' => (string) ($user['full_name'] ?? '') ?: (string) ($user['username'] ?? ''),
                'email' => filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $user['email'] : '',
                'login' => (string) ($user['username'] ?? ''),
                'extension' => (string) ($user['extension'] ?? ''),
            ],
        ];
    }

    private static function ticketCollection(int $uid): string
    {
        return 'tickets_' . max(0, $uid);
    }

    /**
     * Open a ticket for a user. The same reference (chat message, call) opens one ticket only.
     *
     * @return array{ticket: array<string, mixed>, existing: bool}
     */
    public static function open(array $user, array $input, array $settings, ?callable $send = null): array
    {
        if (($settings['enabled'] ?? '') !== '1') {
            throw new RuntimeException('Opening tickets is switched off.');
        }
        $class = self::connector($settings);
        $cfg = self::config($settings);
        $ticket = self::buildTicket($user, $input);
        $uid = (int) ($user['id'] ?? 0);
        $userCol = self::ticketCollection($uid);
        $refKey = $ticket['reference'] !== '' ? hash('sha256', $class::key() . '|' . $uid . '|' . $ticket['reference']) : '';
        if ($refKey !== '') {
            $known = PluginManager::kvGet(self::SLUG, 'refs', $refKey)['value'] ?? null;
            $stored = is_string($known)
                ? (PluginManager::kvGet(self::SLUG, $userCol, $known)['value']
                    ?? PluginManager::kvGet(self::SLUG, 'tickets', $known)['value']
                    ?? null)
                : null;
            if (is_array($stored)) {
                return ['ticket' => $stored, 'existing' => true];
            }
        }
        $send ??= static fn(array $req): array => HelpdeskHttp::send($req);
        $entry = ['at' => time(), 'user' => $uid, 'extension' => $ticket['requester']['extension'], 'connector' => $class::key(),
            'source' => $ticket['source'], 'title' => mb_substr($ticket['title'], 0, 80)];
        try {
            $res = $class::create($ticket, $cfg, $send);
        } catch (Throwable $e) {
            self::log($entry + ['result' => 'error', 'detail' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e instanceof InvalidArgumentException ? $e : new RuntimeException($e->getMessage(), 0, $e);
        }
        $key = $class::key() . '-' . preg_replace('/[^A-Za-z0-9-]/', '_', $res['id']);
        $stored = [
            'key' => $key, 'connector' => $class::key(), 'id' => $res['id'], 'number' => $res['number'], 'url' => $res['url'],
            'owner' => $uid, 'extension' => $ticket['requester']['extension'], 'title' => $ticket['title'],
            'source' => $ticket['source'], 'reference' => $ticket['reference'], 'created_at' => time(),
            'state' => 'new', 'closed' => false, 'checked_at' => 0,
        ];
        PluginManager::kvSet(self::SLUG, $userCol, $key, $stored);
        if ($refKey !== '') {
            PluginManager::kvSet(self::SLUG, 'refs', $refKey, $key);
        }
        self::log($entry + ['result' => 'created', 'number' => $res['number']]);
        return ['ticket' => $stored, 'existing' => false];
    }

    /**
     * A user's tickets, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function ticketsOf(int $uid, int $limit = 50): array
    {
        $byKey = [];
        foreach (PluginManager::kvList(self::SLUG, self::ticketCollection($uid), max(50, $limit)) as $row) {
            $v = $row['value'] ?? null;
            if (is_array($v) && (int) ($v['owner'] ?? 0) === $uid) {
                $byKey[(string) ($v['key'] ?? $row['key'] ?? '')] = $v;
            }
        }
        // Fallback for any legacy tickets stored in the shared collection.
        foreach (PluginManager::kvList(self::SLUG, 'tickets', 500) as $row) {
            $v = $row['value'] ?? null;
            if (is_array($v) && (int) ($v['owner'] ?? 0) === $uid) {
                $k = (string) ($v['key'] ?? $row['key'] ?? '');
                $byKey[$k] ??= $v;
            }
        }
        $out = array_values($byKey);
        usort($out, static fn(array $a, array $b): int => (int) $b['created_at'] <=> (int) $a['created_at']);
        return array_slice($out, 0, $limit);
    }

    /**
     * Ask the helpdesk for the state of one of the user's tickets (owner checked).
     *
     * @return array<string, mixed>
     */
    public static function refresh(int $uid, string $key, array $settings, ?callable $send = null): array
    {
        $userCol = self::ticketCollection($uid);
        $col = $userCol;
        $t = PluginManager::kvGet(self::SLUG, $userCol, $key)['value'] ?? null;
        if (!is_array($t)) {
            $t = PluginManager::kvGet(self::SLUG, 'tickets', $key)['value'] ?? null;
            $col = 'tickets';
        }
        if (!is_array($t) || (int) ($t['owner'] ?? 0) !== $uid) {
            throw new InvalidArgumentException('Ticket not found.');
        }
        $class = self::CONNECTORS[$t['connector']] ?? null;
        if ($class === null || ($settings['connector'] ?? '') !== $t['connector']) {
            return $t;
        }
        $send ??= static fn(array $req): array => HelpdeskHttp::send($req);
        $st = $class::status((string) $t['id'], self::config($settings), $send);
        if ($st !== null) {
            $t['state'] = mb_substr($st['state'], 0, 40);
            $t['closed'] = $st['closed'];
        }
        $t['checked_at'] = time();
        PluginManager::kvSet(self::SLUG, $col, $key, $t);
        return $t;
    }

    public static function test(array $settings, ?callable $send = null): string
    {
        $class = self::connector($settings);
        return $class::test(self::config($settings), $send ?? static fn(array $req): array => HelpdeskHttp::send($req));
    }

    private static function log(array $entry): void
    {
        try {
            PluginManager::kvSet(self::SLUG, 'log', bin2hex(random_bytes(8)), $entry);
        } catch (Throwable) {
        }
    }
}
