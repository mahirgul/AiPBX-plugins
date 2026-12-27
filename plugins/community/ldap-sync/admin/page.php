<?php
/**
 * Status of the last read and the buttons. Rendered below the settings form.
 */
require_once dirname(__DIR__) . '/lib/LdapSync.php';
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$w = (require dirname(__DIR__) . '/lib/i18n.php')((string) ($lang ?? 'en'));
$say = static fn(string $key, array $vars = []): string => strtr($w[$key] ?? $key, $vars);
$slug = (string) $plugin['slug'];
$last = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? null;
$count = 0;
try {
    $st = getDB()->prepare('SELECT COUNT(*) FROM phonebook_contacts WHERE source = ?');
    $st->execute(['ldap-sync']);
    $count = (int) $st->fetchColumn();
} catch (Throwable $e) {
}
$directories = LdapSync::directories(is_array($settings ?? null) ? $settings : []);

$pluginTabs = [
    'ldap-directory' => ['label' => $say('tab'), 'icon' => 'fa-address-book'],
];
?>
<section id="ldap-directory" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo $h($say('title')); ?></h2>
    <div>
        <?php if (!function_exists('ldap_connect')): ?>
            <div class="alert alert-danger"><?php echo $h($say('no_php_ldap')); ?></div>
        <?php endif; ?>
        <p><?php echo strtr($h($say('count')), [
            '{count}' => '<strong>' . $count . '</strong>',
            '{phonebook}' => '<a href="/phonebook">' . $h($say('phonebook')) . '</a>',
        ]); ?></p>
        <?php if (isset($directories[1])): ?>
            <p><?php echo $h($say('two_directories', ['{first}' => trim((string) $directories[0]['host']), '{second}' => trim((string) $directories[1]['host'])])); ?></p>
        <?php endif; ?>
        <?php if ($last === null): ?>
            <p class="text-muted"><?php echo $h($say('not_read')); ?></p>
        <?php elseif (!empty($last['preview'])): ?>
            <div class="alert alert-warning">
                <strong><?php echo $h($say(empty($last['requires_approval']) ? 'preview' : 'approval_required')); ?></strong>
                <p><?php echo $h($say('plan', ['{insert}' => (int) $last['insert'], '{update}' => (int) $last['update'], '{delete}' => (int) $last['delete']])); ?></p>
                <?php if (!empty($last['source_changed'])): ?><p><?php echo $h($say('source_changed')); ?></p><?php endif; ?>
                <?php if (!empty($last['examples'])): ?><p><?php echo $h($say('examples', ['{names}' => implode(', ', $last['examples'])])); ?></p><?php endif; ?>
                <?php if ((int) $last['at'] + LdapSync::APPROVAL_SECONDS > time()): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                        <input type="hidden" name="ldap_sync_action" value="approve">
                        <input type="hidden" name="approval" value="<?php echo $h($last['approval']); ?>">
                        <button type="submit" class="btn btn-primary btn-sm"><?php echo $h($say('apply')); ?></button>
                    </form>
                <?php else: ?>
                    <p><?php echo $h($say('expired')); ?></p>
                <?php endif; ?>
            </div>
        <?php elseif (!empty($last['ok'])): ?>
            <p><span class="badge badge-success"><?php echo $h($say('ok')); ?></span>
                <?php echo $h($say('last_read', ['{at}' => date('Y-m-d H:i', (int) $last['at']), '{found}' => (int) $last['found'],
                    '{insert}' => (int) $last['insert'], '{update}' => (int) $last['update'], '{delete}' => (int) $last['delete']])); ?></p>
        <?php else: ?>
            <p><span class="badge badge-danger"><?php echo $h($say('error')); ?></span>
                <?php echo $h(date('Y-m-d H:i', (int) $last['at'])); ?>: <?php echo $h($last['error'] ?? ''); ?></p>
        <?php endif; ?>
        <?php foreach (['test' => 'btn_test', 'preview' => 'btn_preview', 'run_now' => 'btn_run'] as $action => $label): ?>
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="ldap_sync_action" value="<?php echo $h($action); ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><?php echo $h($say($label)); ?></button>
            </form>
        <?php endforeach; ?>
        <p class="u-muted u-mt-12 u-fs-12"><?php echo $h($say('footer')); ?></p>
    </div>
</section>
