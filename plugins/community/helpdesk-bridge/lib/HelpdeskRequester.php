<?php

declare(strict_types=1);

/**
 * Who a ticket is for, and what was said before it.
 *
 * Whoever handles a colleague's problem from a chat message or a call opens the ticket for that
 * colleague: the helpdesk then knows whom to answer, and the colleague finds the ticket among
 * their own. Everything is worked out on the server from the reference, never taken from the
 * address: a chat message counts only when the person clicking takes part in its conversation;
 * a call only for the support roles, and only when the PBX confirms it: a recent call record
 * between the two extensions (call-<id>), or the two of them in the same call right now
 * (call-live-<n>, from the channels Asterisk reports).
 *
 * Read-only queries on the core tables sys_users, chat_messages, chat_participants and cdrs, and
 * the core's cached `core show channels concise` (CcAsteriskSnapshot).
 */
final class HelpdeskRequester
{
    /** Roles that may open a ticket for the other side of a call. */
    public const SUPPORT_ROLES = ['admin', 'cc_agent', 'cc_manager'];
    /** A finished call counts for this long after it started (the operator panel's recent calls). */
    public const CALL_MAX_AGE = 7 * 86400;

    /**
     * For tests: the lines of `core show channels concise`, in place of the core's snapshot.
     *
     * @var (Closure(): list<string>)|null
     */
    public static ?Closure $channelLines = null;
    /** Chat context: at most this many messages up to the one clicked, written at most this long before it. */
    public const CONTEXT_MAX = 8;
    public const CONTEXT_WINDOW = 1800;

    /**
     * The active PBX user of an extension (not a fax or a device), or null.
     *
     * @return array{id: int, username: string, full_name: string, email: string, extension: string}|null
     */
    public static function userByExtension(PDO $db, string $ext): ?array
    {
        if (!preg_match('/^[0-9]{2,8}$/D', $ext)) {
            return null;
        }
        $st = $db->prepare("SELECT id, username, full_name, email, extension FROM sys_users
            WHERE extension = ? AND is_active = 1 AND COALESCE(is_device, 0) = 0
              AND COALESCE(extension_type, '') <> 'fax' LIMIT 1");
        $st->execute([$ext]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($u)) {
            return null;
        }
        return [
            'id' => (int) $u['id'],
            'username' => (string) $u['username'],
            'full_name' => (string) ($u['full_name'] ?? ''),
            'email' => filter_var($u['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $u['email'] : '',
            'extension' => (string) $u['extension'],
        ];
    }

    /**
     * A chat message the agent may see: in a conversation they still take part in, not deleted.
     *
     * @return array{id: int, conversation_id: int, sender_ext: string, created_at: string}|null
     */
    private static function chatMessage(PDO $db, array $agent, string $reference): ?array
    {
        $agentExt = (string) ($agent['extension'] ?? '');
        if (!preg_match('/^chat-msg-([0-9]{1,18})$/D', $reference, $m) || $agentExt === '') {
            return null;
        }
        $st = $db->prepare("SELECT m.id, m.conversation_id, m.sender_ext, m.created_at FROM chat_messages m
            JOIN chat_participants p ON p.conversation_id = m.conversation_id AND p.extension = ? AND p.left_at IS NULL
            WHERE m.id = ? AND COALESCE(m.is_deleted, 0) = 0 LIMIT 1");
        $st->execute([$agentExt, (int) $m[1]]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? [
            'id' => (int) $row['id'], 'conversation_id' => (int) $row['conversation_id'],
            'sender_ext' => (string) $row['sender_ext'], 'created_at' => (string) $row['created_at'],
        ] : null;
    }

    /**
     * The colleague a ticket from this reference is for, or null when it is for the agent.
     * Chat: the author of a message the agent can see. Call: the internal user at the other end,
     * for support roles only.
     *
     * @param array<string, mixed> $agent the signed-in user
     * @return array{id: int, username: string, full_name: string, email: string, extension: string}|null
     */
    /** Normalized roles of an agent (merges session secondary roles when $agent is the signed-in user). */
    private static function rolesOf(array $agent): array
    {
        $raw = array_merge(
            [(string) ($agent['role'] ?? '')],
            (array) ($agent['roles'] ?? [])
        );
        if (function_exists('userRoles')
            && (int) ($agent['id'] ?? 0) > 0
            && (int) ($agent['id'] ?? 0) === (int) ($_SESSION['user_id'] ?? -1)) {
            $raw = array_merge($raw, userRoles());
        }
        $out = [];
        foreach ($raw as $r) {
            $r = strtolower(trim((string) $r));
            if ($r !== '') {
                $out[$r] = true;
            }
        }
        return array_keys($out);
    }

    public static function colleague(PDO $db, array $agent, string $source, string $reference, string $number = ''): ?array
    {
        $agentExt = (string) ($agent['extension'] ?? '');
        if ($source === 'chat') {
            $msg = self::chatMessage($db, $agent, $reference);
            $ext = $msg['sender_ext'] ?? '';
        } elseif ($source === 'call') {
            $roles = self::rolesOf($agent);
            $number = trim($number);
            $ext = array_intersect($roles, self::SUPPORT_ROLES) !== [] && preg_match('/^[0-9]{2,8}$/D', $number) === 1
                && $number !== $agentExt && self::callBetween($db, $agent, $reference, $number) ? $number : '';
        } else {
            return null;
        }
        if ($ext === '' || $ext === $agentExt) {
            return null;
        }
        $u = self::userByExtension($db, $ext);
        return $u !== null && $u['id'] !== (int) ($agent['id'] ?? 0) ? $u : null;
    }

    /**
     * Does the PBX confirm that the agent and $number were on this call? call-<id>: a call record
     * of that call, at most CALL_MAX_AGE old, between the two (or, for whom the operator panel
     * lists every call — admin, "view all calls" —, with $number on it). call-live-<n>: both in
     * the same call now.
     */
    private static function callBetween(PDO $db, array $agent, string $reference, string $number): bool
    {
        $agentExt = (string) ($agent['extension'] ?? '');
        if (preg_match('/^call-live-[0-9]{1,16}$/D', $reference) === 1) {
            return preg_match('/^[0-9]{2,8}$/D', $agentExt) === 1 && self::inTheSameCallNow($agentExt, $number);
        }
        if (preg_match('/^call-([A-Za-z0-9._:-]{1,64})$/D', $reference, $m) !== 1) {
            return false;
        }
        $seesAll = in_array('admin', self::rolesOf($agent), true) || !empty($agent['can_view_all_cdrs']);
        if ($agentExt === '' && !$seesAll) {
            return false;
        }
        // The same reading as the operator panel (cc_actions/cdrs.php): the other party is the
        // extension called when the agent called, the caller otherwise.
        $sql = 'SELECT 1 FROM cdrs WHERE call_id = ? AND start_time >= ? AND ((caller_num = ? AND agent_extension = ?)
            OR (caller_num = ?' . ($seesAll ? '' : ' AND agent_extension = ?') . ')) LIMIT 1';
        $params = [$m[1], date('Y-m-d H:i:s', time() - self::CALL_MAX_AGE), $agentExt, $number, $number];
        if (!$seesAll) {
            $params[] = $agentExt;
        }
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            return $st->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Are both extensions on the same call now? Their channels (desk phone, web phone, app) must
     * share a bridge, or bridges joined by a Local channel pair (a queue member reached through
     * Local/…). Nothing reported, nothing confirmed.
     */
    private static function inTheSameCallNow(string $extA, string $extB): bool
    {
        try {
            $lines = self::$channelLines !== null ? (self::$channelLines)()
                : (class_exists('CcAsteriskSnapshot') ? CcAsteriskSnapshot::lines('core show channels concise') : []);
        } catch (Throwable $e) {
            return false;
        }
        $parent = [];
        $find = static function (string $b) use (&$parent): string {
            while (isset($parent[$b]) && $parent[$b] !== $b) {
                $b = $parent[$b];
            }
            return $b;
        };
        $localBridge = [];
        $bridgesA = [];
        $bridgesB = [];
        $endpoint = static fn(string $ext): string => '#^PJSIP/' . preg_quote($ext, '#') . '-(sip|webrtc|mob-webrtc)-#';
        foreach ($lines as $line) {
            $f = explode('!', trim((string) $line));
            // Channel!Context!Exten!Priority!State!Application!Data!CallerID!Account!PeerAccount!AMA!Duration!BridgeID!Uniqueid
            if (count($f) < 14 || $f[12] === '') {
                continue;
            }
            [$chan, $bridge] = [$f[0], $f[12]];
            if (preg_match('#^(Local/[^;]+);[12]$#', $chan, $lm) === 1) {
                if (isset($localBridge[$lm[1]])) {
                    $parent[$find($bridge)] = $find($localBridge[$lm[1]]);
                } else {
                    $localBridge[$lm[1]] = $bridge;
                }
            }
            if (preg_match($endpoint($extA), $chan) === 1) {
                $bridgesA[] = $bridge;
            }
            if (preg_match($endpoint($extB), $chan) === 1) {
                $bridgesB[] = $bridge;
            }
        }
        foreach ($bridgesA as $a) {
            foreach ($bridgesB as $b) {
                if ($find($a) === $find($b)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * What was written in the conversation up to the message clicked (text messages, newest last).
     *
     * @return list<array{at: string, name: string, text: string}>
     */
    public static function chatContext(PDO $db, array $agent, string $reference): array
    {
        $msg = self::chatMessage($db, $agent, $reference);
        if ($msg === null) {
            return [];
        }
        $st = $db->prepare("SELECT m.sender_ext, m.message, m.created_at, u.full_name FROM chat_messages m
            LEFT JOIN sys_users u ON u.extension = m.sender_ext
            WHERE m.conversation_id = ? AND m.id <= ? AND COALESCE(m.is_deleted, 0) = 0 AND m.msg_type = 'text'
            ORDER BY m.id DESC LIMIT " . self::CONTEXT_MAX);
        $st->execute([$msg['conversation_id'], $msg['id']]);
        $from = strtotime($msg['created_at']);
        $from = $from === false ? 0 : $from - self::CONTEXT_WINDOW;
        $out = [];
        foreach (array_reverse($st->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $at = strtotime((string) $r['created_at']);
            if ($at === false || $at < $from) {
                continue;   // an older chat is not part of this problem
            }
            $text = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', (string) ($r['message'] ?? '')));
            if ($text === '') {
                continue;
            }
            $name = trim((string) ($r['full_name'] ?? '')) ?: (string) $r['sender_ext'];
            $out[] = ['at' => substr((string) $r['created_at'], 11, 5), 'name' => $name . ' (' . $r['sender_ext'] . ')', 'text' => $text];
        }
        return $out;
    }

    /** The description followed by who wrote the ticket for whom ($template: "page.opened_for_line"). */
    public static function withOpenerLine(string $description, string $template, array $agent, array $for): string
    {
        return rtrim($description) . "\n\n" . sprintf($template, HelpdeskBridge::label($agent), HelpdeskBridge::label($for));
    }

    /** The context as plain text for the ticket description: "[19:01] Name (1001): text" per line. */
    public static function contextText(array $context): string
    {
        $lines = [];
        foreach ($context as $c) {
            $lines[] = '[' . $c['at'] . '] ' . $c['name'] . ': ' . str_replace("\n", "\n    ", $c['text']);
        }
        return implode("\n", $lines);
    }
}
