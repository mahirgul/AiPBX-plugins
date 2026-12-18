<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/WssBridgeStore.php';

$slug = (string) ($plugin['slug'] ?? WssBridgeStore::SLUG);
$devices = WssBridgeStore::listDevices($slug);
$extensions = WssBridgeStore::listExtensions();
$daemon = WssBridgeStore::fetchDaemonStatus($slug);
$liveMap = $daemon['devices'] ?? [];
$wssUrl = WssBridgeStore::buildWssUrl($slug);
$csrf = getCSRFToken();
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$newToken = null;
if (!empty($_SESSION['_wss_bridge_new_token']) && is_array($_SESSION['_wss_bridge_new_token'])) {
    $newToken = $_SESSION['_wss_bridge_new_token'];
    unset($_SESSION['_wss_bridge_new_token']);
}

$pluginDefaultTab = 'wss-clients';
$pluginTabs = [
    'wss-clients'  => ['label' => 'Clients', 'icon' => 'fa-plug'],
    'wss-endpoint' => ['label' => 'Endpoint', 'icon' => 'fa-satellite-dish'],
];
?>
<section id="wss-clients" class="u-pt-16 u-mb-20">
    <?php if ($newToken !== null): ?>
        <div class="alert alert-success u-mb-16">
            <i class="fas fa-key" aria-hidden="true"></i>
            <div class="u-flex-1">
                <div class="u-fw-700 u-mb-6">New Client Token for Extension <?php echo $e($newToken['ext']); ?> (shown once)</div>
                <div class="u-d-flex u-ai-center u-gap-8 u-wrap">
                    <code id="wssBridgeNewToken" class="u-bg-bg-card u-bd-1-solid-border-color u-p-8-12 u-r-8 u-fs-13 u-flex-1 u-word-break-break-all"><?php echo $e($newToken['token']); ?></code>
                    <button type="button" class="btn btn-primary btn-sm" id="wssCopyNewTokenBtn">
                        <i class="fas fa-copy" aria-hidden="true"></i> Copy Token
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-8">
            <?php if (!empty($daemon['ok'])): ?>
                <span class="badge badge-success"><i class="fas fa-circle u-fs-9" aria-hidden="true"></i> Bridge Running (<?php echo count($liveMap); ?> online)</span>
            <?php else: ?>
                <span class="badge badge-warning"><i class="fas fa-circle u-fs-9" aria-hidden="true"></i> Bridge Offline</span>
            <?php endif; ?>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="wssPairClientBtn">
            <i class="fas fa-plus" aria-hidden="true"></i> Pair Client
        </button>
    </div>

    <?php echo uiTableOpen(['Extension', 'Label', 'Token', 'Live Status', 'Client / FW', 'Last Ping', ['label' => t('common.actions', 'Actions'), 'class' => 'u-ta-right']], ['search' => false]); ?>
        <?php if (empty($devices)): ?>
            <?php echo uiTableEmptyRow(7, 'No WSS clients paired yet. Click Pair Client to generate a client token.', 'fa-plug'); ?>
        <?php else: ?>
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
                            <span class="badge badge-info"><i class="fas fa-phone-volume" aria-hidden="true"></i> In Call<?php echo $peer !== '' ? ' (' . $e($peer) . ')' : ''; ?></span>
                        <?php elseif ($state === 'ringing_in' || $state === 'dialing'): ?>
                            <span class="badge badge-warning"><i class="fas fa-bell" aria-hidden="true"></i> <?php echo $e($state); ?></span>
                        <?php elseif (is_array($live) && !empty($live['online'])): ?>
                            <span class="badge badge-success"><i class="fas fa-circle u-fs-9" aria-hidden="true"></i> Online</span>
                        <?php else: ?>
                            <span class="badge badge-secondary">Offline</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo $e(is_array($live) ? ($live['fw'] ?? '—') : '—'); ?></td>
                    <td><?php echo (is_array($live) && !empty($live['last_ping'])) ? $e(date('H:i:s', (int) $live['last_ping'])) : '—'; ?></td>
                    <td class="u-ta-right">
                        <div class="table-actions-cell">
                            <form method="POST" action="/plugins/wss-voice-bridge#wss-clients" class="u-m-0">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                <input type="hidden" name="wss_bridge_action" value="toggle_device">
                                <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                <button type="submit" class="ui-status-icon ui-status-toggle <?php echo $isEnabled ? 'is-active' : 'is-inactive'; ?>" data-tip="<?php echo $isEnabled ? 'Active — Disable' : 'Disabled — Enable'; ?>" aria-label="<?php echo $isEnabled ? 'Disable' : 'Enable'; ?>">
                                    <i class="fas <?php echo $isEnabled ? 'fa-check-circle' : 'fa-times-circle'; ?>" aria-hidden="true"></i>
                                </button>
                            </form>
                            <form method="POST" action="/plugins/wss-voice-bridge#wss-clients" class="u-m-0">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                <input type="hidden" name="wss_bridge_action" value="rotate_token">
                                <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                <button type="submit" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-tip="Rotate Token" aria-label="Rotate Token">
                                    <i class="fas fa-rotate" aria-hidden="true"></i>
                                </button>
                            </form>
                            <form method="POST" action="/plugins/wss-voice-bridge#wss-clients" class="u-m-0" onsubmit="return confirm('Remove this WSS client pairing?');">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                <input type="hidden" name="wss_bridge_action" value="delete_device">
                                <input type="hidden" name="device_id" value="<?php echo $e($d['id']); ?>">
                                <button type="submit" class="btn btn-icon btn-compact-icon btn-danger btn-sm" data-tip="<?php echo $e(t('common.delete', 'Delete')); ?>" aria-label="<?php echo $e(t('common.delete', 'Delete')); ?>">
                                    <i class="fas fa-trash-alt" aria-hidden="true"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</section>

<section id="wss-endpoint" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-8">
            <?php if (!empty($daemon['ok'])): ?>
                <span class="badge badge-success"><i class="fas fa-circle u-fs-9" aria-hidden="true"></i> Bridge Running (<?php echo count($liveMap); ?> online)</span>
            <?php else: ?>
                <span class="badge badge-warning"><i class="fas fa-circle u-fs-9" aria-hidden="true"></i> Bridge Offline</span>
            <?php endif; ?>
        </div>
        <form method="POST" action="/plugins/wss-voice-bridge#wss-endpoint" class="u-m-0">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="wss_bridge_action" value="sync_now">
            <button type="submit" class="btn btn-secondary btn-sm">
                <i class="fas fa-sync" aria-hidden="true"></i> Sync Clients
            </button>
        </form>
    </div>

    <div class="ui-surface-box u-mb-16">
        <label class="form-label u-fw-600" for="wssBridgeEndpointUrl">WSS Endpoint URL</label>
        <div class="u-d-flex u-ai-center u-gap-8 u-wrap">
            <code id="wssBridgeEndpointUrl" class="u-bg-bg-card u-bd-1-solid-border-color u-p-8-12 u-r-8 u-fs-13 u-flex-1 u-word-break-break-all"><?php echo $e($wssUrl); ?></code>
            <button type="button" class="btn btn-secondary btn-sm" id="wssCopyEndpointBtn">
                <i class="fas fa-copy" aria-hidden="true"></i> Copy URL
            </button>
        </div>
    </div>

    <div class="ui-callout-info">
        Connect any thin WSS voice client (ESP32, Raspberry Pi, IoT intercom, PA speaker, or custom app) to this URL with its token and TLS ALPN <code>http/1.1</code>. All signaling (JSON) and audio (160-byte PCMA / 20 ms) run over TLS port 443; Asterisk SIP/RTP stays strictly on <code>127.0.0.1</code>.
    </div>
</section>

<div class="modal-overlay" id="wssPairClientModal">
    <div class="modal-card u-maxw-520">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-plug u-primary" aria-hidden="true"></i> Pair WSS Client</h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" id="wssPairClientClose" aria-label="<?php echo $e(t('common.close', 'Close')); ?>">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="/plugins/wss-voice-bridge#wss-clients" autocomplete="off">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                <input type="hidden" name="wss_bridge_action" value="add_device">
                <div class="form-group">
                    <label class="form-label" for="wssPairExt">Extension</label>
                    <select name="ext" id="wssPairExt" class="form-control" required>
                        <option value="">— Select extension —</option>
                        <?php foreach ($extensions as $ex): ?>
                            <option value="<?php echo $e($ex['extension']); ?>">
                                <?php echo $e($ex['extension'] . ' — ' . $ex['full_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group u-mb-0">
                    <label class="form-label" for="wssPairLabel">Client Label (optional)</label>
                    <input type="text" name="label" id="wssPairLabel" class="form-control" maxlength="64" placeholder="e.g. Front Door Intercom / ESP32 / RPi">
                </div>
            </div>
            <?php echo uiModalFooter("UIHelper.closeOverlayModal('wssPairClientModal')", 'Generate Token', '', 'fa-key'); ?>
        </form>
    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('wssPairClientModal');
    if (modal) {
        const hostCard = modal.closest('.card');
        if (hostCard && hostCard.parentElement) {
            hostCard.parentElement.appendChild(modal);
        }
    }

    function openPairModal() {
        if (!modal) return;
        if (window.UIHelper && typeof window.UIHelper.openOverlayModal === 'function') {
            window.UIHelper.openOverlayModal(modal);
        } else {
            modal.style.display = 'flex';
            modal.classList.add('active');
        }
        document.getElementById('wssPairExt')?.focus();
    }

    function closePairModal() {
        if (!modal) return;
        if (window.UIHelper && typeof window.UIHelper.closeOverlayModal === 'function') {
            window.UIHelper.closeOverlayModal(modal);
        } else {
            modal.style.display = 'none';
            modal.classList.remove('active');
        }
    }

    function copyElementText(elId, btn, defaultLabel) {
        const el = document.getElementById(elId);
        if (!el) return;
        const text = el.textContent || '';
        const flash = () => {
            if (!btn) return;
            btn.textContent = '';
            const okIcon = document.createElement('i');
            okIcon.className = 'fas fa-check';
            btn.appendChild(okIcon);
            btn.appendChild(document.createTextNode(' Copied'));
            setTimeout(() => {
                btn.textContent = '';
                const copyIcon = document.createElement('i');
                copyIcon.className = 'fas fa-copy';
                btn.appendChild(copyIcon);
                btn.appendChild(document.createTextNode(' ' + defaultLabel));
            }, 1500);
        };
        if (window.UIHelper && typeof window.UIHelper.copyToClipboard === 'function') {
            window.UIHelper.copyToClipboard(text, 'Copied to clipboard');
            flash();
            return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(flash).catch(() => {});
        }
    }

    document.getElementById('wssPairClientBtn')?.addEventListener('click', openPairModal);
    document.getElementById('wssPairClientClose')?.addEventListener('click', closePairModal);
    document.getElementById('wssCopyEndpointBtn')?.addEventListener('click', function () {
        copyElementText('wssBridgeEndpointUrl', this, 'Copy URL');
    });
    document.getElementById('wssCopyNewTokenBtn')?.addEventListener('click', function () {
        copyElementText('wssBridgeNewToken', this, 'Copy Token');
    });
})();
</script>
