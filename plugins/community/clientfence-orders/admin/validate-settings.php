<?php

declare(strict_types=1);

if (!class_exists('ClientFenceOrderService', false) && class_exists('PluginManager', false)) {
    $pluginManagerFile = (new ReflectionClass('PluginManager'))->getFileName();
    $core = is_string($pluginManagerFile) ? dirname($pluginManagerFile, 2) . '/services/ClientFenceOrderService.php' : '';
    if ($core !== '' && is_file($core)) {
        require_once $core;
    }
}

return static function (array $settings): void {
    if (!class_exists('ClientFenceOrderService', false)) {
        throw new RuntimeException('ClientFenceOrderService is unavailable on this AiPBX installation.');
    }
    ClientFenceOrderService::validateSettings($settings);
};
