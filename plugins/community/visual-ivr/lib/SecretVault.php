<?php

declare(strict_types=1);

require_once __DIR__ . '/CoreBridge.php';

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

    /**
     * Return names of flows (drafts or active published versions) referencing secret #$id.
     *
     * @return list<string>
     */
    public static function referencedByFlows(int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        $db = getDB();
        $usedBy = [];
        $checkJson = static function (string $rawJson, int $secretId): bool {
            $decoded = json_decode($rawJson, true);
            if (!is_array($decoded) || !is_array($decoded['nodes'] ?? null)) {
                return false;
            }
            foreach ($decoded['nodes'] as $n) {
                $d = is_array($n['data'] ?? null) ? $n['data'] : [];
                if (($d['authType'] ?? 'none') !== 'none' && (int) ($d['secretId'] ?? 0) === $secretId) {
                    return true;
                }
            }
            return false;
        };

        $rows = $db->query(
            'SELECT f.id, f.name, f.draft_json, v.flow_json AS published_json
               FROM plg_visual_ivr_flows f
          LEFT JOIN plg_visual_ivr_versions v ON v.id = f.published_version_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $hit = (is_string($r['draft_json'] ?? null) && $checkJson($r['draft_json'], $id))
                || (is_string($r['published_json'] ?? null) && $checkJson($r['published_json'], $id));
            if ($hit) {
                $usedBy[] = (string) ($r['name'] ?: ('#' . (int) $r['id']));
            }
        }
        return $usedBy;
    }

    public static function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $usedBy = self::referencedByFlows($id);
        if ($usedBy !== []) {
            throw new \RuntimeException('Secret is still referenced by flow(s): ' . implode(', ', $usedBy));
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
        if (!class_exists('SecretBox')) {
            VisualIvrCoreBridge::load('secret_box.php');
        }
    }

    private static function encrypt(string $plain): string
    {
        self::ensureSecretBox();
        if (!class_exists('SecretBox')) {
            throw new \RuntimeException('Core SecretBox encryption helper is unavailable.');
        }
        return SecretBox::encrypt($plain);
    }

    private static function decrypt(string $cipher): ?string
    {
        self::ensureSecretBox();
        if (!class_exists('SecretBox')) {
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
