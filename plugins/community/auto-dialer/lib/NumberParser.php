<?php

declare(strict_types=1);

/**
 * Pure stateless CSV / text number-list parser for Auto Dialer.
 * Safe to execute inside the isolated DynamicUser systemd + Unix socket runner
 * with network=none (PrivateNetwork=yes).
 */
final class AutoDialerNumberParser
{
    /**
     * @return list<array{phone: string, name: string, notes: string}>
     */
    public static function parseText(string $rawText): array
    {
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
            $phone = preg_replace('/[^0-9+]/', '', $rawPhone) ?? '';
            if (strlen($phone) < 3 || strlen($phone) > 40) {
                continue;
            }
            $rows[] = [
                'phone' => $phone,
                'name'  => trim((string) ($parts[1] ?? '')),
                'notes' => trim((string) ($parts[2] ?? '')),
            ];
        }
        return $rows;
    }
}
