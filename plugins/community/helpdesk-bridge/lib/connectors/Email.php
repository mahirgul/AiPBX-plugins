<?php

declare(strict_types=1);

/**
 * Fallback for any helpdesk that opens tickets from a mailbox. Sent with the PBX's outgoing
 * mail settings; Reply-To is the requester, so the helpdesk can answer them directly.
 */
final class HelpdeskEmail implements HelpdeskConnector
{
    /** @var (callable(string $to, string $subject, string $body, array $headers): bool)|null */
    public static $mailer = null;

    public static function key(): string
    {
        return 'email';
    }

    private static function to(array $cfg): string
    {
        $to = trim((string) ($cfg['email_to'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('E-mail: the helpdesk mailbox address is not valid.');
        }
        return $to;
    }

    private static function header(string $v): string
    {
        $v = preg_replace('/[\r\n\x00]+/', ' ', $v) ?? '';
        return preg_match('/[^\x20-\x7e]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v;
    }

    public static function create(array $ticket, array $cfg, callable $send): array
    {
        $to = self::to($cfg);
        $r = is_array($ticket['requester'] ?? null) ? $ticket['requester'] : [];
        $ref = 'AiPBX-' . strtoupper(bin2hex(random_bytes(4)));
        $lines = [(string) $ticket['description'], '', '--', 'Requester: ' . trim(($r['name'] ?? '') . ' <' . ($r['email'] ?? '') . '>'),
            'Extension: ' . ($r['extension'] ?? ''), 'Priority: ' . ($ticket['priority'] ?? 'normal'), 'Source: ' . ($ticket['source'] ?? 'manual'),
            'Reference: ' . $ref];
        $from = '';
        $fromName = 'AiPBX';
        if (class_exists('MailTemplateService') && method_exists('MailTemplateService', 'sender')) {
            [$from, $fromName] = MailTemplateService::sender('portal');
        }
        $headers = ['MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'];
        if (filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'From: ' . self::header((string) $fromName) . ' <' . $from . '>';
        }
        if (filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . self::header((string) ($r['name'] ?? '')) . ' <' . $r['email'] . '>';
        }
        $subject = self::header('[' . $ref . '] ' . (string) $ticket['title']);
        $safeFrom = (filter_var($from, FILTER_VALIDATE_EMAIL)
            && preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $from) === 1) ? $from : '';
        $mailer = self::$mailer ?? static fn(string $t, string $s, string $b, array $h): bool => @mail($t, $s, $b, implode("\r\n", $h), $safeFrom !== '' ? '-f ' . $safeFrom : '');
        if (!$mailer($to, $subject, implode("\n", $lines), $headers)) {
            throw new RuntimeException('E-mail: the PBX could not send the message (check the e-mail settings).');
        }
        return ['id' => $ref, 'number' => $ref, 'url' => ''];
    }

    public static function status(string $id, array $cfg, callable $send): ?array
    {
        return null;
    }

    public static function test(array $cfg, callable $send): string
    {
        return 'Messages go to ' . self::to($cfg) . ' with the PBX e-mail settings.';
    }
}
