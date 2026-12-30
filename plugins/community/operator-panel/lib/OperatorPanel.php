<?php
declare(strict_types=1);

/**
 * Operator Panel: one live picture of the PBX for the operator panel.
 *
 * collect() reads Asterisk (only CLI commands www-data may run: pjsip show endpoints,
 * core show channels concise, queue show, parking show, confbridge list) and the database;
 * build() turns those raw answers into the JSON the page draws. build() and the parse*()
 * functions are pure so they can be tested with fixtures, without Asterisk.
 *
 * state() keeps the last picture for CACHE_SECONDS in a shared file, so ten operators
 * polling every two seconds cost one round of CLI commands, not ten.
 */
final class OperatorPanel
{
    public const CACHE_SECONDS = 1.5;

    /** Device legs of an extension: PJSIP/<ext>-sip-…, PJSIP/<ext>-webrtc-…, PJSIP/<ext>-mob-webrtc-… */
    public const DEVICE_RE = '#^PJSIP/([0-9]+)-(sip|webrtc|mob-webrtc)-[0-9a-f]+$#iD';

    // ------------------------------------------------------------------ access

    /** Roles allowed by the plugin setting (comma separated). */
    public static function allowedRoles(array $settings): array
    {
        $raw = (string) ($settings['visible_roles'] ?? 'admin,cc_manager,read_only_admin');
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($r) => $r !== ''));
    }

    public static function userMayView(array $user, array $settings): bool
    {
        return array_intersect(self::rolesOf($user), self::allowedRoles($settings)) !== [];
    }

    /** The signed-in user's roles (a user may hold several); the user row's role outside a session. */
    public static function rolesOf(array $user): array
    {
        $roles = function_exists('userRoles') ? userRoles() : [];
        return $roles !== [] ? $roles : [(string) ($user['role'] ?? '')];
    }

    /**
     * Returns allowed extension map (ext => true) when a non-admin cc_manager is scoped to
     * specific queues via CcBoardRepository, or null when unrestricted (e.g. admin / no scope repo).
     *
     * @return array<string, true>|null
     */
    public static function scopedExtensionsFor(array $user): ?array
    {
        $roles = self::rolesOf($user);
        if (in_array('admin', $roles, true) || !in_array('cc_manager', $roles, true)) {
            return null;
        }
        if (!class_exists('CcBoardRepository') || !method_exists('CcBoardRepository', 'boardVisibleQueues')) {
            return null;
        }
        try {
            $visibleQueues = CcBoardRepository::boardVisibleQueues();
            if ($visibleQueues === null) {
                return null;
            }
            if (!method_exists('CcBoardRepository', 'membersOfQueues')) {
                return [];
            }
            $members = CcBoardRepository::membersOfQueues($visibleQueues);
            $allowed = [];
            foreach ((array) $members as $m) {
                $e = is_array($m) ? trim((string) ($m['extension'] ?? $m['ext'] ?? '')) : trim((string) $m);
                if ($e !== '') {
                    $allowed[$e] = true;
                }
            }
            $own = trim((string) ($user['extension'] ?? ''));
            if ($own !== '') {
                $allowed[$own] = true;
            }
            return $allowed;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Restrict state payload to a cc_manager's assigned queues and queue members when applicable. */
    public static function scopeStateForUser(array $state, array $user): array
    {
        $roles = self::rolesOf($user);
        if (in_array('admin', $roles, true) || !in_array('cc_manager', $roles, true)) {
            return $state;
        }
        if (!class_exists('CcBoardRepository') || !method_exists('CcBoardRepository', 'boardVisibleQueues')) {
            return $state;
        }
        try {
            $visibleQueues = CcBoardRepository::boardVisibleQueues();
            if ($visibleQueues === null) {
                return $state;
            }
            $allowedQueues = array_fill_keys(array_map('strval', (array) $visibleQueues), true);
            $allowedExts = self::scopedExtensionsFor($user) ?? [];
            if (is_array($state['queues'] ?? null)) {
                $state['queues'] = array_values(array_filter(
                    $state['queues'],
                    static fn(array $q): bool => isset($allowedQueues[(string) ($q['name'] ?? '')])
                ));
            }
            if (is_array($state['extensions'] ?? null)) {
                $state['extensions'] = array_values(array_filter(
                    $state['extensions'],
                    static fn(array $e): bool => isset($allowedExts[(string) ($e['ext'] ?? '')])
                ));
            }
            if (is_array($state['groups'] ?? null)) {
                $filteredGroups = [];
                foreach ($state['groups'] as $g) {
                    $exts = array_values(array_filter(
                        (array) ($g['exts'] ?? []),
                        static fn($e): bool => isset($allowedExts[(string) $e])
                    ));
                    if ($exts !== []) {
                        $filteredGroups[] = ['name' => (string) ($g['name'] ?? ''), 'exts' => $exts];
                    }
                }
                $state['groups'] = $filteredGroups;
            }
            // Hide PBX-wide parking/conferences/trunks for queue-scoped non-admin managers.
            $state['parking'] = [];
            $state['conferences'] = [];
            $state['trunks'] = [];
        } catch (\Throwable $e) {
            $state['queues'] = [];
            $state['extensions'] = [];
            $state['groups'] = [];
            $state['parking'] = [];
            $state['conferences'] = [];
            $state['trunks'] = [];
        }
        return $state;
    }

    /**
     * Extensions starred by $userId in Contacts & Favorites (sys_user_favorites).
     * Applied per-request after the shared state() cache so operators never share favorites.
     *
     * @return list<string>
     */
    public static function favoriteExtensionsForUser(int $userId): array
    {
        if ($userId <= 0 || !function_exists('getDB')) {
            return [];
        }
        try {
            $st = getDB()->prepare(
                "SELECT u.extension
                   FROM sys_user_favorites f
                   INNER JOIN sys_users u ON u.id = f.target_user_id
                  WHERE f.user_id = ?
                    AND u.is_active = 1
                    AND u.extension IS NOT NULL
                    AND u.extension <> ''"
            );
            $st->execute([$userId]);
            return array_values(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Marks each extension in $state with `favorite` according to $favoriteExts. Pure.
     *
     * @param list<string> $favoriteExts
     */
    public static function applyUserFavorites(array $state, array $favoriteExts): array
    {
        $favMap = array_fill_keys(array_map('strval', $favoriteExts), true);
        if (is_array($state['extensions'] ?? null)) {
            foreach ($state['extensions'] as &$extRow) {
                $extRow['favorite'] = isset($favMap[(string) ($extRow['ext'] ?? '')]);
            }
            unset($extRow);
        }
        return $state;
    }

    // ------------------------------------------------------------------ live state

    /** The cached picture, or a fresh one. Never throws. */
    public static function state(array $settings): array
    {
        $file = self::cacheFile();
        if ($file !== null) {
            $cached = self::readCache($file);
            if ($cached !== null) {
                return $cached;
            }
        }
        $lock = $file !== null ? @fopen($file . '.lock', 'c') : false;
        $held = false;
        if ($lock !== false) {
            // One request asks Asterisk; the others wait briefly for its answer.
            for ($i = 0; $i < 50 && !($held = flock($lock, LOCK_EX | LOCK_NB)); $i++) {
                usleep(20000);
                if (($cached = self::readCache($file)) !== null) {
                    fclose($lock);
                    return $cached;
                }
            }
        }
        try {
            if ($held && ($cached = self::readCache($file)) !== null) {
                return $cached;
            }
            $started = microtime(true);
            try {
                $state = self::build(self::collect(), $settings, $started);
            } catch (\Throwable $e) {
                error_log('operator-panel: ' . $e->getMessage());
                $state = self::build(['asterisk' => false], $settings, $started);
            }
            if ($held) {
                $invalidated = (float) @file_get_contents(dirname($file) . '/invalidated');
                if ($started > $invalidated) {
                    $tmp = $file . '.' . getmypid() . '.tmp';
                    if (@file_put_contents($tmp, json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
                        @chmod($tmp, 0640);
                        @rename($tmp, $file);
                    }
                }
            }
            return $state;
        } finally {
            if ($lock !== false) {
                fclose($lock);
            }
        }
    }

    /** Raw answers from Asterisk and the database. */
    public static function collect(): array
    {
        $db = getDB();
        $raw = ['asterisk' => true];

        $raw['users'] = $db->query(
            "SELECT id, extension, full_name, dnd_enabled FROM sys_users
              WHERE extension IS NOT NULL AND extension <> '' AND is_active = 1
                AND COALESCE(extension_type, 'sip') <> 'fax'
              ORDER BY CAST(extension AS UNSIGNED), extension"
        )->fetchAll(PDO::FETCH_ASSOC);
        $raw['queues_db'] = self::safeRows($db, 'SELECT queue_name, title FROM pbx_queues WHERE is_active = 1');
        $raw['trunks_db'] = self::safeRows($db, 'SELECT trunk_name, title, is_active FROM pbx_trunks ORDER BY sort_order, id');
        $raw['conferences_db'] = self::safeRows($db, 'SELECT room_number, title FROM pbx_conferences WHERE is_active = 1 ORDER BY room_number');
        $raw['push_extensions'] = self::collectPushReachableExtensions($db);

        $endpoints = self::cli('pjsip show endpoints');
        $raw['asterisk'] = $endpoints !== null;
        $raw['endpoints'] = $endpoints ?? [];
        $raw['channels'] = class_exists('CcAsteriskSnapshot')
            ? CcAsteriskSnapshot::lines('core show channels concise')
            : (self::cli('core show channels concise') ?? []);
        $raw['queue_show'] = class_exists('CcAsteriskSnapshot')
            ? CcAsteriskSnapshot::lines('queue show')
            : (self::cli('queue show') ?? []);
        $raw['parking'] = self::cli('parking show default') ?? [];

        $raw['confbridge'] = self::cli('confbridge list') ?? [];
        $raw['confbridge_rooms'] = [];
        foreach (self::parseConfbridgeList($raw['confbridge']) as $room => $count) {
            if ($count > 0 && preg_match('/^[0-9A-Za-z_-]{1,32}$/D', (string) $room)) {
                $raw['confbridge_rooms'][$room] = self::cli('confbridge list ' . $room) ?? [];
            }
        }
        return $raw;
    }

    /** Turns raw answers into the page's JSON. Pure. */
    public static function build(array $raw, array $settings, ?float $generatedAt = null): array
    {
        $endpoints = self::parseEndpoints($raw['endpoints'] ?? []);
        $channels = self::parseChannels($raw['channels'] ?? []);
        $queues = self::parseQueueShow($raw['queue_show'] ?? []);
        $names = [];
        foreach ($raw['users'] ?? [] as $u) {
            $names[(string) $u['extension']] = (string) ($u['full_name'] ?? '');
        }

        // Per-extension: paused in any queue (with reason) and queue count.
        $agent = [];
        foreach ($queues as $q) {
            foreach ($q['members'] as $m) {
                $a = &$agent[$m['ext']];
                $a['queues'] = ($a['queues'] ?? 0) + 1;
                if ($m['paused']) {
                    $a['paused'] = true;
                    $a['reason'] = $a['reason'] ?? $m['reason'];
                }
                unset($a);
            }
        }

        $calls = self::callsByExtension($channels);
        $pushMap = array_fill_keys(array_map('strval', (array) ($raw['push_extensions'] ?? [])), true);
        $extensions = [];
        foreach ($raw['users'] ?? [] as $u) {
            $ext = (string) $u['extension'];
            $dnd = !empty($u['dnd_enabled']);
            $pushReachable = isset($pushMap[$ext]);
            $dev = [
                'sip' => self::registered($endpoints[$ext . '-sip'] ?? null),
                'webrtc' => self::registered($endpoints[$ext . '-webrtc'] ?? null),
                'mobile' => self::registered($endpoints[$ext . '-mob-webrtc'] ?? null),
            ];
            $call = $calls[$ext][0] ?? null;
            if ($call !== null) {
                unset($call['leg']);
            }
            if ($call !== null && isset($names[$call['other']])) {
                $call['other_name'] = $names[$call['other']];
            }
            $extensions[] = [
                'user_id' => isset($u['id']) ? (int) $u['id'] : 0,
                'ext' => $ext,
                'name' => (string) ($u['full_name'] ?? ''),
                'state' => self::extensionState($ext, $endpoints, $call, $dnd, !empty($raw['asterisk']), $pushReachable),
                'dnd' => $dnd,
                'devices' => $dev,
                'push_reachable' => $pushReachable,
                'call' => $call,
                'calls' => count($calls[$ext] ?? []),
                'paused' => !empty($agent[$ext]['paused']),
                'pause_reason' => (string) ($agent[$ext]['reason'] ?? ''),
                'queues' => (int) ($agent[$ext]['queues'] ?? 0),
                'favorite' => false,
            ];
        }

        // Queues: database order and titles, live figures from Asterisk.
        $outQueues = [];
        $titles = [];
        foreach ($raw['queues_db'] ?? [] as $q) {
            $titles[(string) $q['queue_name']] = (string) ($q['title'] ?? '');
        }
        foreach (array_unique(array_merge(array_keys($titles), array_keys($queues))) as $name) {
            $q = $queues[$name] ?? ['waiting' => 0, 'strategy' => '', 'holdtime' => 0, 'talktime' => 0,
                'completed' => 0, 'abandoned' => 0, 'sl' => '', 'members' => [], 'callers' => []];
            foreach ($q['members'] as &$m) {
                $m['name'] = $names[$m['ext']] ?? $m['name'];
            }
            unset($m);
            foreach ($q['callers'] as &$c) {
                $c['cid'] = $channels[$c['channel']]['cid'] ?? '';
                unset($c['channel']);
            }
            unset($c);
            $outQueues[] = ['name' => $name, 'title' => $titles[$name] ?? ''] + $q;
        }

        $parking = [];
        foreach (self::parseParking($raw['parking'] ?? []) as $p) {
            $ch = $channels[$p['channel']] ?? null;
            $parking[] = [
                'space' => $p['space'],
                'cid' => $ch['cid'] ?? '',
                'from' => preg_replace('#^PJSIP/([0-9]+)(-.*)?$#', '$1', $p['from']),
                'duration' => $ch['duration'] ?? 0,
            ];
        }

        $confCounts = self::parseConfbridgeList($raw['confbridge'] ?? []);
        $conferences = [];
        $seenRooms = [];
        foreach ($raw['conferences_db'] ?? [] as $c) {
            $room = (string) $c['room_number'];
            $seenRooms[$room] = true;
            $conferences[] = ['room' => $room, 'title' => (string) ($c['title'] ?? ''),
                'members' => self::confMembers($raw['confbridge_rooms'][$room] ?? [], $names)];
        }
        foreach ($confCounts as $room => $n) {
            if (!isset($seenRooms[$room]) && $n > 0) {
                $conferences[] = ['room' => (string) $room, 'title' => '',
                    'members' => self::confMembers($raw['confbridge_rooms'][$room] ?? [], $names)];
            }
        }

        $trunks = [];
        foreach ($raw['trunks_db'] ?? [] as $t) {
            $name = (string) $t['trunk_name'];
            $active = 0;
            foreach ($channels as $chan => $_) {
                if (preg_match('#^PJSIP/' . preg_quote($name, '#') . '-[0-9a-f]+$#i', (string) $chan)) {
                    $active++;
                }
            }
            $trunks[] = [
                'name' => $name,
                'title' => (string) ($t['title'] ?? ''),
                'enabled' => (bool) ($t['is_active'] ?? true),
                'status' => self::classify($endpoints[$name] ?? null) ?? 'unknown',
                'calls' => $active,
            ];
        }

        return [
            'ok' => true,
            'asterisk' => !empty($raw['asterisk']),
            'generated_at' => $generatedAt ?? microtime(true),
            'extensions' => $extensions,
            'groups' => self::groups((string) ($settings['groups'] ?? ''), array_column($extensions, 'ext')),
            'queues' => $outQueues,
            'parking' => $parking,
            'conferences' => $conferences,
            'trunks' => $trunks,
        ];
    }

    // ------------------------------------------------------------------ parsers

    /** `pjsip show endpoints` → [endpoint => "Not in use" | "In use" | "Unavailable" …] */
    public static function parseEndpoints(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*Endpoint:\s+([^\s\/]+)(?:\/\S+)?\s+(.+?)\s+\d+\s+of\s+\S+\s*$/i', (string) $line, $m)) {
                $out[trim($m[1])] = trim($m[2]);
            }
        }
        return $out;
    }

    /**
     * `core show channels concise` (14 '!'-separated columns: channel, context, exten, priority,
     * state, application, data, caller id, account, peer account, ama flags, duration, bridge, uniqueid).
     */
    public static function parseChannels(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $c = explode('!', (string) $line);
            if (count($c) < 14 || $c[0] === '') {
                continue;
            }
            $out[$c[0]] = [
                'context' => $c[1], 'exten' => $c[2], 'state' => $c[4], 'app' => $c[5], 'data' => $c[6],
                'cid' => trim($c[7]), 'duration' => (int) $c[11], 'bridge' => $c[12], 'uid' => trim($c[13]),
            ];
        }
        return $out;
    }

    /** `queue show` → [queue => {waiting, strategy, holdtime, talktime, completed, abandoned, sl, members[], callers[]}] */
    public static function parseQueueShow(array $lines): array
    {
        $queues = [];
        $cur = null;
        $section = '';
        foreach ($lines as $line) {
            $line = preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", '', (string) $line);
            $t = trim($line);
            if (preg_match('/^([A-Za-z0-9_-]+)\s+has\s+(\d+)\s+calls?\b(.*)$/i', $t, $m)) {
                $cur = $m[1];
                $rest = $m[3];
                $queues[$cur] = [
                    'waiting' => (int) $m[2],
                    'strategy' => preg_match("/in '([^']+)' strategy/", $rest, $s) ? $s[1] : '',
                    'holdtime' => preg_match('/\((\d+)s holdtime/', $rest, $s) ? (int) $s[1] : 0,
                    'talktime' => preg_match('/(\d+)s talktime/', $rest, $s) ? (int) $s[1] : 0,
                    'completed' => preg_match('/\bC:(\d+)/', $rest, $s) ? (int) $s[1] : 0,
                    'abandoned' => preg_match('/\bA:(\d+)/', $rest, $s) ? (int) $s[1] : 0,
                    'sl' => preg_match('/\bSL:([0-9.]+%)/', $rest, $s) ? $s[1] : '',
                    'members' => [],
                    'callers' => [],
                ];
                $section = '';
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if (preg_match('/^(Members|Callers):/i', $t, $m)) {
                $section = strtolower($m[1]);
                continue;
            }
            if (preg_match('/^No (Members|Callers)/i', $t)) {
                continue;
            }
            if ($section === 'callers' && preg_match('/^(\d+)\.\s+(\S+)\s+\(wait:\s*(?:(\d+):)?(\d+):(\d+)/', $t, $m)) {
                $queues[$cur]['callers'][] = [
                    'pos' => (int) $m[1],
                    'channel' => $m[2],
                    'wait' => (int) $m[3] * 3600 + (int) $m[4] * 60 + (int) $m[5],
                ];
                continue;
            }
            // "Name (Local/300@…)" or just "Local/300@… (…)" when the member has no display name.
            if ($section === 'members' && preg_match('#^(.*?)\s*\(?(?:PJSIP|Local|SIP)/([0-9]+)(?![0-9])#i', $t, $m)) {
                $status = 'unknown';
                foreach (['Not in use' => 'idle', 'In use' => 'busy', 'Ring+Inuse' => 'busy', 'Busy' => 'busy',
                          'On Hold' => 'busy', 'Ringing' => 'ringing', 'Unavailable' => 'offline', 'Invalid' => 'offline'] as $k => $v) {
                    if (stripos($t, '(' . $k . ')') !== false) {
                        $status = $v;
                        break;
                    }
                }
                $paused = (bool) preg_match('/\(paused(?::([^)]*?))?(?: was \d+ secs? ago)?\)/i', $t, $p);
                $queues[$cur]['members'][] = [
                    'ext' => $m[2],
                    'name' => trim($m[1]),
                    'status' => $status,
                    'paused' => $paused,
                    'reason' => $paused ? trim((string) ($p[1] ?? '')) : '',
                    'taken' => preg_match('/has taken (\d+) calls?/', $t, $n) ? (int) $n[1] : 0,
                    'dynamic' => stripos($t, '(dynamic)') !== false,
                ];
            }
        }
        return $queues;
    }

    /** `parking show default` (one "Space / Channel / Parker Dial String" block per call). */
    public static function parseParking(array $lines): array
    {
        $calls = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\s*(Space|Channel|Parker Dial String)\s*:\s*(.*?)\s*$/', (string) $line, $m)) {
                continue;
            }
            if ($m[1] === 'Space') {
                $calls[] = ['space' => $m[2], 'channel' => '', 'from' => ''];
            } elseif ($calls) {
                $calls[count($calls) - 1][$m[1] === 'Channel' ? 'channel' : 'from'] = $m[2];
            }
        }
        return $calls;
    }

    /** `confbridge list` → [room => users] */
    public static function parseConfbridgeList(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/^(\S+)\s+(\d+)\s+(\d+)\s+(Yes|No|locked|unlocked)\b/i', trim((string) $line), $m)) {
                $out[$m[1]] = (int) $m[2];
            }
        }
        return $out;
    }

    /** `confbridge list <room>` → [{cid, muted, admin}] */
    public static function parseConfbridgeRoom(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('#^((?:PJSIP|Local)/\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)$#i', trim((string) $line), $m)) {
                $out[] = [
                    'channel' => $m[1],
                    'cid' => trim($m[6]),
                    'muted' => str_contains($m[2], 'm'),
                    'admin' => str_contains($m[2], 'A'),
                ];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The calls of each extension, from its device legs.
     * A leg the PBX dialed (AppDial) is an incoming call and carries the caller's number;
     * a leg the phone started is an outgoing call to its Exten.
     */
    public static function callsByExtension(array $channels): array
    {
        $members = [];
        foreach ($channels as $name => $c) {
            if ($c['bridge'] !== '') {
                $members[$c['bridge']][] = $name;
            }
        }
        $peer = static function (string $chan) use ($channels, $members): ?string {
            $b = $channels[$chan]['bridge'] ?? '';
            foreach ($b !== '' ? $members[$b] : [] as $other) {
                if ($other !== $chan) {
                    return $other;
                }
            }
            return null;
        };

        $out = [];
        foreach ($channels as $name => $c) {
            if (!preg_match(self::DEVICE_RE, $name, $m)) {
                continue;
            }
            $ext = $m[1];
            $other = $peer($name);
            // A Local pair in between (queues, ring groups): continue on the other half's bridge.
            if ($other !== null && preg_match('#^(Local/.*);([12])$#', $other, $lm)) {
                $other = $peer($lm[1] . ';' . ($lm[2] === '2' ? '1' : '2'));
            }
            $incoming = strcasecmp($c['app'], 'AppDial') === 0;
            $otherCid = $other !== null ? ($channels[$other]['cid'] ?? '') : '';
            if ($incoming) {
                $number = $otherCid !== '' && $otherCid !== $ext ? $otherCid : $c['cid'];
            } else {
                $exten = in_array($c['exten'], ['s', 'h', ''], true) ? '' : $c['exten'];
                $number = $exten !== '' ? $exten : $otherCid;
            }
            $state = match (strtolower($c['state'])) {
                'ringing' => 'ringing',
                'ring', 'dialing' => 'dialing',
                'up' => 'talking',
                default => 'dialing',
            };
            $where = '';
            if (strcasecmp($c['app'], 'ConfBridge') === 0) {
                $where = 'conference:' . explode(',', $c['data'])[0];
            } elseif (stripos($c['app'], 'VoiceMail') === 0) {
                $where = 'voicemail';
            } elseif (strcasecmp($c['app'], 'ChanSpy') === 0) {
                $where = 'spy';
            }
            $out[$ext][] = [
                // id: the device leg's uniqueid, so an action hits the call the operator saw and not
                // a newer one. leg: its channel name, for the server only (build() leaves it out).
                'id' => $c['uid'],
                'leg' => $name,
                'dir' => $incoming ? 'in' : 'out',
                'other' => $where === '' ? $number : '',
                'state' => $state,
                'duration' => $c['duration'],
                'where' => $where,
            ];
        }
        // The most relevant call first: talking, then ringing, then dialing.
        $rank = ['talking' => 0, 'ringing' => 1, 'dialing' => 2];
        foreach ($out as &$list) {
            usort($list, static fn($a, $b) => [$rank[$a['state']], -$a['duration']] <=> [$rank[$b['state']], -$b['duration']]);
        }
        return $out;
    }

    /** @return 'offline'|'available'|'standby'|'ringing'|'dialing'|'busy'|'dnd'|'unknown' */
    public static function extensionState(string $ext, array $endpoints, ?array $call, bool $dnd, bool $asteriskOk, bool $pushReachable = false): string
    {
        if ($call !== null) {
            return match ($call['state']) {
                'ringing' => 'ringing',
                'dialing' => 'dialing',
                default => 'busy',
            };
        }
        $cls = [];
        $ringing = false;
        foreach (['-sip', '-webrtc', '-mob-webrtc'] as $s) {
            $raw = $endpoints[$ext . $s] ?? null;
            $cls[] = self::classify($raw);
            $ringing = $ringing || strcasecmp((string) $raw, 'Ringing') === 0;
        }
        if (in_array('busy', $cls, true)) {
            return 'busy';
        }
        if ($ringing) {
            return 'ringing';
        }
        if (!$asteriskOk) {
            return 'unknown';
        }
        if (in_array('idle', $cls, true)) {
            return $dnd ? 'dnd' : 'available';
        }
        if ($dnd) {
            return 'dnd';
        }
        return $pushReachable ? 'standby' : 'offline';
    }

    /** Same classes as AsteriskHelper::classifyStatus(). */
    public static function classify(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $r = strtolower($raw);
        if (str_contains($r, 'not in use')) {
            return 'idle';
        }
        if (str_contains($r, 'in use') || in_array($r, ['ring+inuse', 'on hold', 'busy'], true)) {
            return 'busy';
        }
        if (str_contains($r, 'unavailable') || str_contains($r, 'unreachable')) {
            return 'down';
        }
        return 'unknown';
    }

    private static function registered(?string $raw): bool
    {
        $c = self::classify($raw);
        return $c === 'idle' || $c === 'busy' || strcasecmp((string) $raw, 'Ringing') === 0;
    }

    /**
     * Button groups from the setting, one per line: "Sales: 100-119, 150". Extensions in no group
     * go to a last group without a name. No setting: one group with every extension.
     *
     * @return list<array{name: string, exts: list<string>}>
     */
    public static function groups(string $setting, array $exts): array
    {
        $groups = [];
        $placed = [];
        foreach (preg_split('/\r?\n/', $setting) as $line) {
            if (!preg_match('/^\s*([^:=]+?)\s*[:=]\s*(.+)$/', $line, $m)) {
                continue;
            }
            $members = [];
            foreach (preg_split('/[\s,;]+/', $m[2]) as $part) {
                if (preg_match('/^(\d+)-(\d+)$/', $part, $r)) {
                    foreach ($exts as $e) {
                        if (ctype_digit($e) && strlen($e) <= 18 && (int) $e >= (int) $r[1] && (int) $e <= (int) $r[2]) {
                            $members[] = $e;
                        }
                    }
                } elseif ($part !== '' && in_array($part, $exts, true)) {
                    $members[] = $part;
                }
            }
            $members = array_values(array_unique($members));
            if ($members !== []) {
                $groups[] = ['name' => mb_substr($m[1], 0, 60), 'exts' => $members];
                $placed += array_fill_keys($members, true);
            }
        }
        $rest = array_values(array_filter($exts, static fn($e) => !isset($placed[$e])));
        if ($rest !== []) {
            $groups[] = ['name' => '', 'exts' => $rest];
        }
        return $groups;
    }

    private static function confMembers(array $lines, array $names): array
    {
        $out = [];
        foreach (self::parseConfbridgeRoom($lines) as $m) {
            $ext = preg_match(self::DEVICE_RE, $m['channel'], $d) ? $d[1] : '';
            $out[] = ['cid' => $m['cid'], 'ext' => $ext, 'name' => $names[$ext] ?? '', 'muted' => $m['muted'], 'admin' => $m['admin']];
        }
        return $out;
    }

    /** `core show channels concise` straight from Asterisk, past every cache; null when it did not answer. */
    public static function freshChannels(): ?array
    {
        return self::cli('core show channels concise');
    }

    /** After a call changed: the next poll of any panel asks Asterisk again. */
    public static function invalidate(): void
    {
        if (class_exists('CcAsteriskSnapshot')) {
            CcAsteriskSnapshot::invalidate();   // writes the marker readCache() honours
        }
        if (($file = self::cacheFile()) !== null) {
            @unlink($file);
        }
    }

    /** Tests replace the Asterisk CLI: fn(string $command): ?array. */
    public static ?\Closure $cliRunner = null;

    /** One CLI command; null when Asterisk did not answer. */
    private static function cli(string $command): ?array
    {
        if (self::$cliRunner !== null) {
            return (self::$cliRunner)($command);
        }
        if (class_exists('AsteriskHelper', false) && method_exists('AsteriskHelper', 'execCLI')) {
            $res = AsteriskHelper::execCLI($command, true);
            if (empty($res['success'])) {
                return null;
            }
            $out = (string) ($res['output'] ?? '');
            return $out === '' ? [] : preg_split('/\r?\n/', rtrim($out, "\r\n"));
        }
        $lines = [];
        $exit = 1;
        @exec('asterisk -rx ' . escapeshellarg($command) . ' 2>/dev/null', $lines, $exit);
        if ($exit !== 0) {
            return null;
        }
        $joined = implode("\n", $lines);
        if (preg_match('/Unable to connect to remote asterisk|You don\'t have permissions to run/i', $joined)) {
            return null;
        }
        return $lines;
    }

    /** @return list<string> */
    private static function collectPushReachableExtensions(PDO $db): array
    {
        try {
            if (function_exists('getSystemSetting')) {
                $pushOn = (string) getSystemSetting('push_enabled', '0') === '1'
                    && ((string) getSystemSetting('push_provider', 'none') !== 'none'
                        || (string) getSystemSetting('push_apns_enabled', '0') === '1');
                if (!$pushOn) {
                    return [];
                }
            }
            $rows = $db->query(
                "SELECT DISTINCT d.extension, u.allowed_phone_mode
                   FROM sys_mobile_devices d
                   INNER JOIN sys_users u ON u.extension = d.extension AND u.is_active = 1
                  WHERE d.is_active = 1
                    AND d.push_type <> 'none'
                    AND d.updated_at >= (NOW() - INTERVAL 45 DAY)
                    AND ((d.fcm_token IS NOT NULL AND d.fcm_token <> '') OR (d.voip_token IS NOT NULL AND d.voip_token <> ''))"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $out = [];
            foreach ($rows as $r) {
                $ext = trim((string) ($r['extension'] ?? ''));
                if ($ext === '') {
                    continue;
                }
                $modes = function_exists('parsePhoneModes')
                    ? parsePhoneModes($r['allowed_phone_mode'] ?? null)
                    : ['web', 'mobil', 'sip', 'video'];
                if (in_array('mobil', $modes, true)) {
                    $out[] = $ext;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function safeRows(PDO $db, string $sql): array
    {
        try {
            return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function cacheFile(): ?string
    {
        $dir = '/var/lib/aipbx/cc-snapshot';
        return is_dir($dir) && is_writable($dir) ? $dir . '/operator-panel.json' : null;
    }

    private static function readCache(string $file): ?array
    {
        $raw = @file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || !isset($data['generated_at'])) {
            return null;
        }
        $age = microtime(true) - (float) $data['generated_at'];
        // A mutating call-center action invalidates CcAsteriskSnapshot; honour that too.
        $invalidated = (float) @file_get_contents(dirname($file) . '/invalidated');
        return ($age >= 0 && $age < self::CACHE_SECONDS && (float) $data['generated_at'] > $invalidated) ? $data : null;
    }
}
