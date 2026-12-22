<?php
declare(strict_types=1);

/**
 * Who sees the /apps/ai-engineer page: administrators while the engineers are enabled.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $settings
 */
require_once dirname(__DIR__) . '/lib/AiEngineerActions.php';

return static function (array $user, array $settings): bool {
    if (($settings['enabled'] ?? '0') !== '1') {
        return false;
    }
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    return \AiEngineerActions::isAdmin();
};
