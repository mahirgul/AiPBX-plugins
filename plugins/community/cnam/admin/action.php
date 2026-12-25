<?php

declare(strict_types=1);

/**
 * Handles admin form submissions on /plugins/cnam.
 */
require_once dirname(__DIR__) . '/lib/Cnam.php';

return static function (string $slug, array $settings): array {
    $action = (string) ($_POST['cnam_action'] ?? '');
    if ($action === '' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return [];
    }
    if (!verifyCSRFToken((string) ($_POST['csrf_token'] ?? ''))) {
        return ['error' => t('common.invalid_csrf', 'Invalid CSRF token')];
    }

    $db = getDB();

    try {
        switch ($action) {
            case 'clear_cache':
                if (function_exists('hasModulePermission') && !hasModulePermission('plugins', 'delete')) {
                    return ['error' => t('auth.forbidden', 'Permission denied')];
                }
                $count = Cnam::clearAllCache($db);
                if (function_exists('writeAuditLog')) {
                    writeAuditLog('plugins', 'cnam_cache', 0, "Cleared {$count} CNAM cache entries", 'delete', $_SESSION['user_id'] ?? null);
                }
                return ['message' => sprintf(t('cnam.cache_cleared', 'Cache cleared (%d entries removed).'), $count)];

            case 'purge_expired':
                if (function_exists('hasModulePermission') && !hasModulePermission('plugins', 'delete')) {
                    return ['error' => t('auth.forbidden', 'Permission denied')];
                }
                $count = Cnam::purgeExpired($db);
                if (function_exists('writeAuditLog')) {
                    writeAuditLog('plugins', 'cnam_cache', 0, "Purged {$count} expired CNAM cache entries", 'delete', $_SESSION['user_id'] ?? null);
                }
                return ['message' => sprintf(t('cnam.expired_purged', 'Expired cache entries purged (%d removed).'), $count)];

            case 'test_lookup':
                if (function_exists('hasModulePermission') && !hasModulePermission('plugins', 'edit')) {
                    return ['error' => t('auth.forbidden', 'Permission denied')];
                }
                $testNumber = trim((string) ($_POST['test_number'] ?? ''));
                if ($testNumber === '') {
                    return ['error' => t('cnam.err_number_empty', 'Please enter a phone number to test.')];
                }
                $res = Cnam::resolve($db, $settings, $testNumber);
                if ($res['name'] !== null) {
                    return [
                        'message' => sprintf(
                            t('cnam.lookup_success', 'Lookup result for "%s": "%s" (source: %s, latency: %d ms)'),
                            $testNumber,
                            $res['name'],
                            $res['source'],
                            $res['latency_ms']
                        ),
                    ];
                }
                $error = match ($res['status']) {
                    'provider_error' => t('cnam.lookup_provider_error', 'The CNAM provider timed out or returned an error.'),
                    'provider_cooldown' => t('cnam.lookup_provider_cooldown', 'Provider lookup is paused briefly after repeated failures.'),
                    'not_configured' => t('cnam.lookup_not_configured', 'Configure a CNAM provider before testing an external lookup.'),
                    'invalid_number' => t('cnam.lookup_invalid_number', 'Enter a valid phone number.'),
                    default => null,
                };
                if ($error !== null) {
                    return ['error' => $error];
                }
                return [
                    'message' => sprintf(
                        t('cnam.lookup_empty', 'No caller name found for "%s" (source: %s, latency: %d ms).'),
                        $testNumber,
                        $res['source'],
                        $res['latency_ms']
                    ),
                ];
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }

    return [];
};
