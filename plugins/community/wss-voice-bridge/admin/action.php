<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WssBridgeStore.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['wss_bridge_action'])) {
        return [];
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }

    $action = (string) $_POST['wss_bridge_action'];

    if ($action === 'add_device') {
        $ext = trim((string) ($_POST['ext'] ?? ''));
        $label = trim((string) ($_POST['label'] ?? ''));
        $res = WssBridgeStore::addDevice($ext, $label, $slug);
        $_SESSION['_wss_bridge_new_token'] = [
            'ext'   => $res['device']['ext'],
            'label' => $res['device']['label'],
            'token' => $res['token'],
        ];
        $sync = WssBridgeStore::syncToDaemon($slug);
        if (!$sync['ok']) {
            return ['message' => 'Client paired. Copy the token below (enable/start the plugin service to sync: ' . $sync['error'] . ').'];
        }
        return ['message' => 'Client paired and synced to the WSS Voice Bridge. Copy the token below — it is only shown once.'];
    }

    if ($action === 'rotate_token') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        $token = WssBridgeStore::rotateToken($id, $slug);
        $ext = '';
        foreach (WssBridgeStore::listDevices($slug) as $d) {
            if (($d['id'] ?? '') === $id) {
                $ext = (string) $d['ext'];
                break;
            }
        }
        $_SESSION['_wss_bridge_new_token'] = ['ext' => $ext, 'label' => '', 'token' => $token];
        $sync = WssBridgeStore::syncToDaemon($slug);
        return ['message' => $sync['ok']
            ? 'Token rotated and old sessions disconnected. Copy the new token below.'
            : 'Token rotated (sync pending: ' . $sync['error'] . ').'];
    }

    if ($action === 'toggle_device') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        $enabled = WssBridgeStore::toggleDevice($id, $slug);
        $sync = WssBridgeStore::syncToDaemon($slug);
        $stateWord = $enabled ? 'enabled' : 'disabled';
        return ['message' => $sync['ok']
            ? "Client {$stateWord} and synced to the bridge."
            : "Client {$stateWord} (sync pending: {$sync['error']})."];
    }

    if ($action === 'delete_device') {
        $id = trim((string) ($_POST['device_id'] ?? ''));
        WssBridgeStore::deleteDevice($id, $slug);
        $sync = WssBridgeStore::syncToDaemon($slug);
        return ['message' => $sync['ok']
            ? 'Client removed and active session closed.'
            : 'Client removed (sync pending: ' . $sync['error'] . ').'];
    }

    if ($action === 'sync_now') {
        $sync = WssBridgeStore::syncToDaemon($slug);
        if (!$sync['ok']) {
            return ['error' => 'Sync failed: ' . $sync['error']];
        }
        return ['message' => sprintf('Synced %d active client(s) to the WSS Voice Bridge daemon.', (int) $sync['configured_devices'])];
    }

    return ['error' => 'Unknown action.'];
};
