<?php
/**
 * Status of the last Microsoft 365 sync and manual control buttons.
 */
require_once dirname(__DIR__) . '/lib/OutlookSync.php';

$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$slug = (string) $plugin['slug'];
$last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? null;
$count = 0;
try {
    $st = getDB()->prepare('SELECT COUNT(*) FROM phonebook_contacts WHERE source = ?');
    $st->execute([OutlookSync::SOURCE]);
    $count = (int) $st->fetchColumn();
} catch (Throwable $e) {
}

$pluginTabs = [
    'outlook-sync-panel' => ['label' => 'Sync & Status', 'icon' => 'fa-sync-alt'],
];
?>
<section id="outlook-sync-panel" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-8">
            <span><strong><?= $count ?></strong> contact(s) from Microsoft 365 in the <a href="/phonebook">phonebook</a>.</span>
            <?= uiHint('Contacts are read-only from Microsoft Graph (Contacts.Read application permission). A contact needs a display name and at least one phone number.') ?>
        </div>
        <div class="u-flex-gap u-wrap">
            <?php foreach ([
                'test'    => ['label' => 'Test Connection', 'icon' => 'fa-plug',     'class' => 'btn-secondary'],
                'preview' => ['label' => 'Preview Changes', 'icon' => 'fa-eye',      'class' => 'btn-secondary'],
                'run_now' => ['label' => 'Sync Now',        'icon' => 'fa-sync-alt', 'class' => 'btn-primary'],
            ] as $action => $meta): ?>
                <form method="post" action="/plugins/outlook-sync#outlook-sync-panel" class="u-inline">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                    <input type="hidden" name="outlook_sync_action" value="<?= $h($action) ?>">
                    <button type="submit" class="btn <?= $meta['class'] ?> btn-sm">
                        <i class="fas <?= $meta['icon'] ?>" aria-hidden="true"></i> <?= $h($meta['label']) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($last === null): ?>
        <div class="ui-callout-info">
            <i class="fas fa-info-circle u-primary" aria-hidden="true"></i>
            Not synced yet. Enter the Entra ID app credentials and mailbox UPN in Settings, test the connection, then sync.
        </div>
    <?php elseif (!empty($last['preview'])): ?>
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
            <div>
                <div class="u-fw-700 u-mb-4"><?= empty($last['requires_approval']) ? 'Preview' : 'Approval required' ?></div>
                <div class="u-mb-6">
                    <?= (int) $last['insert'] ?> to add, <?= (int) $last['update'] ?> to update,
                    <?= (int) $last['delete'] ?> to remove. No contacts were changed by this read.
                </div>
                <?php if (!empty($last['source_changed'])): ?>
                    <div class="u-mb-6">The Entra tenant, client, or target mailbox changed.</div>
                <?php endif; ?>
                <?php if (!empty($last['examples'])): ?>
                    <div class="u-mb-8 u-fs-12">Examples of contacts to remove: <?= $h(implode(', ', $last['examples'])) ?></div>
                <?php endif; ?>
                <?php if ((int) $last['at'] + OutlookSync::APPROVAL_SECONDS > time()): ?>
                    <form method="post" action="/plugins/outlook-sync#outlook-sync-panel" class="u-m-0">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                        <input type="hidden" name="outlook_sync_action" value="approve">
                        <input type="hidden" name="approval" value="<?= $h($last['approval']) ?>">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="fas fa-check" aria-hidden="true"></i> Apply this preview
                        </button>
                    </form>
                <?php else: ?>
                    <div class="u-muted u-fs-12">This preview expired. Preview the changes again.</div>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif (!empty($last['ok'])): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <div>
                <span class="badge badge-success u-mr-6">OK</span>
                Last sync <?= $h(date('Y-m-d H:i', (int) $last['at'])) ?>:
                <?= (int) $last['found'] ?> found, <?= (int) $last['insert'] ?> added,
                <?= (int) $last['update'] ?> changed, <?= (int) $last['delete'] ?> removed.
            </div>
        </div>
    <?php else: ?>
        <div class="alert alert-danger">
            <i class="fas fa-times-circle" aria-hidden="true"></i>
            <div>
                <span class="badge badge-danger u-mr-6">Error</span>
                <?= $h(date('Y-m-d H:i', (int) $last['at'])) ?>: <?= $h($last['error'] ?? '') ?>
            </div>
        </div>
    <?php endif; ?>
</section>
