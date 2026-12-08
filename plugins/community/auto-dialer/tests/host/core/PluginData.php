<?php
/** Controlled host adapter for Saved Queries tests. */
final class PluginData
{
    /** @var array<string, array<string, mixed>> */
    public static array $queries = [];

    /** @var list<array{key: string, values: array<string, string>}> */
    public static array $writes = [];

    public static function savedQueries(string $slug, string $mode = 'read'): array
    {
        $out = [];
        foreach (self::$queries as $q) {
            $isWrite = ($q['access_mode'] ?? 'public') === 'write';
            if ($mode === 'write' && (!$isWrite || empty($q['allow_write']))) {
                continue;
            }
            if ($mode !== 'write' && $isWrite) {
                continue;
            }
            $out[] = [
                'query_key' => (string)$q['query_key'],
                'description' => (string)($q['description'] ?? ''),
                'connection_name' => (string)($q['connection_name'] ?? 'Test DB'),
                'external_db_id' => (int)($q['external_db_id'] ?? 0),
                'access_mode' => (string)($q['access_mode'] ?? 'public'),
                'allow_write' => !empty($q['allow_write']),
            ];
        }
        return $out;
    }

    public static function savedQuery(string $slug, string $key, string $mode = 'read'): ?array
    {
        $q = self::$queries[$key] ?? null;
        if (!$q) {
            return null;
        }
        $isWrite = ($q['access_mode'] ?? 'public') === 'write';
        if ($mode === 'write' && (!$isWrite || empty($q['allow_write']))) {
            return null;
        }
        if ($mode !== 'write' && $isWrite) {
            return null;
        }
        return $q;
    }

    public static function runSavedQuery(string $slug, string $key, array $values = []): array
    {
        if (self::savedQuery($slug, $key, 'read') === null) {
            throw new RuntimeException("Saved read query '{$key}' is missing or inactive.");
        }
        return self::$queries[$key]['rows'] ?? [];
    }

    public static function runSavedWrite(string $slug, string $key, array $values): int
    {
        if (self::savedQuery($slug, $key, 'write') === null) {
            throw new RuntimeException("Saved write query '{$key}' is missing or inactive.");
        }
        self::$writes[] = ['key' => $key, 'values' => $values];
        return 1;
    }
}
