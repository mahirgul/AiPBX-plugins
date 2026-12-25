<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WpiProvisioning.php';

return static function (string $path, array $settings): void {
    if ($path !== 'wpi' || !isHttpsRequest()) {
        http_response_code(404);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        return;
    }

    $gateway = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (!UnifyWpiProvisioning::allowsGateway($gateway, (string) ($settings['gateway_ips'] ?? ''))) {
        http_response_code(404);
        return;
    }
    ApiRequestContext::rateLimitClient('unify-gateway:' . $gateway, 120, false);
    $device = trim((string) ($_SERVER['HTTP_X_AIPBX_UNIFY_DEVICE_IP'] ?? ''));
    if ($device !== '') {
        ApiRequestContext::rateLimitClient('unify-device:' . $device, 20, false);
    }
    $provisionedExtension = null;
    $body = (string) file_get_contents('php://input', false, null, 0, UnifyWpiProvisioning::MAX_BODY + 1);
    [$status, $xml] = UnifyWpiProvisioning::handle(
        $settings,
        (string) ($_SERVER['HTTP_X_AIPBX_UNIFY_KEY'] ?? ''),
        $device,
        $body,
        static function (string $extension) use (&$provisionedExtension): ?string {
            // A phone gets its own device credential. Portal accounts and shared extensions stay outside this pilot.
            $stmt = getDB()->prepare("SELECT u.sip_password, u.is_device, u.is_active, u.extension_type, u.sip_auth_digest,
                                             (SELECT data FROM sip WHERE id = u.extension AND keyword = 'secret' ORDER BY flags DESC LIMIT 1) AS sip_secret
                                      FROM sys_users u WHERE u.extension = ? LIMIT 2");
            $stmt->execute([$extension]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $phone = $rows[0] ?? [];
            if (count($rows) !== 1 || !$phone['is_device'] || !$phone['is_active']
                || $phone['extension_type'] !== 'sip' || !$phone['sip_auth_digest']) {
                return null;
            }
            $provisionedExtension = $extension;
            $sipSecret = isset($phone['sip_secret']) ? (string) $phone['sip_secret'] : '';
            return $sipSecret !== '' ? $sipSecret : (string) ($phone['sip_password'] ?? '');
        },
        static function (string $mac, string $category, array $metadata): void {
            try {
                PluginManager::kvSet('unify-provisioning', $category === 'configuration_sent' ? 'device_success' : 'device_error',
                    $mac, ['category' => $category, 'at' => time()] + $metadata);
            } catch (Throwable $error) {
                // A statistics write must never interrupt the phone response.
            }
        }
    );
    if ($status === 200 && $provisionedExtension !== null && $xml !== '') {
        writeAuditLog('plugins', 'phone_provision', $provisionedExtension, 'Unify SIP provisioning via ' . $gateway, 'provision');
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($xml !== '') {
        header('Content-Type: text/xml; charset=UTF-8');
        header('Content-Length: ' . strlen($xml));
        echo $xml;
    }
};
