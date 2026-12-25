<?php

declare(strict_types=1);

final class UnifyWpiProvisioning
{
    public const MAX_BODY = 32768;
    private const NS = 'http://www.siemens.com/DLS';

    public static function allowsGateway(string $ip, string $allowed): bool
    {
        $ip = trim($ip);
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/iD', $ip, $mapped)) {
            $ip = $mapped[1];
        }
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        $bitsTotal = strlen($address) * 8;
        foreach (explode(',', $allowed) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (!str_contains($entry, '/')) {
                if (@inet_pton($entry) === $address) {
                    return true;
                }
                continue;
            }
            $parts = explode('/', $entry, 3);
            if (count($parts) !== 2 || !ctype_digit($parts[1])) {
                continue;
            }
            $net = @inet_pton(trim($parts[0]));
            $prefix = (int) $parts[1];
            if ($net === false || strlen($net) !== strlen($address) || $prefix < 1 || $prefix > $bitsTotal) {
                continue;
            }
            $fullBytes = intdiv($prefix, 8);
            $remBits = $prefix % 8;
            if (substr($address, 0, $fullBytes) !== substr($net, 0, $fullBytes)) {
                continue;
            }
            if ($remBits === 0 || (((ord($address[$fullBytes]) ^ ord($net[$fullBytes])) & ((0xFF << (8 - $remBits)) & 0xFF)) === 0)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0: int, 1: string} HTTP status and optional WPI response */
    public static function handle(array $settings, string $key, string $ip, string $body, callable $password, ?callable $observe = null): array
    {
        $expected = strtolower(trim((string) ($settings['gateway_key'] ?? '')));
        if (!preg_match('/\A[0-9a-f]{64}\z/', $expected) || !hash_equals($expected, strtolower($key))) {
            return [404, ''];
        }
        $device = self::enrollment((string) ($settings['devices'] ?? ''))['devices'][$ip] ?? null;
        if ($device === null) {
            return [404, ''];
        }
        $report = static function (string $category, array $metadata = []) use ($observe, $device): void {
            if ($observe !== null) {
                $observe($device['mac'], $category, $metadata);
            }
        };
        if ($body === '' || strlen($body) > self::MAX_BODY) {
            $report('invalid_request');
            return [$body === '' ? 400 : 413, ''];
        }
        $request = self::readMessage($body);
        if ($request === null) {
            $report('invalid_request');
            return [400, ''];
        }
        if ($request['mac'] !== null && !hash_equals($device['mac'], $request['mac'])) {
            $report('mac_mismatch');
            return [404, ''];
        }

        if (!in_array($request['reason'], ['start-up', 'solicited'], true)) {
            return $request['reason'] === 'clean-up' ? [204, ''] : [200, self::reply($request['nonce'])];
        }
        if ($request['mac'] === null || !preg_match('/\A(?:OpenStage \d|OpenScape Desk Phone IP\b)/i', $request['model'])
            || !preg_match('/\bSIP\b/i', $request['firmware']) || preg_match('/\bHFA\b/i', $request['firmware'])) {
            $report('unsupported_device');
            return [404, ''];
        }

        $items = self::sipItems($settings, $device['extension']);
        if ($items === null) {
            $report('invalid_registrar');
            return [503, ''];
        }
        if ($request['max_items'] >= 0 && $request['max_items'] < count($items) + 1) {
            $report('phone_item_limit');
            // These related registrar and authentication items must go in one message.
            return [200, self::reply($request['nonce'])];
        }
        $secret = $password($device['extension']);
        if (!is_string($secret) || $secret === '' || preg_match('/[^\x20-\x7E]/', $secret)) {
            $report('sip_identity_unavailable');
            return [404, ''];
        }
        $report('configuration_sent', [
            'model' => mb_substr($request['model'], 0, 60),
            'firmware' => mb_substr($request['firmware'], 0, 60),
        ]);
        return [200, self::reply($request['nonce'], $items + ['sip-pwd' => $secret])];
    }

    /** Returns valid, unambiguous devices and row-numbered errors. */
    public static function enrollment(string $source): array
    {
        $rows = $errors = [];
        $seen = ['ip' => [], 'mac' => [], 'extension' => []];
        foreach (preg_split('/\R/', $source) ?: [] as $offset => $line) {
            if (trim($line) === '') {
                continue;
            }
            $number = $offset + 1;
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) !== 3) {
                $errors[$number][] = 'Use MAC, reserved IPv4 address, extension.';
                continue;
            }
            [$mac, $ip, $extension] = $parts;
            $mac = self::mac($mac);
            if ($mac === null || !self::privateAddress($ip) || !preg_match('/\A[0-9]{3,6}\z/', $extension)) {
                $errors[$number][] = 'Expected a valid MAC, private IPv4 address and 3–6 digit extension.';
                continue;
            }
            $rows[$number] = ['ip' => $ip, 'mac' => $mac, 'extension' => $extension];
            foreach ($rows[$number] as $field => $value) {
                $seen[$field][$value][] = $number;
            }
        }
        foreach ($seen as $field => $values) {
            foreach ($values as $lines) {
                if (count($lines) > 1) {
                    foreach ($lines as $line) {
                        $errors[$line][] = "Duplicate {$field} on lines " . implode(', ', $lines) . '.';
                    }
                }
            }
        }
        $devices = [];
        foreach ($rows as $line => $device) {
            if (!isset($errors[$line])) {
                $devices[$device['ip']] = $device;
            }
        }
        ksort($errors);
        return ['devices' => $devices, 'errors' => $errors];
    }

    private static function privateAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && preg_match('/\A(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $ip) === 1;
    }

    private static function mac(string $value): ?string
    {
        if (!preg_match('/\A(?:[0-9a-f]{12}|[0-9a-f]{2}(?:[:-][0-9a-f]{2}){5})\z/i', $value)) {
            return null;
        }
        return strtolower(str_replace([':', '-'], '', $value));
    }

    private static function readMessage(string $body): ?array
    {
        if (str_contains($body, "\0") || !preg_match('//u', $body) || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $body)) {
            return null;
        }
        $doc = new DOMDocument();
        if (!$doc->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) {
            return null;
        }
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('w', self::NS);
        $messages = $xpath->query('/w:WorkpointMessage/w:Message');
        $reasons = $xpath->query('/w:WorkpointMessage/w:Message/w:ReasonForContact');
        if ($messages->length !== 1 || $reasons->length !== 1) {
            return null;
        }
        $message = $messages->item(0);
        $nonce = $message->getAttribute('nonce');
        $maxItems = $message->hasAttribute('maxItems') ? filter_var($message->getAttribute('maxItems'), FILTER_VALIDATE_INT) : -1;
        if (!preg_match('/\A[0-9a-f]{8,64}\z/i', $nonce) || $maxItems === false || $maxItems < -1
            || !in_array($message->getAttribute('fragment'), ['', 'final'], true)) {
            return null;
        }

        $items = [];
        foreach ($xpath->query('/w:WorkpointMessage/w:Message/w:ItemList/w:Item') as $item) {
            $name = $item->getAttribute('name');
            if (!in_array($name, ['mac-addr', 'device-type', 'software-type'], true)) {
                continue;
            }
            if (isset($items[$name])) {
                return null;
            }
            $items[$name] = trim($item->textContent);
        }
        $mac = isset($items['mac-addr']) ? self::mac($items['mac-addr']) : null;
        if (isset($items['mac-addr']) && $mac === null) {
            return null;
        }
        return [
            'nonce' => $nonce, 'max_items' => $maxItems, 'mac' => $mac,
            'reason' => trim($reasons->item(0)->textContent),
            'model' => $items['device-type'] ?? '', 'firmware' => $items['software-type'] ?? '',
        ];
    }

    private static function sipItems(array $settings, string $extension): ?array
    {
        $server = trim((string) ($settings['sip_server'] ?? ''));
        $port = filter_var($settings['sip_port'] ?? '5060', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $transport = ['udp' => '0', 'tcp' => '1', 'tls' => '2'][(string) ($settings['sip_transport'] ?? 'udp')] ?? null;
        if ($server === '' || strlen($server) > 64 || !filter_var($server, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $port === false || $transport === null) {
            return null;
        }
        return [
            'server-type' => '0',
            'reg-addr' => $server,
            'reg-port' => (string) $port,
            'registrar-addr' => $server,
            'registrar-port' => (string) $port,
            'sip-transport-user' => $transport,
            'register-by-name' => 'false',
            'e164' => $extension,
            'sip-user-id' => $extension,
        ];
    }

    private static function reply(string $nonce, array $items = []): string
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'DLSMessage', self::NS);
        $xml->startElement('Message');
        $xml->writeAttribute('nonce', $nonce);
        $xml->writeElement('Action', $items ? 'WriteItems' : 'CleanUp');
        if ($items) {
            $xml->startElement('ItemList');
            foreach ($items as $name => $value) {
                $xml->startElement('Item');
                $xml->writeAttribute('name', $name);
                $xml->text($value);
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endDocument();
        return $xml->outputMemory();
    }
}
