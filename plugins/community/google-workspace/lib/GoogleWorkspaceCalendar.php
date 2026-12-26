<?php

declare(strict_types=1);

require_once __DIR__ . '/GoogleWorkspaceClient.php';

/**
 * Synchronizes Google Calendar busy status with AiPBX Do Not Disturb (`sys_users.dnd_enabled`).
 *
 * Strictly manages ONLY the DND states that this plugin enabled itself:
 *  - If a user is in an active busy meeting and DND is currently off -> enables DND and records ownership.
 *  - If a user already had DND on manually -> never records ownership and never turns it off.
 *  - When the meeting ends (or the feature is disabled / released) -> clears DND only for plugin-owned entries.
 */
final class GoogleWorkspaceCalendar
{
    /** Events lasting at least 23 hours (covers 23h DST days) are treated as all-day blocks. */
    public const ALL_DAY_THRESHOLD_SECONDS = 82800;

    /**
     * Parses optional email allowlist (one per line or comma/semicolon-separated).
     *
     * @return array<string, true> lowercase email => true (empty means monitor all active users)
     */
    public static function parseFilterEmails(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) ?: [] as $part) {
            $email = strtolower(trim($part));
            if (GoogleWorkspaceClient::validEmail($email)) {
                $out[$email] = true;
            }
        }
        return $out;
    }

    /**
     * Determines whether a calendar's FreeBusy slots mean the user is busy right now.
     *
     * @param list<array{start: string, end: string}> $busySlots
     */
    public static function isBusyAt(array $busySlots, int $now, bool $ignoreAllDay = true): bool
    {
        foreach ($busySlots as $slot) {
            $startTs = strtotime((string) ($slot['start'] ?? ''));
            $endTs = strtotime((string) ($slot['end'] ?? ''));
            if ($startTs === false || $endTs === false || $endTs <= $startTs) {
                continue;
            }
            if ($ignoreAllDay && ($endTs - $startTs) >= self::ALL_DAY_THRESHOLD_SECONDS) {
                continue;
            }
            if ($startTs <= $now && $now < $endTs) {
                return true;
            }
        }
        return false;
    }

    /**
     * Loads active AiPBX users who have an extension and email address (optionally filtered).
     *
     * @param array<string, true> $filterEmails
     * @return list<array{id: int, extension: string, full_name: string, email: string, dnd_enabled: int}>
     */
    public static function eligibleUsers(PDO $db, array $filterEmails = []): array
    {
        $rows = $db->query(
            "SELECT id, extension, full_name, email, dnd_enabled
             FROM sys_users
             WHERE is_active = 1 AND extension IS NOT NULL AND extension <> '' AND email IS NOT NULL AND email <> ''"
        )->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $email = strtolower(trim((string) ($r['email'] ?? '')));
            if (!GoogleWorkspaceClient::validEmail($email)) {
                continue;
            }
            if ($filterEmails !== [] && !isset($filterEmails[$email])) {
                continue;
            }
            $out[] = [
                'id'          => (int) $r['id'],
                'extension'   => trim((string) ($r['extension'] ?? '')),
                'full_name'   => trim((string) ($r['full_name'] ?? '')),
                'email'       => $email,
                'dnd_enabled' => !empty($r['dnd_enabled']) ? 1 : 0,
            ];
        }
        return $out;
    }

    /**
     * Queries Google Calendar FreeBusy; delegates to the isolated systemd service when enabled.
     *
     * @param array<string, mixed> $cfg
     * @param list<string> $emails
     * @return array<string, array{busy: list<array{start: string, end: string}>, errors: list<string>}>
     */
    public static function fetchBusy(array $cfg, array $emails, ?int $now = null): array
    {
        $nowTs = $now ?? time();
        if (class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('google-workspace')
        ) {
            $res = PluginManager::callServiceHook('google-workspace', 'googleCheckBusy', [
                'config' => $cfg,
                'emails' => $emails,
                'now'    => $nowTs,
            ], 30000);
            if (empty($res['ok'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'Google Calendar FreeBusy check failed.'));
            }
            return is_array($res['calendars'] ?? null) ? $res['calendars'] : [];
        }
        return GoogleWorkspaceClient::fetchFreeBusyLocal($cfg, $emails, $nowTs);
    }

    /**
     * Reconciles live FreeBusy results against `sys_users.dnd_enabled` while preserving manual DND.
     *
     * @param list<array{id: int, extension: string, full_name: string, email: string, dnd_enabled: int}> $users
     * @param array<string, array{busy: list<array{start: string, end: string}>, errors: list<string>}> $calendars
     * @param array<string, array{ext: string, email: string, since: int}> $managed map of (string)userId => metadata
     * @return array{
     *   checked: int,
     *   busy_now: int,
     *   enabled: int,
     *   disabled: int,
     *   calendar_errors: int,
     *   changed: bool,
     *   managed: array<string, array{ext: string, email: string, since: int}>
     * }
     */
    public static function reconcile(
        PDO $db,
        array $users,
        array $calendars,
        array $managed,
        int $now,
        bool $ignoreAllDay = true
    ): array {
        $enabledCount = 0;
        $disabledCount = 0;
        $busyCount = 0;
        $calErrors = 0;
        $nextManaged = $managed;

        $updateStmt = $db->prepare('UPDATE sys_users SET dnd_enabled = ? WHERE id = ? AND COALESCE(dnd_enabled, 0) <> ?');
        $eligibleById = [];

        foreach ($users as $u) {
            $uid = $u['id'];
            $uidKey = (string) $uid;
            $eligibleById[$uidKey] = true;
            $cal = $calendars[$u['email']] ?? null;

            if ($cal === null || !empty($cal['errors'])) {
                $calErrors++;
                // Do not flip DND on a calendar read error (e.g. private/unshared calendar).
                continue;
            }

            $isBusy = self::isBusyAt($cal['busy'], $now, $ignoreAllDay);
            if ($isBusy) {
                $busyCount++;
                if ($u['dnd_enabled'] === 0) {
                    $updateStmt->execute([1, $uid, 1]);
                    if ($updateStmt->rowCount() > 0) {
                        $enabledCount++;
                        $nextManaged[$uidKey] = [
                            'ext'   => $u['extension'],
                            'email' => $u['email'],
                            'since' => $now,
                        ];
                    }
                }
            } elseif (isset($nextManaged[$uidKey])) {
                if ($u['dnd_enabled'] === 1) {
                    $updateStmt->execute([0, $uid, 0]);
                    if ($updateStmt->rowCount() > 0) {
                        $disabledCount++;
                    }
                }
                unset($nextManaged[$uidKey]);
            }
        }

        // Release any previously managed user who left the email filter or became inactive.
        foreach (array_keys($nextManaged) as $uidKey) {
            if (isset($eligibleById[$uidKey])) {
                continue;
            }
            $uid = (int) $uidKey;
            if ($uid > 0) {
                $updateStmt->execute([0, $uid, 0]);
                if ($updateStmt->rowCount() > 0) {
                    $disabledCount++;
                }
            }
            unset($nextManaged[$uidKey]);
        }

        return [
            'checked'         => count($users),
            'busy_now'        => $busyCount,
            'enabled'         => $enabledCount,
            'disabled'        => $disabledCount,
            'calendar_errors' => $calErrors,
            'changed'         => ($enabledCount + $disabledCount) > 0,
            'managed'         => $nextManaged,
        ];
    }

    /**
     * Releases every DND currently owned by this plugin (used when disabling Calendar DND or clicking Release).
     *
     * @param array<string, array{ext: string, email: string, since: int}> $managed
     * @return array{released: int, changed: bool, managed: array<string, array{ext: string, email: string, since: int}>}
     */
    public static function releaseAll(PDO $db, array $managed): array
    {
        if ($managed === []) {
            return ['released' => 0, 'changed' => false, 'managed' => []];
        }
        $updateStmt = $db->prepare('UPDATE sys_users SET dnd_enabled = 0 WHERE id = ? AND COALESCE(dnd_enabled, 0) = 1');
        $released = 0;
        foreach (array_keys($managed) as $uidKey) {
            $uid = (int) $uidKey;
            if ($uid > 0) {
                $updateStmt->execute([$uid]);
                if ($updateStmt->rowCount() > 0) {
                    $released++;
                }
            }
        }
        return ['released' => $released, 'changed' => $released > 0, 'managed' => []];
    }

    /**
     * Triggers Asterisk dialplan + BLF lamp refresh after one or more DND changes.
     */
    public static function applyDialplanSync(?Closure $syncCallback = null): bool
    {
        if ($syncCallback !== null) {
            return (bool) $syncCallback();
        }
        if (!function_exists('syncGeneralDialplan') && class_exists('PluginManager', false)) {
            $pmFile = (new ReflectionClass('PluginManager'))->getFileName();
            if (is_string($pmFile) && $pmFile !== '') {
                $syncFile = dirname($pmFile, 2) . '/asterisk_sync.php';
                if (is_file($syncFile)) {
                    require_once $syncFile;
                }
            }
        }
        if (function_exists('syncGeneralDialplan')) {
            return (bool) syncGeneralDialplan();
        }
        return false;
    }
}
