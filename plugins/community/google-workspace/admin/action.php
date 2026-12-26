<?php
/**
 * Handles connection tests, previews, approvals, manual syncs, and managed DND release.
 */
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceClient.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceContacts.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceCalendar.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['google_workspace_action'])) {
        return [];
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }

    $langCode = function_exists('getCurrentLang') ? (string) getCurrentLang() : 'en';
    $dict = (require dirname(__DIR__) . '/lib/i18n.php')($langCode);
    $L = static fn (string $k, string $fallback = ''): string => (string) ($dict[$k] ?? ($fallback !== '' ? $fallback : $k));

    $action = (string) $_POST['google_workspace_action'];

    if ($action === 'test_contacts') {
        try {
            $found = GoogleWorkspaceContacts::fetch($settings, 500, true);
            $first = array_slice(array_column($found, 'display_name'), 0, 5);
            $countLabel = (count($found) >= 500 ? '>= ' : '') . count($found);
            $sample = $first !== [] ? ' (' . implode(', ', $first) . ')' : '';
            return ['message' => sprintf($L('msg.test_contacts_ok', 'Connected. %s contact(s) with a phone number found%s.'), $countLabel, $sample)];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    if ($action === 'preview_contacts') {
        PluginManager::kvSet($slug, 'state', 'contacts_run_now', ['preview' => true]);
        return ['message' => $L('msg.preview_queued', 'Contact preview queued. Reload this page in a few seconds to review changes.')];
    }

    if ($action === 'approve_contacts') {
        $last = PluginManager::kvGet($slug, 'state', 'contacts_last_run')['value'] ?? [];
        $approval = $_POST['approval'] ?? '';
        $expires = (int) ($last['at'] ?? 0) + GoogleWorkspaceContacts::APPROVAL_SECONDS;
        if (empty($last['preview']) || !is_string($approval) || !is_string($last['approval'] ?? null)
            || $expires <= time() || !hash_equals($last['approval'], $approval)) {
            return ['error' => $L('msg.preview_expired', 'This preview has changed or expired. Request a new preview before applying.')];
        }
        PluginManager::kvSet($slug, 'state', 'contacts_run_now', ['approval' => $approval, 'expires' => $expires]);
        return ['message' => $L('msg.approve_queued', 'Approved contact sync queued. Reload this page in a few seconds to see the result.')];
    }

    if ($action === 'sync_contacts') {
        PluginManager::kvSet($slug, 'state', 'contacts_run_now', true);
        return ['message' => $L('msg.contacts_sync_queued', 'Google Contacts sync queued. Reload this page in a few seconds to see the result.')];
    }

    if ($action === 'test_calendar') {
        try {
            $now = time();
            $filter = GoogleWorkspaceCalendar::parseFilterEmails((string) ($settings['calendar_filter_emails'] ?? ''));
            $users = GoogleWorkspaceCalendar::eligibleUsers(getDB(), $filter);
            if ($users === []) {
                return ['message' => $L('msg.calendar_no_users', 'No active AiPBX users matched the email filter (users need both an extension and an email address).')];
            }
            $sampleUsers = array_slice($users, 0, GoogleWorkspaceClient::FREEBUSY_BATCH_SIZE);
            $emails = array_values(array_unique(array_column($sampleUsers, 'email')));
            $calendars = GoogleWorkspaceCalendar::fetchBusy($settings, $emails, $now);
            $ignoreAllDay = (string) ($settings['calendar_ignore_all_day'] ?? '1') === '1';
            $busy = 0;
            $errors = 0;
            foreach ($sampleUsers as $u) {
                $cal = $calendars[$u['email']] ?? null;
                if ($cal === null || !empty($cal['errors'])) {
                    $errors++;
                } elseif (GoogleWorkspaceCalendar::isBusyAt($cal['busy'], $now, $ignoreAllDay)) {
                    $busy++;
                }
            }
            return ['message' => sprintf(
                $L('msg.test_calendar_ok', 'Calendar FreeBusy connected. Checked %d user(s): %d busy now, %d unreadable calendar(s). No DND states were changed.'),
                count($sampleUsers),
                $busy,
                $errors
            )];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    if ($action === 'sync_calendar') {
        PluginManager::kvSet($slug, 'state', 'calendar_run_now', true);
        return ['message' => $L('msg.calendar_sync_queued', 'Calendar DND check queued. Reload this page in a few seconds to see the result.')];
    }

    if ($action === 'release_dnd') {
        try {
            $managedRaw = PluginManager::kvGet($slug, 'state', 'calendar_managed_dnd')['value'] ?? [];
            $managed = is_array($managedRaw) ? $managedRaw : [];
            $rel = GoogleWorkspaceCalendar::releaseAll(getDB(), $managed);
            PluginManager::kvSet($slug, 'state', 'calendar_managed_dnd', $rel['managed']);
            if ($rel['changed']) {
                try {
                    GoogleWorkspaceCalendar::applyDialplanSync();
                } catch (Throwable $e) {
                    // Non-fatal.
                }
            }
            return ['message' => sprintf($L('msg.release_dnd_ok', 'Released calendar-managed DND for %d user(s).'), $rel['released'])];
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    return ['error' => $L('msg.unknown_action', 'Unknown action.')];
};
