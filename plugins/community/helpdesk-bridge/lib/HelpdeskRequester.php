<?php

declare(strict_types=1);

/**
 * Who a ticket is for, and what was said before it.
 *
 * Whoever handles a colleague's problem from a chat message or a call opens the ticket for that
 * colleague: the helpdesk then knows whom to answer, and the colleague finds the ticket among
 * their own. Everything is worked out on the server from the reference, never taken from the
 * address: a chat message counts only when the person clicking takes part in its conversation,
 * a call (whose live reference cannot be checked) only for the support roles.
 *
 * Read-only queries on the core tables sys_users, chat_messages and chat_participants.
 */
final class HelpdeskRequester
{
    /** Roles that may open a ticket for the other side of a call. */
    public const SUPPORT_ROLES = ['admin', 'cc_agent', 'cc_manager'];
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
    public static function colleague(PDO $db, array $agent, string $source, string $reference, string $number = ''): ?array
    {
        $agentExt = (string) ($agent['extension'] ?? '');
        if ($source === 'chat') {
            $msg = self::chatMessage($db, $agent, $reference);
            $ext = $msg['sender_ext'] ?? '';
        } elseif ($source === 'call') {
            $role = strtolower(trim((string) ($agent['role'] ?? '')));
            $ext = ($reference !== '' && in_array($role, self::SUPPORT_ROLES, true)) ? $number : '';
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
