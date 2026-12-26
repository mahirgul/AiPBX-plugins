<?php

declare(strict_types=1);

/**
 * One helpdesk. Every connector receives the same ticket and returns the same result, so the
 * rest of the plugin does not know which helpdesk is behind it.
 *
 * Ticket: [
 *   'title' => string, 'description' => string (plain text), 'priority' => 'low'|'normal'|'high',
 *   'requester' => ['name' => string, 'email' => string, 'login' => string, 'extension' => string],
 *   'source' => 'chat'|'call'|'manual', 'reference' => string (chat message / call id, for dedup),
 * ]
 * Config: the plugin settings (base_url, token, ...), already validated.
 * $send: callable(array $request): array{complete: bool, status: int, body: string, error?: string}
 */
interface HelpdeskConnector
{
    /** Stable key used in the settings (glpi, zammad, ...). */
    public static function key(): string;

    /**
     * @param array<string, mixed> $ticket
     * @param array<string, string> $cfg
     * @return array{id: string, number: string, url: string}
     */
    public static function create(array $ticket, array $cfg, callable $send): array;

    /**
     * Current state of a ticket, or null when the helpdesk API cannot tell (osTicket, e-mail).
     *
     * @param array<string, string> $cfg
     * @return array{state: string, closed: bool}|null
     */
    public static function status(string $id, array $cfg, callable $send): ?array;

    /**
     * Check address and credentials without creating anything; returns a short success text.
     *
     * @param array<string, string> $cfg
     */
    public static function test(array $cfg, callable $send): string;
}

/** Small helpers shared by the connectors. */
final class HelpdeskConnectorUtil
{
    /** @return array<string, mixed> */
    public static function json(array $res, string $who): array
    {
        if (empty($res['complete'])) {
            $why = is_string($res['error'] ?? null) && $res['error'] !== '' ? $res['error'] : 'no answer';
            throw new RuntimeException("{$who}: {$why}");
        }
        $status = (int) ($res['status'] ?? 0);
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if ($status === 401) {
            throw new RuntimeException("{$who} refused the credentials (HTTP {$status}).");
        }
        if ($status === 403) {
            // The token was accepted, its account may not do this (Zammad group access, a
            // customer-only token, a Redmine role without "Add issues", ...).
            throw new RuntimeException("{$who} refused the request: the account lacks a permission (HTTP {$status}).");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("{$who} answered HTTP {$status}" . self::errorText($data));
        }
        if (!is_array($data)) {
            throw new RuntimeException("{$who} did not answer with JSON.");
        }
        return $data;
    }

    public static function errorText(mixed $data): string
    {
        if (is_array($data)) {
            foreach (['error', 'message', 'errors', 1] as $k) {
                if (isset($data[$k])) {
                    $v = $data[$k];
                    $text = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
                    return ': ' . mb_substr((string) $text, 0, 200);
                }
            }
        }
        return '';
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** A dotted path into decoded JSON: "data.id", "issue.id", "0.id". */
    public static function path(mixed $data, string $path): mixed
    {
        if ($path === '') {
            return $data;
        }
        foreach (explode('.', $path) as $part) {
            if (is_array($data) && array_key_exists($part, $data)) {
                $data = $data[$part];
            } elseif (is_array($data) && ctype_digit($part) && array_key_exists((int) $part, $data)) {
                $data = $data[(int) $part];
            } else {
                return null;
            }
        }
        return $data;
    }

    /**
     * The description followed by the requester, for helpdesks where the ticket author is the
     * API account: "— Mario Rossi (mario.rossi@example.com) · ☎ 1002" (no words to translate; no
     * angle brackets, which osTicket takes for an HTML tag and drops with the e-mail).
     */
    public static function withRequester(array $ticket): string
    {
        $r = is_array($ticket['requester'] ?? null) ? $ticket['requester'] : [];
        $one = static fn(mixed $v): string => trim((string) preg_replace('/[\x00-\x1f\x7f<>\s]+/u', ' ', is_scalar($v) ? (string) $v : ''));
        $who = $one($r['name'] ?? '') !== '' ? $one($r['name']) : $one($r['login'] ?? '');
        $email = filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $r['email'] : '';
        $parts = [];
        if ($who !== '' || $email !== '') {
            $parts[] = $who !== '' && $email !== '' ? $who . ' (' . $email . ')' : $who . $email;
        }
        if ($one($r['extension'] ?? '') !== '') {
            $parts[] = '☎ ' . $one($r['extension']);
        }
        $text = (string) ($ticket['description'] ?? '');
        return $parts === [] ? $text : $text . "\n\n— " . implode(' · ', $parts);
    }

    public static function requireCfg(array $cfg, array $keys, string $who): void
    {
        foreach ($keys as $k) {
            if (trim((string) ($cfg[$k] ?? '')) === '') {
                throw new InvalidArgumentException("{$who}: setting \"{$k}\" is empty.");
            }
        }
    }
}
