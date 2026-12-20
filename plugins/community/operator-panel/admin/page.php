<?php
/**
 * /plugins/operator-panel. The core lists this page under Call Center for admins (admin_page
 * group "call_center"; other roles get /apps/operator-panel there), so it opens on the live panel
 * and keeps the settings in their own tab.
 * Available: $plugin, $settings, $csrf_token, $lang; tabs through $pluginTabs and $pluginDefaultTab.
 */
require_once dirname(__DIR__) . '/lib/OperatorPanel.php';
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$words = (require dirname(__DIR__) . '/lib/i18n.php')((string) $lang);
$oppUser = function_exists('getCurrentUser') ? (array) getCurrentUser() : [];

$pluginTabs = ['opp-live' => ['label' => $words['tab_panel'], 'icon' => 'fa-table-cells']];
$pluginDefaultTab = 'opp-live';
?>
<section id="opp-live" class="u-pt-16">
<?php if (empty($plugin['enabled'])): ?>
    <p class="u-muted u-p-16"><?= $h($words['admin_disabled']) ?></p>
<?php elseif (!OperatorPanel::userMayView($oppUser, $settings)): ?>
    <p class="u-muted u-p-16"><?= $h($words['admin_no_role']) ?></p>
<?php else: ?>
    <?= (require dirname(__DIR__) . '/lib/view.php')($settings, $oppUser, (string) $csrf_token, $words) ?>
<?php endif; ?>
</section>
