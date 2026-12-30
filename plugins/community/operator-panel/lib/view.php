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
<div id="opp-panel" class="opp opp-compact"
     data-csrf="<?= $h($csrfToken) ?>"
     data-endpoint="/apps/operator-panel"
     data-refresh="<?= $refresh ?>"
     data-can-control="<?= $canControl ? '1' : '0' ?>"
     data-can-listen="<?= $canListen ? '1' : '0' ?>"
     data-can-favorite="<?= $canFavorite ? '1' : '0' ?>"
     data-my-ext="<?= $h($myExt) ?>"
     data-words="<?= $h(json_encode($words, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="opp-toolbar" role="toolbar" focusgroup="toolbar wrap" aria-label="<?= $h($words['toolbar'] ?? $words['title']) ?>" aria-controls="oppGroups">
        <div class="opp-search-wrap">
            <i class="fas fa-search opp-search-ico" aria-hidden="true"></i>
            <input type="search" class="form-control opp-search" id="oppSearch" placeholder="<?= $h($words['search']) ?>" aria-label="<?= $h($words['search']) ?>">
        </div>
        <div class="opp-filters" id="oppFilters" role="group" aria-label="<?= $h($words['filters'] ?? 'Filters') ?>"></div>
        <span class="opp-sep" role="separator" aria-orientation="vertical"></span>
        <div class="opp-toggles" role="group" aria-label="<?= $h($words['view_options'] ?? 'View') ?>">
            <button type="button" id="oppHideOffline" class="opp-toggle-btn" aria-pressed="true" data-tip="<?= $h($words['hide_offline']) ?>" aria-label="<?= $h($words['hide_offline']) ?>">
                <i class="fas fa-eye-slash" aria-hidden="true"></i>
            </button>
            <button type="button" id="oppCompact" class="opp-toggle-btn" aria-pressed="true" data-tip="<?= $h($words['compact']) ?>" aria-label="<?= $h($words['compact']) ?>">
                <i class="fas fa-compress" aria-hidden="true"></i>
            </button>
        </div>
        <span class="opp-sep" role="separator" aria-orientation="vertical"></span>
        <div class="opp-pager" id="oppPager" role="group" aria-label="<?= $h($words['pagination'] ?? 'Pagination') ?>">
            <select id="oppPageSize" class="form-control opp-page-size" data-tip="<?= $h($words['per_page'] ?? 'Per page') ?>" aria-label="<?= $h($words['per_page'] ?? 'Per page') ?>">
                <option value="25">25</option>
                <option value="50" selected>50</option>
                <option value="100">100</option>
                <option value="200">200</option>
            </select>
            <button type="button" id="oppPrevPage" class="opp-page-btn" aria-disabled="true" data-tip="<?= $h($words['prev_page'] ?? 'Previous') ?>" aria-label="<?= $h($words['prev_page'] ?? 'Previous') ?>">
                <i class="fas fa-chevron-left" aria-hidden="true"></i>
            </button>
            <span id="oppPageInfo" class="opp-page-info" aria-live="polite">0/0</span>
            <button type="button" id="oppNextPage" class="opp-page-btn" aria-disabled="true" data-tip="<?= $h($words['next_page'] ?? 'Next') ?>" aria-label="<?= $h($words['next_page'] ?? 'Next') ?>">
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>
    <div class="opp-alert" id="oppAlert" role="status" hidden></div>
    <div class="opp-layout">
        <div class="opp-main-col">
            <div class="opp-main" id="oppGroups" aria-live="off"></div>
            <div class="opp-pager opp-pager-bottom" id="oppPagerBottom" role="navigation" aria-label="<?= $h($words['pagination'] ?? 'Pagination') ?>" hidden></div>
        </div>
        <aside class="opp-side" id="oppSide"></aside>
    </div>
</div>
<script src="<?= $h($asset('operator-panel.js')) ?>" defer></script>
    <?php
    return (string) ob_get_clean();
};
