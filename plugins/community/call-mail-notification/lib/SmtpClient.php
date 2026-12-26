<?php
/** Local Postfix SMTP transport; deliberately no authentication or external hosts. */
final class CallMailSmtpClient
{
    private static function response($socket, array $allowed): void
    {
        $code = null;
        for ($i = 0; $i < 100; $i++) {
            $line = fgets($socket, 2048);
            if ($line === false) throw new RuntimeException('SMTP: no response');
            if (!preg_match('/^([0-9]{3})([ -])/', $line, $m)) throw new RuntimeException('SMTP: invalid response');
            $code = (int)$m[1];
            if ($m[2] === ' ') break;
            if ($i === 99) throw new RuntimeException('SMTP: response too long');
        }
        if (!in_array($code, $allowed, true)) throw new RuntimeException('SMTP: server replied with ' . $code);
    }

    private static function command($socket, string $line, array $allowed): void
    {
        if (fwrite($socket, $line . "\r\n") === false) throw new RuntimeException('SMTP: write error');
        self::response($socket, $allowed);
    }

    public static function send(string $to, string $from, string $subject, string $body): void
    {
        // Never allow SMTP command or header injection.
        foreach ([$to, $from] as $address) {
            if (preg_match('/[\r\n<>]/', $address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Invalid email address');
            }
        }
        if (preg_match('/[\r\n]/', $subject)) throw new InvalidArgumentException('Invalid subject');
        $errno = 0; $errstr = '';
        $socket = @stream_socket_client('tcp://127.0.0.1:25', $errno, $errstr, 5, STREAM_CLIENT_CONNECT);
        if ($socket === false) throw new RuntimeException('Postfix unreachable: ' . $errno);
        stream_set_timeout($socket, 10);
        try {
            self::response($socket, [220]);
            self::command($socket, 'EHLO localhost', [250]);
            self::command($socket, 'MAIL FROM:<' . $from . '>', [250]);
            self::command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::command($socket, 'DATA', [354]);
            $subjectEncoded = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $headers = [
                'From: <' . $from . '>',
                'To: <' . $to . '>',
                'Subject: ' . $subjectEncoded,
                'Date: ' . gmdate('D, d M Y H:i:s +0000'),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];
            $text = implode("\r\n", $headers) . "\r\n\r\n" . str_replace(["\r\n", "\r"], "\n", $body);
            $lines = explode("\n", $text);
            foreach ($lines as $line) {
                if (str_starts_with($line, '.')) $line = '.' . $line;
                // RFC 5321 max 998 octets; fail instead of silently corrupting content.
                if (strlen($line) > 998) throw new RuntimeException('SMTP: message line too long');
                if (fwrite($socket, $line . "\r\n") === false) throw new RuntimeException('SMTP: write error');
            }
            if (fwrite($socket, ".\r\n") === false) throw new RuntimeException('SMTP: write error');
            self::response($socket, [250]);
            // Acceptance by Postfix does not guarantee remote delivery.
            try { self::command($socket, 'QUIT', [221]); } catch (Throwable $ignored) {}
        } finally {
            fclose($socket);
        }
    }
}
