<?php

declare(strict_types=1);

/**
 * The plugin's words for a language: lang/en.json, overlaid with lang/<code>.json.
 *
 * @return array<string, string>
 */
return static function (string $lang): array {
    static $cache = [];
    $code = strtolower(substr($lang, 0, 2));
    if (!preg_match('/^[a-z]{2}$/', $code)) {
        $code = 'en';
    }
    if (isset($cache[$code])) {
        return $cache[$code];
    }
    $read = static function (string $c): array {
        $file = dirname(__DIR__) . '/lang/' . $c . '.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? array_filter($data, static fn(mixed $v): bool => is_string($v) && $v !== '') : [];
    };
    return $cache[$code] = ($code === 'en' ? [] : $read($code)) + $read('en');
};
