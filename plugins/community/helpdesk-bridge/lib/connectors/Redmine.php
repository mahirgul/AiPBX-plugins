<?php

declare(strict_types=1);

/**
 * Redmine REST API (must be enabled in Administration → Settings → API). With an administrator's
 * key and "Act as the requester", the issue is created as the Redmine user whose login is the
 * PBX user's login (X-Redmine-Switch-User).
 */
final class HelpdeskRedmine implements HelpdeskConnector
{
    public static function key(): string
    {
        return 'redmine';
    }

    /** @return list<string> */
    private static function headers(array $cfg, string $switchUser = ''): array
    {
        $h = ['Content-Type: application/json', 'Accept: application/json', 'X-Redmine-API-Key: ' . trim((string) $cfg['api_token'])];
        if ($switchUser !== '' && preg_match('/^[A-Za-z0-9._@-]{1,100}$/', $switchUser)) {
            $h[] = 'X-Redmine-Switch-User: ' . $switchUser;
        }
        return $h;
    }

    private static function base(array $cfg): string
    {
        HelpdeskConnectorUtil::requireCfg($cfg, ['base_url', 'api_token'], 'Redmine');
        return rtrim((string) $cfg['base_url'], '/');
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        $base = self::base($cfg);
        HelpdeskConnectorUtil::requireCfg($cfg, ['redmine_project'], 'Redmine');
        $issue = [
            'project_id' => trim((string) $cfg['redmine_project']),
            'subject' => (string) $ticket['title'],
            'description' => (string) $ticket['description'],
        ];
        if (ctype_digit((string) ($cfg['redmine_tracker_id'] ?? '')) && (int) $cfg['redmine_tracker_id'] > 0) {
            $issue['tracker_id'] = (int) $cfg['redmine_tracker_id'];
        }
        $switch = ($cfg['redmine_switch_user'] ?? '') === '1' ? (string) ($ticket['requester']['login'] ?? '') : '';
        $data = HelpdeskConnectorUtil::json($send(['method' => 'POST', 'url' => $base . '/issues.json', 'headers' => self::headers($cfg, $switch),
            'body' => HelpdeskConnectorUtil::encode(['issue' => $issue]), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Redmine');
        $id = (int) ($data['issue']['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('Redmine did not return the issue' . HelpdeskConnectorUtil::errorText($data));
        }
        return ['id' => (string) $id, 'number' => (string) $id, 'url' => $base . '/issues/' . $id];
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::base($cfg) . '/issues/' . $id . '.json',
            'headers' => self::headers($cfg), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Redmine');
        $st = is_array($data['issue']['status'] ?? null) ? $data['issue']['status'] : [];
        return ['state' => (string) ($st['name'] ?? 'unknown'), 'closed' => !empty($st['is_closed']) || !empty($data['issue']['closed_on'])];
    }

    public static function test(array $cfg, callable $send): string
    {
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::base($cfg) . '/users/current.json',
            'headers' => self::headers($cfg), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Redmine');
        return 'Redmine accepted the key (user ' . mb_substr((string) ($data['user']['login'] ?? '?'), 0, 80) . ').';
    }
}
