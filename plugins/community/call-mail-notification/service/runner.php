<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/SmtpClient.php';

return [
    'hooks' => [
        // Runs inside the isolated loopback service (127.0.0.1:25 only; payload re-validated here).
        'sendMail' => static function (array $payload): array {
            try {
                return CallMailSmtpClient::execute($payload);
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200), 'unreachable' => false];
            }
        },
    ],
];
