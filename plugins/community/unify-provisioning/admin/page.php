<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WpiProvisioning.php';

$pluginTabs = ['unify-status' => ['label' => 'Device status', 'icon' => 'fa-phone']];
$enrollment = UnifyWpiProvisioning::enrollment((string) ($settings['devices'] ?? ''));
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<section id="unify-status" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Device provisioning status</h2>
    <p class="u-muted">A sent configuration confirms the WPI response. Verify SIP registration separately on the phone.</p>
    <?php foreach ($enrollment['errors'] as $line => $problems): ?>
        <p class="u-danger">Line <?= (int) $line ?> · <?= $h(implode(' ', $problems)) ?></p>
    <?php endforeach; ?>
    <?= uiTableOpen(['Extension', 'MAC', 'Model / firmware', 'Configuration sent (UTC)', 'Last error (UTC)']) ?>
    <?php if ($enrollment['devices'] === []): ?>
        <?= uiTableEmptyRow(5, 'No valid devices enrolled.') ?>
    <?php endif; ?>
    <?php foreach ($enrollment['devices'] as $device):
        $sent = PluginManager::kvGet('unify-provisioning', 'device_success', $device['mac'])['value'] ?? [];
        $error = PluginManager::kvGet('unify-provisioning', 'device_error', $device['mac'])['value'] ?? [];
    ?>
        <tr>
            <td><?= $h($device['extension']) ?></td>
            <td><?= $h($device['mac']) ?></td>
            <td><?= $h($sent === [] ? '—' : ($sent['model'] . ' / ' . $sent['firmware'])) ?></td>
            <td><?= $h(isset($sent['at']) ? gmdate('Y-m-d H:i:s', (int) $sent['at']) : '—') ?></td>
            <td><?= $h(isset($error['at']) ? str_replace('_', ' ', $error['category']) . ' · ' . gmdate('Y-m-d H:i:s', (int) $error['at']) : '—') ?></td>
        </tr>
    <?php endforeach; ?>
    <?= uiTableClose() ?>
</section>
