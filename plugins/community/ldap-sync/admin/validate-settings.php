<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/LdapSync.php';

return static function (string $slug, array $settings): ?string {
    $host = trim((string) ($settings['host'] ?? ''));
    if ($host !== '') {
        try {
            LdapSync::validateTarget($settings, null, false);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    $interval = trim((string) ($settings['interval_minutes'] ?? '60'));
    if ($interval !== '' && (!ctype_digit($interval) || (int) $interval < 5 || (int) $interval > 10080)) {
        return 'Sync interval must be between 5 and 10080 minutes.';
    }

    try {
        LdapSync::idAttribute($settings);
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    $dn = trim((string) ($settings['bind_dn'] ?? ''));
    $pass = (string) ($settings['bind_password'] ?? '');
    if ($dn !== '' && $pass === '') {
        return 'Enter a bind password when Bind DN is specified.';
    }

    return null;
};
