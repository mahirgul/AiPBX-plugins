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
?>
<section id="outlook-directory" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Outlook / Microsoft 365 contacts</h2>
    <div>
        <p><strong><?= $count ?></strong> contact(s) from Microsoft 365 are in the
            <a href="/phonebook">phonebook</a>.</p>
        <?php if ($last === null): ?>
            <p class="text-muted">Not synced yet. Enter the Entra ID app credentials and mailbox UPN, test the connection, then sync.</p>
        <?php elseif (!empty($last['preview'])): ?>
            <div class="alert alert-warning">
                <strong><?= empty($last['requires_approval']) ? 'Preview' : 'Approval required' ?></strong>
                <p><?= (int) $last['insert'] ?> to add, <?= (int) $last['update'] ?> to update,
                    <?= (int) $last['delete'] ?> to remove. No contacts were changed by this read.</p>
                <?php if (!empty($last['source_changed'])): ?><p>The Entra tenant, client, or target mailbox changed.</p><?php endif; ?>
                <?php if (!empty($last['examples'])): ?><p>Examples of contacts to remove: <?= $h(implode(', ', $last['examples'])) ?></p><?php endif; ?>
                <?php if ((int) $last['at'] + OutlookSync::APPROVAL_SECONDS > time()): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                        <input type="hidden" name="outlook_sync_action" value="approve">
                        <input type="hidden" name="approval" value="<?= $h($last['approval']) ?>">
                        <button type="submit" class="btn btn-primary btn-sm">Apply this preview</button>
                    </form>
                <?php else: ?>
                    <p>This preview expired. Preview the changes again.</p>
                <?php endif; ?>
            </div>
        <?php elseif (!empty($last['ok'])): ?>
            <p><span class="badge badge-success">OK</span>
                Last sync <?= $h(date('Y-m-d H:i', (int) $last['at'])) ?>:
                <?= (int) $last['found'] ?> found, <?= (int) $last['insert'] ?> added,
                <?= (int) $last['update'] ?> changed, <?= (int) $last['delete'] ?> removed.</p>
        <?php else: ?>
            <p><span class="badge badge-danger">Error</span>
                <?= $h(date('Y-m-d H:i', (int) $last['at'])) ?>: <?= $h($last['error'] ?? '') ?></p>
        <?php endif; ?>
        <?php foreach (['test' => 'Test the connection', 'preview' => 'Preview changes', 'run_now' => 'Sync now'] as $action => $label): ?>
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                <input type="hidden" name="outlook_sync_action" value="<?= $h($action) ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><?= $h($label) ?></button>
            </form>
        <?php endforeach; ?>
        <p class="u-muted u-mt-12 u-fs-12">Contacts are read-only from Microsoft Graph (<code>Contacts.Read</code> application permission). A contact needs a display name and at least one phone number.</p>
    </div>
</section>
