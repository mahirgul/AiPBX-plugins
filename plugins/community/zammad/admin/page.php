<?php

declare(strict_types=1);

$w = (require dirname(__DIR__) . '/lib/i18n.php')((string) ($lang ?? 'en'));
$log = PluginManager::kvList('zammad', 'log', 30);
usort($log, static function (array $a, array $b): int {
    $atA = is_array($a['value'] ?? null) ? (int) ($a['value']['at'] ?? 0) : 0;
    $atB = is_array($b['value'] ?? null) ? (int) ($b['value']['at'] ?? 0) : 0;
    return $atB <=> $atA;
});
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
// "error · HTTP 502", and the detail only when it says more than the status (0.1.0 logged both).
$result = static function (array $v): string {
    $status = (int) ($v['status'] ?? 0);
    $parts = [(string) ($v['result'] ?? '')];
    if ($status > 0) {
        $parts[] = 'HTTP ' . $status;
    }
    $detail = (string) ($v['detail'] ?? '');
    if ($detail !== '' && $detail !== 'HTTP ' . $status) {
        $parts[] = $detail;
    }
    return implode(' · ', $parts);
};

$pluginTabs = [
    'zammad-delivery' => ['label' => $w['delivery'], 'icon' => 'fa-paper-plane'],
];
?>
<section id="zammad-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['title']) ?></h2>
    <form method="post" class="u-mb-12">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
        <button type="submit" class="btn btn-secondary" name="zammad_check" value="1"><?= $escape($w['test']) ?></button>
    </form>
    <?php if ($log === []): ?>
        <p><?= $escape($w['empty']) ?></p>
    <?php else: ?>
        <?= uiTableOpen([$w['time'], $w['event'], $w['direction'], $w['from'], $w['to'], $w['result']]) ?>
        <?php foreach ($log as $row): $v = is_array($row['value'] ?? null) ? $row['value'] : []; ?>
            <tr>
                <td><?= $escape(date('Y-m-d H:i:s', (int) ($v['at'] ?? 0))) ?></td>
                <td><?= $escape($v['event'] ?? '') ?></td>
                <td><?= $escape($v['direction'] ?? '') ?></td>
                <td><?= $escape($v['from'] ?? '') ?></td>
                <td><?= $escape($v['to'] ?? '') ?></td>
                <td><?= $escape($result($v)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
