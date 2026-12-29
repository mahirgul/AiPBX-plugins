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
 * (sys_plugin_kv): "tickets_<uid>" (one per ticket, per user), "refs" (dedup of the same chat
 * message / call), "watch_<n>" (the open tickets whose state the worker checks, see tick())
 * and "log" (every attempt, for the administrator).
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

    /** Helpdesks whose API reports a ticket's state (custom: only with a status address). */
    public const TRACKED = ['glpi', 'zammad', 'redmine', 'custom'];
    /** The open tickets are spread over this many KV collections (each keeps at most 500 items). */
    public const WATCH_SHARDS = 8;
    /** Background state check: one round every 5 minutes at most. */
    public const ROUND_EVERY = 300;
    /** A ticket is asked again at most every 10 minutes. */
    public const MIN_AGE = 600;
    /** At most this many tickets per round. */
    public const ROUND_MAX = 20;
    /**
     * A round goes in slices, one per worker tick (~2 s apart): at most SLICE tickets and SLICE_BUDGET
     * seconds each, so the worker, which also delivers the PBX's events to webhooks and other
     * plugins, is held for about two seconds at worst (a second ticket only after a quick first one).
     */
    public const SLICE = 2;
    public const SLICE_BUDGET = 0.5;
    /** Each background request may take at most this long. */
    public const ROUND_TIMEOUT_MS = 1500;
    /** After an error the next round waits twice as long, up to an hour. */
    public const BACKOFF_MAX = 3600;
    /** A ticket the helpdesk keeps refusing (404…) is no longer checked after this many tries. */
    public const TICKET_MAX_FAILS = 3;
    private const NOT_FOUND = 'Ticket not found.';

    /** Next round time for this process, so the worker's 2-second tick does not read the database. */
    private static int $nextRound = 0;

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
     * @param array<string, mixed>|null $for the colleague the ticket is for (HelpdeskRequester::colleague()):
     *        the requester the helpdesk sees; null when it is the user themselves
     * @return array<string, mixed>
     */
    public static function buildTicket(array $user, array $input, ?array $for = null): array
    {
        $requester = $for ?? $user;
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
                'name' => (string) ($requester['full_name'] ?? '') ?: (string) ($requester['username'] ?? ''),
                'email' => filter_var($requester['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $requester['email'] : '',
                'login' => (string) ($requester['username'] ?? ''),
                'extension' => (string) ($requester['extension'] ?? ''),
            ],
        ];
    }

    private static function ticketCollection(int $uid): string
    {
        return 'tickets_' . max(0, $uid);
    }

    private static function watchCollection(int $uid): string
    {
        return 'watch_' . (max(0, $uid) % self::WATCH_SHARDS);
    }

    /** Whether the configured helpdesk can report ticket states, so a background check makes sense. */
    public static function tracksStates(array $settings): bool
    {
        $key = (string) ($settings['connector'] ?? '');
        return ($settings['enabled'] ?? '') === '1' && in_array($key, self::TRACKED, true)
            && ($key !== 'custom' || trim((string) ($settings['custom_status_url'] ?? '')) !== '');
    }

    /** Put an open ticket on the background check list, or take a closed one off. */
    private static function watch(array $t, int $checkedAt = 0, int $fails = 0): void
    {
        if (!empty($t['copy_of'])) {
            return;   // a colleague's copy follows the opener's ticket (mirror()), it is not checked itself
        }
        $uid = (int) ($t['owner'] ?? 0);
        $key = (string) ($t['key'] ?? '');
        if ($uid <= 0 || $key === '') {
            return;
        }
        if (!empty($t['closed']) || !in_array((string) ($t['connector'] ?? ''), self::TRACKED, true)) {
            PluginManager::kvDelete(self::SLUG, self::watchCollection($uid), $key);
            return;
        }
        PluginManager::kvSet(self::SLUG, self::watchCollection($uid), $key, [
            'uid' => $uid, 'key' => $key, 'connector' => (string) $t['connector'], 'checked_at' => $checkedAt, 'fails' => $fails,
        ]);
    }

    /**
     * Tickets opened before the background check existed join the list the first time their owner's
     * summary or page is shown (a KV write, no helpdesk request).
     *
     * @param list<array<string, mixed>> $tickets the user's tickets (ticketsOf())
     */
    public static function watchUnlisted(array $tickets): void
    {
        foreach ($tickets as $t) {
            if (empty($t['closed']) && empty($t['watched']) && empty($t['copy_of']) && in_array((string) ($t['connector'] ?? ''), self::TRACKED, true)) {
                $t['watched'] = true;
                $uid = (int) ($t['owner'] ?? 0);
                $col = PluginManager::kvGet(self::SLUG, self::ticketCollection($uid), (string) $t['key']) !== null
                    ? self::ticketCollection($uid) : 'tickets';
                PluginManager::kvSet(self::SLUG, $col, (string) $t['key'], $t);
                self::watch($t, (int) ($t['checked_at'] ?? 0));
            }
        }
    }

    /**
     * Open a ticket for a user. The same reference (chat message, call) opens one ticket only.
     * With $for (a colleague, checked by HelpdeskRequester) the colleague is the requester and the
     * ticket is also listed among theirs, its state following the opener's.
     *
     * @return array{ticket: array<string, mixed>, existing: bool}
     */
    public static function open(array $user, array $input, array $settings, ?callable $send = null, ?array $for = null): array
    {
        if (($settings['enabled'] ?? '') !== '1') {
            throw new RuntimeException('Opening tickets is switched off.');
        }
        $class = self::connector($settings);
        $cfg = self::config($settings);
        $uid = (int) ($user['id'] ?? 0);
        $forUid = $for !== null ? (int) ($for['id'] ?? 0) : 0;
        if ($forUid === $uid) {
            $for = null;
            $forUid = 0;
        }
        $ticket = self::buildTicket($user, $input, $for);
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
        $entry = ['at' => time(), 'user' => $uid, 'extension' => (string) ($user['extension'] ?? ''), 'connector' => $class::key(),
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
            'owner' => $uid, 'extension' => (string) ($user['extension'] ?? ''), 'title' => $ticket['title'],
            'source' => $ticket['source'], 'reference' => $ticket['reference'], 'created_at' => time(),
            'state' => 'new', 'closed' => false, 'checked_at' => 0, 'watched' => true,
        ];
        if ($forUid > 0) {
            $stored['for_uid'] = $forUid;
            $stored['for_name'] = self::label($for);
            // The colleague's own list: the same ticket, marked as opened by someone else.
            $copy = $stored;
            unset($copy['for_uid'], $copy['for_name']);
            $copy['owner'] = $forUid;
            $copy['extension'] = (string) ($for['extension'] ?? '');
            $copy['copy_of'] = $uid;
            $copy['opened_by'] = self::label($user);
            $copy['watched'] = false;
            PluginManager::kvSet(self::SLUG, self::ticketCollection($forUid), $key, $copy);
        }
        PluginManager::kvSet(self::SLUG, $userCol, $key, $stored);
        self::watch($stored, time());
        if ($refKey !== '') {
            PluginManager::kvSet(self::SLUG, 'refs', $refKey, $key);
        }
        self::log($entry + ['result' => 'created', 'number' => $res['number']] + ($forUid > 0 ? ['for' => (string) ($for['extension'] ?? '')] : []));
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
     * Ask the helpdesk for the state of one of the user's tickets (owner checked). When the state
     * changes, the person the ticket is for gets a chat notice (chatNotice()), unless they are the
     * one looking now ($background false: a user's own refresh).
     *
     * @return array<string, mixed>
     */
    public static function refresh(int $uid, string $key, array $settings, ?callable $send = null, ?int $now = null, bool $background = false): array
    {
        $userCol = self::ticketCollection($uid);
        $col = $userCol;
        $t = PluginManager::kvGet(self::SLUG, $userCol, $key)['value'] ?? null;
        if (!is_array($t)) {
            $t = PluginManager::kvGet(self::SLUG, 'tickets', $key)['value'] ?? null;
            $col = 'tickets';
        }
        if (!is_array($t) || (int) ($t['owner'] ?? 0) !== $uid) {
            throw new InvalidArgumentException(self::NOT_FOUND);
        }
        $class = self::CONNECTORS[$t['connector']] ?? null;
        if ($class === null || ($settings['connector'] ?? '') !== $t['connector']) {
            return $t;
        }
        $send ??= static fn(array $req): array => HelpdeskHttp::send($req);
        $st = $class::status((string) $t['id'], self::config($settings), $send);
        $before = $t;
        if ($st !== null) {
            $t['state'] = mb_substr($st['state'], 0, 40);
            $t['closed'] = $st['closed'];
        }
        $t['checked_at'] = $now ?? time();
        PluginManager::kvSet(self::SLUG, $col, $key, $t);
        self::watch($t, $t['checked_at']);
        self::mirror($t, $key);
        if ($st !== null && self::stateChanged($before, $t)) {
            [$forUid, $forExt] = self::requester($t, $key);
            if ($background || $forUid !== $uid) {
                self::chatNotice($t, $forExt, $settings);
            }
        }
        return $t;
    }

    /**
     * Whether a check found a new state worth telling. A ticket starts as "new" before its first
     * check: the same word from the helpdesk is no change; an in-house helpdesk may use another
     * word for it, so its first check only counts when the ticket is already closed.
     */
    public static function stateChanged(array $before, array $after): bool
    {
        if (!empty($after['closed']) !== !empty($before['closed'])) {
            return true;
        }
        $old = mb_strtolower(trim((string) ($before['state'] ?? '')));
        $new = mb_strtolower(trim((string) ($after['state'] ?? '')));
        if ($old === $new || $new === '' || $new === 'unknown') {
            return false;
        }
        return !((int) ($before['checked_at'] ?? 0) === 0 && ($before['connector'] ?? '') === 'custom');
    }

    /**
     * The user a ticket is for and their extension: the colleague it was opened for, else its owner.
     *
     * @return array{0: int, 1: string}
     */
    private static function requester(array $t, string $key): array
    {
        $forUid = (int) ($t['for_uid'] ?? 0);
        if ($forUid > 0) {
            $copy = PluginManager::kvGet(self::SLUG, self::ticketCollection($forUid), $key)['value'] ?? null;
            return [$forUid, is_array($copy) && (int) ($copy['owner'] ?? 0) === $forUid ? (string) ($copy['extension'] ?? '') : ''];
        }
        return [(int) ($t['owner'] ?? 0), (string) ($t['extension'] ?? '')];
    }

    /**
     * Tell the person a ticket is for, in the PBX chat, that its state changed (AiPBX 1.87+,
     * PluginChat, scope chat.notice), with a link to the ticket on their Helpdesk page. Off with
     * the "chat_notices" setting; a PBX without chat notices, or a user who left them, is skipped.
     */
    private static function chatNotice(array $t, string $ext, array $settings): void
    {
        if (($settings['chat_notices'] ?? '1') !== '1' || preg_match('/^[0-9]{2,16}$/D', $ext) !== 1) {
            return;
        }
        if (!class_exists('PluginChat', false) && class_exists('PluginManager', false)) {
            $pmFile = (new ReflectionClass('PluginManager'))->getFileName();
            if (is_string($pmFile) && $pmFile !== '') {
                $pcFile = dirname($pmFile) . '/PluginChat.php';
                if (is_file($pcFile)) {
                    require_once $pcFile;
                }
            }
        }
        if (!class_exists('PluginChat')) {
            return;
        }
        $words = (require __DIR__ . '/lang.php')(function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en');
        $closed = !empty($t['closed']);
        $template = $closed
            ? ($words['notice.closed'] ?? 'Ticket #{number} “{title}” is closed ({state}).')
            : ($words['notice.changed'] ?? 'Ticket #{number} “{title}”: {state}.');
        $title = (string) ($t['title'] ?? '');
        $text = strtr($template, [
            '{number}' => ltrim((string) ($t['number'] ?? ''), '#'),
            '{title}' => mb_strlen($title) > 80 ? mb_substr($title, 0, 79) . '…' : $title,
            '{state}' => (string) ($t['state'] ?? ''),
        ]);
        try {
            PluginChat::notice(self::SLUG, $ext, $text, (string) ($t['key'] ?? ''));
        } catch (Throwable) {
            // The scope is missing (an older manifest) or the chat said no: the ticket state is saved anyway.
        }
    }

    /** The other copy of a ticket opened for a colleague takes the state just read. */
    private static function mirror(array $t, string $key): void
    {
        $other = (int) ($t['copy_of'] ?? $t['for_uid'] ?? 0);
        if ($other <= 0) {
            return;
        }
        $col = self::ticketCollection($other);
        $copy = PluginManager::kvGet(self::SLUG, $col, $key)['value'] ?? null;
        if (is_array($copy) && (int) ($copy['owner'] ?? 0) === $other) {
            $copy['state'] = $t['state'] ?? ($copy['state'] ?? '');
            $copy['closed'] = !empty($t['closed']);
            $copy['checked_at'] = (int) ($t['checked_at'] ?? 0);
            PluginManager::kvSet(self::SLUG, $col, $key, $copy);
            if (!empty($copy['closed']) && empty($copy['copy_of'])) {
                self::watch($copy, (int) $copy['checked_at']);
            }
        }
    }

    /** "Name (ext)" for a user row. */
    public static function label(array $u): string
    {
        $name = trim((string) ($u['full_name'] ?? '')) ?: (string) ($u['username'] ?? '');
        $ext = (string) ($u['extension'] ?? '');
        return $ext !== '' ? $name . ' (' . $ext . ')' : $name;
    }

    /**
     * The worker's tick (worker/tick.php, every ~2 s): at most one round every ROUND_EVERY seconds,
     * later after errors. A round asks the helpdesk for the state of the open tickets checked the
     * longest ago (at most ROUND_MAX, at least MIN_AGE since their last check), SLICE tickets per tick,
     * so the operator card and "My tickets" stay current without a request per page view.
     * Never throws: an error in the worker would count towards the plugin's Safe Mode.
     *
     * @return array<string, mixed>|null the round's result, or null when no round was due
     */
    public static function tick(array $settings, ?callable $send = null, ?int $now = null): ?array
    {
        $now ??= time();
        if ($now < self::$nextRound) {
            return null;
        }
        try {
            if (!self::tracksStates($settings)) {
                self::$nextRound = $now + self::ROUND_EVERY;
                return null;
            }
            $state = PluginManager::kvGet(self::SLUG, 'bg', 'state')['value'] ?? [];
            $state = is_array($state) ? $state : [];
            if ($now < (int) ($state['next_at'] ?? 0)) {
                self::$nextRound = (int) $state['next_at'];
                return null;
            }
            // A round still going on (its next slice), or a new one.
            $left = (int) ($state['left'] ?? 0);
            $fresh = $left <= 0;
            $roundAt = $fresh ? $now : (int) ($state['round_at'] ?? $now);
            $left = $fresh ? self::ROUND_MAX : $left;
            // Claim the slice first: a second worker process reading the state now skips it.
            $delay = max(self::ROUND_EVERY, (int) ($state['delay'] ?? self::ROUND_EVERY));
            PluginManager::kvSet(self::SLUG, 'bg', 'state', ['next_at' => $now + $delay] + $state);
            $result = self::round($settings, $send, $now, min(self::SLICE, $left));
            $checked = ($fresh ? 0 : (int) ($state['checked'] ?? 0)) + $result['checked'];
            $closed = ($fresh ? 0 : (int) ($state['closed'] ?? 0)) + $result['closed'];
            $left -= $result['tried'];
            if ($result['error'] !== '') {
                $delay = min(self::BACKOFF_MAX, max(2 * self::ROUND_EVERY, 2 * (int) ($state['delay'] ?? 0)));
                $next = $now + $delay;
                $left = 0;
            } elseif ($result['more'] && $left > 0) {
                $delay = self::ROUND_EVERY;
                $next = $now + 1;   // the next slice at the next tick
            } else {
                $delay = self::ROUND_EVERY;
                $next = max($now + 1, $roundAt + self::ROUND_EVERY);
                $left = 0;
            }
            $state = [
                'at' => $now, 'next_at' => $next, 'delay' => $delay, 'round_at' => $roundAt, 'left' => $left,
                'checked' => $checked, 'closed' => $closed, 'error' => $result['error'],
                'ok_at' => $result['error'] === '' ? $now : (int) ($state['ok_at'] ?? 0),
            ];
            PluginManager::kvSet(self::SLUG, 'bg', 'state', $state);
            self::$nextRound = $state['next_at'];
            return $state;
        } catch (Throwable $e) {
            self::$nextRound = $now + self::ROUND_EVERY;
            return null;
        }
    }

    /** The background check's last result, for the administrator's page. */
    public static function backgroundState(): array
    {
        $state = PluginManager::kvGet(self::SLUG, 'bg', 'state')['value'] ?? [];
        return is_array($state) ? $state : [];
    }

    /** Forget the in-process clock (tests). */
    public static function resetClock(): void
    {
        self::$nextRound = 0;
    }

    /**
     * One slice of a round of the background check: at most $max tickets.
     *
     * @return array{checked: int, closed: int, tried: int, more: bool, error: string}
     */
    private static function round(array $settings, ?callable $send, int $now, int $max): array
    {
        $connector = (string) ($settings['connector'] ?? '');
        $due = [];
        for ($i = 0; $i < self::WATCH_SHARDS; $i++) {
            foreach (PluginManager::kvList(self::SLUG, 'watch_' . $i, 500) as $row) {
                $w = $row['value'] ?? null;
                if (is_array($w) && (int) ($w['uid'] ?? 0) > 0 && is_string($w['key'] ?? null)
                    && ($w['connector'] ?? '') === $connector && $now - (int) ($w['checked_at'] ?? 0) >= self::MIN_AGE) {
                    $due[] = $w;
                }
            }
        }
        usort($due, static fn(array $a, array $b): int => (int) $a['checked_at'] <=> (int) $b['checked_at']);
        $base = $send ?? static fn(array $req): array => HelpdeskHttp::send($req);
        $last = null;
        // Short timeouts here: the worker also delivers the PBX's events.
        $send = static function (array $req) use ($base, &$last): array {
            $req['timeout_ms'] = min(self::ROUND_TIMEOUT_MS, (int) ($req['timeout_ms'] ?? self::ROUND_TIMEOUT_MS));
            return $last = $base($req);
        };
        $started = microtime(true);
        $checked = $closed = $tried = 0;
        foreach (array_slice($due, 0, $max) as $w) {
            if ($tried > 0 && microtime(true) - $started > self::SLICE_BUDGET) {
                break;
            }
            $tried++;
            $last = null;
            try {
                $t = self::refresh((int) $w['uid'], $w['key'], $settings, $send, $now, true);
                $checked++;
                $closed += empty($t['closed']) ? 0 : 1;
            } catch (Throwable $e) {
                $gone = $last === null && $e->getMessage() === self::NOT_FOUND;
                $status = is_array($last) ? (int) ($last['status'] ?? 0) : 0;
                if (!$gone && ($last === null || empty($last['complete']) || $status >= 500 || in_array($status, [401, 403, 429], true))) {
                    // The helpdesk does not answer, refuses the credentials or the settings are wrong:
                    // stop here and wait longer before the next round.
                    return ['checked' => $checked, 'closed' => $closed, 'tried' => $tried, 'more' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
                }
                // This ticket only (gone from the PBX, deleted on the helpdesk…): try it later, then give up.
                $fails = (int) ($w['fails'] ?? 0) + 1;
                if ($gone || $fails >= self::TICKET_MAX_FAILS) {
                    PluginManager::kvDelete(self::SLUG, self::watchCollection((int) $w['uid']), $w['key']);
                } else {
                    PluginManager::kvSet(self::SLUG, self::watchCollection((int) $w['uid']), $w['key'],
                        ['checked_at' => $now, 'fails' => $fails] + $w);
                }
            }
        }
        return ['checked' => $checked, 'closed' => $closed, 'tried' => $tried, 'more' => count($due) > $tried, 'error' => ''];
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
