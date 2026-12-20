<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZammadCti.php';

return static function (string $name, array $envelope, array $settings): void {
    ZammadCti::handle($name, $envelope, $settings);
};
