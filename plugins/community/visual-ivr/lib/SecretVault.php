<?php

declare(strict_types=1);

/**
 * Encrypted Secret Vault for Visual IVR API nodes (`plg_visual_ivr_secrets`).
 *
 * Layer 2: Uses AiPBX core `SecretBox` (AES-256-GCM / authenticated encryption).
 * Plaintext secrets are NEVER returned to the UI and NEVER written into flow JSON.
 */
final class VisualIvrSecretVault
{
    /**
     * List all secrets with masked metadata only (never returns plaintext).
     *
     * @return list<array{id: int, name: string, description: string, updated_at: string}>
     */
    public static function listAll(): array
    {
        $rows = getDB()->query(
            'SELECT id, name, description, updated_at FROM plg_visual_ivr_secrets ORDER BY name ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'description' => (string) $r['description'],
                'updated_at' => (string) $r['updated_at'],
            ];
        }
        return $out;
    }

    /** Create or update an encrypted secret. Blank value on update preserves existing ciphertext. */
    public static function save(?int $id, string $name, string $description, string $plainValue, ?int $userId = null): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 100) {
            throw new \InvalidArgumentException('Secret name is required (max 100 characters).');
        }
        $description = mb_substr(trim($description), 0, 255, 'UTF-8');
        $db = getDB();

        if ($id !== null && $id > 0) {
            if ($plainValue !== '') {
                $enc = self::encrypt($plainValue);
                $st = $db->prepare('UPDATE plg_visual_ivr_secrets SET name = ?, description = ?, value_enc = ?, updated_at = NOW() WHERE id = ?');
                $st->execute([$name, $description, $enc, $id]);
            } else {
                $st = $db->prepare('UPDATE plg_visual_ivr_secrets SET name = ?, description = ?, updated_at = NOW() WHERE id = ?');
                $st->execute([$name, $description, $id]);
            }
            return $id;
        }

        if ($plainValue === '') {
            throw new \InvalidArgumentException('Secret value is required when creating a new secret.');
        }
        $enc = self::encrypt($plainValue);
        $st = $db->prepare('INSERT INTO plg_visual_ivr_secrets (name, description, value_enc, created_by) VALUES (?, ?, ?, ?)');
        $st->execute([$name, $description, $enc, $userId]);
        return (int) $db->lastInsertId();
    }

    public static function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $st = getDB()->prepare('DELETE FROM plg_visual_ivr_secrets WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /** Decrypt secret value server-side only (for live API execution / test call). */
    public static function decryptById(int $id): ?string
    {
        if ($id <= 0) {
            return null;
        }
        $st = getDB()->prepare('SELECT value_enc FROM plg_visual_ivr_secrets WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $enc = $st->fetchColumn();
        if (!is_string($enc) || $enc === '') {
            return null;
        }
        return self::decrypt($enc);
    }

    private static function ensureSecretBox(): void
    {
        if (!class_exists('SecretBox', false)) {
            $coreFile = dirname(__DIR__, 4) . '/web/src/secret_box.php';
            if (is_file($coreFile)) {
                require_once $coreFile;
            } elseif (defined('APP_ROOT') && is_file(APP_ROOT . '/src/secret_box.php')) {
                require_once APP_ROOT . '/src/secret_box.php';
            }
        }
    }

    private static function encrypt(string $plain): string
    {
        self::ensureSecretBox();
        if (!class_exists('SecretBox', false)) {
            throw new \RuntimeException('Core SecretBox encryption helper is unavailable.');
        }
        return SecretBox::encrypt($plain);
    }

    private static function decrypt(string $cipher): ?string
    {
        self::ensureSecretBox();
        if (!class_exists('SecretBox', false)) {
            return null;
        }
        try {
            $plain = SecretBox::decrypt($cipher);
            return is_string($plain) ? $plain : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
