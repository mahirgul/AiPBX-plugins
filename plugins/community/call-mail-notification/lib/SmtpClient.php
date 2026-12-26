<?php

declare(strict_types=1);

/**
 * Local Postfix SMTP transport on 127.0.0.1:25; deliberately no authentication or external hosts.
 * Runs inside the plugin's isolated loopback service when the PBX enforces service isolation,
 * or directly in-process otherwise.
 */
final class CallMailSmtpClient
{
    public const SLUG = 'call-mail-notification';
    public const CONNECT_TIMEOUT_SEC = 2;
    public const IO_TIMEOUT_SEC = 4;
    private const MAX_SUBJECT_BYTES = 255;
    private const MAX_BODY_BYTES = 65536;

    /** @var (callable(string $to, string $from, string $subject, string $body): void)|null Test hook */
    public static $transport = null;

    private static function response($socket, array $allowed): void
    {
        $code = null;
        for ($i = 0; $i < 100; $i++) {
            $line = fgets($socket, 2048);
            if ($line === false) {
                throw new RuntimeException('SMTP: no response');
            }
            if (!preg_match('/^([0-9]{3})([ -])/', $line, $m)) {
                throw new RuntimeException('SMTP: invalid response');
            }
            $code = (int) $m[1];
            if ($m[2] === ' ') {
                break;
            }
            if ($i === 99) {
                throw new RuntimeException('SMTP: response too long');
            }
        }
        if (!in_array($code, $allowed, true)) {
            throw new RuntimeException('SMTP: server replied with ' . (string) $code);
        }
    }

    private static function command($socket, string $line, array $allowed): void
    {
        if (fwrite($socket, $line . "\r\n") === false) {
            throw new RuntimeException('SMTP: write error');
        }
        self::response($socket, $allowed);
    }

    /**
     * Validate and normalize one outbound local-SMTP message payload.
     *
     * @param array<string, mixed> $payload
     * @return array{to: string, from: string, subject: string, body: string}
     */
    public static function validatePayload(array $payload): array
    {
        $to = trim((string) ($payload['to'] ?? ''));
        $from = trim((string) ($payload['from'] ?? ''));
        $subject = (string) ($payload['subject'] ?? '');
        $body = (string) ($payload['body'] ?? '');

        foreach ([$to, $from] as $address) {
            if ($address === '' || strlen($address) > 254 || preg_match('/[\x00-\x1f\x7f<>]/', $address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Invalid email address');
            }
        }
        if ($subject === '' || strlen($subject) > self::MAX_SUBJECT_BYTES || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
            throw new InvalidArgumentException('Invalid subject');
        }
        if (strlen($body) > self::MAX_BODY_BYTES || str_contains($body, "\x00")) {
            throw new InvalidArgumentException('Invalid message body');
        }

        $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
        foreach (explode("\n", $normalizedBody) as $line) {
            $wireLen = strlen($line) + (str_starts_with($line, '.') ? 1 : 0);
            if ($wireLen > 998) {
                throw new InvalidArgumentException('SMTP: message line too long');
            }
        }

        return [
            'to' => $to,
            'from' => $from,
            'subject' => $subject,
            'body' => $normalizedBody,
        ];
    }

    /**
     * Execute the local 127.0.0.1:25 SMTP delivery. Also invoked by service/runner.php.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, error?: string, unreachable?: bool}
     */
    public static function execute(array $payload): array
    {
        try {
            $msg = self::validatePayload($payload);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'unreachable' => false];
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('tcp://127.0.0.1:25', $errno, $errstr, self::CONNECT_TIMEOUT_SEC, STREAM_CLIENT_CONNECT);
        if ($socket === false) {
            return ['ok' => false, 'error' => 'Postfix unreachable: ' . $errno, 'unreachable' => true];
        }
        stream_set_timeout($socket, self::IO_TIMEOUT_SEC);
        try {
            self::response($socket, [220]);
            self::command($socket, 'EHLO localhost', [250]);
            self::command($socket, 'MAIL FROM:<' . $msg['from'] . '>', [250]);
            self::command($socket, 'RCPT TO:<' . $msg['to'] . '>', [250, 251]);
            self::command($socket, 'DATA', [354]);
            $subjectEncoded = '=?UTF-8?B?' . base64_encode($msg['subject']) . '?=';
            $headers = [
                'From: <' . $msg['from'] . '>',
                'To: <' . $msg['to'] . '>',
                'Subject: ' . $subjectEncoded,
                'Date: ' . gmdate('D, d M Y H:i:s +0000'),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];
            $wire = implode("\r\n", $headers) . "\r\n\r\n" . $msg['body'];
            foreach (explode("\n", $wire) as $line) {
                $line = rtrim($line, "\r");
                if (str_starts_with($line, '.')) {
                    $line = '.' . $line;
                }
                if (strlen($line) > 998) {
                    throw new RuntimeException('SMTP: message line too long');
                }
                if (fwrite($socket, $line . "\r\n") === false) {
                    throw new RuntimeException('SMTP: write error');
                }
            }
            if (fwrite($socket, ".\r\n") === false) {
                throw new RuntimeException('SMTP: write error');
            }
            self::response($socket, [250]);
            try {
                self::command($socket, 'QUIT', [221]);
            } catch (Throwable $ignored) {
            }
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300), 'unreachable' => false];
        } finally {
            fclose($socket);
        }
    }

    /**
     * Deliver via the isolated loopback service when enforced by AiPBX, or directly otherwise.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public static function send(string $to, string $from, string $subject, string $body): void
    {
        $msg = self::validatePayload(['to' => $to, 'from' => $from, 'subject' => $subject, 'body' => $body]);

        if (self::$transport !== null) {
            (self::$transport)($msg['to'], $msg['from'], $msg['subject'], $msg['body']);
            return;
        }

        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced(self::SLUG)
        ) {
            $res = PluginManager::callServiceHook(self::SLUG, 'sendMail', $msg, 8000);
            if (!empty($res['ok'])) {
                return;
            }
            throw new RuntimeException((string) ($res['error'] ?? 'Isolated mail service failed'));
        }

        $res = self::execute($msg);
        if (empty($res['ok'])) {
            throw new RuntimeException((string) ($res['error'] ?? 'SMTP delivery failed'));
        }
    }
}
