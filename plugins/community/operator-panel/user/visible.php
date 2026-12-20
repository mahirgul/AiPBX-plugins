<?php
/**
 * Who sees Operator Panel in the sidebar and may open /apps/operator-panel (GET and POST: the core
 * answers 404 before page.php or action.php when this returns false). The panel shows every
 * call and caller number, so only the roles in the plugin setting get in.
 */
require_once dirname(__DIR__) . '/lib/OperatorPanel.php';

return static fn(array $user, array $settings): bool => OperatorPanel::userMayView($user, $settings);
