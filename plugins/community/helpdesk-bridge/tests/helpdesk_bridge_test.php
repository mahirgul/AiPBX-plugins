<?php

declare(strict_types=1);

// php plugins/community/helpdesk-bridge/tests/helpdesk_bridge_test.php
// Each helpdesk is a fake that answers like its documented API; the tests check the
// requests the connectors send and how they read the answers.

/** The plugin key-value store, in memory. */
final class PluginManager
{
    /** @var array<string, mixed> */
    public static array $kv = [];
    public static int $writes = 0;

    public static function kvGet(string $slug, string $collection, string $key): ?array
    {
        $k = "{$slug}/{$collection}/{$key}";
        return array_key_exists($k, self::$kv) ? ['key' => $key, 'value' => self::$kv[$k]] : null;
    }

    public static function kvSet(string $slug, string $collection, string $key, mixed $value): void
    {
        self::$writes++;
        self::$kv["{$slug}/{$collection}/{$key}"] = json_decode((string) json_encode($value), true);
    }

    /** @return list<array{key: string, value: mixed}> */
    public static function kvList(string $slug, string $collection, int $limit = 100): array
    {
        $out = [];
        foreach (self::$kv as $k => $v) {
            if (str_starts_with($k, "{$slug}/{$collection}/")) {
                $out[] = ['key' => substr($k, strlen("{$slug}/{$collection}/")), 'value' => $v];
            }
        }
        return array_slice($out, 0, $limit);
    }

    public static function kvDelete(string $slug, string $collection, string $key): bool
    {
        $k = "{$slug}/{$collection}/{$key}";
        $had = array_key_exists($k, self::$kv);
        unset(self::$kv[$k]);
        return $had;
    }

    public static function isServiceEnforced(string $slug): bool
    {
        return false;
    }
}

require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

$failures = 0;
$count = 0;
function check(bool $ok, string $what): void
{
    global $failures, $count;
    $count++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: {$what}\n");
    }
}
function throws(callable $fn, string $needle, string $what): void
{
    try {
        $fn();
        check(false, $what . ' (no exception)');
    } catch (Throwable $e) {
        check(str_contains($e->getMessage(), $needle), $what . ' (got: ' . $e->getMessage() . ')');
    }
}
/** A fake helpdesk: $routes maps "METHOD path-prefix" to a response; requests are recorded. */
function fake(array $routes, array &$seen): Closure
{
    return static function (array $req) use ($routes, &$seen): array {
        $req = HelpdeskHttp::normalize($req);
        $seen[] = $req;
        $path = (string) parse_url($req['url'], PHP_URL_PATH);
        $query = (string) parse_url($req['url'], PHP_URL_QUERY);
        foreach ($routes as $route => $res) {
            [$m, $p] = explode(' ', $route, 2);
            if ($m === $req['method'] && str_starts_with($path . ($query !== '' ? '?' . $query : ''), $p)) {
                return ['complete' => true, 'status' => $res[0], 'body' => is_string($res[1]) ? $res[1] : json_encode($res[1])];
            }
        }
        return ['complete' => true, 'status' => 404, 'body' => '{"error":"not found"}'];
    };
}
function header_of(array $req, string $name): ?string
{
    foreach ($req['headers'] as $h) {
        if (stripos($h, $name . ':') === 0) {
            return trim(substr($h, strlen($name) + 1));
        }
    }
    return null;
}

$user = ['id' => 7, 'username' => 'mrossi', 'full_name' => 'Mario Rossi', 'email' => 'mario.rossi@example.com', 'extension' => '1002'];
$input = ['title' => 'Printer on floor 2', 'description' => "It prints blank pages.\nSince this morning \"urgent\".", 'priority' => 'high', 'source' => 'chat', 'reference' => 'msg:42'];

// --- SSRF guard and addresses ---------------------------------------------------------
check(HelpdeskHttp::isBlockedIp('127.0.0.1') && HelpdeskHttp::isBlockedIp('169.254.169.254') && HelpdeskHttp::isBlockedIp('::1')
    && HelpdeskHttp::isBlockedIp('::ffff:127.0.0.1') && HelpdeskHttp::isBlockedIp('0.0.0.0')
    && HelpdeskHttp::isBlockedIp('fd00:ec2::254') && HelpdeskHttp::isBlockedIp('64:ff9b::169.254.169.254')
    && HelpdeskHttp::isBlockedIp('2002:a9fe:a9fe::1') && HelpdeskHttp::isBlockedIp('100.64.0.1'), 'loopback/IMDS/NAT64/6to4/CGNAT/unspecified blocked');
check(!HelpdeskHttp::isBlockedIp('10.1.2.3') && !HelpdeskHttp::isBlockedIp('192.168.1.10') && !HelpdeskHttp::isBlockedIp('8.8.8.8'), 'LAN and public allowed');
throws(static fn() => HelpdeskHttp::resolveSafeTarget('https://intranet.example/x', false, static fn() => ['127.0.0.1']), 'Blocked', 'host resolving to loopback refused');
throws(static fn() => HelpdeskHttp::resolveSafeTarget('https://localhost/x', false), 'Blocked', 'localhost explicitly refused');
throws(static fn() => HelpdeskHttp::resolveSafeTarget('https://0x7f000001/x', false), 'Blocked', 'hex IPv4 encoding refused');
throws(static fn() => HelpdeskHttp::baseUrl('http://glpi.lan'), 'https://', 'plain HTTP refused by default');
check(HelpdeskHttp::baseUrl('http://glpi.lan/glpi/', true) === 'http://glpi.lan/glpi', 'plain HTTP allowed when switched on, trailing slash removed');
throws(static fn() => HelpdeskHttp::baseUrl('https://u:p@glpi.lan'), 'credentials', 'credentials in the address refused');
throws(static fn() => HelpdeskHttp::normalize(['method' => 'DELETE', 'url' => 'https://x']), 'method', 'DELETE not allowed');
throws(static fn() => HelpdeskHttp::normalize(['method' => 'GET', 'url' => 'https://x', 'headers' => ["X: a\r\nInjected: b"]]), 'header', 'header injection refused');

// --- ticket building ------------------------------------------------------------------
$t = HelpdeskBridge::buildTicket($user, ['description' => "First line is the title\nmore"]);
check($t['title'] === 'First line is the title' && $t['priority'] === 'normal' && $t['source'] === 'manual', 'title from the first line, defaults');
check($t['requester']['email'] === 'mario.rossi@example.com' && $t['requester']['extension'] === '1002', 'requester from the PBX user');
throws(static fn() => HelpdeskBridge::buildTicket($user, ['title' => ' ']), 'title', 'empty ticket refused');
throws(static fn() => HelpdeskBridge::buildTicket($user, ['title' => 'x', 'reference' => 'a b']), 'reference', 'bad reference refused');

// --- GLPI -----------------------------------------------------------------------------
$seen = [];
$glpi = ['enabled' => '1', 'connector' => 'glpi', 'base_url' => 'https://glpi.example.com/glpi', 'api_token' => 'usertok', 'app_token' => 'apptok'];
$send = fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    // As GLPI 10 answers: a user with several e-mails gets a list.
    'GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 1, 'data' => [['1' => 'mrossi', '2' => 15, '5' => ['m.rossi@example.com', 'Mario.Rossi@example.com']]]]],
    'POST /glpi/apirest.php/Ticket' => [201, ['id' => 321, 'message' => '']],
    'GET /glpi/apirest.php/Ticket/321' => [200, ['id' => 321, 'status' => 5]],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen);
$r = HelpdeskBridge::open($user, $input, $glpi, $send);
check($r['ticket']['number'] === '321' && $r['ticket']['url'] === 'https://glpi.example.com/glpi/front/ticket.form.php?id=321', 'GLPI ticket number and link');
check(header_of($seen[0], 'Authorization') === 'user_token usertok' && header_of($seen[0], 'App-Token') === 'apptok', 'GLPI initSession headers');
$create = array_values(array_filter($seen, static fn(array $q): bool => $q['method'] === 'POST'))[0];
$body = json_decode($create['body'], true);
check(header_of($create, 'Session-Token') === 'abc123SESSION', 'GLPI uses the session');
check($body['input']['_users_id_requester'] === 15 && $body['input']['urgency'] === 4, 'GLPI requester found by e-mail, high = urgency 4');
$search = array_values(array_filter($seen, static fn(array $q): bool => str_contains($q['url'], '/search/User')))[0];
parse_str((string) parse_url($search['url'], PHP_URL_QUERY), $sq);
check(($sq['criteria'][0]['searchtype'] ?? '') === 'contains' && ($sq['criteria'][0]['value'] ?? '') === '^mario.rossi@example.com$'
    && ($sq['criteria'][0]['field'] ?? '') === '5', 'GLPI user search: anchored "contains" on e-mails ("equals" finds nothing on GLPI 10)');
check(str_contains($body['input']['content'], '&quot;urgent&quot;') && str_contains($body['input']['content'], '<br>'), 'GLPI content escaped HTML');
check(str_ends_with($body['input']['content'], '— Mario Rossi (mario.rossi@example.com) · ☎ 1002'), 'GLPI: the extension follows the text');
check(end($seen)['url'] === 'https://glpi.example.com/glpi/apirest.php/killSession', 'GLPI session closed');
$again = HelpdeskBridge::open($user, $input, $glpi, $send);
check($again['existing'] === true && $again['ticket']['number'] === '321', 'same chat message opens one ticket only');
$st = HelpdeskBridge::refresh(7, $r['ticket']['key'], $glpi, $send);
check($st['state'] === 'solved' && $st['closed'] === true, 'GLPI status 5 = solved, closed');
throws(static fn() => HelpdeskBridge::refresh(8, $r['ticket']['key'], $glpi, $send), 'not found', 'another user cannot read the ticket');
check(count(HelpdeskBridge::ticketsOf(7)) === 1 && HelpdeskBridge::ticketsOf(8) === [], 'tickets listed per owner');
$seen = [];
$noUser = fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    'GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 0]],
    'POST /glpi/apirest.php/Ticket' => [201, ['id' => 322]],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen);
HelpdeskBridge::open($user, ['title' => 'Unknown user', 'reference' => ''] + $input, $glpi, $noUser);
$body = json_decode(array_values(array_filter($seen, static fn(array $q): bool => $q['method'] === 'POST'))[0]['body'], true);
check(($body['input']['_users_id_requester_notif']['alternative_email'][0] ?? '') === 'mario.rossi@example.com', 'GLPI unknown user: e-mail as alternative requester');
$seen = [];
$loose = fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    'GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 1, 'data' => [['2' => 16, '5' => 'xmario.rossi@example.com']]]],
    'POST /glpi/apirest.php/Ticket' => [201, ['id' => 323]],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen);
HelpdeskBridge::open($user, ['title' => 'Loose match', 'reference' => ''] + $input, $glpi, $loose);
$body = json_decode(array_values(array_filter($seen, static fn(array $q): bool => $q['method'] === 'POST'))[0]['body'], true);
check(($body['input']['_users_id_requester'] ?? null) === 0, 'GLPI: a user whose e-mail is not exactly the requester\'s is not used');
$seen = [];
throws(static fn() => HelpdeskBridge::test($glpi, fake(['GET /glpi/apirest.php/initSession' => [401, ['ERROR_LOGIN_PARAMETERS_MISSING', 'bad']]], $seen)), 'refused', 'GLPI wrong token reported');
$glpiSession = ['GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']], 'GET /glpi/apirest.php/killSession' => [200, []]];
check(HelpdeskBridge::test($glpi, fake($glpiSession + ['GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 3]]], $seen)) === 'GLPI accepted the tokens.', 'GLPI test: tokens and user search');
check(str_contains(HelpdeskBridge::test($glpi, fake($glpiSession + ['GET /glpi/apirest.php/search/User' => [401, ['ERROR_RIGHT_MISSING', 'no right']]], $seen)), 'cannot read users'),
    'GLPI test: a user that cannot read users is reported (requesters would silently become e-mails)');
$seen = [];
$r = HelpdeskBridge::open($user, ['title' => 'API URL pasted', 'reference' => ''] + $input,
    ['base_url' => 'https://glpi.example.com/glpi/apirest.php/'] + $glpi, fake([
        'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
        'POST /glpi/apirest.php/Ticket' => [201, ['id' => 324]],
    ], $seen));
check($seen[0]['url'] === 'https://glpi.example.com/glpi/apirest.php/initSession'
    && $r['ticket']['url'] === 'https://glpi.example.com/glpi/front/ticket.form.php?id=324', 'GLPI: the "URL of the API" shown by GLPI (…/apirest.php) works as the address');

// --- Zammad ---------------------------------------------------------------------------
$seen = [];
$zammad = ['enabled' => '1', 'connector' => 'zammad', 'base_url' => 'https://zammad.example.com', 'api_token' => 'ztok', 'zammad_group' => 'IT'];
$send = fake([
    'POST /api/v1/tickets' => [201, ['id' => 55, 'number' => '31055']],
    'GET /api/v1/tickets/55' => [200, ['id' => 55, 'state' => 'pending reminder']],
    'GET /api/v1/users/me' => [200, ['login' => 'agent@example.com']],
], $seen);
$r = HelpdeskBridge::open($user, ['reference' => 'msg:z1'] + $input, $zammad, $send);
$body = json_decode($seen[0]['body'], true);
check($r['ticket']['number'] === '31055' && $r['ticket']['url'] === 'https://zammad.example.com/#ticket/zoom/55', 'Zammad number and link');
check(header_of($seen[0], 'Authorization') === 'Token token=ztok' && $body['group'] === 'IT' && $body['customer_id'] === 'guess:mario.rossi@example.com', 'Zammad token, group, customer');
check($body['priority_id'] === 3 && $body['article']['content_type'] === 'text/plain' && str_contains($body['article']['body'], '"urgent"'), 'Zammad priority and plain text body');
$st = HelpdeskBridge::refresh(7, $r['ticket']['key'], $zammad, $send);
check($st['state'] === 'pending reminder' && $st['closed'] === false, 'Zammad state');
check(str_contains(HelpdeskBridge::test($zammad, $send), 'agent@example.com'), 'Zammad test shows the login');
// Zammad sets origin_by (the customer) only for sender "Customer" with type phone/note/web.
check($body['article']['sender'] === 'Customer' && $body['article']['type'] === 'web' && $body['article']['internal'] === false,
    'Zammad: the article is the customer\'s (web), not a note of the API agent');
check(str_ends_with($body['article']['body'], '· ☎ 1002'), 'Zammad: the extension follows the text');
$seen = [];
HelpdeskBridge::open($user, ['reference' => '', 'source' => 'call'] + $input, $zammad, $send);
check(json_decode($seen[0]['body'], true)['article']['type'] === 'phone', 'Zammad: a ticket from a call is a phone article');
$seen = [];
throws(static fn() => HelpdeskBridge::open(['email' => ''] + $user, ['reference' => ''] + $input, $zammad, $send), 'e-mail', 'Zammad needs an e-mail (it refuses tickets without a customer)');
check($seen === [], 'Zammad: nothing sent without an e-mail');
$zmeOk = ['GET /api/v1/users/me' => [200, ['login' => 'agent@example.com']]];
throws(static fn() => HelpdeskBridge::test($zammad, fake($zmeOk + ['GET /api/v1/users/search' => [403, ['error' => 'Token authorization failed.']]], $seen)),
    'ticket.agent', 'Zammad test: a token without ticket.agent is refused (it reads users/me but cannot open tickets)');
throws(static fn() => HelpdeskBridge::test($zammad, fake($zmeOk + ['GET /api/v1/users/search' => [200, []], 'GET /api/v1/groups' => [200, [['id' => 1, 'name' => 'Users']]]], $seen)),
    'no group "IT"', 'Zammad test: a group that does not exist is reported');
check(str_contains(HelpdeskBridge::test($zammad, fake($zmeOk + ['GET /api/v1/users/search' => [200, []], 'GET /api/v1/groups' => [200, [['id' => 2, 'name' => 'IT']]]], $seen)), 'agent@example.com'),
    'Zammad test: agent token and existing group');
// Zammad answers 403 to an accepted token whose agent has no access to the group: not a credentials problem.
throws(static fn() => HelpdeskBridge::open($user, ['reference' => ''] + $input, $zammad, fake(['POST /api/v1/tickets' => [403, ['error' => 'Not authorized']]], $seen)),
    'lacks a permission (HTTP 403)', 'HTTP 403 reported as a missing permission, not as wrong credentials');
throws(static fn() => HelpdeskBridge::open($user, ['reference' => ''] + $input, $zammad, fake(['POST /api/v1/tickets' => [401, ['error' => 'Invalid token']]], $seen)),
    'refused the credentials (HTTP 401)', 'HTTP 401 reported as wrong credentials');

// --- osTicket -------------------------------------------------------------------------
$seen = [];
$ost = ['enabled' => '1', 'connector' => 'osticket', 'base_url' => 'https://support.example.com', 'api_token' => 'KEY1', 'osticket_topic_id' => '2'];
$send = fake(['POST /api/tickets.json' => [201, '458812']], $seen);
$r = HelpdeskBridge::open($user, ['reference' => 'call:1700000000.12'] + $input, $ost, $send);
$body = json_decode($seen[0]['body'], true);
check($r['ticket']['number'] === '458812' && str_contains($r['ticket']['url'], 'query=458812'), 'osTicket number');
check(header_of($seen[0], 'X-API-Key') === 'KEY1' && $body['email'] === 'mario.rossi@example.com' && $body['topicId'] === 2 && $body['priorityId'] === 3, 'osTicket key, requester, topic, high = priority 3');
// osTicket 1.17 refuses the first ticket of a new user when "phone" has fewer than 7 digits.
check(!array_key_exists('phone', $body), 'osTicket: the extension is not sent as a phone number');
// osTicket's Format::parseRfc2397, as it is (it reads "charset=" from the whole parameter list).
$osticketRead = static function (string $data): string {
    if (substr($data, 0, 5) !== 'data:') {
        return $data;
    }
    [$meta, $contents] = explode(',', substr($data, 5), 2);
    $extra = explode(';', $meta, 2)[1] ?? '';
    $charset = 'iso-8859-1';
    foreach (explode(';', $extra) as $unused) {
        [$param, $value] = explode('=', $extra) + [1 => ''];
        if ($param === 'charset') {
            $charset = $value;
        } elseif ($param === 'base64') {
            $contents = base64_decode($contents);
        }
    }
    return strcasecmp($charset, 'utf-8') === 0 ? $contents : 'unreadable';
};
check($osticketRead($body['message']) === $input['description'] . "\n\n— Mario Rossi (mario.rossi@example.com) · ☎ 1002",
    'osTicket reads the message as written (not URL-encoded), extension after it');
$seen = [];
HelpdeskBridge::open($user, ['reference' => '', 'description' => "data:text/html,<b>x</b> 100% & more, à"] + $input, $ost, $send);
check(str_starts_with($osticketRead(json_decode($seen[0]['body'], true)['message']), "data:text/html,<b>x</b> 100% & more, à"),
    'osTicket: a description starting with "data:" stays plain text');
check(HelpdeskBridge::refresh(7, $r['ticket']['key'], $ost, $send)['state'] === 'new', 'osTicket has no status: unchanged');
$seen = [];
check(str_contains(HelpdeskBridge::test($ost, fake(['POST /api/tickets.json' => [400, 'Required field missing']], $seen)), 'accepted'), 'osTicket test: 400 = key accepted');
throws(static fn() => HelpdeskBridge::test($ost, fake(['POST /api/tickets.json' => [401, 'API key not authorized']], $seen)), 'IP address', 'osTicket 401 explained');
throws(static fn() => HelpdeskBridge::open(['email' => ''] + $user, ['reference' => ''] + $input, $ost, $send), 'e-mail', 'osTicket needs an e-mail');

// --- Redmine --------------------------------------------------------------------------
$seen = [];
$rm = ['enabled' => '1', 'connector' => 'redmine', 'base_url' => 'https://redmine.example.com', 'api_token' => 'RK', 'redmine_project' => 'helpdesk', 'redmine_tracker_id' => '3', 'redmine_switch_user' => '1'];
// As Redmine 6 answers: an editable list, "Normal" is the default.
$priorities = [200, ['issue_priorities' => [
    ['id' => 1, 'name' => 'Low', 'is_default' => false, 'active' => true], ['id' => 2, 'name' => 'Normal', 'is_default' => true, 'active' => true],
    ['id' => 3, 'name' => 'High', 'is_default' => false, 'active' => true], ['id' => 4, 'name' => 'Urgent', 'is_default' => false, 'active' => true],
]]];
$send = fake([
    'GET /enumerations/issue_priorities.json' => $priorities,
    'POST /issues.json' => [201, ['issue' => ['id' => 901]]],
    'GET /issues/901.json' => [200, ['issue' => ['id' => 901, 'status' => ['id' => 5, 'name' => 'Closed', 'is_closed' => true]]]],
    'GET /users/current.json' => [200, ['user' => ['login' => 'admin']]],
], $seen);
$posts = static fn(array $seen): array => array_values(array_filter($seen, static fn(array $q): bool => $q['method'] === 'POST'));
$r = HelpdeskBridge::open($user, ['reference' => 'msg:r1'] + $input, $rm, $send);
$body = json_decode($posts($seen)[0]['body'], true);
check($r['ticket']['url'] === 'https://redmine.example.com/issues/901' && $body['issue']['project_id'] === 'helpdesk' && $body['issue']['tracker_id'] === 3, 'Redmine issue');
check(header_of($posts($seen)[0], 'X-Redmine-API-Key') === 'RK' && header_of($posts($seen)[0], 'X-Redmine-Switch-User') === 'mrossi', 'Redmine key and act-as user');
check(($body['issue']['priority_id'] ?? null) === 3, 'Redmine: high = the priority after the default one');
check(str_ends_with($body['issue']['description'], "\n\n— Mario Rossi (mario.rossi@example.com) · ☎ 1002")
    && str_starts_with($body['issue']['description'], 'It prints blank pages.'), 'Redmine: the requester and extension follow the description');
$st = HelpdeskBridge::refresh(7, $r['ticket']['key'], $rm, $send);
check($st['state'] === 'Closed' && $st['closed'] === true, 'Redmine closed status');
throws(static fn() => HelpdeskBridge::validateSettings(['redmine_project' => ''] + $rm), 'project', 'Redmine needs a project');
$rmMe = static fn(bool $admin): array => ['GET /users/current.json' => [200, ['user' => ['login' => 'helpdesk-bot', 'admin' => $admin]]]];
throws(static fn() => HelpdeskBridge::test($rm, fake($rmMe(false) + ['GET /projects/helpdesk.json' => [200, ['project' => ['id' => 1]]]], $seen)),
    'administrator', 'Redmine test: "Act as requester" with a key that is not an administrator\'s is reported');
throws(static fn() => HelpdeskBridge::test($rm, fake($rmMe(true) + ['GET /projects/helpdesk.json' => [404, '']], $seen)),
    'project "helpdesk" not found', 'Redmine test: a project the key cannot see is reported');
check(str_contains(HelpdeskBridge::test(['redmine_switch_user' => '0'] + $rm, fake($rmMe(false) + ['GET /projects/helpdesk.json' => [200, ['project' => ['id' => 1]]]], $seen)), 'helpdesk-bot'),
    'Redmine test: a normal key is enough without "Act as requester"');
$seen = [];
HelpdeskBridge::open($user, ['reference' => '', 'priority' => 'low'] + $input, $rm, $send);
check((json_decode($posts($seen)[0]['body'], true)['issue']['priority_id'] ?? null) === 1, 'Redmine: low = the priority before the default one');
// Redmine answers 412 when no active user has the login: the issue is opened as the key's user.
$seen = [];
$tries = 0;
$unknown = static function (array $req) use (&$seen, &$tries, $priorities): array {
    $req = HelpdeskHttp::normalize($req);
    $seen[] = $req;
    if ($req['method'] === 'GET') {
        return ['complete' => true, 'status' => 403, 'body' => ''];
    }
    $tries++;
    return header_of($req, 'X-Redmine-Switch-User') !== null
        ? ['complete' => true, 'status' => 412, 'body' => '']
        : ['complete' => true, 'status' => 201, 'body' => '{"issue":{"id":902}}'];
};
$r = HelpdeskBridge::open($user, ['reference' => ''] + $input, $rm, $unknown);
$second = $posts($seen)[1] ?? ['headers' => [], 'body' => '{}'];
check($r['ticket']['id'] === '902' && $tries === 2 && header_of($second, 'X-Redmine-Switch-User') === null
    && str_contains((string) json_decode($second['body'], true)['issue']['description'], 'Mario Rossi (mario.rossi@example.com)'),
    'Redmine: unknown login (412) opens the issue as the key\'s user, requester in the description');
check(!array_key_exists('priority_id', json_decode($second['body'], true)['issue']), 'Redmine: priorities not readable, Redmine\'s default');
$seen = [];
throws(static fn() => HelpdeskBridge::open($user, ['reference' => ''] + $input, ['redmine_switch_user' => '0'] + $rm,
    fake(['POST /issues.json' => [412, '']], $seen)), 'HTTP 412', 'Redmine: 412 without act-as is an error');
check(HelpdeskConnectorUtil::withRequester(['description' => 'x', 'requester' => ['name' => "Eve <script>\n", 'email' => 'not-an-email', 'extension' => '']])
    === "x\n\n— Eve script", 'requester line: no markup brackets, control characters or invalid e-mail');
check(HelpdeskConnectorUtil::withRequester(['description' => 'x', 'requester' => ['name' => '', 'login' => 'eve', 'email' => 'eve@example.com', 'extension' => '']])
    === "x\n\n— eve (eve@example.com)" && HelpdeskConnectorUtil::withRequester(['description' => 'x', 'requester' => []]) === 'x', 'requester line: login when there is no name, nothing when nothing is known');

// --- Custom HTTP (in-house helpdesk) --------------------------------------------------
$seen = [];
$custom = ['enabled' => '1', 'connector' => 'custom', 'api_token' => 'S3CRET',
    'custom_url' => 'https://helpdesk.lan/api/ticket.php?src=pbx', 'custom_headers' => "Authorization: Bearer {token}\nX-Origin: AiPBX",
    'custom_body' => '{"oggetto": "{title}", "testo": "{description}", "utente": "{requester_email}", "interno": "{requester_extension}", "urgente": "{priority}"}',
    'custom_id_path' => 'result.ticket_id', 'custom_number_path' => 'result.code', 'custom_link' => 'https://helpdesk.lan/view.php?id={id}',
    'custom_status_url' => 'https://helpdesk.lan/api/ticket.php?id={id}', 'custom_status_path' => 'result.stato', 'custom_closed_values' => 'chiuso, risolto'];
$send = fake([
    'POST /api/ticket.php?src=pbx' => [200, ['result' => ['ticket_id' => 77, 'code' => 'GEV-2026-77']]],
    'GET /api/ticket.php?id=77' => [200, ['result' => ['stato' => 'Risolto']]],
], $seen);
$r = HelpdeskBridge::open($user, ['reference' => 'msg:c1'] + $input, $custom, $send);
$body = json_decode($seen[0]['body'], true);
check($r['ticket']['number'] === 'GEV-2026-77' && $r['ticket']['url'] === 'https://helpdesk.lan/view.php?id=77', 'Custom: id, number and link');
check($body['testo'] === $input['description'] && $body['utente'] === 'mario.rossi@example.com' && $body['urgente'] === 'high', 'Custom: JSON template filled and escaped');
check(header_of($seen[0], 'Authorization') === 'Bearer S3CRET' && header_of($seen[0], 'Content-Type') === 'application/json', 'Custom: headers with {token}');
$st = HelpdeskBridge::refresh(7, $r['ticket']['key'], $custom, $send);
check($st['state'] === 'Risolto' && $st['closed'] === true, 'Custom: status path and closed values');
$seen = [];
$form = ['custom_format' => 'form', 'custom_body' => 'oggetto={title}&testo={description}', 'custom_id_path' => '', 'custom_link' => ''] + $custom;
$r = HelpdeskBridge::open($user, ['reference' => 'msg:c2'] + $input, $form, fake(['POST /api/ticket.php' => [201, " 1234\n"]], $seen));
parse_str($seen[0]['body'], $fields);
check($r['ticket']['number'] === '1234' && $fields['testo'] === $input['description'] && header_of($seen[0], 'Content-Type') === 'application/x-www-form-urlencoded', 'Custom: form body, plain-text id');
throws(static fn() => HelpdeskBridge::validateSettings(['custom_body' => '{"a": "{titel}"}'] + $custom), 'placeholder', 'Custom: unknown placeholder refused');
throws(static fn() => HelpdeskBridge::validateSettings(['custom_body' => '{"a": {title}}'] + $custom), 'JSON', 'Custom: invalid JSON template refused');
throws(static fn() => HelpdeskBridge::validateSettings(['custom_headers' => 'Host: evil'] + $custom), 'Host', 'Custom: Host header refused');
check(str_contains(HelpdeskBridge::test($custom, $send), 'valid'), 'Custom: test without test address checks templates');

// --- E-mail ---------------------------------------------------------------------------
$mails = [];
HelpdeskEmail::$mailer = static function (string $to, string $subject, string $body, array $headers) use (&$mails): bool {
    $mails[] = compact('to', 'subject', 'body', 'headers');
    return true;
};
$mail = ['enabled' => '1', 'connector' => 'email', 'email_to' => 'helpdesk@example.com'];
$r = HelpdeskBridge::open($user, ['reference' => 'msg:e1'] + $input, $mail, static fn(array $q): array => []);
check(count($mails) === 1 && $mails[0]['to'] === 'helpdesk@example.com' && str_contains($mails[0]['body'], 'Extension: 1002'), 'E-mail sent to the mailbox');
check(in_array('Reply-To: Mario Rossi <mario.rossi@example.com>', $mails[0]['headers'], true) && str_starts_with($r['ticket']['number'], 'AiPBX-'), 'E-mail Reply-To and reference');
throws(static fn() => HelpdeskBridge::validateSettings(['email_to' => 'nope'] + $mail), 'not valid', 'E-mail: bad mailbox refused');

// --- switched off, log ------------------------------------------------------------------
throws(static fn() => HelpdeskBridge::open($user, $input, ['enabled' => '0'] + $glpi, $send), 'switched off', 'switched off');
$log = PluginManager::kvList('helpdesk-bridge', 'log', 100);
check(count(array_filter($log, static fn(array $r): bool => ($r['value']['result'] ?? '') === 'created')) >= 7, 'attempts logged');

// --- translated messages ----------------------------------------------------------------
$it = (require dirname(__DIR__) . '/lib/messages.php')('it');
$en = (require dirname(__DIR__) . '/lib/messages.php')('en');
check($it('The helpdesk answered HTTP 200.') === "L'helpdesk ha risposto HTTP 200.", 'IT: test result');
check($it('Zammad accepted the token (user agent@example.com).') === 'Zammad ha accettato il token (utente agent@example.com).', 'IT: placeholder kept');
check($it('Read-only accounts cannot open tickets.') === 'Gli account in sola lettura non possono aprire ticket.', 'IT: read-only message translated');
check($it('GLPI: The helpdesk server refused the connection.') === 'GLPI: il server helpdesk ha rifiutato la connessione.', 'IT: transport error with prefix');
check($it('Something new') === 'Something new' && $en('The helpdesk answered HTTP 200.') === 'The helpdesk answered HTTP 200.', 'untranslated kept, English unchanged');
check($it("Zammad needs the requester's e-mail: add it to the PBX user.") === "Zammad richiede l'email del richiedente: aggiungila all'utente del centralino.", 'IT: e-mail needed, helpdesk name kept');
foreach (['GLPI accepted the tokens, but its user cannot read users: requesters are added by e-mail only.', 'Zammad: the token needs the ticket.agent permission (user a@b.c).',
    'Zammad: there is no group "IT".', 'Redmine: "Act as requester" needs an administrator\'s API key (user bot is not one).',
    'Redmine: project "hd" not found, or user bot cannot see it.'] as $m) {
    check($it($m) !== $m && $en($m) === $m, "IT: translated: {$m}");
}
check($it('Zammad refused the request: the account lacks a permission (HTTP 403).') === "Zammad ha rifiutato la richiesta: all'account manca un permesso (HTTP 403).", 'IT: missing permission');
check($it('Redmine: project "hd" not found, or user bot cannot see it.') === 'Redmine: progetto "hd" non trovato, oppure l\'utente bot non può vederlo.', 'IT: two placeholders');
$w = (require dirname(__DIR__) . '/lib/i18n.php')('it');
$wen = (require dirname(__DIR__) . '/lib/i18n.php')('en');
check($w['st_new'] === 'nuovo' && $w['r_created'] === 'creato' && array_diff_key($wen, $w) === [], 'IT: page words complete');

// --- Call Center → Operator card and chat action (core hooks, AiPBX 1.87+) ----------------------
$summary = (require dirname(__DIR__) . '/user/summary.php')('helpdesk-bridge', [], $user);
$openOf7 = array_values(array_filter(HelpdeskBridge::ticketsOf(7, 500), static fn(array $t): bool => empty($t['closed'])));
check($summary['count'] === count($openOf7) && $summary['count'] > 0 && count($summary['items']) === min(10, count($openOf7)), 'summary: open tickets only, counted');
$allKeysOk = true;
foreach ($summary['items'] as $it) {
    // The core accepts focus=<ref> only in this shape, and builds the link itself.
    $allKeysOk = $allKeysOk && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $it['focus']) === 1
        && str_starts_with($it['title'], '#') && $it['subtitle'] !== '';
}
check($allKeysOk, 'summary: every item has a usable focus key, a number and a state');
$closedKeys = array_column(array_filter(HelpdeskBridge::ticketsOf(7, 500), static fn(array $t): bool => !empty($t['closed'])), 'key');
check(array_intersect($closedKeys, array_column($summary['items'], 'focus')) === [], 'summary: closed tickets left out');
$other = (require dirname(__DIR__) . '/user/summary.php')('helpdesk-bridge', [], ['id' => 8]);
check($other === ['count' => 0, 'items' => []], 'summary: another user sees none of them');
$manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/plugin.json'), true);
$up = $manifest['hooks']['user_page'] ?? [];
check(($up['group'] ?? '') === 'call_center' && is_array($up['chat_message_action'] ?? null) && is_array($up['operator_summary'] ?? null),
    'manifest: user page under Call Center, chat action and operator card declared');

check(is_array($up['call_action'] ?? null) && ($manifest['hooks']['worker'] ?? false) === true && is_file(dirname(__DIR__) . '/worker/tick.php'),
    'manifest: call action and background worker declared');

// --- background state check (worker/tick.php) ---------------------------------------------
PluginManager::$kv = [];
HelpdeskBridge::resetClock();
$zs = ['enabled' => '1', 'connector' => 'zammad', 'base_url' => 'https://zammad.example.com', 'api_token' => 'ztok'];
$states = [];   // Zammad ticket id => state the fake answers
$down = false;  // the fake helpdesk does not answer
$bgSeen = [];
$zfake = static function (array $req) use (&$states, &$down, &$bgSeen): array {
    $req = HelpdeskHttp::normalize($req);
    $bgSeen[] = $req;
    if ($down) {
        return ['complete' => false, 'status' => 0, 'body' => '', 'error' => 'The helpdesk server did not answer in time.'];
    }
    if ($req['method'] === 'POST') {
        $id = count($states) + 100;
        $states[$id] = 'new';
        return ['complete' => true, 'status' => 201, 'body' => json_encode(['id' => $id, 'number' => (string) (5000 + $id)])];
    }
    $id = (int) basename((string) parse_url($req['url'], PHP_URL_PATH));
    return isset($states[$id])
        ? ['complete' => true, 'status' => 200, 'body' => json_encode(['id' => $id, 'state' => $states[$id]])]
        : ['complete' => true, 'status' => 404, 'body' => '{"error":"not found"}'];
};
$t0 = time();
$mk = static function (int $uid, string $ref) use ($zs, $zfake): array {
    return HelpdeskBridge::open(['id' => $uid, 'username' => 'u' . $uid, 'email' => 'u' . $uid . '@example.com', 'extension' => (string) (2000 + $uid)],
        ['title' => 'Ticket ' . $ref, 'reference' => $ref], $zs, $zfake)['ticket'];
};
$a = $mk(21, 'call-1.1');
$b = $mk(22, 'call-1.2');
$c = $mk(29, 'call-1.3'); // 29 % 8 = 5: another shard
check(count(array_filter(array_keys(PluginManager::$kv), static fn(string $k): bool => str_starts_with($k, 'helpdesk-bridge/watch_'))) === 3,
    'bg: new tickets join the check list, spread over the shards');
$noStates = true;
foreach ([['connector' => 'email', 'email_to' => 'h@example.com'], ['connector' => 'custom', 'custom_status_url' => ''], ['enabled' => '0']] as $cfg) {
    HelpdeskBridge::resetClock();
    $bgSeen = [];
    $noStates = $noStates && HelpdeskBridge::tick($cfg + $zs, $zfake, $t0) === null && $bgSeen === [];
}
check($noStates && HelpdeskBridge::backgroundState() === [], 'bg: nothing to do for helpdesks without states or when switched off');
HelpdeskBridge::resetClock();
$bgSeen = [];
check(HelpdeskBridge::tick($zs, $zfake, $t0) !== null && $bgSeen === [], 'bg: tickets checked moments ago are not asked again');
HelpdeskBridge::resetClock();
check(HelpdeskBridge::tick($zs, $zfake, $t0 + 100) === null, 'bg: one round every 5 minutes (stored clock)');
// A whole round, slice by slice (one tick every 2 s): the last state, and the most requests one tick made.
$fullRound = static function (array $zs, callable $send, int $now) use (&$bgSeen): array {
    $most = 0;
    for ($i = 0; $i < 50; $i++) {
        HelpdeskBridge::resetClock();
        $before = count($bgSeen);
        $r = HelpdeskBridge::tick($zs, $send, $now);
        $most = max($most, count($bgSeen) - $before);
        if (!is_array($r) || $r['error'] !== '' || (int) $r['left'] === 0) {
            return [$r, $most, $now];
        }
        $now += 2;
    }
    return [$r, $most, $now];
};
$states[(int) $a['id']] = 'open';
$states[(int) $b['id']] = 'closed';
$bgSeen = [];
HelpdeskBridge::resetClock();
$first = HelpdeskBridge::tick($zs, $zfake, $t0 + HelpdeskBridge::ROUND_EVERY + HelpdeskBridge::MIN_AGE + 1);
check(is_array($first) && count($bgSeen) === HelpdeskBridge::SLICE && $first['left'] > 0
    && $first['next_at'] === $t0 + HelpdeskBridge::ROUND_EVERY + HelpdeskBridge::MIN_AGE + 2, 'bg: a round goes in slices, the next one at the next tick');
[$r1, $most, $r1at] = $fullRound($zs, $zfake, $t0 + HelpdeskBridge::ROUND_EVERY + HelpdeskBridge::MIN_AGE + 3);
check(is_array($r1) && $r1['checked'] === 3 && $r1['closed'] === 1 && $r1['error'] === '' && $r1['left'] === 0, 'bg: due tickets checked, one found closed');
check($r1['next_at'] === $t0 + 2 * HelpdeskBridge::ROUND_EVERY + HelpdeskBridge::MIN_AGE + 1, 'bg: the next round 5 minutes after this one started');
check(count($bgSeen) === 3 && max(array_column($bgSeen, 'timeout_ms')) <= HelpdeskBridge::ROUND_TIMEOUT_MS, 'bg: short request timeouts in the worker');
$ta = HelpdeskBridge::ticketsOf(21)[0];
$tb = HelpdeskBridge::ticketsOf(22)[0];
check($ta['state'] === 'open' && empty($ta['closed']) && $tb['state'] === 'closed' && !empty($tb['closed']), 'bg: states stored for the card and "My tickets"');
check(PluginManager::kvGet('helpdesk-bridge', 'watch_' . (22 % 8), $b['key']) === null
    && PluginManager::kvGet('helpdesk-bridge', 'watch_' . (21 % 8), $a['key']) !== null, 'bg: closed ticket leaves the check list, open one stays');
$card = (require dirname(__DIR__) . '/user/summary.php')('helpdesk-bridge', $zs, ['id' => 21]);
check(str_starts_with($card['items'][0]['subtitle'], 'open'), 'bg: the operator card shows the state the worker read');
check(HelpdeskBridge::tick($zs, $zfake, $r1at + 2) === null, 'bg: in-process clock skips the next ticks');

// The helpdesk stops answering: the round stops at the first ticket and waits longer each time.
$down = true;
$now = $t0 + 10_000;
HelpdeskBridge::resetClock();
$bgSeen = [];
$r2 = HelpdeskBridge::tick($zs, $zfake, $now);
check(is_array($r2) && $r2['error'] !== '' && $r2['next_at'] === $now + 2 * HelpdeskBridge::ROUND_EVERY && count($bgSeen) === 1, 'bg: helpdesk down: stop and wait 10 minutes');
HelpdeskBridge::resetClock();
$r3 = HelpdeskBridge::tick($zs, $zfake, $r2['next_at']);
check(is_array($r3) && $r3['next_at'] === $r2['next_at'] + 4 * HelpdeskBridge::ROUND_EVERY, 'bg: then 20 minutes');
for ($i = 0, $r = $r3; $i < 6; $i++) {
    HelpdeskBridge::resetClock();
    $r = HelpdeskBridge::tick($zs, $zfake, $r['next_at']);
}
check(is_array($r) && $r['delay'] === HelpdeskBridge::BACKOFF_MAX, 'bg: at most an hour between rounds');
check(PluginManager::kvGet('helpdesk-bridge', 'watch_' . (21 % 8), $a['key']) !== null, 'bg: an unreachable helpdesk does not empty the check list');
$down = false;
HelpdeskBridge::resetClock();
$r4 = HelpdeskBridge::tick($zs, $zfake, $r['next_at']);
check(is_array($r4) && $r4['error'] === '' && $r4['delay'] === HelpdeskBridge::ROUND_EVERY, 'bg: back to every 5 minutes once it answers');
$admin = HelpdeskBridge::backgroundState();
check(($admin['ok_at'] ?? 0) === $r['next_at'] && isset($admin['checked']), 'bg: last result kept for the administrator');

// Wrong settings (no request possible) also pause the rounds instead of dropping tickets.
HelpdeskBridge::resetClock();
$bad = HelpdeskBridge::tick(['base_url' => 'ftp://zammad.example.com'] + $zs, $zfake, $r4['next_at'] + HelpdeskBridge::MIN_AGE);
check(is_array($bad) && $bad['error'] !== '' && PluginManager::kvGet('helpdesk-bridge', 'watch_' . (21 % 8), $a['key']) !== null, 'bg: bad settings pause, tickets kept');

// A ticket deleted on the helpdesk (404) is tried 3 times, then dropped; one gone from the PBX at once.
unset($states[(int) $c['id']]);
$gone = ['uid' => 30, 'key' => 'zammad-999', 'connector' => 'zammad', 'checked_at' => 0, 'fails' => 0];
PluginManager::kvSet('helpdesk-bridge', 'watch_' . (30 % 8), 'zammad-999', $gone);
$now = $bad['next_at'];
for ($i = 1; $i <= 3; $i++) {
    [$ri] = $fullRound($zs, $zfake, $now);
    check(is_array($ri) && $ri['error'] === '', "bg: a 404 is not a helpdesk outage (round {$i})");
    if ($i === 1) {
        check(PluginManager::kvGet('helpdesk-bridge', 'watch_' . (30 % 8), 'zammad-999') === null, 'bg: ticket gone from the PBX dropped at once');
        check((PluginManager::kvGet('helpdesk-bridge', 'watch_' . (29 % 8), $c['key'])['value']['fails'] ?? 0) === 1, 'bg: 404 counted');
    }
    $now = $ri['next_at'] + HelpdeskBridge::MIN_AGE;
}
check(PluginManager::kvGet('helpdesk-bridge', 'watch_' . (29 % 8), $c['key']) === null, 'bg: ticket refused 3 times dropped');

// At most ROUND_MAX tickets a round, the longest unchecked first.
for ($i = 0; $i < 25; $i++) {
    $states[1000 + $i] = 'open';
    PluginManager::kvSet('helpdesk-bridge', 'tickets_40', 'zammad-' . (1000 + $i), ['key' => 'zammad-' . (1000 + $i), 'connector' => 'zammad',
        'id' => (string) (1000 + $i), 'number' => (string) $i, 'owner' => 40, 'title' => 'T', 'created_at' => $t0, 'state' => 'new', 'closed' => false]);
}
$legacy = HelpdeskBridge::ticketsOf(40, 100);
HelpdeskBridge::watchUnlisted($legacy);
check(count(PluginManager::kvList('helpdesk-bridge', 'watch_0', 500)) === 25 && !empty(HelpdeskBridge::ticketsOf(40, 1)[0]['watched']),
    'bg: tickets from before the check join it from the card or page');
$writes = PluginManager::$writes;
HelpdeskBridge::watchUnlisted(HelpdeskBridge::ticketsOf(40, 100));
check(PluginManager::$writes === $writes, 'bg: and only once');
$bgSeen = [];
[$rm, $most] = $fullRound($zs, $zfake, $now + HelpdeskBridge::BACKOFF_MAX);
check(is_array($rm) && $rm['checked'] === HelpdeskBridge::ROUND_MAX && count($bgSeen) === HelpdeskBridge::ROUND_MAX, 'bg: at most 20 tickets a round');
check($most <= HelpdeskBridge::SLICE, 'bg: never more than 2 requests in one worker tick');

// A slow helpdesk: the second ticket of a slice waits for the next tick.
$slow = static function (array $req) use ($zfake): array { usleep(600000); return $zfake($req); };
foreach (HelpdeskBridge::ticketsOf(40, 100) as $t) {
    PluginManager::kvSet('helpdesk-bridge', 'watch_0', $t['key'], ['uid' => 40, 'key' => $t['key'], 'connector' => 'zammad', 'checked_at' => 0]);
}
HelpdeskBridge::resetClock();
$bgSeen = [];
$rs = HelpdeskBridge::tick($zs, $slow, $rm['next_at'] + HelpdeskBridge::MIN_AGE);
check(is_array($rs) && $rs['checked'] === 1 && $rs['left'] > 0, 'bg: a slow answer ends the slice after one ticket');
$tick = require dirname(__DIR__) . '/worker/tick.php';
HelpdeskBridge::resetClock();
$tick('helpdesk-bridge', ['enabled' => '1', 'connector' => 'glpi', 'base_url' => 'not a url']);
check(true, 'bg: worker/tick.php never throws');

// --- a call opens the form pre-filled (core call action, AiPBX 1.87+) --------------------------
if (!function_exists('uiPageHeader')) {
    function uiPageHeader(string $icon, string $title): string { return '<h1>' . htmlspecialchars($title) . '</h1>'; }
    function uiTableOpen(array $cols): string { return '<table>'; }
    function uiTableClose(): string { return '</table>'; }
}
$renderPage = static function (array $get) use ($zs): string {
    $_GET = $get;
    $slug = 'helpdesk-bridge';
    $settings = $zs;
    $user = ['id' => 50, 'username' => 'op', 'email' => 'op@example.com', 'extension' => '2050'];
    $csrf_token = 'tok';
    ob_start();
    require dirname(__DIR__) . '/user/page.php';
    return (string) ob_get_clean();
};
$html = $renderPage(['source' => 'call', 'reference' => 'call-1766740502.1234', 'number' => '+390811234567',
    'name' => 'Eve <script>alert(1)</script>', 'direction' => 'in', 'queue' => 'Support', 'started_at' => '2026-12-26 09:15:02',
    'duration' => '184', 'call_id' => '1766740502.1234']);
check(!str_contains($html, '<script>alert(1)') && str_contains($html, 'Call from Eve &lt;script&gt;alert(1)&lt;/script&gt; (+390811234567)'),
    'call: title from the caller, escaped');
check(str_contains($html, "Queue: Support\nDate and time: 2026-12-26 09:15:02\nDuration: 3:04\nCall ID: 1766740502.1234"), 'call: details in the description');
check(str_contains($html, 'name="reference" value="call-1766740502.1234"') && str_contains($html, 'name="source" value="call"'), 'call: reference and source kept');
$html = $renderPage(['source' => 'call', 'number' => '1001 OR 1=1', 'name' => '', 'direction' => 'out', 'started_at' => 'now', 'duration' => '-1',
    'call_id' => '../x', 'queue' => "Q\r\nX"]);
check(!str_contains($html, '1001 OR') && !str_contains($html, 'Call ID') && !str_contains($html, 'Duration') && !str_contains($html, 'Date and time')
    && str_contains($html, 'Queue: Q X'), 'call: odd values left out or cleaned');
$html = $renderPage(['source' => 'call', 'number' => '1001', 'direction' => 'out', 'title' => 'My own title']);
check(str_contains($html, 'value="My own title"') && str_contains($html, 'Call to 1001'), 'call: a given title wins, outgoing call worded');
$_GET = [];

// --- a ticket for the colleague of a chat message or call (HelpdeskRequester) -------------------
require_once dirname(__DIR__) . '/lib/HelpdeskRequester.php';
$hdb = new PDO('sqlite::memory:');
$hdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$hdb->exec("CREATE TABLE sys_users (id INTEGER PRIMARY KEY, username TEXT, full_name TEXT, email TEXT, extension TEXT, role TEXT,
    extension_type TEXT, is_active INTEGER, is_device INTEGER)");
$hdb->exec("CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, conversation_id INTEGER, sender_ext TEXT, msg_type TEXT, message TEXT,
    is_deleted INTEGER DEFAULT 0, created_at TEXT)");
$hdb->exec("CREATE TABLE chat_participants (id INTEGER PRIMARY KEY, conversation_id INTEGER, extension TEXT, left_at TEXT)");
$hdb->exec("CREATE TABLE cdrs (id INTEGER PRIMARY KEY, call_id TEXT, start_time TEXT, caller_num TEXT, agent_extension TEXT)");
$recent = date('Y-m-d H:i:s', time() - 3600);
$tooOld = date('Y-m-d H:i:s', time() - 10 * 86400);
$cdr = $hdb->prepare('INSERT INTO cdrs (call_id, start_time, caller_num, agent_extension) VALUES (?, ?, ?, ?)');
foreach ([['1766740502.11', $recent, '2051', '2050'], ['1766740502.12', $recent, '2050', '2054'], ['1766740502.13', $recent, '2051', '2060'],
    ['1766740502.14', $tooOld, '2051', '2050'], ['1766740502.15', $recent, '2052', '2050'], ['1766740502.16', $recent, '2053', '2050'],
    ['1766740502.17', $recent, '+390811234567', '2050']] as $row) {
    $cdr->execute($row);
}
// `core show channels concise`: Channel!Context!Exten!Priority!State!Application!Data!CallerID!Account!PeerAccount!AMA!Duration!BridgeID!Uniqueid
$chan = static fn(string $name, string $bridge): string => "{$name}!from-internal!s!1!Up!AppDial!(Outgoing Line)!2050!!!3!42!{$bridge}!1766740600.1";
HelpdeskRequester::$channelLines = static fn(): array => [];
$hdb->exec("INSERT INTO sys_users VALUES
    (50, 'op', 'Olga Operator', 'op@example.com', '2050', 'cc_agent', 'standard', 1, 0),
    (61, 'amorgan', 'Alex Morgan', 'alex.morgan@example.com', '2051', 'user', 'standard', 1, 0),
    (62, 'fax', 'Fax', '', '2052', 'user', 'fax', 1, 0),
    (63, 'gone', 'Gone User', 'g@example.com', '2053', 'user', 'standard', 0, 0),
    (64, 'nomail', 'No Mail', '', '2054', 'user', 'standard', 1, 0)");
$hdb->exec("INSERT INTO chat_participants (conversation_id, extension, left_at) VALUES (9, '2050', NULL), (9, '2051', NULL),
    (10, '2051', NULL), (10, '2054', NULL), (11, '2050', '2026-12-20 10:00:00'), (11, '2051', NULL)");
$hdb->exec("INSERT INTO chat_messages (id, conversation_id, sender_ext, msg_type, message, is_deleted, created_at) VALUES
    (100, 9, '2051', 'text', 'old chat from yesterday', 0, '2026-12-25 18:00:00'),
    (101, 9, '2051', 'text', 'hi, are you there?', 0, '2026-12-26 18:58:00'),
    (102, 9, '2050', 'text', 'yes, tell me', 0, '2026-12-26 18:59:00'),
    (103, 9, '2051', 'image', '', 0, '2026-12-26 18:59:30'),
    (104, 9, '2051', 'text', 'deleted one', 1, '2026-12-26 19:00:00'),
    (105, 9, '2051', 'text', 'my monitor is black', 0, '2026-12-26 19:01:00'),
    (106, 9, '2051', 'text', 'later message', 0, '2026-12-26 19:05:00'),
    (200, 10, '2051', 'text', 'not your conversation', 0, '2026-12-26 19:01:00'),
    (300, 11, '2051', 'text', 'you left this one', 0, '2026-12-26 19:01:00')");
$op = ['id' => 50, 'username' => 'op', 'full_name' => 'Olga Operator', 'email' => 'op@example.com', 'extension' => '2050', 'role' => 'cc_agent'];
$alex = HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-105');
check(($alex['id'] ?? 0) === 61 && $alex['email'] === 'alex.morgan@example.com', 'colleague: the author of a message in my conversation');
check(HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-200') === null, 'colleague: not for a conversation I am not in');
check(HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-300') === null, 'colleague: not for a conversation I left');
check(HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-102') === null, 'colleague: my own message is for me');
check(HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-104') === null, 'colleague: not from a deleted message');
check(HelpdeskRequester::colleague($hdb, $op, 'chat', 'chat-msg-105 OR 1=1') === null
    && HelpdeskRequester::colleague($hdb, $op, 'chat', 'msg:105') === null, 'colleague: odd references refused');
check((HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.11', '2051')['id'] ?? 0) === 61
    && (HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.12', '2054')['id'] ?? 0) === 64,
    'colleague: the other end of my recent call, called or calling, for a support role');
check(HelpdeskRequester::colleague($hdb, $op, 'call', '', '2051') === null, 'colleague: a call without reference is refused');
check(HelpdeskRequester::colleague($hdb, ['role' => 'user'] + $op, 'call', 'call-1766740502.11', '2051') === null, 'colleague: not from a call for other roles');
// SEC: the colleague is the one the PBX recorded on that call, never any extension put in the address.
check(HelpdeskRequester::colleague($hdb, $op, 'call', 'call-x', '2051') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.11', '2054') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.13', '2051') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.14', '2051') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', "call-1766740502.11' OR '1'='1", '2051') === null,
    'colleague: no call record, another number than the record\'s, someone else\'s call, a call too old, an odd reference');
check(HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.15', '2052') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.16', '2053') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.17', '+390811234567') === null
    && HelpdeskRequester::colleague($hdb, $op, 'call', 'call-1766740502.11', '2050') === null, 'colleague: no fax, inactive user, outside number or myself');
check((HelpdeskRequester::colleague($hdb, ['role' => 'admin'] + $op, 'call', 'call-1766740502.13', '2051')['id'] ?? 0) === 61
    && (HelpdeskRequester::colleague($hdb, ['role' => 'cc_manager', 'can_view_all_cdrs' => 1] + $op, 'call', 'call-1766740502.13', '2051')['id'] ?? 0) === 61
    && HelpdeskRequester::colleague($hdb, ['role' => 'admin'] + $op, 'call', 'call-1766740502.13', '2054') === null,
    'colleague: who sees every call may open it for the caller of any recent call, not for someone else');
HelpdeskRequester::$channelLines = static fn(): array => [
    $chan('PJSIP/2050-webrtc-00000001', 'b-1'), $chan('PJSIP/2054-sip-00000002', 'b-1'),
    $chan('PJSIP/2051-sip-00000003', 'b-2'), $chan('PJSIP/2053-sip-00000004', 'b-2'),
];
check((HelpdeskRequester::colleague($hdb, $op, 'call', 'call-live-1', '2054')['id'] ?? 0) === 64, 'colleague: the one in my call now');
check(HelpdeskRequester::colleague($hdb, $op, 'call', 'call-live-1', '2051') === null, 'colleague: not someone in another call');
HelpdeskRequester::$channelLines = static fn(): array => [
    $chan('PJSIP/2051-sip-00000005', 'b-q1'), $chan('Local/2050@agents-0000abcd;1', 'b-q1'),
    $chan('Local/2050@agents-0000abcd;2', 'b-q2'), $chan('PJSIP/2050-sip-00000006', 'b-q2'),
];
check((HelpdeskRequester::colleague($hdb, $op, 'call', 'call-live-7', '2051')['id'] ?? 0) === 61, 'colleague: a queue call reaching me through a Local channel');
HelpdeskRequester::$channelLines = static fn(): array => [$chan('PJSIP/2051-sip-00000007', 'b-3')];
check(HelpdeskRequester::colleague($hdb, $op, 'call', 'call-live-1', '2051') === null, 'colleague: not when I am in no call');
HelpdeskRequester::$channelLines = static fn(): array => [];
check(HelpdeskRequester::colleague($hdb, $op, 'manual', '', '2051') === null, 'colleague: none for a ticket typed by hand');
$ctx = HelpdeskRequester::chatContext($hdb, $op, 'chat-msg-105');
check(array_column($ctx, 'text') === ['hi, are you there?', 'yes, tell me', 'my monitor is black'],
    'context: the text messages of the last half hour up to the one clicked, oldest first');
check($ctx[0]['name'] === 'Alex Morgan (2051)' && $ctx[1]['name'] === 'Olga Operator (2050)' && $ctx[2]['at'] === '19:01', 'context: who and when');
check(HelpdeskRequester::contextText($ctx) === "[18:58] Alex Morgan (2051): hi, are you there?\n[18:59] Olga Operator (2050): yes, tell me\n[19:01] Alex Morgan (2051): my monitor is black",
    'context: as text');
check(HelpdeskRequester::chatContext($hdb, $op, 'chat-msg-200') === [], 'context: none from a conversation I am not in');

// Opened for the colleague: the requester the helpdesk sees, the colleague's own list, one state.
$seen = [];
$send = fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    'GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 1, 'data' => [['1' => 'amorgan', '2' => 61, '5' => 'alex.morgan@example.com']]]],
    'POST /glpi/apirest.php/Ticket' => [201, ['id' => 777, 'message' => '']],
    'GET /glpi/apirest.php/Ticket/777' => [200, ['id' => 777, 'status' => 5]],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen);
$r = HelpdeskBridge::open($op, ['title' => 'Monitor', 'description' => 'black', 'source' => 'chat', 'reference' => 'chat-msg-105'], $glpi, $send, $alex);
$create = array_values(array_filter($seen, static fn(array $q): bool => $q['method'] === 'POST'))[0];
$body = json_decode($create['body'], true);
check(str_ends_with($body['input']['content'], '— Alex Morgan (alex.morgan@example.com) · ☎ 2051') && $body['input']['_users_id_requester'] === 61,
    'for colleague: GLPI requester is the colleague');
check($r['ticket']['extension'] === '2050', 'for colleague: the opener\'s copy keeps the opener\'s extension');
check(($r['ticket']['for_uid'] ?? 0) === 61 && ($r['ticket']['for_name'] ?? '') === 'Alex Morgan (2051)', 'for colleague: the opener\'s copy says for whom');
$theirs = HelpdeskBridge::ticketsOf(61);
check(count($theirs) === 1 && $theirs[0]['owner'] === 61 && $theirs[0]['extension'] === '2051' && $theirs[0]['copy_of'] === 50 && $theirs[0]['opened_by'] === 'Olga Operator (2050)',
    'for colleague: listed among the colleague\'s tickets, opened by the operator');
$watched = [];
for ($i = 0; $i < HelpdeskBridge::WATCH_SHARDS; $i++) {
    foreach (PluginManager::kvList('helpdesk-bridge', 'watch_' . $i, 500) as $row) {
        if (($row['value']['key'] ?? '') === $r['ticket']['key']) {
            $watched[] = (int) $row['value']['uid'];
        }
    }
}
check($watched === [50], 'for colleague: the state is checked once, on the opener\'s copy');
HelpdeskBridge::refresh(50, $r['ticket']['key'], $glpi, $send);
$theirs = HelpdeskBridge::ticketsOf(61);
check($theirs[0]['state'] === 'solved' && $theirs[0]['closed'] === true, 'for colleague: their copy follows the state');
$mine = HelpdeskBridge::refresh(61, $r['ticket']['key'], $glpi, $send);
check($mine['state'] === 'solved', 'for colleague: they may refresh their own copy');
// Colleague refreshing a newly-closed ticket also unwatches the opener's copy immediately.
$openForCol = HelpdeskBridge::open($op, ['title' => 'Close via colleague', 'description' => 'x', 'source' => 'chat', 'reference' => 'chat-msg-106'], $glpi, fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    'GET /glpi/apirest.php/search/User' => [200, ['totalcount' => 1, 'data' => [['1' => 'amorgan', '2' => 61, '5' => 'alex.morgan@example.com']]]],
    'POST /glpi/apirest.php/Ticket' => [201, ['id' => 778, 'message' => '']],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen), $alex);
HelpdeskBridge::refresh(61, $openForCol['ticket']['key'], $glpi, fake([
    'GET /glpi/apirest.php/initSession' => [200, ['session_token' => 'abc123SESSION']],
    'GET /glpi/apirest.php/Ticket/778' => [200, ['id' => 778, 'status' => 6]],
    'GET /glpi/apirest.php/killSession' => [200, []],
], $seen));
$stillWatched = false;
for ($i = 0; $i < HelpdeskBridge::WATCH_SHARDS; $i++) {
    foreach (PluginManager::kvList('helpdesk-bridge', 'watch_' . $i, 500) as $row) {
        if (($row['value']['key'] ?? '') === $openForCol['ticket']['key']) {
            $stillWatched = true;
        }
    }
}
check(!$stillWatched, 'for colleague: closing via colleague refresh unwatches opener copy');
throws(static fn() => HelpdeskBridge::refresh(64, $r['ticket']['key'], $glpi, $send), 'not found', 'for colleague: nobody else can read it');
$again = HelpdeskBridge::open($op, ['title' => 'Monitor', 'source' => 'chat', 'reference' => 'chat-msg-105'], $glpi, $send, $alex);
check($again['existing'] === true, 'for colleague: the same message opens one ticket only');
$self = HelpdeskBridge::open($op, ['title' => 'Mine', 'source' => 'manual', 'reference' => ''], $glpi, $send, ['id' => 50] + $op);
check(!isset($self['ticket']['for_uid']), 'for colleague: "for myself" is a normal ticket');

// The page offers the colleague and starts from the conversation; the form posts to the bare address.
if (!function_exists('getDB')) {
    function getDB(): PDO { return $GLOBALS['hdb']; }
}
$renderAs = static function (array $get, array $who) use ($zs): string {
    $_GET = $get;
    $slug = 'helpdesk-bridge';
    $settings = $zs;
    $user = $who;
    $csrf_token = 'tok';
    ob_start();
    require dirname(__DIR__) . '/user/page.php';
    return (string) ob_get_clean();
};
$html = $renderAs(['source' => 'chat', 'reference' => 'chat-msg-105', 'title' => 'my monitor is black',
    'description' => 'my monitor is black', 'author' => 'Alex Morgan (2051)'], $op);
check(str_contains($html, 'name="for" value="colleague" checked') && str_contains($html, 'For Alex Morgan (2051)')
    && str_contains($html, 'alex.morgan@example.com') && str_contains($html, 'For me: Olga Operator (2050)'), 'page: requester choice, the colleague first');
check(str_contains($html, "Conversation:\n[18:58] Alex Morgan (2051): hi, are you there?"), 'page: the description starts from the conversation');
check(str_contains($html, '<form method="post" action="/apps/helpdesk-bridge">'), 'page: the form posts to the address without the pre-filled fields');
$html = $renderAs(['source' => 'chat', 'reference' => 'chat-msg-200', 'description' => 'x'], $op);
check(!str_contains($html, 'name="for"') && !str_contains($html, 'Conversation:'), 'page: nothing offered for a conversation I am not in');
HelpdeskRequester::$channelLines = static fn(): array => [$chan('PJSIP/2050-webrtc-00000001', 'b-1'), $chan('PJSIP/2054-sip-00000002', 'b-1')];
$html = $renderAs(['source' => 'call', 'reference' => 'call-live-1', 'number' => '2054', 'direction' => 'in'], $op);
check(str_contains($html, 'For No Mail (2054)') && str_contains($html, 'No Mail (2054) has no e-mail address'), 'page: a colleague without e-mail is pointed out');
$html = $renderAs(['source' => 'call', 'reference' => 'call-live-1', 'number' => '2051', 'direction' => 'in'], $op);
check(!str_contains($html, 'name="for"') && !str_contains($html, 'alex.morgan@example.com') && !str_contains($html, 'For Alex Morgan'),
    'page: no name or e-mail of a colleague the PBX does not put in my call');
HelpdeskRequester::$channelLines = static fn(): array => [];
$html = $renderAs([], ['id' => 61, 'username' => 'amorgan', 'full_name' => 'Alex Morgan', 'email' => 'alex.morgan@example.com', 'extension' => '2051']);
check(str_contains($html, 'Opened for you by Olga Operator (2050)'), 'page: the colleague sees who opened it for them');
$_GET = [];

// The form's "for colleague" is checked again on the server: a forged reference is refused.
$act = require dirname(__DIR__) . '/user/action.php';
$_POST = ['hb_action' => 'open', 'title' => 'x', 'source' => 'chat', 'reference' => 'chat-msg-200', 'for' => 'colleague', 'format' => 'json'];
$res = $act('helpdesk-bridge', $glpi, $op);
check(($res['json']['success'] ?? true) === false && str_contains((string) $res['json']['error'], 'could not be confirmed'), 'action: an unconfirmed colleague is refused');
$_POST = ['hb_action' => 'open', 'title' => 'x', 'source' => 'call', 'reference' => 'call-1766740502.13', 'number' => '2051', 'for' => 'colleague', 'format' => 'json'];
$res = $act('helpdesk-bridge', $glpi, $op);
check(($res['json']['success'] ?? true) === false && str_contains((string) $res['json']['error'], 'could not be confirmed'), 'action: a colleague from a call that is not mine is refused');
$w = (require dirname(__DIR__) . '/lib/i18n.php')('en');
check(HelpdeskRequester::withOpenerLine("see chat\n", $w['opened_for_line'], $op, $alex) === "see chat\n\nTicket written by Olga Operator (2050) for Alex Morgan (2051) from the PBX.",
    'action: the ticket says who wrote it for whom');
$wIt = (require dirname(__DIR__) . '/lib/i18n.php')('it');
check(str_ends_with(HelpdeskRequester::withOpenerLine('x', $wIt['opened_for_line'], $op, $alex), 'Ticket scritto da Olga Operator (2050) per Alex Morgan (2051) dal centralino.'),
    'action: the line in the user\'s language, names in order');
$_POST = [];

// --- chat notices to the person a ticket is for (PluginChat, AiPBX 1.87+) ----------------------
// Declared here, not at the top: the earlier sections run as on a PBX without chat notices.
if (!class_exists('PluginChat')) {
    final class PluginChat
    {
        /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
        public static array $sent = [];
        public static bool $refuse = false;

        public static function notice(string $slug, string $extension, string $text, string $focus = ''): bool
        {
            if (self::$refuse) {
                throw new RuntimeException('Plugin helpdesk-bridge may not send chat notices (chat.notice)');
            }
            self::$sent[] = [$slug, $extension, $text, $focus];
            return true;
        }
    }
}
PluginManager::$kv = [];
$n = HelpdeskBridge::open(['id' => 31, 'username' => 'u31', 'full_name' => 'Uma', 'email' => 'u31@example.com', 'extension' => '2031'],
    ['title' => 'Printer «jam»', 'reference' => 'n-1'], $zs, $zfake)['ticket'];
HelpdeskBridge::refresh(31, $n['key'], $zs, $zfake, $t0 + 1000, true);
check(PluginChat::$sent === [], 'notice: the first check finds "new", nothing to tell');
$states[(int) $n['id']] = 'open';
HelpdeskBridge::refresh(31, $n['key'], $zs, $zfake, $t0 + 2000, true);
check(PluginChat::$sent === [['helpdesk-bridge', '2031', 'Ticket #' . $n['number'] . ' “Printer «jam»”: open.', $n['key']]],
    'notice: the background check tells the requester, with a link to the ticket');
HelpdeskBridge::refresh(31, $n['key'], $zs, $zfake, $t0 + 3000, true);
check(count(PluginChat::$sent) === 1, 'notice: the same state is not told twice');
$states[(int) $n['id']] = 'pending reminder';
HelpdeskBridge::refresh(31, $n['key'], $zs, $zfake, $t0 + 4000);
check(count(PluginChat::$sent) === 1, 'notice: not for what the requester just saw on their own refresh');
$states[(int) $n['id']] = 'closed';
HelpdeskBridge::refresh(31, $n['key'], $zs, $zfake, $t0 + 5000, true);
check(count(PluginChat::$sent) === 2 && PluginChat::$sent[1][2] === 'Ticket #' . $n['number'] . ' “Printer «jam»” is closed (closed).', 'notice: closed');

PluginChat::$sent = [];
$n2 = HelpdeskBridge::open(['id' => 32, 'username' => 'u32', 'email' => 'u32@example.com', 'extension' => '2032'], ['title' => 'Off', 'reference' => 'n-2'], $zs, $zfake)['ticket'];
$states[(int) $n2['id']] = 'open';
HelpdeskBridge::refresh(32, $n2['key'], ['chat_notices' => '0'] + $zs, $zfake, $t0 + 1000, true);
check(PluginChat::$sent === [], 'notice: off in the settings');
$states[(int) $n2['id']] = 'closed';
PluginChat::$refuse = true;
$st = HelpdeskBridge::refresh(32, $n2['key'], $zs, $zfake, $t0 + 2000, true);
PluginChat::$refuse = false;
check($st['closed'] === true && PluginChat::$sent === [], 'notice: a refused notice (no scope) leaves the state saved');

$n3 = HelpdeskBridge::open($op, ['title' => 'Monitor', 'source' => 'chat', 'reference' => 'n-3'], $zs, $zfake, $alex)['ticket'];
$states[(int) $n3['id']] = 'open';
HelpdeskBridge::refresh(50, $n3['key'], $zs, $zfake, $t0 + 1000);
check(count(PluginChat::$sent) === 1 && PluginChat::$sent[0][1] === '2051', 'notice: the opener\'s refresh tells the colleague the ticket is for, not the opener');
$states[(int) $n3['id']] = 'closed';
HelpdeskBridge::refresh(61, $n3['key'], $zs, $zfake, $t0 + 2000);
check(count(PluginChat::$sent) === 1, 'notice: the colleague refreshing their own copy is not told');

check(!HelpdeskBridge::stateChanged(['state' => 'new', 'checked_at' => 0, 'connector' => 'glpi'], ['state' => 'New']), 'notice: "New" from the helpdesk is no change');
check(!HelpdeskBridge::stateChanged(['state' => 'new', 'checked_at' => 0, 'connector' => 'custom'], ['state' => 'aperto']),
    'notice: an in-house helpdesk\'s first word for "new" is no change');
check(HelpdeskBridge::stateChanged(['state' => 'new', 'checked_at' => 0, 'connector' => 'custom'], ['state' => 'chiuso', 'closed' => true]),
    'notice: closed at the first check is told');
check(HelpdeskBridge::stateChanged(['state' => 'aperto', 'checked_at' => 5, 'connector' => 'custom'], ['state' => 'in lavorazione'])
    && !HelpdeskBridge::stateChanged(['state' => 'open', 'checked_at' => 5], ['state' => 'unknown']), 'notice: later changes count, "unknown" does not');

// --- every language has every English text, with the same placeholders ---------------------
$enLang = json_decode((string) file_get_contents(dirname(__DIR__) . '/lang/en.json'), true);
$marks = static function (string $s): array {
    preg_match_all('/\{[a-z_]+\}|\$\d|%[sd]/', $s, $m);
    preg_match_all('/%[sd]/', $s, $p);
    sort($m[0]);
    return [$m[0], $p[0]]; // the % placeholders in order: sprintf() reads them that way
};
$langFiles = glob(dirname(__DIR__) . '/lang/*.json') ?: [];
check(count($langFiles) === 24, '24 languages (got ' . count($langFiles) . ')');
foreach ($langFiles as $file) {
    $data = json_decode((string) file_get_contents($file), true);
    $code = basename($file, '.json');
    check(is_array($data) && array_diff_key($enLang, $data) === [], "lang/{$code}.json has every key");
    foreach ($enLang as $key => $text) {
        if (is_array($data) && isset($data[$key]) && $marks($text) !== $marks((string) $data[$key])) {
            check(false, "lang/{$code}.json {$key}: placeholders differ");
        }
    }
}
foreach (['de', 'fr', 'zh', 'ru'] as $code) {
    $say = (require dirname(__DIR__) . '/lib/messages.php')($code);
    check($say('The helpdesk answered HTTP 200.') !== 'The helpdesk answered HTTP 200.' && str_contains($say('The helpdesk answered HTTP 200.'), '200'), "{$code}: messages translated");
}

echo ($failures === 0 ? 'OK' : 'FAILED') . " — {$count} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
