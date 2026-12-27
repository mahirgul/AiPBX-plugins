<?php

declare(strict_types=1);

/** The plugin pages' words ("page.*" in lang/<code>.json); missing ones fall back to English. */
return static function (string $lang): array {
    $out = [];
    foreach ((require __DIR__ . '/lang.php')($lang) as $key => $text) {
        if (str_starts_with($key, 'page.')) {
            $out[substr($key, 5)] = $text;
        }
    }
    return $out;
};
