<?php

declare(strict_types=1);

/**
 * GLPI 10 REST API (apirest.php): initSession with the API client App-Token and a user's
 * API token, then Ticket. The requester is the GLPI user with the PBX user's e-mail; without one
 * the e-mail is added as an alternative (notified) requester.
 */
final class HelpdeskGlpi implements HelpdeskConnector
{
    private const STATES = [1 => 'new', 2 => 'assigned', 3 => 'planned', 4 => 'waiting', 5 => 'solved', 6 => 'closed'];

    public static function key(): string
    {
        return 'glpi';
    }

    /** @return list<string> */
    private static function headers(array $cfg, string $session = ''): array
    {
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if (trim((string) ($cfg['app_token'] ?? '')) !== '') {
            $h[] = 'App-Token: ' . trim((string) $cfg['app_token']);
        }
        $h[] = $session !== '' ? 'Session-Token: ' . $session : 'Authorization: user_token ' . trim((string) $cfg['api_token']);
        return $h;
    }

    private static function api(array $cfg): string
    {
        return rtrim((string) $cfg['base_url'], '/') . '/apirest.php';
    }

    private static function open(array $cfg, callable $send): string
    {
        HelpdeskConnectorUtil::requireCfg($cfg, ['base_url', 'api_token'], 'GLPI');
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::api($cfg) . '/initSession',
            'headers' => self::headers($cfg), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'GLPI');
        $token = (string) ($data['session_token'] ?? '');
        if ($token === '' || !preg_match('/^[A-Za-z0-9]{8,128}$/', $token)) {
            throw new RuntimeException('GLPI did not return a session.');
        }
        return $token;
    }

    private static function close(array $cfg, callable $send, string $session): void
    {
        try {
            $send(['method' => 'GET', 'url' => self::api($cfg) . '/killSession', 'headers' => self::headers($cfg, $session),
                'allow_http' => ($cfg['allow_http'] ?? '') === '1', 'timeout_ms' => 3000]);
        } catch (Throwable) {
        }
    }

    private static function userIdByEmail(array $cfg, callable $send, string $session, string $email): int
    {
        if ($email === '') {
            return 0;
        }
        // Search option 5 = e-mail, 2 = ID.
        $q = http_build_query(['criteria' => [['field' => 5, 'searchtype' => 'equals', 'value' => $email]], 'forcedisplay' => [2], 'range' => '0-1']);
        $res = $send(['method' => 'GET', 'url' => self::api($cfg) . '/search/User?' . $q, 'headers' => self::headers($cfg, $session),
            'allow_http' => ($cfg['allow_http'] ?? '') === '1']);
        if (empty($res['complete']) || (int) $res['status'] < 200 || (int) $res['status'] >= 300) {
            return 0;
        }
        $data = json_decode((string) $res['body'], true);
        $row = is_array($data['data'] ?? null) ? ($data['data'][0] ?? null) : null;
        return is_array($row) ? (int) ($row['2'] ?? $row[2] ?? 0) : 0;
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        $session = self::open($cfg, $send);
        try {
            $email = (string) ($ticket['requester']['email'] ?? '');
            $input = [
                'name' => (string) $ticket['title'],
                'content' => nl2br(htmlspecialchars((string) $ticket['description'], ENT_QUOTES, 'UTF-8'), false),
                'urgency' => ['low' => 2, 'normal' => 3, 'high' => 4][$ticket['priority'] ?? 'normal'] ?? 3,
                'type' => 1, // incident
            ];
            $uid = self::userIdByEmail($cfg, $send, $session, $email);
            if ($uid > 0) {
                $input['_users_id_requester'] = $uid;
            } elseif ($email !== '') {
                $input['_users_id_requester'] = 0;
                $input['_users_id_requester_notif'] = ['use_notification' => [1], 'alternative_email' => [$email]];
            }
            if (ctype_digit((string) ($cfg['glpi_category_id'] ?? '')) && (int) $cfg['glpi_category_id'] > 0) {
                $input['itilcategories_id'] = (int) $cfg['glpi_category_id'];
            }
            $data = HelpdeskConnectorUtil::json($send(['method' => 'POST', 'url' => self::api($cfg) . '/Ticket',
                'headers' => self::headers($cfg, $session), 'body' => HelpdeskConnectorUtil::encode(['input' => $input]),
                'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'GLPI');
            $id = (int) ($data['id'] ?? 0);
            if ($id <= 0) {
                throw new RuntimeException('GLPI did not return the ticket number' . HelpdeskConnectorUtil::errorText($data));
            }
            return ['id' => (string) $id, 'number' => (string) $id, 'url' => rtrim((string) $cfg['base_url'], '/') . '/front/ticket.form.php?id=' . $id];
        } finally {
            self::close($cfg, $send, $session);
        }
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $session = self::open($cfg, $send);
        try {
            $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::api($cfg) . '/Ticket/' . $id,
                'headers' => self::headers($cfg, $session), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'GLPI');
            $n = (int) ($data['status'] ?? 0);
            return ['state' => self::STATES[$n] ?? (string) $n, 'closed' => $n >= 5];
        } finally {
            self::close($cfg, $send, $session);
        }
    }

    public static function test(array $cfg, callable $send): string
    {
        $session = self::open($cfg, $send);
        self::close($cfg, $send, $session);
        return 'GLPI accepted the tokens.';
    }
}
