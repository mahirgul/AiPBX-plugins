<?php

declare(strict_types=1);

/**
 * Zammad REST API with an agent's access token (permission ticket.agent). The customer is
 * the Zammad user with the PBX user's e-mail ("guess:" creates it when missing).
 */
final class HelpdeskZammad implements HelpdeskConnector
{
    private const CLOSED = ['closed', 'merged', 'removed'];

    public static function key(): string
    {
        return 'zammad';
    }

    /** @return list<string> */
    private static function headers(array $cfg): array
    {
        return ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Token token=' . trim((string) $cfg['api_token'])];
    }

    private static function base(array $cfg): string
    {
        HelpdeskConnectorUtil::requireCfg($cfg, ['base_url', 'api_token'], 'Zammad');
        return rtrim((string) $cfg['base_url'], '/');
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        $base = self::base($cfg);
        $email = (string) ($ticket['requester']['email'] ?? '');
        if ($email === '') {
            // Zammad refuses a ticket without a customer ("Missing required value for field
            // 'customer_id'"), and only an e-mail can find or create one.
            throw new InvalidArgumentException('Zammad needs the requester\'s e-mail: add it to the PBX user.');
        }
        $body = [
            'title' => (string) $ticket['title'],
            'group' => trim((string) ($cfg['zammad_group'] ?? '')) ?: 'Users',
            'priority_id' => ['low' => 1, 'normal' => 2, 'high' => 3][$ticket['priority'] ?? 'normal'] ?? 2,
            'customer_id' => 'guess:' . $email,
            // Written by the customer (Zammad sets origin_by to them), not as a note of the API
            // agent: the ticket then shows who asked and counts as a customer contact.
            'article' => [
                'subject' => (string) $ticket['title'],
                'body' => HelpdeskConnectorUtil::withRequester($ticket),
                'type' => ($ticket['source'] ?? '') === 'call' ? 'phone' : 'web',
                'sender' => 'Customer',
                'internal' => false,
                'content_type' => 'text/plain',
            ],
        ];
        $data = HelpdeskConnectorUtil::json($send(['method' => 'POST', 'url' => $base . '/api/v1/tickets', 'headers' => self::headers($cfg),
            'body' => HelpdeskConnectorUtil::encode($body), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Zammad');
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('Zammad did not return the ticket' . HelpdeskConnectorUtil::errorText($data));
        }
        return ['id' => (string) $id, 'number' => (string) ($data['number'] ?? $id), 'url' => $base . '/#ticket/zoom/' . $id];
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::base($cfg) . '/api/v1/tickets/' . $id . '?expand=true',
            'headers' => self::headers($cfg), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Zammad');
        $state = strtolower((string) ($data['state'] ?? ''));
        return ['state' => $state !== '' ? $state : 'unknown', 'closed' => in_array($state, self::CLOSED, true)];
    }

    public static function test(array $cfg, callable $send): string
    {
        $base = self::base($cfg);
        $http = ($cfg['allow_http'] ?? '') === '1';
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => $base . '/api/v1/users/me',
            'headers' => self::headers($cfg), 'allow_http' => $http]), 'Zammad');
        $login = mb_substr((string) ($data['login'] ?? '?'), 0, 80);
        // A token without ticket.agent still reads users/me, then cannot open tickets for others
        // (403). Searching users needs the same permission and changes nothing.
        $res = $send(['method' => 'GET', 'url' => $base . '/api/v1/users/search?' . http_build_query(['query' => $login, 'limit' => 1]),
            'headers' => self::headers($cfg), 'allow_http' => $http]);
        if (!empty($res['complete']) && in_array((int) ($res['status'] ?? 0), [401, 403], true)) {
            throw new RuntimeException("Zammad: the token needs the ticket.agent permission (user {$login}).");
        }
        $group = trim((string) ($cfg['zammad_group'] ?? '')) ?: 'Users';
        $res = $send(['method' => 'GET', 'url' => $base . '/api/v1/groups', 'headers' => self::headers($cfg), 'allow_http' => $http]);
        $groups = !empty($res['complete']) && (int) ($res['status'] ?? 0) === 200 ? json_decode((string) $res['body'], true) : null;
        if (is_array($groups)) {
            $names = array_map(static fn(mixed $g): string => is_array($g) ? (string) ($g['name'] ?? '') : '', $groups);
            if (!in_array($group, $names, true)) {
                throw new RuntimeException('Zammad: there is no group "' . mb_substr($group, 0, 80) . '".');
            }
        }
        return 'Zammad accepted the token (user ' . $login . ').';
    }
}
