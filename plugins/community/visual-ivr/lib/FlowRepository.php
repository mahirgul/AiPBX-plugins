<?php

declare(strict_types=1);

require_once __DIR__ . '/CoreBridge.php';
require_once __DIR__ . '/FlowSchema.php';

/**
 * Visual IVR Flow & Version Repository (`plg_visual_ivr_flows`, `plg_visual_ivr_versions`).
 *
 * Layer 2: Handles flow CRUD, central internal-number conflict validation,
 * draft saving, immutable version snapshots on Publish, one-click rollback,
 * and JSON export/import.
 */
final class VisualIvrFlowRepository
{
    public const INTERNAL_NUMBER_SOURCE = 'visual_ivr';

    /**
     * List all flows with summary counts (nodes, published version, usage count).
     *
     * @return list<array<string, mixed>>
     */
    public static function listFlows(): array
    {
        $rows = getDB()->query(
            'SELECT f.*,
                    (SELECT COUNT(*) FROM plg_visual_ivr_versions v WHERE v.flow_id = f.id) AS version_count
               FROM plg_visual_ivr_flows f
              ORDER BY f.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $decoded = json_decode((string) ($r['draft_json'] ?? ''), true);
            $r['node_count'] = is_array($decoded['nodes'] ?? null) ? count($decoded['nodes']) : 0;
            $r['edge_count'] = is_array($decoded['edges'] ?? null) ? count($decoded['edges']) : 0;
            $r['usage_count'] = self::usageCount((int) $r['id']);
            $r['id'] = (int) $r['id'];
            $r['is_active'] = (int) $r['is_active'];
            $r['published_version_id'] = $r['published_version_id'] !== null ? (int) $r['published_version_id'] : null;
            $r['published_version_num'] = (int) $r['published_version_num'];
            $r['version_count'] = (int) $r['version_count'];
        }
        unset($r);
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public static function findById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $st = getDB()->prepare('SELECT * FROM plg_visual_ivr_flows WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['is_active'] = (int) $row['is_active'];
        $row['published_version_id'] = $row['published_version_id'] !== null ? (int) $row['published_version_id'] : null;
        $row['published_version_num'] = (int) $row['published_version_num'];
        $row['draft'] = VisualIvrFlowSchema::normalize((string) ($row['draft_json'] ?? ''));
        $row['versions'] = self::listVersions($id);
        $row['usage_count'] = self::usageCount($id);
        return $row;
    }

    /**
     * List all active published flows (for DestinationRegistry, Subflow picker, and Compiler).
     *
     * @return list<array<string, mixed>>
     */
    public static function listPublishedActive(): array
    {
        $sql = 'SELECT f.id, f.name, f.internal_number, f.published_version_id, f.published_version_num,
                       v.flow_json AS published_json
                  FROM plg_visual_ivr_flows f
                  JOIN plg_visual_ivr_versions v ON v.id = f.published_version_id
                 WHERE f.is_active = 1
                 ORDER BY f.id ASC';
        return getDB()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Load the immediately previous published version for a flow so in-flight calls
     * started right before a Publish finish smoothly on their original version context.
     *
     * @return array{version_num: int, flow_json: string}|null
     */
    public static function previousPublishedVersion(int $flowId, int $currentVersionNum): ?array
    {
        if ($flowId <= 0 || $currentVersionNum <= 1) {
            return null;
        }
        $st = getDB()->prepare(
            'SELECT version_num, flow_json FROM plg_visual_ivr_versions
              WHERE flow_id = ? AND version_num < ?
              ORDER BY version_num DESC LIMIT 1'
        );
        $st->execute([$flowId, $currentVersionNum]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? ['version_num' => (int) $row['version_num'], 'flow_json' => (string) $row['flow_json']] : null;
    }

    /** @return list<array<string, mixed>> */
    public static function listVersions(int $flowId): array
    {
        $st = getDB()->prepare(
            'SELECT id, flow_id, version_num, note, dialplan_hash, published_by, published_at
               FROM plg_visual_ivr_versions
              WHERE flow_id = ?
              ORDER BY version_num DESC
              LIMIT 50'
        );
        $st->execute([$flowId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['flow_id'] = (int) $r['flow_id'];
            $r['version_num'] = (int) $r['version_num'];
        }
        unset($r);
        return $rows;
    }

    /**
     * Create a new Visual IVR flow from a starter template or provided FlowJson.
     *
     * @param array<string, mixed>|null $initialFlow
     * @return array{id: int, route_warning: ?string}
     */
    public static function create(
        string $name,
        string $description = '',
        string $internalNumber = '',
        ?array $initialFlow = null,
        ?int $userId = null
    ): array {
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            throw new \InvalidArgumentException('Flow name is required (max 120 characters).');
        }
        $description = mb_substr(trim($description), 0, 255, 'UTF-8');
        [$cleanNum, $routeWarning] = self::validateInternalNumber($internalNumber, 0);

        $flow = VisualIvrFlowSchema::normalize($initialFlow ?? VisualIvrFlowSchema::emptyFlow());
        $json = (string) json_encode($flow, JSON_UNESCAPED_UNICODE);

        $st = getDB()->prepare(
            'INSERT INTO plg_visual_ivr_flows (name, description, internal_number, is_active, draft_json, created_by)
             VALUES (?, ?, ?, 1, ?, ?)'
        );
        $st->execute([$name, $description, $cleanNum !== '' ? $cleanNum : null, $json, $userId]);
        return ['id' => (int) getDB()->lastInsertId(), 'route_warning' => $routeWarning];
    }

    /**
     * Update metadata (name, description, optional internal number) and/or draft JSON.
     *
     * @param array<string, mixed>|null $draftFlow
     * @return array{route_warning: ?string, internal_number_changed: bool}
     */
    public static function saveDraft(
        int $id,
        ?string $name = null,
        ?string $description = null,
        ?string $internalNumber = null,
        ?array $draftFlow = null
    ): array {
        $existing = self::findById($id);
        if ($existing === null) {
            throw new \InvalidArgumentException('Flow not found.');
        }

        $newName = $name !== null ? trim($name) : (string) $existing['name'];
        if ($newName === '' || mb_strlen($newName, 'UTF-8') > 120) {
            throw new \InvalidArgumentException('Flow name is required (max 120 characters).');
        }
        $newDesc = $description !== null ? mb_substr(trim($description), 0, 255, 'UTF-8') : (string) $existing['description'];

        $oldNum = (string) ($existing['internal_number'] ?? '');
        $routeWarning = null;
        $newNum = $oldNum;
        if ($internalNumber !== null) {
            [$newNum, $routeWarning] = self::validateInternalNumber($internalNumber, $id);
        }

        $newJson = $draftFlow !== null
            ? (string) json_encode(VisualIvrFlowSchema::normalize($draftFlow), JSON_UNESCAPED_UNICODE)
            : (string) $existing['draft_json'];

        $st = getDB()->prepare(
            'UPDATE plg_visual_ivr_flows
                SET name = ?, description = ?, internal_number = ?, draft_json = ?, updated_at = NOW()
              WHERE id = ?'
        );
        $st->execute([$newName, $newDesc, $newNum !== '' ? $newNum : null, $newJson, $id]);

        return [
            'route_warning' => $routeWarning,
            'internal_number_changed' => $newNum !== $oldNum,
        ];
    }

    /**
     * Validate draft and create an immutable published version snapshot.
     *
     * @return array{ok: bool, version_id?: int, version_num?: int, errors: list<string>, warnings: list<string>}
     */
    public static function publish(int $id, string $note = '', ?int $userId = null): array
    {
        $flowRow = self::findById($id);
        if ($flowRow === null) {
            return ['ok' => false, 'errors' => ['Flow not found.'], 'warnings' => []];
        }

        $publishedIds = array_map(
            static fn(array $r): int => (int) $r['id'],
            self::listPublishedActive()
        );
        $draft = $flowRow['draft'];
        $check = VisualIvrFlowSchema::validate($draft, [
            'currentFlowId' => $id,
            'publishedFlowIds' => $publishedIds,
        ]);
        if (!$check['ok']) {
            return ['ok' => false, 'errors' => $check['errors'], 'warnings' => $check['warnings']];
        }

        $db = getDB();
        $nextVer = (int) $db->query('SELECT COALESCE(MAX(version_num), 0) + 1 FROM plg_visual_ivr_versions WHERE flow_id = ' . (int) $id)->fetchColumn();
        $json = (string) json_encode($draft, JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);
        $noteClean = mb_substr(trim($note), 0, 255, 'UTF-8');

        $st = $db->prepare(
            'INSERT INTO plg_visual_ivr_versions (flow_id, version_num, note, flow_json, dialplan_hash, published_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$id, $nextVer, $noteClean, $json, $hash, $userId]);
        $verId = (int) $db->lastInsertId();

        $db->prepare(
            'UPDATE plg_visual_ivr_flows
                SET published_version_id = ?, published_version_num = ?, updated_at = NOW()
              WHERE id = ?'
        )->execute([$verId, $nextVer, $id]);

        return [
            'ok' => true,
            'version_id' => $verId,
            'version_num' => $nextVer,
            'errors' => [],
            'warnings' => $check['warnings'],
        ];
    }

    /**
     * One-click rollback: restores an earlier version into both draft and published pointer.
     *
     * @return array{ok: bool, version_num?: int, error?: string}
     */
    public static function rollback(int $flowId, int $versionId): array
    {
        $db = getDB();
        $st = $db->prepare('SELECT id, version_num, flow_json FROM plg_visual_ivr_versions WHERE id = ? AND flow_id = ? LIMIT 1');
        $st->execute([$versionId, $flowId]);
        $ver = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ver) {
            return ['ok' => false, 'error' => 'Version not found.'];
        }
        $db->prepare(
            'UPDATE plg_visual_ivr_flows
                SET draft_json = ?, published_version_id = ?, published_version_num = ?, updated_at = NOW()
              WHERE id = ?'
        )->execute([(string) $ver['flow_json'], (int) $ver['id'], (int) $ver['version_num'], $flowId]);

        return ['ok' => true, 'version_num' => (int) $ver['version_num']];
    }

    public static function toggleActive(int $id): ?int
    {
        $row = self::findById($id);
        if ($row === null) {
            return null;
        }
        $newState = $row['is_active'] ? 0 : 1;
        getDB()->prepare('UPDATE plg_visual_ivr_flows SET is_active = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$newState, $id]);
        return $newState;
    }

    public static function duplicate(int $id, ?int $userId = null): int
    {
        $row = self::findById($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Flow not found.');
        }
        $copyName = mb_substr((string) $row['name'] . ' (Copy)', 0, 120, 'UTF-8');
        $created = self::create($copyName, (string) $row['description'], '', $row['draft'], $userId);
        return $created['id'];
    }

    public static function delete(int $id): void
    {
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid flow ID.');
        }
        $used = self::usageCount($id);
        if ($used > 0) {
            throw new \RuntimeException("Cannot delete this flow while {$used} PBX destination(s) still route to it.");
        }
        $db = getDB();
        $db->prepare('DELETE FROM plg_visual_ivr_versions WHERE flow_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM plg_visual_ivr_flows WHERE id = ?')->execute([$id]);
    }

    public static function usageCount(int $flowId): int
    {
        $n = 0;
        try {
            if (class_exists('\PBX\Destinations\DestinationRegistry')) {
                $n += \PBX\Destinations\DestinationRegistry::usageCount('visual_ivr', (string) $flowId);
            }
        } catch (\Throwable $e) {
        }
        $referencesFlow = static function (string $json) use ($flowId): bool {
            $decoded = json_decode($json, true);
            foreach (is_array($decoded['nodes'] ?? null) ? $decoded['nodes'] : [] as $node) {
                $type = (string) ($node['type'] ?? '');
                $data = is_array($node['data'] ?? null) ? $node['data'] : [];
                if ($type === 'subflow' && (int) ($data['flowId'] ?? 0) === $flowId) {
                    return true;
                }
                if ($type === 'transfer' && (string) ($data['destType'] ?? '') === 'visual_ivr' && (int) ($data['destId'] ?? 0) === $flowId) {
                    return true;
                }
            }
            return false;
        };
        try {
            $st = getDB()->prepare(
                'SELECT f.id, f.draft_json, v.flow_json AS published_json
                   FROM plg_visual_ivr_flows f
                   LEFT JOIN plg_visual_ivr_versions v ON v.id = f.published_version_id
                  WHERE f.id <> ?'
            );
            $st->execute([$flowId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $other) {
                if ($referencesFlow((string) ($other['draft_json'] ?? ''))
                    || $referencesFlow((string) ($other['published_json'] ?? ''))) {
                    $n++;
                }
            }
        } catch (\Throwable $e) {
        }
        return $n;
    }

    /**
     * Validate optional internal dial number using AiPBX's central conflict checker.
     *
     * @return array{0: string, 1: ?string} [cleanNumber, outboundRouteWarning]
     */
    private static function validateInternalNumber(string $raw, int $ownerId): array
    {
        $clean = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';
        if ($clean === '') {
            return ['', null];
        }
        if (strlen($clean) < 2 || strlen($clean) > 6) {
            throw new \InvalidArgumentException("Internal number '{$clean}' must be 2–6 digits.");
        }
        if (!function_exists('assertInternalNumberAvailable')) {
            VisualIvrCoreBridge::load('internal_numbers.php');
        }
        if (function_exists('assertInternalNumberAvailable')) {
            assertInternalNumberAvailable($clean, self::INTERNAL_NUMBER_SOURCE, $ownerId);
        }
        $warn = function_exists('internalNumberRouteWarning') ? internalNumberRouteWarning($clean) : null;
        return [$clean, $warn];
    }
}
