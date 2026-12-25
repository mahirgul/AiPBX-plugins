<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WpiProvisioning.php';

return static function (array $settings): void {
    $gatewayKey = trim((string) ($settings['gateway_key'] ?? ''));
    if ($gatewayKey !== '' && !preg_match('/\A[0-9a-f]{64}\z/i', $gatewayKey)) {
        throw new InvalidArgumentException('Gateway key must be a 64-character hexadecimal string.');
    }

    $gatewayIps = trim((string) ($settings['gateway_ips'] ?? ''));
    if ($gatewayIps !== '') {
        foreach (explode(',', $gatewayIps) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (!str_contains($entry, '/')) {
                if (@inet_pton($entry) === false) {
                    throw new InvalidArgumentException('Invalid trusted gateway IP: ' . $entry);
                }
                continue;
            }
            $parts = explode('/', $entry, 3);
            if (count($parts) !== 2 || !ctype_digit($parts[1])) {
                throw new InvalidArgumentException('Invalid trusted gateway CIDR: ' . $entry);
            }
            $net = @inet_pton(trim($parts[0]));
            $prefix = (int) $parts[1];
            $maxBits = $net !== false ? strlen($net) * 8 : 0;
            $minPrefix = $maxBits === 32 ? 8 : 32;
            if ($net === false || $prefix < $minPrefix || $prefix > $maxBits) {
                throw new InvalidArgumentException('Trusted gateway CIDR is invalid or too broad: ' . $entry);
            }
        }
    }

    $sipServer = trim((string) ($settings['sip_server'] ?? ''));
    if ($sipServer !== '' && (strlen($sipServer) > 64 || !filter_var($sipServer, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        throw new InvalidArgumentException('SIP registrar must be a valid IPv4 address or hostname (max 64 characters).');
    }

    $sipPort = filter_var($settings['sip_port'] ?? '5060', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($sipPort === false) {
        throw new InvalidArgumentException('SIP port must be between 1 and 65535.');
    }

    $sipTransport = (string) ($settings['sip_transport'] ?? 'udp');
    if (!in_array($sipTransport, ['udp', 'tcp', 'tls'], true)) {
        throw new InvalidArgumentException('SIP transport must be udp, tcp, or tls.');
    }

    $errors = UnifyWpiProvisioning::enrollment((string) ($settings['devices'] ?? ''))['errors'];
    if ($errors === []) {
        return;
    }
    $messages = [];
    foreach (array_slice($errors, 0, 20, true) as $line => $problems) {
        $messages[] = "Line {$line}: " . implode(' ', $problems);
    }
    throw new InvalidArgumentException(implode(' ', $messages));
};
