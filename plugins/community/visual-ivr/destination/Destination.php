<?php

declare(strict_types=1);

/**
 * First-Class Destination Hook for `visual-ivr` plugin (`hooks.destination = true`).
 *
 * Registers `visual_ivr` inside AiPBX's central DestinationRegistry so Inbound DIDs,
 * Time Conditions, Classic IVRs, Ring Groups, Announcements, etc. can route straight
 * into any published Visual IVR flow, and exposes optional per-flow internal numbers
 * to `src/internal_numbers.php` with full bidirectional conflict detection.
 */

require_once dirname(__DIR__) . '/lib/FlowCompiler.php';

return new class implements \PBX\Destinations\PBXPluginDestinationInterface {
    public function getKey(): string
    {
        return 'visual_ivr';
    }

    public function getName(): string
    {
        $isTr = function_exists('getUserLanguage') && getUserLanguage() === 'tr';
        return '🔀 ' . ($isTr ? 'Görsel IVR' : 'Visual IVR');
    }

    public function getBadgeClass(): string
    {
        return 'badge-purple';
    }

    /** @return list<array{id: string, name: string}> */
    public function getOptions(): array
    {
        try {
            $rows = getDB()->query(
                'SELECT id, name, internal_number, published_version_num
                   FROM plg_visual_ivr_flows
                  WHERE is_active = 1 AND published_version_id IS NOT NULL
                  ORDER BY name ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $label = (string) $r['name'] . ' (v' . (int) $r['published_version_num'] . ')';
                if (!empty($r['internal_number'])) {
                    $label .= ' [' . $r['internal_number'] . ']';
                }
                $out[] = ['id' => (string) (int) $r['id'], 'name' => $label];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function resolve($agi, string $destId): array
    {
        return ['type' => 'visual_ivr', 'id' => (string) (int) $destId];
    }

    public function buildDialplanLines(string $destId, string $origDid = '', int $depth = 0): string
    {
        $id = (int) $destId;
        if ($id <= 0) {
            return '';
        }
        $ctx = VisualIvrFlowCompiler::CONTEXT_PREFIX . $id;
        return " same => n,GotoIf(\$[\${DIALPLAN_EXISTS({$ctx},s,1)} = 1]?{$ctx},s,1)\n"
             . " same => n,Hangup()";
    }

    public function getInternalNumberSourceKey(): string
    {
        return 'visual_ivr';
    }

    public function getInternalNumberUiLabel(): string
    {
        $isTr = function_exists('getUserLanguage') && getUserLanguage() === 'tr';
        return $isTr ? 'Görsel IVR' : 'Visual IVR';
    }

    /** @return list<array{id: int, number: string, label: string, dest_id: string}> */
    public function getInternalNumbers(): array
    {
        try {
            $rows = getDB()->query(
                "SELECT id, name, internal_number
                   FROM plg_visual_ivr_flows
                  WHERE is_active = 1
                    AND published_version_id IS NOT NULL
                    AND internal_number IS NOT NULL
                    AND internal_number <> ''
                  ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $id = (int) $r['id'];
                $out[] = [
                    'id' => $id,
                    'number' => (string) $r['internal_number'],
                    'label' => (string) $r['name'],
                    'dest_id' => (string) $id,
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return list<array{id: int, number: string, label: string}> */
    public function getAllInternalNumbers(): array
    {
        try {
            $rows = getDB()->query(
                "SELECT id, name, internal_number
                   FROM plg_visual_ivr_flows
                  WHERE internal_number IS NOT NULL
                    AND internal_number <> ''
                  ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'number' => (string) $r['internal_number'],
                    'label' => (string) $r['name'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }
};
