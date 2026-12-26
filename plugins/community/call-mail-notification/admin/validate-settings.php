<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Notification.php';

return static function (array $settings): void {
    CallMailNotification::validateSettings($settings);
};
