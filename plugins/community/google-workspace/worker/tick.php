<?php
/**
 * Scheduled & on-demand Google Workspace worker:
 *  1) Contacts sync -> phonebook_contacts (source "google-workspace")
 *  2) Calendar FreeBusy -> safe managed DND on sys_users.dnd_enabled
 */
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceClient.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceContacts.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceCalendar.php';

return static function (string $slug, array $settings): void {
    $configured = GoogleWorkspaceClient::isConfigured($settings);
    $contactsRequest = PluginManager::kvGet($slug, 'state', 'contacts_run_now')['value'] ?? null;
    $calendarRequest = PluginManager::kvGet($slug, 'state', 'calendar_run_now')['value'] ?? null;
    $contactsEnabled = (string) ($settings['contacts_enabled'] ?? '0') === '1';
    $calendarEnabled = (string) ($settings['calendar_dnd_enabled'] ?? '0') === '1';
    $managedRaw = PluginManager::kvGet($slug, 'state', 'calendar_managed_dnd')['value'] ?? [];
    $managed = is_array($managedRaw) ? $managedRaw : [];

    $wantContacts = $configured && ($contactsRequest !== null || $contactsEnabled);
    $wantCalendar = ($configured && ($calendarRequest !== null || $calendarEnabled))
        || (!$calendarEnabled && $managed !== []);

    if (!$wantContacts && !$wantCalendar) {
        return;
    }

    $db = getDB();
    $lock = "SHA2(CONCAT(DATABASE(), ':aipbx:google-workspace'), 256)";
    if ((int) $db->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        return;
    }
    try {
        // --- 1. Google Contacts Sync ---
        if ($wantContacts) {
            $every = max(5, (int) ($settings['contacts_interval_minutes'] ?? 60)) * 60;
            $last = PluginManager::kvGet($slug, 'state', 'contacts_last_run')['value'] ?? [];
            if ($contactsRequest !== null || time() - (int) ($last['at'] ?? 0) >= $every) {
                PluginManager::kvDelete($slug, 'state', 'contacts_run_now');
                try {
                    $previousSource = PluginManager::kvGet($slug, 'state', 'source_fingerprint')['value'] ?? null;
                    $currentSource = GoogleWorkspaceContacts::sourceFingerprint($settings);
                    $incoming = GoogleWorkspaceContacts::fetch($settings);
                    if ($currentSource !== GoogleWorkspaceContacts::sourceFingerprint(PluginManager::getAllSettings($slug))) {
                        throw new RuntimeException('Google Workspace settings changed during the contact read. Preview or sync again.');
                    }
                    $approval = is_array($contactsRequest) ? ($contactsRequest['approval'] ?? null) : null;
                    $expired = $approval !== null && (int) ($contactsRequest['expires'] ?? 0) <= time();
                    $result = GoogleWorkspaceContacts::reconcile(
                        $db,
                        $incoming,
                        $currentSource,
                        is_string($previousSource) ? $previousSource : null,
                        !$expired && is_string($approval) ? $approval : null,
                        !empty($contactsRequest['preview']) || $expired
                    );
                    if (isset($result['source_fingerprint'])) {
                        PluginManager::kvSet($slug, 'state', 'source_fingerprint', $result['source_fingerprint']);
                        unset($result['source_fingerprint']);
                    }
                    PluginManager::kvSet($slug, 'state', 'contacts_last_run', ['at' => time(), 'ok' => empty($result['preview'])] + $result);
                } catch (Throwable $e) {
                    PluginManager::kvSet($slug, 'state', 'contacts_last_run', [
                        'at'    => time(),
                        'ok'    => false,
                        'error' => mb_substr($e->getMessage(), 0, 300),
                    ]);
                }
            }
        }

        // --- 2. Google Calendar Auto-DND ---
        if ($wantCalendar) {
            if (!$calendarEnabled && $calendarRequest === null) {
                // Feature turned off while users were on calendar DND: release them safely.
                $rel = GoogleWorkspaceCalendar::releaseAll($db, $managed);
                PluginManager::kvSet($slug, 'state', 'calendar_managed_dnd', $rel['managed']);
                if ($rel['changed']) {
                    try {
                        GoogleWorkspaceCalendar::applyDialplanSync();
                    } catch (Throwable $e) {
                        // Dialplan reload failure is non-fatal; DB state is updated.
                    }
                }
                PluginManager::kvSet($slug, 'state', 'calendar_last_run', [
                    'at'       => time(),
                    'ok'       => true,
                    'checked'  => 0,
                    'busy_now' => 0,
                    'enabled'  => 0,
                    'disabled' => $rel['released'],
                ]);
            } else {
                $every = max(1, min(60, (int) ($settings['calendar_interval_minutes'] ?? 5))) * 60;
                $lastCal = PluginManager::kvGet($slug, 'state', 'calendar_last_run')['value'] ?? [];
                if ($calendarRequest !== null || time() - (int) ($lastCal['at'] ?? 0) >= $every) {
                    PluginManager::kvDelete($slug, 'state', 'calendar_run_now');
                    try {
                        $now = time();
                        $filter = GoogleWorkspaceCalendar::parseFilterEmails((string) ($settings['calendar_filter_emails'] ?? ''));
                        $users = GoogleWorkspaceCalendar::eligibleUsers($db, $filter);
                        $emails = array_values(array_unique(array_column($users, 'email')));
                        $calendars = $emails !== [] ? GoogleWorkspaceCalendar::fetchBusy($settings, $emails, $now) : [];
                        $ignoreAllDay = (string) ($settings['calendar_ignore_all_day'] ?? '1') === '1';

                        $res = GoogleWorkspaceCalendar::reconcile($db, $users, $calendars, $managed, $now, $ignoreAllDay);
                        PluginManager::kvSet($slug, 'state', 'calendar_managed_dnd', $res['managed']);
                        if ($res['changed']) {
                            try {
                                GoogleWorkspaceCalendar::applyDialplanSync();
                            } catch (Throwable $e) {
                                // Non-fatal; DB state is authoritative and next sync catches up.
                            }
                        }
                        PluginManager::kvSet($slug, 'state', 'calendar_last_run', [
                            'at'              => $now,
                            'ok'              => true,
                            'checked'         => $res['checked'],
                            'busy_now'        => $res['busy_now'],
                            'enabled'         => $res['enabled'],
                            'disabled'        => $res['disabled'],
                            'calendar_errors' => $res['calendar_errors'],
                        ]);
                    } catch (Throwable $e) {
                        PluginManager::kvSet($slug, 'state', 'calendar_last_run', [
                            'at'    => time(),
                            'ok'    => false,
                            'error' => mb_substr($e->getMessage(), 0, 300),
                        ]);
                    }
                }
            }
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)");
    }
};
