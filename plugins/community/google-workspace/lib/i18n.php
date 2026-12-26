<?php

declare(strict_types=1);

/**
 * Loads localized plugin strings (`page.*` and `msg.*`) from `lang/<code>.json` with English fallback.
 */
return static function (string $lang): array {
    static $cache = [];
    $code = strtolower(preg_replace('/[^a-z]/', '', $lang) ?? 'en');
    if (strlen($code) !== 2) {
        $code = 'en';
    }
    if (isset($cache[$code])) {
        return $cache[$code];
    }

    $load = static function (string $c): array {
        $file = dirname(__DIR__) . '/lang/' . $c . '.json';
        if (!is_file($file)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        return is_array($decoded) ? $decoded : [];
    };

    $merged = $load('en');
    if ($code !== 'en') {
        foreach ($load($code) as $k => $v) {
            if (is_string($v) && $v !== '') {
                $merged[$k] = $v;
            }
        }
    }
    return $cache[$code] = $merged;
};
