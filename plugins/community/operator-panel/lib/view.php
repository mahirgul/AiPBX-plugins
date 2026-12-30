<?php
/**
 * The panel's frame, shared by /apps/operator-panel (user/page.php) and the admins' page under
 * Call Center (admin/page.php). operator-panel.js asks /apps/operator-panel for the live picture
 * every few seconds and draws it.
 */
require_once __DIR__ . '/Actions.php';

return static function (array $settings, array $user, string $csrfToken, array $words): string {
    $h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    // What this user may do: only decides which buttons appear; action.php checks again on every request.
    $canControl = OperatorPanelActions::may($user, $settings, 'control');
    $myExt = (string) OperatorPanelActions::cleanExt($user['extension'] ?? '');
    $canListen = $myExt !== '' && OperatorPanelActions::may($user, $settings, 'listen');
    $roles = OperatorPanel::rolesOf($user);
    $canFavorite = (!in_array('read_only_admin', $roles, true) || in_array('admin', $roles, true))
        && (!function_exists('hasModulePermission') || hasModulePermission('my_phone', 'edit'));
    $refresh = max(1, min(30, (int) ($settings['refresh_seconds'] ?? 2)));
    $asset = static fn(string $f): string => '/api/plugins/operator-panel/' . $f . '?v=' . (int) @filemtime(dirname(__DIR__) . '/public/' . $f);
    ob_start();
    ?>
<link rel="stylesheet" href="<?= $h($asset('operator-panel.css')) ?>">
<div id="opp-panel" class="opp"
     data-csrf="<?= $h($csrfToken) ?>"
     data-endpoint="/apps/operator-panel"
     data-refresh="<?= $refresh ?>"
     data-can-control="<?= $canControl ? '1' : '0' ?>"
     data-can-listen="<?= $canListen ? '1' : '0' ?>"
     data-can-favorite="<?= $canFavorite ? '1' : '0' ?>"
     data-my-ext="<?= $h($myExt) ?>"
     data-words="<?= $h(json_encode($words, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="opp-toolbar">
        <input type="search" class="form-control opp-search" id="oppSearch" placeholder="<?= $h($words['search']) ?>" aria-label="<?= $h($words['search']) ?>">
        <div class="opp-filters" id="oppFilters" role="group"></div>
        <label class="opp-check"><input type="checkbox" id="oppHideOffline"> <?= $h($words['hide_offline']) ?></label>
        <label class="opp-check"><input type="checkbox" id="oppCompact"> <?= $h($words['compact']) ?></label>
    </div>
    <div class="opp-alert" id="oppAlert" role="status" hidden></div>
    <div class="opp-layout">
        <div class="opp-main" id="oppGroups" aria-live="off"></div>
        <aside class="opp-side" id="oppSide"></aside>
    </div>
</div>
<script src="<?= $h($asset('operator-panel.js')) ?>" defer></script>
    <?php
    return (string) ob_get_clean();
};
