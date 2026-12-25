<?php

declare(strict_types=1);

$validate = require dirname(__DIR__) . '/admin/validate-settings.php';

$threwMissing = false;
try {
    $validate(['extension_start' => '2000', 'extension_end' => '2099']);
} catch (RuntimeException $e) {
    $threwMissing = str_contains($e->getMessage(), 'ClientFenceOrderService');
}
if (!$threwMissing) {
    fwrite(STDERR, "FAIL: validate-settings must fail closed when ClientFenceOrderService is absent.\n");
    exit(1);
}

eval(<<<'PHP'
final class ClientFenceOrderService
{
    public static array $calls = [];
    public static function validateSettings(array $settings): void
    {
        self::$calls[] = $settings;
        $start = (int) ($settings['extension_start'] ?? 0);
        $end = (int) ($settings['extension_end'] ?? 0);
        if ($start < 100 || $end < $start) {
            throw new InvalidArgumentException('Invalid extension range.');
        }
    }
}
PHP);

$validate(['extension_start' => '2000', 'extension_end' => '2099']);
if (count(ClientFenceOrderService::$calls) !== 1) {
    fwrite(STDERR, "FAIL: validate-settings must delegate to ClientFenceOrderService::validateSettings.\n");
    exit(1);
}

$threwInvalid = false;
try {
    $validate(['extension_start' => '2100', 'extension_end' => '2000']);
} catch (InvalidArgumentException $e) {
    $threwInvalid = true;
}
if (!$threwInvalid) {
    fwrite(STDERR, "FAIL: invalid extension range must propagate InvalidArgumentException.\n");
    exit(1);
}

echo "clientfence-orders: all checks passed\n";
