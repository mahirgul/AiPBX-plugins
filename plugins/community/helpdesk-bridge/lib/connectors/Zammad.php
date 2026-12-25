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
        $body = [
            'title' => (string) $ticket['title'],
            'group' => trim((string) ($cfg['zammad_group'] ?? '')) ?: 'Users',
            'priority_id' => ['low' => 1, 'normal' => 2, 'high' => 3][$ticket['priority'] ?? 'normal'] ?? 2,
            'article' => [
                'subject' => (string) $ticket['title'],
                'body' => (string) $ticket['description'],
                'type' => 'note',
                'internal' => false,
                'content_type' => 'text/plain',
            ],
        ];
        if ($email !== '') {
            $body['customer_id'] = 'guess:' . $email;
        }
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
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::base($cfg) . '/api/v1/users/me',
            'headers' => self::headers($cfg), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Zammad');
        return 'Zammad accepted the token (user ' . mb_substr((string) ($data['login'] ?? '?'), 0, 80) . ').';
    }
}
