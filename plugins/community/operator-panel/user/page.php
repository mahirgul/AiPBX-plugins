<?php
/**
 * /apps/operator-panel: the operator overview, under Call Center in the sidebar.
 * Available: $slug, $settings, $user, $csrf_token.
 */
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$lang = function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en';
$words = (require dirname(__DIR__) . '/lib/i18n.php')($lang);

echo function_exists('uiPageHeader') ? uiPageHeader('fas fa-table-cells', $h($words['title'])) : '<h2>' . $h($words['title']) . '</h2>';
echo (require dirname(__DIR__) . '/lib/view.php')($settings, $user, $csrf_token, $words);
