<?php

declare(strict_types=1);

/**
 * Any helpdesk with an HTTP interface, including in-house ones, described by templates:
 *  - custom_url:      request address, e.g. https://helpdesk.lan/api/ticket.php
 *  - custom_method:   POST (default) or PUT
 *  - custom_format:   json (default) or form (application/x-www-form-urlencoded)
 *  - custom_headers:  "Name: value" lines; {token} is the secret "API token" setting
 *  - custom_body:     the body; placeholders are escaped for the format
 *                     (JSON string content, or URL encoding for form)
 *  - custom_id_path:  where the ticket id is in the JSON answer ("data.id"); empty = whole body
 *  - custom_number_path (optional), custom_link: e.g. https://helpdesk.lan/ticket.php?id={id}
 *  - custom_status_url (optional, GET, {id}), custom_status_path, custom_closed_values ("closed,solved")
 *  - custom_test_url (optional, GET): checked by "Test connection"
 * Placeholders: {title} {description} {priority} {requester_name} {requester_email}
 * {requester_login} {requester_extension} {source} {reference} {token}
 */
final class HelpdeskCustomHttp implements HelpdeskConnector
{
    public const PLACEHOLDERS = ['title', 'description', 'priority', 'requester_name', 'requester_email',
        'requester_login', 'requester_extension', 'source', 'reference', 'token', 'id'];

    public static function key(): string
    {
        return 'custom';
    }

    /** @return array<string, string> */
    public static function values(array $ticket, array $cfg): array
    {
        $r = is_array($ticket['requester'] ?? null) ? $ticket['requester'] : [];
        return [
            'title' => (string) ($ticket['title'] ?? ''),
            'description' => (string) ($ticket['description'] ?? ''),
            'priority' => (string) ($ticket['priority'] ?? 'normal'),
            'requester_name' => (string) ($r['name'] ?? ''),
            'requester_email' => (string) ($r['email'] ?? ''),
            'requester_login' => (string) ($r['login'] ?? ''),
            'requester_extension' => (string) ($r['extension'] ?? ''),
            'source' => (string) ($ticket['source'] ?? 'manual'),
            'reference' => (string) ($ticket['reference'] ?? ''),
            'token' => (string) ($cfg['api_token'] ?? ''),
        ];
    }

    /**
     * Replace {name} placeholders; $escape decides how each value is written.
     * Unknown placeholders are an error, so a typo does not reach the helpdesk silently.
     *
     * @param array<string, string> $values
     */
    public static function render(string $template, array $values, string $escape): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($values, $escape): string {
            if (!in_array($m[1], self::PLACEHOLDERS, true) || !array_key_exists($m[1], $values)) {
                throw new InvalidArgumentException('Unknown placeholder {' . $m[1] . '}.');
            }
            $v = $values[$m[1]];
            return match ($escape) {
                'json' => substr(HelpdeskConnectorUtil::encode($v), 1, -1),
                'form', 'url' => rawurlencode($v),
                'header' => preg_replace('/[\r\n\x00]+/', ' ', $v) ?? '',
                default => $v,
            };
        }, $template);
    }

    /** Check the templates without sending anything (used when the settings are saved). */
    public static function validate(array $cfg): void
    {
        HelpdeskConnectorUtil::requireCfg($cfg, ['custom_url', 'custom_body'], 'Custom HTTP');
        $sample = ['title' => 'T', 'description' => "D \"x\"\nline", 'priority' => 'normal', 'requester_name' => 'N',
            'requester_email' => 'n@example.com', 'requester_login' => 'n', 'requester_extension' => '1000',
            'source' => 'manual', 'reference' => 'r', 'token' => 'x', 'id' => '1'];
        HelpdeskHttp::requestUrl(self::render((string) $cfg['custom_url'], $sample, 'url'), ($cfg['allow_http'] ?? '') === '1');
        self::headerLines($cfg, $sample);
        $body = self::render((string) $cfg['custom_body'], $sample, self::format($cfg));
        if (self::format($cfg) === 'json' && json_decode($body) === null) {
            throw new InvalidArgumentException('Custom HTTP: the body template is not valid JSON once filled in.');
        }
        foreach (['custom_link', 'custom_status_url', 'custom_test_url'] as $k) {
            if (trim((string) ($cfg[$k] ?? '')) !== '') {
                HelpdeskHttp::requestUrl(self::render((string) $cfg[$k], $sample, 'url'), ($cfg['allow_http'] ?? '') === '1');
            }
        }
    }

    private static function format(array $cfg): string
    {
        return ($cfg['custom_format'] ?? 'json') === 'form' ? 'form' : 'json';
    }

    /** @return list<string> */
    private static function headerLines(array $cfg, array $values): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', (string) ($cfg['custom_headers'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^([A-Za-z0-9-]{1,64}):\s*(.*)$/', $line, $m)) {
                throw new InvalidArgumentException('Custom HTTP: header lines must look like "Name: value".');
            }
            if (in_array(strtolower($m[1]), ['host', 'content-length', 'transfer-encoding', 'connection'], true)) {
                throw new InvalidArgumentException('Custom HTTP: header ' . $m[1] . ' is set by the PBX.');
            }
            $out[] = $m[1] . ': ' . self::render($m[2], $values, 'header');
        }
        return $out;
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        self::validate($cfg);
        $values = self::values($ticket, $cfg);
        $format = self::format($cfg);
        $headers = self::headerLines($cfg, $values);
        $hasType = (bool) array_filter($headers, static fn(string $h): bool => stripos($h, 'content-type:') === 0);
        if (!$hasType) {
            $headers[] = $format === 'json' ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded';
        }
        $method = strtoupper((string) ($cfg['custom_method'] ?? 'POST')) === 'PUT' ? 'PUT' : 'POST';
        $res = $send(['method' => $method, 'url' => self::render((string) $cfg['custom_url'], $values, 'url'), 'headers' => $headers,
            'body' => self::render((string) $cfg['custom_body'], $values, $format), 'allow_http' => ($cfg['allow_http'] ?? '') === '1']);
        if (empty($res['complete'])) {
            throw new RuntimeException('Helpdesk: ' . ($res['error'] ?? 'no answer'));
        }
        $status = (int) $res['status'];
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Helpdesk answered HTTP {$status}: " . mb_substr(trim((string) $res['body']), 0, 200));
        }
        $idPath = trim((string) ($cfg['custom_id_path'] ?? ''));
        $data = json_decode((string) $res['body'], true);
        $id = $idPath === '' ? trim((string) $res['body']) : HelpdeskConnectorUtil::path($data, $idPath);
        if (!is_scalar($id) || trim((string) $id) === '' || strlen((string) $id) > 64) {
            throw new RuntimeException('Helpdesk: no ticket id at "' . $idPath . '" in the answer.');
        }
        $id = trim((string) $id);
        $numberPath = trim((string) ($cfg['custom_number_path'] ?? ''));
        $number = $numberPath !== '' ? HelpdeskConnectorUtil::path($data, $numberPath) : null;
        $link = trim((string) ($cfg['custom_link'] ?? ''));
        return [
            'id' => $id,
            'number' => is_scalar($number) && (string) $number !== '' ? (string) $number : $id,
            'url' => $link !== '' ? self::render($link, ['id' => $id] + $values, 'url') : '',
        ];
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        $url = trim((string) ($cfg['custom_status_url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $values = ['id' => $id, 'token' => (string) ($cfg['api_token'] ?? '')] + array_fill_keys(self::PLACEHOLDERS, '');
        $data = HelpdeskConnectorUtil::json($send(['method' => 'GET', 'url' => self::render($url, $values, 'url'),
            'headers' => array_merge(['Accept: application/json'], self::headerLines($cfg, $values)),
            'allow_http' => ($cfg['allow_http'] ?? '') === '1']), 'Helpdesk');
        $state = HelpdeskConnectorUtil::path($data, trim((string) ($cfg['custom_status_path'] ?? 'status')));
        $state = is_scalar($state) ? (string) $state : 'unknown';
        $closed = array_filter(array_map('trim', explode(',', strtolower((string) ($cfg['custom_closed_values'] ?? 'closed')))));
        return ['state' => $state, 'closed' => in_array(strtolower($state), $closed, true)];
    }

    public static function test(array $cfg, callable $send): string
    {
        self::validate($cfg);
        $url = trim((string) ($cfg['custom_test_url'] ?? ''));
        if ($url === '') {
            return 'The templates are valid. Set a test address to check the connection too.';
        }
        $values = ['token' => (string) ($cfg['api_token'] ?? '')] + array_fill_keys(self::PLACEHOLDERS, '');
        $res = $send(['method' => 'GET', 'url' => self::render($url, $values, 'url'), 'headers' => self::headerLines($cfg, $values),
            'allow_http' => ($cfg['allow_http'] ?? '') === '1']);
        if (empty($res['complete'])) {
            throw new RuntimeException('Helpdesk: ' . ($res['error'] ?? 'no answer'));
        }
        $status = (int) $res['status'];
        if ($status >= 200 && $status < 300) {
            return "The helpdesk answered HTTP {$status}.";
        }
        throw new RuntimeException("The helpdesk answered HTTP {$status}.");
    }
}
