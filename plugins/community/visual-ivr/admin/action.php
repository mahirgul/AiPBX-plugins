<?php

declare(strict_types=1);

/**
 * Admin Action Handler for `/plugins/visual-ivr`.
 * Handles both classic form POST actions and authenticated JSON AJAX requests
 * for the Visual IVR Canvas Designer, Encrypted Secret Vault, and Live Simulator.
 */
require_once dirname(__DIR__) . '/lib/FlowSchema.php';
require_once dirname(__DIR__) . '/lib/FlowLogic.php';
require_once dirname(__DIR__) . '/lib/SecretVault.php';
require_once dirname(__DIR__) . '/lib/FlowHttpClient.php';
require_once dirname(__DIR__) . '/lib/FlowSimulator.php';
require_once dirname(__DIR__) . '/lib/CoreBridge.php';
require_once dirname(__DIR__) . '/lib/FlowRepository.php';
require_once dirname(__DIR__) . '/lib/FlowRuntime.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return [];
    }

    // Parse JSON payload when JS calls fetch() with application/json, else fall back to $_POST.
    $payload = $_POST;
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
        if (is_array($decoded)) {
            $payload = $decoded + $payload;
        }
    }

    $action = trim((string) ($payload['vivr_action'] ?? ''));
    if ($action === '') {
        return [];
    }

    $isTr = function_exists('getUserLanguage') && getUserLanguage() === 'tr';
    $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

    // RBAC checks against valid core 'plugins' module actions.
    // Note: `test_api_node` and `simulate_flow` can issue live outbound HTTP requests with
    // decrypted vault secrets, so they require `edit` permission (not read-only).
    if (function_exists('hasModulePermission')) {
        $isDelete = in_array($action, ['delete_flow', 'delete_secret'], true);
        $isReadOnly = in_array($action, ['load_flow', 'validate_flow', 'export_flow', 'list_secrets'], true);
        if ($isDelete && !hasModulePermission('plugins', 'delete')) {
            return ['json' => ['success' => false, 'error' => t('auth.forbidden', 'Permission denied')]];
        }
        if (!$isReadOnly && !$isDelete && !hasModulePermission('plugins', 'edit')) {
            return ['json' => ['success' => false, 'error' => t('auth.forbidden', 'Permission denied')]];
        }
    }

    $syncFlowDialplan = static function (bool $syncInternalNumbers = false) use ($slug, $settings, $userId): ?string {
        VisualIvrCoreBridge::load('pending_sync.php');
        if ($syncInternalNumbers) {
            VisualIvrCoreBridge::load('sync/SyncInternalNumbers.php');
        }
        try {
            $syncFile = dirname(__DIR__) . '/sync/Sync.php';
            if (is_file($syncFile)) {
                $fn = require $syncFile;
                if (is_callable($fn)) {
                    $fn($slug, $settings);
                }
            }
            if ($syncInternalNumbers) {
                if (function_exists('syncInternalNumbers')) {
                    syncInternalNumbers();
                } elseif (function_exists('markPendingSync')) {
                    markPendingSync('internal_numbers', 'plugin', $slug, 'Visual IVR internal numbers', 'update', $userId);
                }
            }
            return null;
        } catch (\Throwable $e) {
            // Queue for next Apply if live Asterisk reload is unavailable.
            if (function_exists('markPendingSync')) {
                try {
                    markPendingSync('general_dialplan', 'plugin', $slug, 'Visual IVR dialplan', 'update', $userId);
                    if ($syncInternalNumbers) {
                        markPendingSync('internal_numbers', 'plugin', $slug, 'Visual IVR internal numbers', 'update', $userId);
                    }
                } catch (\Throwable $ignore) {
                }
            }
            return $e->getMessage();
        }
    };

    try {
        switch ($action) {
            case 'create_flow': {
                $name = (string) ($payload['name'] ?? '');
                $desc = (string) ($payload['description'] ?? '');
                $intNum = (string) ($payload['internal_number'] ?? '');
                $tplKey = (string) ($payload['template'] ?? 'blank');
                $templates = VisualIvrFlowSchema::starterTemplates($isTr ? 'tr' : 'en');
                $initial = isset($templates[$tplKey]) ? $templates[$tplKey]['flow'] : VisualIvrFlowSchema::emptyFlow();

                $res = VisualIvrFlowRepository::create($name, $desc, $intNum, $initial, $userId);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $res['id'], "Created Visual IVR flow: {$name}", 'create', $userId);
                return ['json' => [
                    'success' => true,
                    'id' => $res['id'],
                    'route_warning' => $res['route_warning'],
                    'flow' => VisualIvrFlowRepository::findById($res['id']),
                ]];
            }

            case 'load_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $flow = VisualIvrFlowRepository::findById($id);
                if ($flow === null) {
                    return ['json' => ['success' => false, 'error' => $isTr ? 'Akış bulunamadı.' : 'Flow not found.']];
                }
                $publishedIds = array_map(static fn(array $r): int => (int) $r['id'], VisualIvrFlowRepository::listPublishedActive());
                $validation = VisualIvrFlowSchema::validate($flow['draft'], ['currentFlowId' => $id, 'publishedFlowIds' => $publishedIds]);
                return ['json' => [
                    'success' => true,
                    'flow' => $flow,
                    'validation' => $validation,
                    'secrets' => VisualIvrSecretVault::listAll(),
                    'published_flows' => array_values(array_map(
                        static fn(array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'version_num' => (int) $r['published_version_num']],
                        VisualIvrFlowRepository::listPublishedActive()
                    )),
                ]];
            }

            case 'save_draft': {
                $id = (int) ($payload['id'] ?? 0);
                $name = array_key_exists('name', $payload) ? (string) $payload['name'] : null;
                $desc = array_key_exists('description', $payload) ? (string) $payload['description'] : null;
                $intNum = array_key_exists('internal_number', $payload) ? (string) $payload['internal_number'] : null;
                $draftRaw = $payload['flow'] ?? null;
                $draftArr = is_string($draftRaw) ? json_decode($draftRaw, true) : (is_array($draftRaw) ? $draftRaw : null);

                $res = VisualIvrFlowRepository::saveDraft($id, $name, $desc, $intNum, $draftArr);
                $updated = VisualIvrFlowRepository::findById($id);
                $publishedIds = array_map(static fn(array $r): int => (int) $r['id'], VisualIvrFlowRepository::listPublishedActive());
                $validation = $updated ? VisualIvrFlowSchema::validate($updated['draft'], ['currentFlowId' => $id, 'publishedFlowIds' => $publishedIds]) : ['ok' => false, 'errors' => [], 'warnings' => []];

                $syncWarn = null;
                if ($res['internal_number_changed'] && $updated && $updated['published_version_id'] !== null) {
                    $syncWarn = $syncFlowDialplan(true);
                }

                writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, 'Saved Visual IVR draft #' . $id, 'update', $userId);
                return ['json' => [
                    'success' => true,
                    'flow' => $updated,
                    'validation' => $validation,
                    'route_warning' => $res['route_warning'],
                    'sync_warning' => $syncWarn,
                ]];
            }

            case 'validate_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $draftRaw = $payload['flow'] ?? null;
                $draftArr = is_string($draftRaw) ? json_decode($draftRaw, true) : (is_array($draftRaw) ? $draftRaw : []);
                $norm = VisualIvrFlowSchema::normalize($draftArr);
                $publishedIds = array_map(static fn(array $r): int => (int) $r['id'], VisualIvrFlowRepository::listPublishedActive());
                $validation = VisualIvrFlowSchema::validate($norm, ['currentFlowId' => $id, 'publishedFlowIds' => $publishedIds]);
                return ['json' => ['success' => true, 'validation' => $validation]];
            }

            case 'publish_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $note = (string) ($payload['note'] ?? '');
                $beforeFlow = VisualIvrFlowRepository::findById($id);
                $hadNum = !empty($beforeFlow['internal_number']);
                $numChanged = false;
                // Save latest canvas state first if included in request.
                if (array_key_exists('flow', $payload) || array_key_exists('name', $payload)) {
                    $draftRaw = $payload['flow'] ?? null;
                    $draftArr = is_string($draftRaw) ? json_decode($draftRaw, true) : (is_array($draftRaw) ? $draftRaw : null);
                    $savedDraft = VisualIvrFlowRepository::saveDraft(
                        $id,
                        array_key_exists('name', $payload) ? (string) $payload['name'] : null,
                        array_key_exists('description', $payload) ? (string) $payload['description'] : null,
                        array_key_exists('internal_number', $payload) ? (string) $payload['internal_number'] : null,
                        $draftArr
                    );
                    $numChanged = !empty($savedDraft['internal_number_changed']);
                }

                $pub = VisualIvrFlowRepository::publish($id, $note, $userId);
                if (!$pub['ok']) {
                    return ['json' => [
                        'success' => false,
                        'error' => $isTr ? 'Doğrulama hataları nedeniyle yayınlanamadı.' : 'Cannot publish due to validation errors.',
                        'validation' => ['ok' => false, 'errors' => $pub['errors'], 'warnings' => $pub['warnings']],
                    ]];
                }

                $flow = VisualIvrFlowRepository::findById($id);
                $hasNum = !empty($flow['internal_number']);
                $syncErr = $syncFlowDialplan($hasNum || $hadNum || $numChanged);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, "Published Visual IVR #{$id} v{$pub['version_num']}", 'update', $userId);

                return ['json' => [
                    'success' => true,
                    'version_num' => $pub['version_num'],
                    'flow' => $flow,
                    'warnings' => $pub['warnings'],
                    'sync_warning' => $syncErr,
                ]];
            }

            case 'rollback_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $versionId = (int) ($payload['version_id'] ?? 0);
                $beforeFlow = VisualIvrFlowRepository::findById($id);
                $hadNum = !empty($beforeFlow['internal_number']);
                $res = VisualIvrFlowRepository::rollback($id, $versionId);
                if (!$res['ok']) {
                    return ['json' => ['success' => false, 'error' => $res['error'] ?? 'Rollback failed']];
                }
                $flow = VisualIvrFlowRepository::findById($id);
                $syncErr = $syncFlowDialplan(!empty($flow['internal_number']) || $hadNum);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, "Rolled back Visual IVR #{$id} to v{$res['version_num']}", 'update', $userId);
                return ['json' => [
                    'success' => true,
                    'version_num' => $res['version_num'],
                    'flow' => $flow,
                    'sync_warning' => $syncErr,
                ]];
            }

            case 'simulate_flow': {
                $draftRaw = $payload['flow'] ?? null;
                $draftArr = is_string($draftRaw) ? json_decode($draftRaw, true) : (is_array($draftRaw) ? $draftRaw : []);
                $dtmfStr = trim((string) ($payload['dtmf'] ?? ''));
                $dtmfSeq = $dtmfStr === '' ? [] : array_values(array_map('trim', explode(',', $dtmfStr)));
                $mockRaw = trim((string) ($payload['mock_api'] ?? ''));
                $mockApi = [];
                if ($mockRaw !== '') {
                    $decodedMock = json_decode($mockRaw, true);
                    if (!is_array($decodedMock)) {
                        return ['json' => ['success' => false, 'error' => $isTr ? 'Mock API JSON geçersiz.' : 'Invalid Mock API JSON.']];
                    }
                    $mockApi = $decodedMock;
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                $sim = VisualIvrFlowSimulator::simulate($draftArr, [
                    'caller' => (string) ($payload['caller'] ?? '05551234567'),
                    'did' => (string) ($payload['did'] ?? '8501234567'),
                    'time' => (string) ($payload['time'] ?? ''),
                    'language' => (string) ($settings['default_language'] ?? 'tr'),
                    'scheduleOverride' => (string) ($payload['schedule_override'] ?? 'auto'),
                    'dtmfSequence' => $dtmfSeq,
                    'mockApiResponses' => $mockApi,
                    'directoryExtensions' => VisualIvrFlowRuntime::loadActiveExtensions(),
                    'subflowLoader' => static function (int $subId): ?array {
                        $row = VisualIvrFlowRepository::findById($subId);
                        if (!$row || $row['published_version_id'] === null) {
                            return null;
                        }
                        $st = getDB()->prepare('SELECT flow_json FROM plg_visual_ivr_versions WHERE id = ? LIMIT 1');
                        $st->execute([(int) $row['published_version_id']]);
                        $raw = $st->fetchColumn();
                        return is_string($raw) && $raw !== '' ? VisualIvrFlowSchema::normalize($raw) : null;
                    },
                    'maxSteps' => max(20, min(1000, (int) ($settings['max_flow_steps'] ?? 300))),
                    'defaultTimeoutMs' => max(500, min(10000, (int) ($settings['api_default_timeout_ms'] ?? 3000))),
                ]);
                return ['json' => ['success' => true, 'simulation' => $sim]];
            }

            case 'test_api_node': {
                $nodeRaw = $payload['node_data'] ?? [];
                $nodeData = is_string($nodeRaw) ? (json_decode($nodeRaw, true) ?: []) : (is_array($nodeRaw) ? $nodeRaw : []);
                $sampleVarsRaw = $payload['sample_vars'] ?? [];
                $sampleVars = is_string($sampleVarsRaw) ? (json_decode($sampleVarsRaw, true) ?: []) : (is_array($sampleVarsRaw) ? $sampleVarsRaw : []);
                $vars = array_merge([
                    'caller' => '05551234567',
                    'did' => '8501234567',
                    'time' => date('H:i'),
                    'date' => date('Y-m-d'),
                    'lang' => (string) ($settings['default_language'] ?? 'tr'),
                ], is_array($sampleVars) ? $sampleVars : []);
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                $defaultTimeoutMs = max(500, min(10000, (int) ($settings['api_default_timeout_ms'] ?? 3000)));
                $res = VisualIvrHttpClient::execute($nodeData, $vars, $defaultTimeoutMs);
                return ['json' => ['success' => true, 'result' => $res]];
            }

            case 'import_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $rawJson = (string) ($payload['json'] ?? '');
                $decoded = json_decode($rawJson, true);
                if (!is_array($decoded)) {
                    return ['json' => ['success' => false, 'error' => $isTr ? 'Geçersiz JSON dosyası.' : 'Invalid JSON payload.']];
                }
                $flowPayload = is_array($decoded['flow'] ?? null) ? $decoded['flow'] : $decoded;
                $norm = VisualIvrFlowSchema::normalize($flowPayload);
                if ($id > 0) {
                    VisualIvrFlowRepository::saveDraft($id, null, null, null, $norm);
                    writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, "Imported JSON into Visual IVR #{$id}", 'update', $userId);
                    return ['json' => ['success' => true, 'flow' => VisualIvrFlowRepository::findById($id)]];
                }
                $impName = trim((string) ($decoded['name'] ?? ($payload['name'] ?? ($isTr ? 'İçe Aktarılan Akış' : 'Imported Flow'))));
                $created = VisualIvrFlowRepository::create($impName, (string) ($decoded['description'] ?? ''), '', $norm, $userId);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $created['id'], "Imported new Visual IVR: {$impName}", 'create', $userId);
                return ['json' => ['success' => true, 'id' => $created['id'], 'flow' => VisualIvrFlowRepository::findById($created['id'])]];
            }

            case 'toggle_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $state = VisualIvrFlowRepository::toggleActive($id);
                if ($state === null) {
                    return ['error' => $isTr ? 'Akış bulunamadı.' : 'Flow not found.'];
                }
                $syncFlowDialplan(true);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, "Toggled Visual IVR #{$id} -> " . ($state ? 'active' : 'inactive'), 'update', $userId);
                return ['message' => $isTr ? 'Akış durumu güncellendi.' : 'Flow status updated.'];
            }

            case 'duplicate_flow': {
                $id = (int) ($payload['id'] ?? 0);
                $newId = VisualIvrFlowRepository::duplicate($id, $userId);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $newId, "Duplicated Visual IVR #{$id} -> #{$newId}", 'create', $userId);
                return ['message' => $isTr ? 'Akış kopyalandı.' : 'Flow duplicated.'];
            }

            case 'delete_flow': {
                $id = (int) ($payload['id'] ?? 0);
                VisualIvrFlowRepository::delete($id);
                $syncFlowDialplan(true);
                writeAuditLog('plugins', 'visual_ivr_flow', (string) $id, "Deleted Visual IVR #{$id}", 'delete', $userId);
                return ['message' => $isTr ? 'Akış silindi.' : 'Flow deleted.'];
            }

            case 'save_secret': {
                $secId = isset($payload['secret_id']) && (int) $payload['secret_id'] > 0 ? (int) $payload['secret_id'] : null;
                $sName = (string) ($payload['secret_name'] ?? '');
                $sDesc = (string) ($payload['secret_description'] ?? '');
                $sVal = (string) ($payload['secret_value'] ?? '');
                $savedId = VisualIvrSecretVault::save($secId, $sName, $sDesc, $sVal, $userId);
                writeAuditLog('plugins', 'visual_ivr_secret', (string) $savedId, "Saved Visual IVR secret: {$sName}", $secId ? 'update' : 'create', $userId);
                if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                    return ['json' => ['success' => true, 'id' => $savedId, 'secrets' => VisualIvrSecretVault::listAll()]];
                }
                return ['message' => $isTr ? 'Secret şifrelenerek kaydedildi.' : 'Encrypted secret saved.'];
            }

            case 'delete_secret': {
                $secId = (int) ($payload['secret_id'] ?? 0);
                VisualIvrSecretVault::delete($secId);
                writeAuditLog('plugins', 'visual_ivr_secret', (string) $secId, "Deleted Visual IVR secret #{$secId}", 'delete', $userId);
                if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                    return ['json' => ['success' => true, 'secrets' => VisualIvrSecretVault::listAll()]];
                }
                return ['message' => $isTr ? 'Secret silindi.' : 'Secret deleted.'];
            }

            case 'list_secrets':
                return ['json' => ['success' => true, 'secrets' => VisualIvrSecretVault::listAll()]];

            default:
                return ['json' => ['success' => false, 'error' => 'Unknown action']];
        }
    } catch (\Throwable $e) {
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || str_contains($contentType, 'application/json')) {
            return ['json' => ['success' => false, 'error' => $e->getMessage()]];
        }
        return ['error' => $e->getMessage()];
    }
};
