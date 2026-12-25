<?php

declare(strict_types=1);

return static function (array $settings): void {
    foreach (['visible_roles', 'control_roles', 'listen_roles'] as $key) {
        $raw = trim((string) ($settings[$key] ?? ''));
        if ($raw === '') {
            continue;
        }
        if (strlen($raw) > 255) {
            throw new InvalidArgumentException("Setting {$key} is too long.");
        }
        foreach (explode(',', $raw) as $role) {
            $role = trim($role);
            if ($role === '') {
                continue;
            }
            if (!preg_match('/^[a-z0-9_]{1,40}$/D', $role)) {
                throw new InvalidArgumentException("Invalid role key in {$key}: {$role}");
            }
        }
    }
    $refresh = filter_var($settings['refresh_seconds'] ?? '2', FILTER_VALIDATE_INT);
    if ($refresh === false || $refresh < 1 || $refresh > 30) {
        throw new InvalidArgumentException('Refresh interval must be between 1 and 30 seconds.');
    }
    $groups = (string) ($settings['groups'] ?? '');
    if (strlen($groups) > 8192) {
        throw new InvalidArgumentException('Extension groups configuration is too long.');
    }
};
