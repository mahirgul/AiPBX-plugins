<?php
/**
 * Status of the last read and the two buttons. Rendered below the settings form.
 */
require_once dirname(__DIR__) . '/lib/LdapSync.php';
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$slug = (string) $plugin['slug'];
$last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? null;
$count = 0;
try {
    $st = getDB()->prepare('SELECT COUNT(*) FROM phonebook_contacts WHERE source = ?');
    $st->execute(['ldap-sync']);
    $count = (int) $st->fetchColumn();
} catch (Throwable $e) {
}

$pluginTabs = [
    'ldap-directory' => ['label' => 'Directory', 'icon' => 'fa-address-book'],
];
?>
<section id="ldap-directory" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Directory contacts</h2>
    <div>
        <?php if (!function_exists('ldap_connect')): ?>
            <div class="alert alert-danger">PHP LDAP support (php-ldap) is missing on this PBX. Updating AiPBX installs it.</div>
        <?php endif; ?>
        <p><strong><?php echo $count; ?></strong> contact(s) from the directory are in the
            <a href="/phonebook">phonebook</a>; the desk phones see them there.</p>
        <?php if ($last === null): ?>
            <p class="text-muted">Not read yet. Fill in the connection settings, test the connection, then read.</p>
        <?php elseif (!empty($last['preview'])): ?>
            <div class="alert alert-warning">
                <strong><?php echo empty($last['requires_approval']) ? 'Preview' : 'Approval required'; ?></strong>
                <p><?php echo (int) $last['insert']; ?> to add, <?php echo (int) $last['update']; ?> to update,
                    <?php echo (int) $last['delete']; ?> to remove. No contacts were changed by this read.</p>
                <?php if (!empty($last['source_changed'])): ?><p>The directory source or contact mapping changed.</p><?php endif; ?>
                <?php if (!empty($last['examples'])): ?><p>Examples of contacts to remove: <?php echo $h(implode(', ', $last['examples'])); ?></p><?php endif; ?>
                <?php if ((int) $last['at'] + LdapSync::APPROVAL_SECONDS > time()): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                        <input type="hidden" name="ldap_sync_action" value="approve">
                        <input type="hidden" name="approval" value="<?php echo $h($last['approval']); ?>">
                        <button type="submit" class="btn btn-primary btn-sm">Apply this preview</button>
                    </form>
                <?php else: ?>
                    <p>This preview expired. Preview the changes again.</p>
                <?php endif; ?>
            </div>
        <?php elseif (!empty($last['ok'])): ?>
            <p><span class="badge badge-success">OK</span>
                Last read <?php echo $h(date('Y-m-d H:i', (int) $last['at'])); ?>:
                <?php echo (int) $last['found']; ?> found, <?php echo (int) $last['insert']; ?> added,
                <?php echo (int) $last['update']; ?> changed, <?php echo (int) $last['delete']; ?> removed.</p>
        <?php else: ?>
            <p><span class="badge badge-danger">Error</span>
                <?php echo $h(date('Y-m-d H:i', (int) $last['at'])); ?>: <?php echo $h($last['error'] ?? ''); ?></p>
        <?php endif; ?>
        <?php foreach (['test' => 'Test the connection', 'preview' => 'Preview changes', 'run_now' => 'Read now'] as $action => $label): ?>
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="ldap_sync_action" value="<?php echo $h($action); ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><?php echo $h($label); ?></button>
            </form>
        <?php endforeach; ?>
        <p class="u-muted u-mt-12 u-fs-12">Contacts are only read: nothing is written to
            the directory. A contact needs a name and at least one number. When the directory answers with nobody, the
            phonebook is left as it is.</p>
    </div>
</section>
