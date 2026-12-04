<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WpiProvisioning.php';

return static function (array $settings): void {
    $errors = UnifyWpiProvisioning::enrollment((string) ($settings['devices'] ?? ''))['errors'];
    if ($errors === []) {
        return;
    }
    $messages = [];
    foreach (array_slice($errors, 0, 20, true) as $line => $problems) {
        $messages[] = "Line {$line}: " . implode(' ', $problems);
    }
    throw new InvalidArgumentException(implode(' ', $messages));
};
