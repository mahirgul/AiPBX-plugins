<?php

declare(strict_types=1);

/**
 * Pure stateless CSV / text number-list parser for Auto Dialer.
 * Safe to execute inside the isolated DynamicUser systemd + Unix socket runner
 * with network=none (PrivateNetwork=yes).
 */
final class AutoDialerNumberParser
{
    public const MAX_INPUT_BYTES = 4 * 1024 * 1024;
    public const MAX_ROWS = 50000;

    /**
     * @return list<array{phone: string, name: string, notes: string}>
     */
    public static function parseText(string $rawText): array
    {
        if (strlen($rawText) > self::MAX_INPUT_BYTES) {
            throw new \InvalidArgumentException('Number list exceeds maximum allowed size (4 MB).');
        }
        $lines = preg_split('/\R/', $rawText) ?: [];
        $rows = [];
        $first = true;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $delim = (str_contains($line, ';') && !str_contains($line, ',')) ? ';' : ',';
            $parts = str_getcsv($line, $delim, '"', '\\');
            $rawPhone = trim((string) ($parts[0] ?? ''));
            if ($first && preg_match('/^(phone|number|numara|telefon|tel)$/i', $rawPhone)) {
                $first = false;
                continue;
            }
            $first = false;
            $phone = self::normalizeDialablePhone($rawPhone);
            if ($phone === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new \InvalidArgumentException('Number list exceeds maximum allowed row count (' . self::MAX_ROWS . ').');
            }
            $rows[] = [
                'phone' => $phone,
                'name'  => trim((string) ($parts[1] ?? '')),
                'notes' => trim((string) ($parts[2] ?? '')),
            ];
        }
        return $rows;
    }

    /**
     * Normalizes formatting separators and enforces a strict external dialable number
     * (7-15 digits with an optional single leading '+'). Rejects short internal extensions,
     * feature codes (*, #), and malformed strings.
     */
    public static function normalizeDialablePhone(string $raw): string
    {
        $clean = preg_replace('/[\s().-]+/', '', trim($raw)) ?? '';
        if (preg_match('/^\+?[0-9]{7,15}$/D', $clean) !== 1) {
            return '';
        }
        return $clean;
    }
}
