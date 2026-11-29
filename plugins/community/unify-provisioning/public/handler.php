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

    $body = (string) file_get_contents('php://input', false, null, 0, UnifyWpiProvisioning::MAX_BODY + 1);
    [$status, $xml] = UnifyWpiProvisioning::handle(
        $settings,
        (string) ($_SERVER['HTTP_X_AIPBX_UNIFY_KEY'] ?? ''),
        (string) ($_SERVER['HTTP_X_AIPBX_UNIFY_DEVICE_IP'] ?? ''),
        $body,
        static function (string $extension): ?string {
            // A phone gets its own device credential. Portal accounts and shared extensions stay outside this pilot.
            $stmt = getDB()->prepare('SELECT sip_password, is_device, is_active, extension_type, sip_auth_digest
                                      FROM sys_users WHERE extension = ? LIMIT 2');
            $stmt->execute([$extension]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $phone = $rows[0] ?? [];
            return count($rows) === 1 && $phone['is_device'] && $phone['is_active']
                && $phone['extension_type'] === 'sip' && $phone['sip_auth_digest']
                ? (string) $phone['sip_password']
                : null;
        }
    );
    http_response_code($status);
    if ($xml !== '') {
        header('Content-Type: text/xml; charset=UTF-8');
        header('Content-Length: ' . strlen($xml));
        echo $xml;
    }
};
