<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WpiProvisioning.php';

$key = str_repeat('a', 64);
$ip = '192.168.50.31';
$settings = [
    'gateway_key' => $key,
    'devices' => '02:00:00:00:00:31, 192.168.50.31, 42031',
    'sip_server' => 'sip.example.test',
    'sip_port' => '5061',
    'sip_transport' => 'tls',
];
$calls = 0;
$lookup = static function (string $extension) use (&$calls): ?string {
    $calls++;
    return $extension === '42031' ? 'mock&<secret>' : null;
};
$startup = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<WorkpointMessage xmlns="http://www.siemens.com/DLS">
    <Message nonce="0123456789ABCDEF" maxItems="-1" fragment="final">
        <ReasonForContact>start-up</ReasonForContact>
        <ItemList>
            <Item name="mac-addr">02:00:00:00:00:31</Item>
            <Item name="device-type">OpenStage 40</Item>
            <Item name="software-type">Siemens SIP</Item>
        </ItemList>
    </Message>
</WorkpointMessage>
XML;

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ' failed');
    }
}

[$status, $xml] = UnifyWpiProvisioning::handle($settings, $key, $ip, $startup, $lookup);
same(200, $status, 'startup');
$doc = new DOMDocument();
same(true, $doc->loadXML($xml, LIBXML_NONET), 'generated XML');
$xpath = new DOMXPath($doc);
$xpath->registerNamespace('w', 'http://www.siemens.com/DLS');
same('WriteItems', $xpath->evaluate('string(/w:DLSMessage/w:Message/w:Action)'), 'WPI action');
same('0123456789ABCDEF', $xpath->evaluate('string(/w:DLSMessage/w:Message/@nonce)'), 'nonce');
same('mock&<secret>', $xpath->evaluate('string(//w:Item[@name="sip-pwd"])'), 'XML credential escaping');
same('42031', $xpath->evaluate('string(//w:Item[@name="sip-user-id"])'), 'SIP username');
same('sip.example.test', $xpath->evaluate('string(//w:Item[@name="registrar-addr"])'), 'registrar');
same('5061', $xpath->evaluate('string(//w:Item[@name="registrar-port"])'), 'registrar port');
same('2', $xpath->evaluate('string(//w:Item[@name="sip-transport-user"])'), 'TLS transport');

$ack = '<WorkpointMessage xmlns="http://www.siemens.com/DLS"><Message nonce="0123456789ABCDEF">'
    . '<ReasonForContact action="WriteItems" status="accepted">reply-to</ReasonForContact>'
    . '</Message></WorkpointMessage>';
[$status, $xml] = UnifyWpiProvisioning::handle($settings, $key, $ip, $ack, $lookup);
same(200, $status, 'acknowledgment');
same(true, str_contains($xml, '<Action>CleanUp</Action>'), 'end exchange');
same(false, str_contains($xml, 'sip-pwd'), 'no credential in acknowledgment');

[$status, $xml] = UnifyWpiProvisioning::handle($settings, $key, $ip, str_replace('maxItems="-1"', 'maxItems="3"', $startup), $lookup);
same(200, $status, 'small handset response limit');
same(true, str_contains($xml, '<Action>CleanUp</Action>'), 'keep related items together');

$rejections = [
    [404, $settings, str_repeat('b', 64), $ip, $startup],
    [404, $settings, $key, '192.168.50.32', $startup],
    [404, $settings, $key, $ip, str_replace('00:31</Item>', '00:32</Item>', $startup)],
    [404, $settings, $key, $ip, str_replace('Siemens SIP', 'Siemens HFA', $startup)],
    [404, $settings, $key, $ip, str_replace('OpenStage 40', 'Other phone', $startup)],
    [404, array_replace($settings, ['devices' => $settings['devices'] . "\n" . $settings['devices']]), $key, $ip, $startup],
    [404, array_replace($settings, ['devices' => '02:00:00:00:00:31, 203.0.113.31, 42031']), $key, '203.0.113.31', $startup],
    [400, $settings, $key, $ip, '<!DOCTYPE WorkpointMessage [<!ENTITY x "bad">]>' . $startup],
    [400, $settings, $key, $ip, str_replace('http://www.siemens.com/DLS', 'https://example.test', $startup)],
    [400, $settings, $key, $ip, str_replace('fragment="final"', 'fragment="next"', $startup)],
    [400, $settings, $key, $ip, str_replace('0123456789ABCDEF', 'bad', $startup)],
    [413, $settings, $key, $ip, str_repeat(' ', UnifyWpiProvisioning::MAX_BODY + 1)],
    [503, array_replace($settings, ['sip_server' => 'sip.example.test/unexpected']), $key, $ip, $startup],
];
foreach ($rejections as $i => [$expected, $config, $header, $address, $request]) {
    same([$expected, ''], UnifyWpiProvisioning::handle($config, $header, $address, $request, $lookup), 'rejection ' . $i);
}
same(1, $calls, 'database callback is only reached by an eligible startup');
same([404, ''], UnifyWpiProvisioning::handle($settings, $key, $ip, $startup, static fn(): ?string => null), 'missing credential');
same(true, UnifyWpiProvisioning::allowsGateway('127.0.0.1', '::1, 127.0.0.1'), 'trusted gateway address');
same(false, UnifyWpiProvisioning::allowsGateway('192.168.50.31', '127.0.0.1, *'), 'gateway wildcard denied');
same(true, UnifyWpiProvisioning::allowsGateway('192.168.50.31', '192.168.50.0/24'), 'trusted IPv4 CIDR');
same(false, UnifyWpiProvisioning::allowsGateway('192.168.51.31', '192.168.50.0/24'), 'outside IPv4 CIDR');
same(true, UnifyWpiProvisioning::allowsGateway('fd00:10::5', 'fd00:10::/64'), 'trusted IPv6 CIDR');
same(false, UnifyWpiProvisioning::allowsGateway('fd00:11::5', 'fd00:10::/64'), 'outside IPv6 CIDR');
same(true, UnifyWpiProvisioning::allowsGateway('::ffff:192.168.50.31', '192.168.50.0/24'), 'IPv4-mapped IPv6 gateway matches IPv4 CIDR');
same(false, UnifyWpiProvisioning::allowsGateway('192.168.50.31', '0.0.0.0/0, 192.168.50.0/33, 192.168.50.0/bad'), '/0 and malformed CIDRs denied');

$validateSettings = require dirname(__DIR__) . '/admin/validate-settings.php';
$validateSettings($settings + ['gateway_ips' => '127.0.0.1, 192.168.50.0/24']);
foreach ([
    'bad key' => ['gateway_key' => 'short'],
    'broad cidr' => ['gateway_ips' => '10.0.0.0/4'],
    'bad port' => ['sip_port' => '70000'],
] as $case => $badCfg) {
    $threw = false;
    try {
        $validateSettings($badCfg + $settings);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    same(true, $threw, 'validate-settings rejects ' . $case);
}
$someInvalid = array_replace($settings, ['gateway_key' => strtoupper($key), 'devices' => $settings['devices'] . "\nbad entry"]);
[$status] = UnifyWpiProvisioning::handle($someInvalid, $key, $ip, $startup, $lookup);
same(200, $status, 'uppercase key and an unrelated invalid device row');

echo "Unify WPI protocol checks passed.\n";
