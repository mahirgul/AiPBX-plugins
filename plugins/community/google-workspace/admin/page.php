<?php
/**
 * Admin status & manual controls for Google Workspace (Contacts sync + Calendar Auto-DND).
 */
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceClient.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceContacts.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceCalendar.php';

$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$slug = (string) $plugin['slug'];
$langCode = (string) ($lang ?? (function_exists('getCurrentLang') ? getCurrentLang() : 'en'));
$dict = (require dirname(__DIR__) . '/lib/i18n.php')($langCode);
$L = static fn (string $k, string $fallback = ''): string => (string) ($dict[$k] ?? ($fallback !== '' ? $fallback : $k));

$contactsLast = PluginManager::kvGet($slug, 'state', 'contacts_last_run')['value'] ?? null;
$calendarLast = PluginManager::kvGet($slug, 'state', 'calendar_last_run')['value'] ?? null;
$managedRaw = PluginManager::kvGet($slug, 'state', 'calendar_managed_dnd')['value'] ?? [];
$managed = is_array($managedRaw) ? $managedRaw : [];

$contactCount = 0;
$eligibleCount = 0;
try {
    $db = getDB();
    $st = $db->prepare('SELECT COUNT(*) FROM phonebook_contacts WHERE source = ?');
    $st->execute([GoogleWorkspaceContacts::SOURCE]);
    $contactCount = (int) $st->fetchColumn();
    $filter = GoogleWorkspaceCalendar::parseFilterEmails((string) (($settings ?? [])['calendar_filter_emails'] ?? ''));
    $eligibleCount = count(GoogleWorkspaceCalendar::eligibleUsers($db, $filter));
} catch (Throwable $e) {
}

$pluginTabs = [
    'google-workspace-status' => ['label' => $L('page.tab_status', 'Sync & Status'), 'icon' => 'fa-sync-alt'],
];
?>
<section id="google-workspace-status" class="u-pt-16 u-mb-20">
    <!-- 1. Google Contacts Sync -->
    <div class="card u-p-16 u-mb-16">
        <div class="u-flex-between u-wrap u-gap-12 u-mb-14">
            <div class="u-d-inline-flex u-ai-center u-gap-8">
                <i class="fas fa-address-book u-primary" aria-hidden="true"></i>
                <span class="u-fw-700"><?= $h($L('page.contacts_heading', 'Google Contacts')) ?></span>
                <span class="u-muted">·</span>
                <span><strong><?= $contactCount ?></strong> <?= $h($L('page.contacts_synced_in', 'synced in')) ?> <a href="/phonebook"><?= $h($L('page.phonebook_link', 'phonebook')) ?></a></span>
                <?= uiHint($L('page.contacts_hint', 'Read-only sync from Google People API (Directory and/or My Contacts). Only contacts with a display name and at least one phone number are imported; other phonebook sources are untouched.')) ?>
            </div>
            <div class="u-flex-gap u-wrap">
                <?php foreach ([
                    'test_contacts'    => ['tip' => $L('page.btn_test_contacts', 'Test contacts connection'), 'icon' => 'fa-plug',     'class' => 'btn-secondary'],
                    'preview_contacts' => ['tip' => $L('page.btn_preview', 'Preview changes'),                'icon' => 'fa-eye',      'class' => 'btn-secondary'],
                    'sync_contacts'    => ['tip' => $L('page.btn_sync_now', 'Sync now'),                      'icon' => 'fa-sync-alt', 'class' => 'btn-primary'],
                ] as $act => $meta): ?>
                    <form method="post" action="/plugins/google-workspace#google-workspace-status" class="u-inline">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                        <input type="hidden" name="google_workspace_action" value="<?= $h($act) ?>">
                        <button type="submit" class="btn btn-icon btn-sm <?= $meta['class'] ?>" data-tip="<?= $h($meta['tip']) ?>" aria-label="<?= $h($meta['tip']) ?>">
                            <i class="fas <?= $meta['icon'] ?>" aria-hidden="true"></i>
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($contactsLast === null): ?>
            <div class="ui-callout-info">
                <i class="fas fa-info-circle u-primary" aria-hidden="true"></i>
                <?= $h($L('page.contacts_not_synced', 'Not synced yet. Configure Google Workspace credentials in Settings, test the connection, then sync.')) ?>
            </div>
        <?php elseif (!empty($contactsLast['preview'])): ?>
            <div class="alert alert-warning">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <div>
                    <div class="u-fw-700 u-mb-4"><?= $h(empty($contactsLast['requires_approval']) ? $L('page.preview_title', 'Preview') : $L('page.approval_title', 'Approval required')) ?></div>
                    <div class="u-mb-6">
                        <?= $h(sprintf(
                            $L('page.preview_counts', '%d to add, %d to update, %d to remove. No contacts were changed yet.'),
                            (int) ($contactsLast['insert'] ?? 0),
                            (int) ($contactsLast['update'] ?? 0),
                            (int) ($contactsLast['delete'] ?? 0)
                        )) ?>
                    </div>
                    <?php if (!empty($contactsLast['source_changed'])): ?>
                        <div class="u-mb-6"><?= $h($L('page.source_changed', 'Google Workspace credentials or contact scope changed since the previous sync.')) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($contactsLast['examples'])): ?>
                        <div class="u-mb-8 u-fs-12"><?= $h($L('page.delete_examples', 'Examples to remove:')) ?> <?= $h(implode(', ', $contactsLast['examples'])) ?></div>
                    <?php endif; ?>
                    <?php if ((int) ($contactsLast['at'] ?? 0) + GoogleWorkspaceContacts::APPROVAL_SECONDS > time()): ?>
                        <form method="post" action="/plugins/google-workspace#google-workspace-status" class="u-m-0">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                            <input type="hidden" name="google_workspace_action" value="approve_contacts">
                            <input type="hidden" name="approval" value="<?= $h($contactsLast['approval'] ?? '') ?>">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="fas fa-check" aria-hidden="true"></i> <?= $h($L('page.btn_apply', 'Apply')) ?>
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="u-muted u-fs-12"><?= $h($L('page.preview_expired', 'This preview expired. Request a new preview.')) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif (!empty($contactsLast['ok'])): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle" aria-hidden="true"></i>
                <div>
                    <span class="badge badge-success u-mr-6">OK</span>
                    <?= $h(sprintf(
                        $L('page.contacts_ok', 'Last sync %s: %d found, %d added, %d updated, %d removed.'),
                        date('Y-m-d H:i', (int) ($contactsLast['at'] ?? 0)),
                        (int) ($contactsLast['found'] ?? 0),
                        (int) ($contactsLast['insert'] ?? 0),
                        (int) ($contactsLast['update'] ?? 0),
                        (int) ($contactsLast['delete'] ?? 0)
                    )) ?>
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-danger">
                <i class="fas fa-times-circle" aria-hidden="true"></i>
                <div>
                    <span class="badge badge-danger u-mr-6"><?= $h($L('page.badge_error', 'Error')) ?></span>
                    <?= $h(date('Y-m-d H:i', (int) ($contactsLast['at'] ?? 0))) ?>: <?= $h($contactsLast['error'] ?? '') ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- 2. Google Calendar Auto-DND -->
    <div class="card u-p-16 u-mb-0">
        <div class="u-flex-between u-wrap u-gap-12 u-mb-14">
            <div class="u-d-inline-flex u-ai-center u-gap-8">
                <i class="fas fa-calendar-check u-primary" aria-hidden="true"></i>
                <span class="u-fw-700"><?= $h($L('page.calendar_heading', 'Google Calendar Auto-DND')) ?></span>
                <span class="u-muted">·</span>
                <span><?= $h(sprintf($L('page.calendar_counts', '%d monitored user(s), %d on calendar DND'), $eligibleCount, count($managed))) ?></span>
                <?= uiHint($L('page.calendar_hint', 'Checks Google Calendar FreeBusy for active AiPBX users by email. Enables DND during busy meetings and clears it when the meeting ends; manually enabled DND is never touched.')) ?>
            </div>
            <div class="u-flex-gap u-wrap">
                <?php
                $calButtons = [
                    'test_calendar' => ['tip' => $L('page.btn_test_calendar', 'Test calendar FreeBusy'), 'icon' => 'fa-plug',     'class' => 'btn-secondary'],
                    'sync_calendar' => ['tip' => $L('page.btn_check_now', 'Check calendars now'),        'icon' => 'fa-sync-alt', 'class' => 'btn-primary'],
                ];
                if ($managed !== []) {
                    $calButtons['release_dnd'] = ['tip' => $L('page.btn_release_dnd', 'Release all calendar DND'), 'icon' => 'fa-bell', 'class' => 'btn-warning'];
                }
                foreach ($calButtons as $act => $meta): ?>
                    <form method="post" action="/plugins/google-workspace#google-workspace-status" class="u-inline">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                        <input type="hidden" name="google_workspace_action" value="<?= $h($act) ?>">
                        <button type="submit" class="btn btn-icon btn-sm <?= $meta['class'] ?>" data-tip="<?= $h($meta['tip']) ?>" aria-label="<?= $h($meta['tip']) ?>">
                            <i class="fas <?= $meta['icon'] ?>" aria-hidden="true"></i>
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($calendarLast === null): ?>
            <div class="ui-callout-info">
                <i class="fas fa-info-circle u-primary" aria-hidden="true"></i>
                <?= $h($L('page.calendar_not_checked', 'Not checked yet. Enable Calendar Auto-DND in Settings or click Test to check FreeBusy access without changing DND.')) ?>
            </div>
        <?php elseif (!empty($calendarLast['ok'])): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle" aria-hidden="true"></i>
                <div>
                    <span class="badge badge-success u-mr-6">OK</span>
                    <?= $h(sprintf(
                        $L('page.calendar_ok', 'Last check %s: %d user(s) checked, %d busy, %d DND enabled, %d DND cleared%s.'),
                        date('Y-m-d H:i', (int) ($calendarLast['at'] ?? 0)),
                        (int) ($calendarLast['checked'] ?? 0),
                        (int) ($calendarLast['busy_now'] ?? 0),
                        (int) ($calendarLast['enabled'] ?? 0),
                        (int) ($calendarLast['disabled'] ?? 0),
                        !empty($calendarLast['calendar_errors']) ? sprintf($L('page.calendar_err_suffix', ', %d unreadable'), (int) $calendarLast['calendar_errors']) : ''
                    )) ?>
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-danger">
                <i class="fas fa-times-circle" aria-hidden="true"></i>
                <div>
                    <span class="badge badge-danger u-mr-6"><?= $h($L('page.badge_error', 'Error')) ?></span>
                    <?= $h(date('Y-m-d H:i', (int) ($calendarLast['at'] ?? 0))) ?>: <?= $h($calendarLast['error'] ?? '') ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($managed !== [] && function_exists('uiTableOpen') && function_exists('uiTableClose')): ?>
            <div class="u-mt-12">
                <?= uiTableOpen([
                    $L('page.col_extension', 'Extension'),
                    $L('page.col_email', 'Email'),
                    $L('page.col_since', 'DND since'),
                ]) ?>
                    <?php foreach ($managed as $entry): ?>
                        <tr>
                            <td><span class="badge badge-info"><?= $h($entry['ext'] ?? '') ?></span></td>
                            <td><?= $h($entry['email'] ?? '') ?></td>
                            <td class="u-muted"><?= $h(!empty($entry['since']) ? date('Y-m-d H:i', (int) $entry['since']) : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?= uiTableClose() ?>
            </div>
        <?php endif; ?>
    </div>
</section>
