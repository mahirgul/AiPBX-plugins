<?php

declare(strict_types=1);

$w = (require dirname(__DIR__) . '/lib/i18n.php')((string) ($lang ?? 'en'));
$log = PluginManager::kvList('helpdesk-bridge', 'log', 50);
usort($log, static function (array $a, array $b): int {
    $atA = is_array($a['value'] ?? null) ? (int) ($a['value']['at'] ?? 0) : 0;
    $atB = is_array($b['value'] ?? null) ? (int) ($b['value']['at'] ?? 0) : 0;
    return $atB <=> $atA;
});
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$result = static function (array $v): string {
    $parts = [(string) ($v['result'] ?? '')];
    if (($v['number'] ?? '') !== '') {
        $parts[] = '#' . $v['number'];
    }
    if (($v['detail'] ?? '') !== '') {
        $parts[] = (string) $v['detail'];
    }
    return implode(' · ', $parts);
};

$pluginTabs = [
    'helpdesk-delivery' => ['label' => $w['delivery'], 'icon' => 'fa-paper-plane'],
];
?>
<section id="helpdesk-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['log_title']) ?></h2>
    <form method="post" class="u-mb-12">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
        <button type="submit" class="btn btn-secondary" name="helpdesk_check" value="1"><?= $escape($w['test']) ?></button>
    </form>
    <?php if ($log === []): ?>
        <p><?= $escape($w['log_empty']) ?></p>
    <?php else: ?>
        <?= uiTableOpen([$w['time'], $w['user'], $w['helpdesk'], $w['source'], $w['title'], $w['result']]) ?>
        <?php foreach ($log as $row): $v = is_array($row['value'] ?? null) ? $row['value'] : []; ?>
            <tr>
                <td><?= $escape(date('Y-m-d H:i:s', (int) ($v['at'] ?? 0))) ?></td>
                <td><?= $escape($v['extension'] ?? '') ?></td>
                <td><?= $escape($v['connector'] ?? '') ?></td>
                <td><?= $escape($w['src_' . ($v['source'] ?? 'manual')] ?? '') ?></td>
                <td><?= $escape($v['title'] ?? '') ?></td>
                <td><?= $escape($result($v)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
