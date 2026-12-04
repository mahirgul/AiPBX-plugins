<?php

declare(strict_types=1);

require_once __DIR__ . '/Provider.php';
require_once __DIR__ . '/providers/Bulkvs.php';
require_once __DIR__ . '/providers/Opencnam.php';
require_once __DIR__ . '/providers/Telnyx.php';
require_once __DIR__ . '/providers/Twilio.php';
require_once __DIR__ . '/providers/Vonage.php';
require_once __DIR__ . '/providers/Signalwire.php';
require_once __DIR__ . '/providers/Numverify.php';
require_once __DIR__ . '/providers/Abstractapi.php';
require_once __DIR__ . '/providers/Openapi.php';
require_once __DIR__ . '/providers/Custom.php';

final class Cnam
{
    private const NO_NAME_TTL_SECONDS = 300;
    private const FAILURE_WINDOW_SECONDS = 30;
    private const FAILURE_THRESHOLD = 3;

    /**
     * Instantiates provider by id.
     *
     * @param array<string, mixed> $settings
     */
    public static function provider(string $id, array $settings): ?CnamProvider
    {
        return match ($id) {
            'bulkvs'      => new CnamBulkvs($settings),
            'opencnam'    => new CnamOpencnam($settings),
            'telnyx'      => new CnamTelnyx($settings),
            'twilio'      => new CnamTwilio($settings),
            'vonage'      => new CnamVonage($settings),
            'signalwire'  => new CnamSignalwire($settings),
            'numverify'   => new CnamNumverify($settings),
            'abstractapi' => new CnamAbstractapi($settings),
            'openapi'     => new CnamOpenapi($settings),
            'custom'      => new CnamCustom($settings),
            default       => null,
        };
    }

    /**
     * Checks local PBX extensions, phonebook, or SMS contacts for this number.
     */
    public static function lookupLocal(PDO $db, string $number, string $countryCode = ''): ?string
    {
        $digits = CnamProvider::digits($number);
        if ($digits === '') {
            return null;
        }

        $international = CnamProvider::e164($number, $countryCode);

        // 1. Extensions table
        try {
            $stmt = $db->prepare(
                'SELECT full_name FROM sys_users
                 WHERE is_active = 1 AND (extension = ? OR cid_external IN (?, ?, ?))
                 LIMIT 1'
            );
            $stmt->execute([$digits, $digits, $international, CnamProvider::digits($international)]);
            $name = $stmt->fetchColumn();
            if (is_string($name) && trim($name) !== '') {
                $name = CnamProvider::sanitizeName($name);
                if ($name !== null) {
                    return $name;
                }
            }
        } catch (\Throwable $ignore) {
        }

        // 2. Shared phonebook. Read the number index without rebuilding it on the call path.
        try {
            if (is_callable([PhonebookService::class, 'matchKey'])) {
                $stmt = $db->prepare(
                    "SELECT c.display_name FROM phonebook_numbers n JOIN phonebook_contacts c ON c.id = n.contact_id
                     WHERE n.match_key IN (?, ?) ORDER BY c.source = 'manual' DESC, c.id LIMIT 1"
                );
                $stmt->execute([PhonebookService::matchKey($number), PhonebookService::matchKey($international)]);
                $name = $stmt->fetchColumn();
                $name = CnamProvider::sanitizeName(is_string($name) ? $name : null);
                if ($name !== null) {
                    return $name;
                }
            }
        } catch (Throwable $ignore) {
        }

        // 3. SMS contacts table (if SMS plugin is installed)
        try {
            $stmt = $db->prepare('SELECT name FROM plg_sms_contacts WHERE phone = ? LIMIT 1');
            $stmt->execute([$international]);
            $name = $stmt->fetchColumn();
            if (is_string($name) && trim($name) !== '') {
                return CnamProvider::sanitizeName($name);
            }
        } catch (\Throwable $ignore) {
        }

        return null;
    }

    /**
     * Retrieves valid cached name from `plg_cnam_cache`.
     */
    private static function getCache(PDO $db, string $number, string $provider): ?string
    {
        try {
            $stmt = $db->prepare(
                "SELECT caller_name FROM plg_cnam_cache
                 WHERE caller_number = ? AND expires_at > NOW() AND (caller_name <> '' OR source = ?)
                 LIMIT 1"
            );
            $stmt->execute([$number, $provider]);
            $name = $stmt->fetchColumn();
            if (is_string($name)) {
                // Increment lookups count for cache stats
                $db->prepare('UPDATE plg_cnam_cache SET lookups_count = lookups_count + 1 WHERE caller_number = ?')
                   ->execute([$number]);
                return $name;
            }
        } catch (\Throwable $ignore) {
        }
        return null;
    }

    /**
     * Stores or updates cache record in `plg_cnam_cache`.
     */
    private static function setCache(PDO $db, string $number, string $name, string $source, int $ttlSeconds): void
    {
        try {
            $stmt = $db->prepare(
                'INSERT INTO plg_cnam_cache (caller_number, caller_name, source, lookups_count, created_at, expires_at)
                 VALUES (?, ?, ?, 1, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
                 ON DUPLICATE KEY UPDATE
                    caller_name = VALUES(caller_name),
                    source = VALUES(source),
                    lookups_count = lookups_count + 1,
                    expires_at = VALUES(expires_at)'
            );
            $stmt->execute([$number, $name, $source, $ttlSeconds]);
        } catch (\Throwable $ignore) {
        }
    }

    /**
     * Purges expired cache entries.
     */
    public static function purgeExpired(PDO $db): int
    {
        try {
            $stmt = $db->query('DELETE FROM plg_cnam_cache WHERE expires_at <= NOW()');
            return $stmt ? $stmt->rowCount() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Clears all cache entries.
     */
    public static function clearAllCache(PDO $db): int
    {
        try {
            $stmt = $db->query('DELETE FROM plg_cnam_cache');
            return $stmt ? $stmt->rowCount() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Returns cache usage metrics.
     *
     * @return array{total: int, active: int, total_hits: int}
     */
    public static function getStats(PDO $db): array
    {
        $stats = ['total' => 0, 'active' => 0, 'total_hits' => 0];
        try {
            $row = $db->query(
                'SELECT COUNT(*) AS total,
                        SUM(CASE WHEN expires_at > NOW() THEN 1 ELSE 0 END) AS active,
                        SUM(lookups_count) AS total_hits
                 FROM plg_cnam_cache'
            )->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $stats['total'] = (int) ($row['total'] ?? 0);
                $stats['active'] = (int) ($row['active'] ?? 0);
                $stats['total_hits'] = (int) ($row['total_hits'] ?? 0);
            }
        } catch (\Throwable $ignore) {
        }
        return $stats;
    }

    /** @return array{last_failure: string, cooling_down: bool}|null */
    private static function providerHealth(PDO $db, string $provider): ?array
    {
        try {
            $stmt = $db->prepare('SELECT last_failure, blocked_until > NOW(6) AS cooling_down FROM plg_cnam_provider_health WHERE provider = ?');
            $stmt->execute([$provider]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? ['last_failure' => $row['last_failure'], 'cooling_down' => (bool) $row['cooling_down']] : null;
        } catch (Throwable $ignore) {
            return null;
        }
    }

    private static function recordProviderFailure(PDO $db, string $provider): void
    {
        try {
            $window = self::FAILURE_WINDOW_SECONDS;
            $threshold = self::FAILURE_THRESHOLD;
            $db->prepare(
                "INSERT INTO plg_cnam_provider_health (provider, failures, last_failure) VALUES (?, 1, NOW(6))
                 ON DUPLICATE KEY UPDATE
                    blocked_until = CASE
                        WHEN blocked_until > NOW(6) THEN blocked_until
                        WHEN last_failure > NOW(6) - INTERVAL {$window} SECOND AND failures + 1 >= {$threshold}
                            THEN NOW(6) + INTERVAL {$window} SECOND
                        ELSE NULL
                    END,
                    failures = IF(last_failure > NOW(6) - INTERVAL {$window} SECOND, LEAST(failures + 1, {$threshold}), 1),
                    last_failure = NOW(6)"
            )->execute([$provider]);
        } catch (Throwable $ignore) {
        }
    }

    private static function clearProviderFailure(PDO $db, string $provider, string $lastFailure): void
    {
        try {
            $db->prepare('DELETE FROM plg_cnam_provider_health WHERE provider = ? AND last_failure = ?')
                ->execute([$provider, $lastFailure]);
        } catch (Throwable $ignore) {
        }
    }

    /**
     * Full CNAM resolution pipeline: Local -> Cache -> Provider.
     *
     * @param array<string, mixed> $settings
     * @return array{name: ?string, source: string, status: string, latency_ms: int}
     */
    public static function resolve(PDO $db, array $settings, string $rawNumber): array
    {
        $start = hrtime(true);
        $result = static fn(?string $name, string $source, string $status): array => [
            'name' => $name, 'source' => $source, 'status' => $status,
            'latency_ms' => (int) ((hrtime(true) - $start) / 1e6),
        ];
        $number = trim($rawNumber);
        if (!preg_match('/^\+?[0-9]{3,17}$/D', $number)) {
            return $result(null, 'none', 'invalid_number');
        }
        $countryCode = trim((string) ($settings['default_country_code'] ?? ''));
        $international = CnamProvider::e164($number, $countryCode);
        $providerId = (string) ($settings['provider'] ?? 'bulkvs');
        if (!empty($settings['check_phonebook']) || $providerId === 'phonebook_only') {
            $localName = self::lookupLocal($db, $number, $countryCode);
            if ($localName !== null) {
                return $result($localName, 'phonebook', 'found');
            }
        }
        if ($providerId === 'phonebook_only') {
            return $result(null, $providerId, 'not_found');
        }

        if (!preg_match('/^\+[0-9]{3,15}$/D', $international)) {
            return $result(null, 'none', 'invalid_number');
        }

        $cacheDays = (int) ($settings['cache_days'] ?? 30);
        if ($cacheDays > 0) {
            $cached = self::getCache($db, $international, $providerId);
            if ($cached !== null) {
                return $result($cached === '' ? null : $cached, 'cache', $cached === '' ? 'not_found' : 'found');
            }
        }

        $provider = self::provider($providerId, $settings);
        if ($provider === null || !$provider->configured()) {
            return $result(null, $providerId, 'not_configured');
        }
        $health = self::providerHealth($db, $providerId);
        if ($health !== null && $health['cooling_down']) {
            return $result(null, $providerId, 'provider_cooldown');
        }

        $lookup = $provider->lookupResult($providerId === 'custom' ? $number : $international);
        if ($lookup['status'] === 'provider_error') {
            self::recordProviderFailure($db, $providerId);
            return $result(null, $providerId, $lookup['status']);
        }
        if ($health !== null) {
            self::clearProviderFailure($db, $providerId, $health['last_failure']);
        }
        if ($cacheDays > 0) {
            $ttl = $lookup['name'] === null ? self::NO_NAME_TTL_SECONDS : min(365, $cacheDays) * 86400;
            self::setCache($db, $international, $lookup['name'] ?? '', $providerId, $ttl);
        }
        return $result($lookup['name'], $providerId, $lookup['status']);
    }
}
