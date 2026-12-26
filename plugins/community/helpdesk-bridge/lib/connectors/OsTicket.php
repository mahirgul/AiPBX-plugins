<?php

declare(strict_types=1);

/**
 * osTicket API (api/tickets.json) with an API key, which osTicket ties to the caller's IP
 * address: create it for the PBX address. The API only creates tickets, so there is no status.
 */
final class HelpdeskOsTicket implements HelpdeskConnector
{
    public static function key(): string
    {
        return 'osticket';
    }

    /** @return list<string> */
    private static function headers(array $cfg): array
    {
        return ['Content-Type: application/json', 'X-API-Key: ' . trim((string) $cfg['api_token'])];
    }

    private static function base(array $cfg): string
    {
        HelpdeskConnectorUtil::requireCfg($cfg, ['base_url', 'api_token'], 'osTicket');
        return rtrim((string) $cfg['base_url'], '/');
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        $base = self::base($cfg);
        $email = (string) ($ticket['requester']['email'] ?? '');
        if ($email === '') {
            throw new InvalidArgumentException('osTicket needs the requester\'s e-mail: add it to the PBX user.');
        }
        $body = [
            'alert' => true,
            'autorespond' => true,
            'source' => 'API',
            'name' => (string) ($ticket['requester']['name'] ?? '') ?: $email,
            'email' => $email,
            'subject' => (string) $ticket['title'],
            // RFC 2397 as osTicket reads it: the text after the comma is taken as it is. It must
            // not be URL-encoded (osTicket does not decode it), nor base64 with a charset (osTicket
            // then reads neither); the data: prefix also keeps a description starting with
            // "data:" from being taken for one.
            'message' => 'data:text/plain;charset=utf-8,' . HelpdeskConnectorUtil::withRequester($ticket),
            // priorityId is always accepted, even when the "priority" form field was removed.
            'priorityId' => ['low' => 1, 'normal' => 2, 'high' => 3][$ticket['priority'] ?? 'normal'] ?? 2,
        ];
        if (ctype_digit((string) ($cfg['osticket_topic_id'] ?? '')) && (int) $cfg['osticket_topic_id'] > 0) {
            $body['topicId'] = (int) $cfg['osticket_topic_id'];
        }
        // No "phone": osTicket wants at least 7 digits, and an internal extension made it refuse
        // the first ticket of every new user ("Incomplete client information"). The extension is
        // in the message instead.
        $res = $send(['method' => 'POST', 'url' => $base . '/api/tickets.json', 'headers' => self::headers($cfg),
            'body' => HelpdeskConnectorUtil::encode($body), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']);
        if (empty($res['complete'])) {
            throw new RuntimeException('osTicket: ' . ($res['error'] ?? 'no answer'));
        }
        $status = (int) $res['status'];
        $text = trim((string) $res['body']);
        if ($status === 401) {
            throw new RuntimeException('osTicket refused the API key (it must be created for the PBX\'s IP address).');
        }
        if ($status !== 201 || !preg_match('/^[A-Za-z0-9-]{1,32}$/', $text)) {
            throw new RuntimeException("osTicket answered HTTP {$status}: " . mb_substr($text, 0, 200));
        }
        return ['id' => $text, 'number' => $text, 'url' => $base . '/scp/tickets.php?a=search&query=' . rawurlencode($text)];
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        return null;
    }

    public static function test(array $cfg, callable $send): string
    {
        // An empty ticket passes the key check and is then refused for the missing fields.
        $res = $send(['method' => 'POST', 'url' => self::base($cfg) . '/api/tickets.json', 'headers' => self::headers($cfg),
            'body' => '{}', 'allow_http' => ($cfg['allow_http'] ?? '') === '1']);
        if (empty($res['complete'])) {
            throw new RuntimeException('osTicket: ' . ($res['error'] ?? 'no answer'));
        }
        $status = (int) $res['status'];
        if ($status === 401) {
            throw new RuntimeException('osTicket refused the API key (it must be created for the PBX\'s IP address).');
        }
        if ($status === 400) {
            return 'osTicket accepted the API key.';
        }
        throw new RuntimeException("Unexpected answer from osTicket (HTTP {$status}).");
    }
}
