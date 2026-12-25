<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

return static function (array $settings): void {
    HelpdeskBridge::validateSettings($settings);
};
