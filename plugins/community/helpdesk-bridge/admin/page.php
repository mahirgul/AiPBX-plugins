<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

$w = (require dirname(__DIR__) . '/lib/i18n.php')((string) ($lang ?? 'en'));
$log = PluginManager::kvList('helpdesk-bridge', 'log', 50);
usort($log, static function (array $a, array $b): int {
    $atA = is_array($a['value'] ?? null) ? (int) ($a['value']['at'] ?? 0) : 0;
    $atB = is_array($b['value'] ?? null) ? (int) ($b['value']['at'] ?? 0) : 0;
    return $atB <=> $atA;
});
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$say = (require dirname(__DIR__) . '/lib/messages.php')((string) ($lang ?? 'en'));
$names = ['glpi' => 'GLPI', 'zammad' => 'Zammad', 'osticket' => 'osTicket', 'redmine' => 'Redmine', 'custom' => $w['opt_custom'], 'email' => $w['opt_email']];
$result = static function (array $v) use ($w, $say): string {
    $r = (string) ($v['result'] ?? '');
    $parts = [$w['r_' . $r] ?? $r];
    if (($v['number'] ?? '') !== '') {
        $parts[] = '#' . $v['number'];
    }
    if (($v['detail'] ?? '') !== '') {
        $parts[] = $say((string) $v['detail']);
    }
    return implode(' · ', $parts);
};

// The background check of the open tickets' states (worker/tick.php).
$bgText = '';
if ((($settings ?? [])['enabled'] ?? '') === '1') {
    $bg = HelpdeskBridge::backgroundState();
    if (!HelpdeskBridge::tracksStates($settings)) {
        $bgText = $w['bg_off'];
    } elseif (($bg['error'] ?? '') !== '' && (int) ($bg['next_at'] ?? 0) > time()) {
        $bgText = sprintf($w['bg_paused'], date('Y-m-d H:i', (int) $bg['next_at']), $say((string) $bg['error']));
    } elseif ((int) ($bg['ok_at'] ?? 0) > 0) {
        $bgText = sprintf($w['bg_ok'], date('Y-m-d H:i', (int) $bg['ok_at']), (int) ($bg['checked'] ?? 0));
    } else {
        $bgText = $w['bg_never'];
    }
}

$pluginTabs = [
    'helpdesk-delivery' => ['label' => $w['delivery'], 'icon' => 'fa-paper-plane'],
];

// Settings shown for each helpdesk; the helpdesk choice and "Open tickets" are always shown.
$fieldsFor = [
    'glpi' => ['base_url', 'api_token', 'app_token', 'allow_http', 'glpi_category_id'],
    'zammad' => ['base_url', 'api_token', 'allow_http', 'zammad_group'],
    'osticket' => ['base_url', 'api_token', 'allow_http', 'osticket_topic_id'],
    'redmine' => ['base_url', 'api_token', 'allow_http', 'redmine_project', 'redmine_tracker_id', 'redmine_switch_user'],
    'custom' => ['api_token', 'allow_http', 'custom_url', 'custom_method', 'custom_format', 'custom_headers', 'custom_body',
        'custom_id_path', 'custom_number_path', 'custom_link', 'custom_status_url', 'custom_status_path',
        'custom_closed_values', 'custom_test_url'],
    'email' => ['email_to'],
];
?>
<script>
(function () {
    var fieldsFor = <?= json_encode($fieldsFor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var always = ['connector', 'enabled', 'chat_notices'];
    var optionLabels = <?= json_encode(['custom' => $w['opt_custom'], 'email' => $w['opt_email']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    function setup() {
        var form = document.querySelector('#plugin-settings form, form input[name="save_plugin_settings"]');
        form = form && form.tagName !== 'FORM' ? form.form : form;
        var select = form && form.querySelector('select[name="connector"]');
        if (!select) return;
        Array.prototype.forEach.call(select.options, function (o) {
            if (optionLabels[o.value]) o.textContent = optionLabels[o.value];
        });
        var groups = {};
        Array.prototype.forEach.call(form.querySelectorAll('[name]'), function (el) {
            var g = el.closest('.form-group');
            if (g && !(el.name in groups)) groups[el.name] = g;
        });
        function apply() {
            var shown = always.concat(fieldsFor[select.value] || []);
            Object.keys(groups).forEach(function (name) {
                if (name === 'csrf_token' || name === 'save_plugin_settings') return;
                groups[name].hidden = shown.indexOf(name) === -1;
            });
        }
        select.addEventListener('change', apply);
        apply();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setup); else setup();
})();
</script>
<section id="helpdesk-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['log_title']) ?></h2>
    <form method="post" class="u-mb-12">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
        <button type="submit" class="btn btn-secondary" name="helpdesk_check" value="1"><?= $escape($w['test']) ?></button>
    </form>
    <?php if ($bgText !== ''): ?>
        <p class="u-mb-12"><i class="fas fa-rotate"></i> <?= $escape($bgText) ?></p>
    <?php endif; ?>
    <?php if ($log === []): ?>
        <p><?= $escape($w['log_empty']) ?></p>
    <?php else: ?>
        <?= uiTableOpen([$w['time'], $w['user'], $w['helpdesk'], $w['source'], $w['title'], $w['result']]) ?>
        <?php foreach ($log as $row): $v = is_array($row['value'] ?? null) ? $row['value'] : []; ?>
            <tr>
                <td><?= $escape(date('Y-m-d H:i:s', (int) ($v['at'] ?? 0))) ?></td>
                <td><?= $escape(($v['extension'] ?? '') . (($v['for'] ?? '') !== '' ? ' → ' . $v['for'] : '')) ?></td>
                <td><?= $escape($names[$v['connector'] ?? ''] ?? ($v['connector'] ?? '')) ?></td>
                <td><?= $escape($w['src_' . ($v['source'] ?? 'manual')] ?? '') ?></td>
                <td><?= $escape($v['title'] ?? '') ?></td>
                <td><?= $escape($result($v)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
