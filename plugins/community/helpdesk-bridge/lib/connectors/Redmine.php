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
        $http = ($cfg['allow_http'] ?? '') === '1';
        $issue = [
            'project_id' => trim((string) $cfg['redmine_project']),
            'subject' => (string) $ticket['title'],
            // The issue author is the API key's user unless Redmine switches to the requester, and
            // Redmine ignores the switch for a key that is not an administrator's: the requester
            // is always written in the description, with the extension to call back.
            'description' => HelpdeskConnectorUtil::withRequester($ticket),
        ];
        if (ctype_digit((string) ($cfg['redmine_tracker_id'] ?? '')) && (int) $cfg['redmine_tracker_id'] > 0) {
            $issue['tracker_id'] = (int) $cfg['redmine_tracker_id'];
        }
        $priority = self::priorityId((string) ($ticket['priority'] ?? 'normal'), $base, $cfg, $send);
        if ($priority > 0) {
            $issue['priority_id'] = $priority;
        }
        $switch = ($cfg['redmine_switch_user'] ?? '') === '1' ? (string) ($ticket['requester']['login'] ?? '') : '';
        $post = static fn(string $as): array => $send(['method' => 'POST', 'url' => $base . '/issues.json', 'headers' => self::headers($cfg, $as),
            'body' => HelpdeskConnectorUtil::encode(['issue' => $issue]), 'allow_http' => $http]);
        $res = $post($switch);
        if ($switch !== '' && !empty($res['complete']) && (int) ($res['status'] ?? 0) === 412) {
            // 412: Redmine has no active user with this login. Open the issue as the key's user
            // rather than refusing the ticket; the description names the requester.
            $res = $post('');
        }
        $data = HelpdeskConnectorUtil::json($res, 'Redmine');
        $id = (int) ($data['issue']['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('Redmine did not return the issue' . HelpdeskConnectorUtil::errorText($data));
        }
        return ['id' => (string) $id, 'number' => (string) $id, 'url' => $base . '/issues/' . $id];
    }

    /**
     * Redmine's priorities are an editable list (Low, Normal, High, Urgent, Immediate by default):
     * normal is the default one, low the one before it, high the one after it. 0 when the list
     * cannot be read, and the issue then gets Redmine's default.
     */
    private static function priorityId(string $priority, string $base, array $cfg, callable $send): int
    {
        try {
            $res = $send(['method' => 'GET', 'url' => $base . '/enumerations/issue_priorities.json', 'headers' => self::headers($cfg),
                'allow_http' => ($cfg['allow_http'] ?? '') === '1', 'timeout_ms' => 4000]);
        } catch (Throwable) {
            return 0;
        }
        if (empty($res['complete']) || (int) ($res['status'] ?? 0) !== 200) {
            return 0;
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        $ids = [];
        $default = -1;
        foreach (is_array($data['issue_priorities'] ?? null) ? $data['issue_priorities'] : [] as $p) {
            if (is_array($p) && (int) ($p['id'] ?? 0) > 0 && ($p['active'] ?? true) !== false) {
                if (!empty($p['is_default'])) {
                    $default = count($ids);
                }
                $ids[] = (int) $p['id'];
            }
        }
        if ($ids === [] || $default < 0) {
            return 0;
        }
        $at = $default + (['low' => -1, 'normal' => 0, 'high' => 1][$priority] ?? 0);
        return $ids[max(0, min(count($ids) - 1, $at))];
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
        $base = self::base($cfg);
        $http = ($cfg['allow_http'] ?? '') === '1';
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => $base . '/users/current.json',
            'headers' => self::headers($cfg), 'allow_http' => $http]), 'Redmine');
        $login = mb_substr((string) ($data['user']['login'] ?? '?'), 0, 80);
        // Redmine ignores X-Redmine-Switch-User, without an error, for a key that is not an administrator's.
        if (($cfg['redmine_switch_user'] ?? '') === '1' && ($data['user']['admin'] ?? null) !== true) {
            throw new RuntimeException("Redmine: \"Act as requester\" needs an administrator's API key (user {$login} is not one).");
        }
        $project = trim((string) ($cfg['redmine_project'] ?? ''));
        if ($project !== '') {
            $res = $send(['method' => 'GET', 'url' => $base . '/projects/' . rawurlencode($project) . '.json',
                'headers' => self::headers($cfg), 'allow_http' => $http]);
            if (!empty($res['complete']) && in_array((int) ($res['status'] ?? 0), [403, 404], true)) {
                throw new RuntimeException('Redmine: project "' . mb_substr($project, 0, 80) . "\" not found, or user {$login} cannot see it.");
            }
        }
        return 'Redmine accepted the key (user ' . $login . ').';
    }
}
