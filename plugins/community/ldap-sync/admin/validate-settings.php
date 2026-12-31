<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/LdapSync.php';

return static function (array $settings): void {
    $host = trim((string) ($settings['host'] ?? ''));
    if ($host !== '') {
        LdapSync::validateTarget($settings, null, false);
    }

    $interval = trim((string) ($settings['interval_minutes'] ?? '60'));
    if ($interval !== '' && (!ctype_digit($interval) || (int) $interval < 5 || (int) $interval > 10080)) {
        throw new InvalidArgumentException('Sync interval must be between 5 and 10080 minutes.');
    }

    LdapSync::idAttribute($settings);

    $dn = trim((string) ($settings['bind_dn'] ?? ''));
    $pass = (string) ($settings['bind_password'] ?? '');
    if ($dn !== '' && $pass === '') {
        throw new InvalidArgumentException('Enter a bind password when Bind DN is specified.');
    }

    if (!empty($settings['second_directory'])) {
        if (trim((string) ($settings['host_2'] ?? '')) === '') {
            throw new InvalidArgumentException('Enter the server of the second directory, or turn the second directory off.');
        }
        $second = LdapSync::directories($settings)[1];
        try {
            LdapSync::validateTarget($second, null, false);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Second directory: ' . $e->getMessage(), 0, $e);
        }
        if (trim((string) $second['bind_dn']) !== '' && (string) $second['bind_password'] === '') {
            throw new InvalidArgumentException('Second directory: enter a bind password when Bind DN is specified.');
        }
    }
};
