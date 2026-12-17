<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/EspBridgeStore.php';

$slug = (string) ($plugin['slug'] ?? EspBridgeStore::SLUG);
$devices = EspBridgeStore::listDevices($slug);
$extensions = EspBridgeStore::listExtensions();
$daemon = EspBridgeStore::fetchDaemonStatus($slug);
$liveMap = $daemon['devices'] ?? [];
$wssUrl = EspBridgeStore::buildWssUrl($slug);
$csrf = getCSRFToken();
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$newToken = null;
if (!empty($_SESSION['_esp_wss_new_token']) && is_array($_SESSION['_esp_wss_new_token'])) {
    $newToken = $_SESSION['_esp_wss_new_token'];
    unset($_SESSION['_esp_wss_new_token']);
}
?>

<div class="card u-mb-16">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-satellite-dish u-primary"></i> ESP32 Cloud WSS Endpoint</div>
        <div class="u-d-flex u-ai-center u-gap-8">
            <?php if (!empty($daemon['ok'])): ?>
                <span class="badge badge-success"><i class="fas fa-circle u-fs-9"></i> Bridge Running (<?php echo count($liveMap); ?> online)</span>
            <?php else: ?>
                <span class="badge badge-warning"><i class="fas fa-circle u-fs-9"></i> Bridge Offline</span>
            <?php endif; ?>
            <form method="POST" class="u-m-0">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                <input type="hidden" name="esp_bridge_action" value="sync_now">
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-sync"></i> Sync Devices</button>
            </form>
        </div>
    </div>

    <div class="u-d-flex u-ai-center u-gap-8 u-wrap u-mb-8">
        <code id="espWssEndpointUrl" class="u-bg-bg-input u-bd-1-solid-border-color u-p-8-12 u-r-8 u-fs-13 u-flex-1"><?php echo $e($wssUrl); ?></code>
        <button type="button" class="btn btn-secondary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('espWssEndpointUrl').textContent).then(()=>{this.innerHTML='<i class=\'fas fa-check\'></i> Copied';setTimeout(()=>{this.innerHTML='<i class=\'fas fa-copy\'></i> Copy URL';},1500);})">
            <i class="fas fa-copy"></i> Copy URL
        </button>
    </div>
    <p class="u-muted u-fs-12 u-m-0">
        Paste this URL and the generated Device Token into your ESP32-S3 Web Portal (<strong>SIP / Cloud → Cloud WSS</strong> mode). All signaling (JSON) and audio (160-byte PCMA / 20 ms) run over TLS port 443; Asterisk SIP/RTP stays strictly on <code>127.0.0.1</code>.
    </p>
</div>

<?php if ($newToken !== null): ?>
<div class="alert alert-success u-mb-16">
    <div class="u-fw-700 u-mb-6"><i class="fas fa-key"></i> New Device Token for Extension <?php echo $e($newToken['ext']); ?> (shown once)</div>
    <div class="u-d-flex u-ai-center u-gap-8 u-wrap">
        <code id="espNewDeviceToken" class="u-bg-bg-card u-bd-1-solid-border-color u-p-8-12 u-r-8 u-fs-13 u-flex-1"><?php echo $e($newToken['token']); ?></code>
        <button type="button" class="btn btn-primary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('espNewDeviceToken').textContent).then(()=>{this.innerHTML='<i class=\'fas fa-check\'></i> Copied';})">
            <i class="fas fa-copy"></i> Copy Token
        </button>
    </div>
</div>
<?php endif; ?>

<div class="card u-mb-16">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-plus-circle u-primary"></i> Pair ESP32 Device</div>
    </div>
    <form method="POST" class="u-d-flex u-gap-12 u-wrap u-ai-end">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="esp_bridge_action" value="add_device">
        <div class="form-group u-m-0 u-flex-1">
            <label class="form-label">Extension</label>
            <select name="ext" class="form-control" required>
                <option value="">— Select extension —</option>
                <?php foreach ($extensions as $ex): ?>
                    <option value="<?php echo $e($ex['extension']); ?>">
                        <?php echo $e($ex['extension'] . ' — ' . $ex['full_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group u-m-0 u-flex-1">
            <label class="form-label">Device Label (optional)</label>
            <input type="text" name="label" class="form-control" maxlength="64" placeholder="e.g. Front Door Intercom">
        </div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-key"></i> Generate Token</button>
    </form>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-microchip u-primary"></i> Paired Devices (<?php echo count($devices); ?>)</div>
    </div>
    <?php if (empty($devices)): ?>
        <p class="u-muted u-fs-13 u-m-0">No ESP32 devices paired yet. Select an extension above to generate a device token.</p>
    <?php else: ?>
        <?php echo uiTableOpen(['Extension', 'Label', 'Token', 'Live Status', 'Firmware', 'Last Ping', ['label' => 'Actions', 'class' => 'u-ta-right']], ['responsive' => true]); ?>
                    <?php foreach ($devices as $d):
                        $ext = (string) $d['ext'];
                        $live = $liveMap[$ext] ?? null;
                        $isEnabled = !empty($d['enabled']);
                        $state = is_array($live) ? (string) ($live['state'] ?? 'idle') : 'offline';
                        $peer = is_array($live) ? (string) ($live['peer'] ?? '') : '';
                    ?>
                    <tr>
                        <td><strong><?php echo $e($ext); ?></strong></td>
                        <td><?php echo $e($d['label'] ?: '—'); ?></td>
                        <td><code><?php echo $e(($d['token_prefix'] ?? '••••••••') . '…'); ?></code></td>
                        <td>
                            <?php if (!$isEnabled): ?>
                                <span class="badge badge-secondary">Disabled</span>
                            <?php elseif ($state === 'connected'): ?>
                                <span class="badge badge-info"><i class="fas fa-phone-volume"></i> In Call<?php echo $peer !== '' ? ' (' . $e($peer) . ')' : ''; ?></span>
                            <?php elseif ($state === 'ringing_in' || $state === 'dialing'): ?>
                                <span class="badge badge-warning"><i class="fas fa-bell"></i> <?php echo $e($state); ?></span>
                            <?php elseif (is_array($live) && !empty($live['online'])): ?>
                                <span class="badge badge-success"><i class="fas fa-circle u-fs-9"></i> Online</span>
                            <?php else: ?>
                                <span class="badge badge-secondary">Offline</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo $e(is_array($live) ? ($live['fw'] ?? '—') : '—'); ?></td>
                        <td><?php echo (is_array($live) && !empty($live['last_ping'])) ? $e(date('H:i:s', (int) $live['last_ping'])) : '—'; ?></td>
                        <td class="u-ta-right">
                            <div class="u-d-inline-flex u-gap-6">
                                <form method="POST" class="u-m-0">
                                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                    <input type="hidden" name="esp_bridge_action" value="rotate_token">
                                    <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                    <button type="submit" class="btn btn-icon btn-secondary btn-sm" data-tip="Rotate Token" aria-label="Rotate Token"><i class="fas fa-rotate"></i></button>
                                </form>
                                <form method="POST" class="u-m-0">
                                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                    <input type="hidden" name="esp_bridge_action" value="toggle_device">
                                    <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                    <button type="submit" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo $isEnabled ? 'Disable' : 'Enable'; ?>" aria-label="<?php echo $isEnabled ? 'Disable' : 'Enable'; ?>">
                                        <i class="fas <?php echo $isEnabled ? 'fa-pause' : 'fa-play'; ?>"></i>
                                    </button>
                                </form>
                                <form method="POST" class="u-m-0" onsubmit="return confirm('Remove this ESP32 device pairing?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                    <input type="hidden" name="esp_bridge_action" value="delete_device">
                                    <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                    <button type="submit" class="btn btn-icon btn-danger btn-sm" data-tip="Delete" aria-label="Delete"><i class="fas fa-trash"></i></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    <?php endif; ?>
</div>
