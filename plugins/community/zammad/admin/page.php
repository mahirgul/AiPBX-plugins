<?php

declare(strict_types=1);

$log = PluginManager::kvList('zammad', 'log', 30);
usort($log, static function (array $a, array $b): int {
    $atA = is_array($a['value'] ?? null) ? (int) ($a['value']['at'] ?? 0) : 0;
    $atB = is_array($b['value'] ?? null) ? (int) ($b['value']['at'] ?? 0) : 0;
    return $atB <=> $atA;
});
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

$pluginTabs = [
    'zammad-delivery' => ['label' => 'Delivery', 'icon' => 'fa-paper-plane'],
];
?>
<section id="zammad-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Zammad delivery</h2>
    <form method="post" class="u-mb-12">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
        <button type="submit" class="btn btn-secondary" name="zammad_check" value="1">Test saved endpoint</button>
    </form>
    <?php if ($log === []): ?>
        <p>No calls sent yet.</p>
    <?php else: ?>
        <?= uiTableOpen(['Time', 'Event', 'Direction', 'From', 'To', 'Result']) ?>
        <?php foreach ($log as $row): $v = is_array($row['value'] ?? null) ? $row['value'] : []; ?>
            <tr>
                <td><?= $escape(date('Y-m-d H:i:s', (int) ($v['at'] ?? 0))) ?></td>
                <td><?= $escape($v['event'] ?? '') ?></td>
                <td><?= $escape($v['direction'] ?? '') ?></td>
                <td><?= $escape($v['from'] ?? '') ?></td>
                <td><?= $escape($v['to'] ?? '') ?></td>
                <td><?= $escape(($v['result'] ?? '') . (isset($v['status']) && $v['status'] ? ' · HTTP ' . $v['status'] : '') . (isset($v['detail']) ? ' · ' . $v['detail'] : '')) ?></td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
