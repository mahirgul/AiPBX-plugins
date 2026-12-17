<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/EspBridgeStore.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['esp_bridge_action'])) {
        return [];
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }

    $action = (string) $_POST['esp_bridge_action'];

    if ($action === 'add_device') {
        $ext = trim((string) ($_POST['ext'] ?? ''));
        $label = trim((string) ($_POST['label'] ?? ''));
        $res = EspBridgeStore::addDevice($ext, $label, $slug);
        $_SESSION['_esp_wss_new_token'] = [
            'ext'   => $res['device']['ext'],
            'label' => $res['device']['label'],
            'token' => $res['token'],
        ];
        $sync = EspBridgeStore::syncToDaemon($slug);
        if (!$sync['ok']) {
            return ['message' => 'Device paired. Copy the token below (enable/start the plugin service to sync: ' . $sync['error'] . ').'];
        }
        return ['message' => 'Device paired and synced to the WSS bridge. Copy the token below — it is only shown once.'];
    }

    if ($action === 'rotate_token') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        $token = EspBridgeStore::rotateToken($id, $slug);
        $ext = '';
        foreach (EspBridgeStore::listDevices($slug) as $d) {
            if (($d['id'] ?? '') === $id) {
                $ext = (string) $d['ext'];
                break;
            }
        }
        $_SESSION['_esp_wss_new_token'] = ['ext' => $ext, 'label' => '', 'token' => $token];
        $sync = EspBridgeStore::syncToDaemon($slug);
        return ['message' => $sync['ok']
            ? 'Token rotated and old sessions disconnected. Copy the new token below.'
            : 'Token rotated (sync pending: ' . $sync['error'] . ').'];
    }

    if ($action === 'toggle_device') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        $enabled = EspBridgeStore::toggleDevice($id, $slug);
        $sync = EspBridgeStore::syncToDaemon($slug);
        $stateWord = $enabled ? 'enabled' : 'disabled';
        return ['message' => $sync['ok']
            ? "Device {$stateWord} and synced to the bridge."
            : "Device {$stateWord} (sync pending: {$sync['error']})."];
    }

    if ($action === 'delete_device') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        EspBridgeStore::deleteDevice($id, $slug);
        $sync = EspBridgeStore::syncToDaemon($slug);
        return ['message' => $sync['ok']
            ? 'Device removed and active session closed.'
            : 'Device removed (sync pending: ' . $sync['error'] . ').'];
    }

    if ($action === 'sync_now') {
        $sync = EspBridgeStore::syncToDaemon($slug);
        if (!$sync['ok']) {
            return ['error' => 'Sync failed: ' . $sync['error']];
        }
        return ['message' => sprintf('Synced %d active device(s) to the WSS bridge daemon.', (int) $sync['configured_devices'])];
    }

    return ['error' => 'Unknown action.'];
};
