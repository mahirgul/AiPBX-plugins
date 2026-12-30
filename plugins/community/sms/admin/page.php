<?php
/**
 * /plugins/sms admin page: modal-based SMS provider configuration, numbers & user access,
 * and incoming webhook addresses. Available: $plugin, $settings, $masked_settings, $csrf_token.
 */
require_once dirname(__DIR__) . '/lib/Sms.php';

$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$providers = Sms::providers();
$numbers = Sms::numbers();
$users = getDB()->query("SELECT id, full_name, username, extension FROM sys_users ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
$userName = [];
foreach ($users as $u) {
    $userName[(int) $u['id']] = trim($u['full_name'] . ($u['extension'] !== '' ? ' (' . $u['extension'] . ')' : '')) ?: $u['username'];
}

$maskedSettings = is_array($masked_settings ?? null) ? $masked_settings : [];
$schemaList = is_array($schema ?? null) && $schema !== []
    ? $schema
    : (is_array($plugin['settings_schema'] ?? null) ? $plugin['settings_schema'] : []);
if ($schemaList === []) {
    $rawManifest = @file_get_contents(dirname(__DIR__) . '/plugin.json');
    $decodedManifest = is_string($rawManifest) ? json_decode($rawManifest, true) : null;
    if (is_array($decodedManifest['settings_schema'] ?? null)) {
        $schemaList = $decodedManifest['settings_schema'];
    }
}

$providerWhere = [
    'bandwidth' => 'Messaging application → Callback URL (POST)',
    'bulkvs'    => 'Messaging → Messaging Webhooks (HTTP POST)',
    'openapi'   => 'Outbound SMS API (console.openapi.com — no inbound webhook)',
    'plivo'     => 'Application → Message URL, method POST',
    'sinch'     => 'Service plan → Callback URL',
    'telnyx'    => 'Messaging profile → Inbound webhook URL',
    'twilio'    => 'Phone number → Messaging → A message comes in (HTTP POST)',
    'voipms'    => 'DID → SMS/MMS → SMS URL Callback, with the part after "?"',
    'vonage'    => 'Application → Messages → Inbound URL (POST)',
];
$optionalKeys = [
    'openapi_sender'          => true,
    'sinch_region'            => true,
];

$providerCatalog = [];
foreach ($providers as $id => $class) {
    $p = new $class($settings);
    $prefix = $id . '_';
    $fields = [];
    foreach ($schemaList as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = (string) ($item['key'] ?? '');
        if ($key === '' || !str_starts_with($key, $prefix)) {
            continue;
        }
        $isSecret = !empty($item['secret']);
        $rawLabel = (string) ($item['label'] ?? $key);
        $cleanLabel = preg_replace('/^[^:]+:\s*/', '', $rawLabel) ?: $rawLabel;
        $rawVal = (string) ($settings[$key] ?? ($item['default'] ?? ''));
        $maskedVal = '';
        if ($isSecret) {
            $maskedVal = (string) ($maskedSettings[$key] ?? '');
            if ($maskedVal === '' && trim($rawVal) !== '') {
                $maskedVal = '••••••••';
            }
        }
        $fields[] = [
            'key'      => $key,
            'label'    => $cleanLabel,
            'type'     => (string) ($item['type'] ?? 'text'),
            'secret'   => $isSecret,
            'required' => empty($optionalKeys[$key]),
            'default'  => (string) ($item['default'] ?? ''),
            'options'  => is_array($item['options'] ?? null) ? $item['options'] : [],
            'value'    => $isSecret ? '' : $rawVal,
            'masked'   => $maskedVal,
        ];
    }
    $providerCatalog[$id] = [
        'id'           => $id,
        'label'        => $class::label(),
        'configured'   => $p->configured(),
        'webhook_url'  => Sms::webhookUrl($id) . ($id === 'voipms' ? SmsVoipms::CALLBACK_QUERY : ''),
        'webhook_hint' => $providerWhere[$id] ?? '',
        'fields'       => $fields,
    ];
}

$configuredProviders = array_filter($providerCatalog, static fn(array $item): bool => $item['configured']);
$emailNotify = (($settings['email_notify'] ?? '1') === '1');
$chatNotices = (($settings['chat_notices'] ?? '1') === '1');

$pluginHideSettingsTab = true;
$pluginDefaultTab = 'sms-providers';
$pluginTabs = [
    'sms-providers' => ['label' => 'Providers', 'icon' => 'fa-server'],
    'sms-numbers'   => ['label' => 'Numbers', 'icon' => 'fa-hashtag'],
    'sms-webhooks'  => ['label' => 'Webhooks', 'icon' => 'fa-link'],
];
?>
<section id="sms-providers" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-flex u-wrap u-ai-center u-gap-16">
            <form method="post" action="/plugins/sms#sms-providers" class="u-d-inline-flex u-ai-center u-gap-8 u-m-0 no-dirty-track">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="sms_action" value="save_email_notify">
                <label class="u-check-label u-m-0">
                    <input type="checkbox" name="email_notify" value="1" class="u-check" <?php echo $emailNotify ? 'checked' : ''; ?> onchange="this.form.submit()">
                    <span>Email notifications</span>
                </label>
                <?php echo uiHint("E-mail a number's users when a message arrives (at most one mail per conversation in 10 minutes)."); ?>
            </form>
            <form method="post" action="/plugins/sms#sms-providers" class="u-d-inline-flex u-ai-center u-gap-8 u-m-0 no-dirty-track">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="sms_action" value="save_chat_notices">
                <label class="u-check-label u-m-0">
                    <input type="checkbox" name="chat_notices" value="1" class="u-check" <?php echo $chatNotices ? 'checked' : ''; ?> onchange="this.form.submit()">
                    <span>Chat &amp; mobile push</span>
                </label>
                <?php echo uiHint("Send an in-app chat notice and mobile push notification to a number's users when a message arrives."); ?>
            </form>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="smsAddProviderBtn">
            <i class="fas fa-plus" aria-hidden="true"></i> Add Provider
        </button>
    </div>

    <?php echo uiTableOpen(['Provider', 'Webhook URL', ['label' => t('common.actions', 'Actions'), 'class' => 'u-ta-right']], ['search' => false]); ?>
    <?php if ($configuredProviders === []): ?>
        <?php echo uiTableEmptyRow(3, 'No SMS providers configured yet. Click Add Provider to connect one.', 'fa-server'); ?>
    <?php else: ?>
        <?php foreach ($configuredProviders as $prov): ?>
            <tr>
                <td>
                    <strong><?php echo $h($prov['label']); ?></strong>
                    <?php if ($prov['webhook_hint'] !== ''): ?>
                        <?php echo uiHint($prov['webhook_hint']); ?>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="u-d-flex u-ai-center u-gap-6">
                        <code class="u-fs-12 u-word-break-break-all"><?php echo $h($prov['webhook_url']); ?></code>
                        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-sms-copy="<?php echo $h($prov['webhook_url']); ?>" data-tip="Copy URL" aria-label="Copy URL">
                            <i class="fas fa-copy" aria-hidden="true"></i>
                        </button>
                    </div>
                </td>
                <td class="u-ta-right">
                    <div class="table-actions-cell">
                        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-sms-edit-provider="<?php echo $h($prov['id']); ?>" data-tip="<?php echo $h(t('common.edit', 'Edit')); ?>" aria-label="<?php echo $h(t('common.edit', 'Edit')); ?>">
                            <i class="fas fa-edit" aria-hidden="true"></i>
                        </button>
                        <form method="post" action="/plugins/sms#sms-providers" class="u-inline" onsubmit="return confirm(<?php echo $h(json_encode('Remove credentials for ' . $prov['label'] . '?')); ?>);">
                            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                            <input type="hidden" name="sms_action" value="delete_provider">
                            <input type="hidden" name="provider" value="<?php echo $h($prov['id']); ?>">
                            <button type="submit" class="btn btn-icon btn-compact-icon btn-danger btn-sm" data-tip="<?php echo $h(t('common.delete', 'Delete')); ?>" aria-label="<?php echo $h(t('common.delete', 'Delete')); ?>">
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

<section id="sms-numbers" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-6">
            <?php echo uiHint('A number takes messages only when it is listed here. Its users find them under Messages; administrators see every number.'); ?>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="smsAddNumberBtn">
            <i class="fas fa-plus" aria-hidden="true"></i> Add Number
        </button>
    </div>

    <?php echo uiTableOpen(['Number', 'Provider', 'Name', 'Users', ['label' => t('common.actions', 'Actions'), 'class' => 'u-ta-right']], ['search' => false]); ?>
    <?php if ($numbers === []): ?>
        <?php echo uiTableEmptyRow(5, 'No numbers yet. Click Add Number to assign one.', 'fa-hashtag'); ?>
    <?php else: ?>
        <?php foreach ($numbers as $n):
            $numJson = json_encode([
                'id'       => (int) $n['id'],
                'number'   => (string) $n['number'],
                'provider' => (string) $n['provider'],
                'label'    => (string) $n['label'],
                'user_ids' => array_values($n['user_ids']),
            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        ?>
            <tr>
                <td><strong><?php echo $h($n['number']); ?></strong></td>
                <td><?php echo $h(isset($providers[$n['provider']]) ? $providers[$n['provider']]::label() : $n['provider']); ?></td>
                <td><?php echo $h($n['label'] !== '' ? $n['label'] : '—'); ?></td>
                <td><?php echo $h($n['user_ids'] !== [] ? implode(', ', array_map(static fn(int $id): string => $userName[$id] ?? '#' . $id, $n['user_ids'])) : '—'); ?></td>
                <td class="u-ta-right">
                    <div class="table-actions-cell">
                        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-sms-edit-number="<?php echo $h((string) $numJson); ?>" data-tip="<?php echo $h(t('common.edit', 'Edit')); ?>" aria-label="<?php echo $h(t('common.edit', 'Edit')); ?>">
                            <i class="fas fa-edit" aria-hidden="true"></i>
                        </button>
                        <form method="post" action="/plugins/sms#sms-numbers" class="u-inline" onsubmit="return confirm('Delete this number and all its messages?');">
                            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                            <input type="hidden" name="sms_action" value="delete_number">
                            <input type="hidden" name="number_id" value="<?php echo (int) $n['id']; ?>">
                            <button type="submit" class="btn btn-icon btn-compact-icon btn-danger btn-sm" data-tip="<?php echo $h(t('common.delete', 'Delete')); ?>" aria-label="<?php echo $h(t('common.delete', 'Delete')); ?>">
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

<section id="sms-webhooks" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-6">
            <?php echo uiHint('Give your provider the address of its name as the address for incoming messages. The last part is a secret: whoever knows it can post messages here.'); ?>
        </div>
        <form method="post" action="/plugins/sms#sms-webhooks" class="u-m-0" onsubmit="return confirm('The addresses below stop working until you give the new ones to your providers. Continue?');">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="sms_action" value="new_key">
            <button type="submit" class="btn btn-secondary btn-sm">
                <i class="fas fa-key" aria-hidden="true"></i> Make a new secret key
            </button>
        </form>
    </div>

    <?php echo uiTableOpen(['Provider', ['label' => 'Ready', 'class' => 'u-ta-center'], 'Webhook URL', 'Where it goes'], ['search' => false]); ?>
    <?php foreach ($providerCatalog as $prov): ?>
        <tr>
            <td><strong><?php echo $h($prov['label']); ?></strong></td>
            <td class="u-ta-center">
                <?php if ($prov['configured']): ?>
                    <span class="ui-status-icon is-active" data-tip="Configured" aria-label="Configured">
                        <i class="fas fa-check-circle" aria-hidden="true"></i>
                    </span>
                <?php else: ?>
                    <span class="ui-status-icon is-muted" data-tip="Not configured" aria-label="Not configured">
                        <i class="fas fa-minus-circle" aria-hidden="true"></i>
                    </span>
                <?php endif; ?>
            </td>
            <td>
                <div class="u-d-flex u-ai-center u-gap-6">
                    <code class="u-fs-12 u-word-break-break-all"><?php echo $h($prov['webhook_url']); ?></code>
                    <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-sms-copy="<?php echo $h($prov['webhook_url']); ?>" data-tip="Copy URL" aria-label="Copy URL">
                        <i class="fas fa-copy" aria-hidden="true"></i>
                    </button>
                </div>
            </td>
            <td class="u-muted u-fs-12"><?php echo $h($prov['webhook_hint']); ?></td>
        </tr>
    <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</section>

<div class="modal-overlay" id="smsProviderModal">
    <div class="modal-card u-maxw-600">
        <div class="modal-header">
            <h3 class="u-title" id="smsProviderModalTitle"><i class="fas fa-server u-primary"></i> Add SMS Provider</h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" id="smsProviderModalClose" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <form method="post" action="/plugins/sms#sms-providers" autocomplete="off" id="smsProviderForm">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="sms_action" value="save_provider">
                <div class="form-group">
                    <label class="form-label" for="smsProviderSelect">Provider</label>
                    <select name="provider" id="smsProviderSelect" class="form-control" required>
                        <?php foreach ($providerCatalog as $id => $prov): ?>
                            <option value="<?php echo $h($id); ?>"><?php echo $h($prov['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="smsProviderFields"></div>
                <div id="smsProviderWebhookBox" class="ui-callout-info u-mt-12">
                    <div class="u-fw-600 u-mb-4 u-text-main"><i class="fas fa-link u-primary" aria-hidden="true"></i> Webhook URL</div>
                    <div class="u-d-flex u-ai-center u-gap-6">
                        <code id="smsProviderWebhookUrl" class="u-fs-12 u-word-break-break-all u-flex-1"></code>
                        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" id="smsProviderCopyWebhook" data-tip="Copy URL" aria-label="Copy URL">
                            <i class="fas fa-copy" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="smsProviderWebhookHint" class="u-fs-12 u-muted u-mt-6"></div>
                </div>
            </div>
            <?php echo uiModalFooter("UIHelper.closeOverlayModal('smsProviderModal')", t('common.save', 'Save')); ?>
        </form>
    </div>
</div>

<div class="modal-overlay" id="smsNumberModal">
    <div class="modal-card u-maxw-600">
        <div class="modal-header">
            <h3 class="u-title" id="smsNumberModalTitle"><i class="fas fa-hashtag u-primary"></i> Add Number</h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" id="smsNumberModalClose" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <form method="post" action="/plugins/sms#sms-numbers" autocomplete="off" id="smsNumberForm">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="sms_action" value="save_number">
                <input type="hidden" name="number_id" id="smsNumberId" value="0">
                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="smsNumberInput">
                            Number <?php echo uiHint('International E.164 format, e.g. +15551234567.'); ?>
                        </label>
                        <input type="text" name="number" id="smsNumberInput" class="form-control" placeholder="+15551234567" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="smsNumberProvider">Provider</label>
                        <select name="provider" id="smsNumberProvider" class="form-control" required>
                            <?php foreach ($providers as $id => $class): ?>
                                <option value="<?php echo $h($id); ?>"><?php echo $h($class::label()); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="smsNumberLabel">Name (optional)</label>
                    <input type="text" name="label" id="smsNumberLabel" class="form-control" maxlength="60" placeholder="Sales">
                </div>
                <div class="form-group u-mb-0">
                    <label class="form-label" for="smsNumberUsers">
                        Users who read and answer <?php echo uiHint('Administrators always see all numbers.'); ?>
                    </label>
                    <?php if (function_exists('uiCheckPicker')): ?>
                        <?php
                        $smsUserItems = [];
                        foreach ($userName as $id => $name) {
                            $smsUserItems[] = [
                                'value' => (string) $id,
                                'label' => (string) $name,
                            ];
                        }
                        echo uiCheckPicker([
                            'name' => 'user_ids[]',
                            'id' => 'smsNumberUsers',
                            'items' => $smsUserItems,
                            'columns' => 'compact',
                            'max_height' => 180,
                        ]);
                        ?>
                    <?php else: ?>
                        <select name="user_ids[]" id="smsNumberUsers" class="form-control" multiple size="5">
                            <?php foreach ($userName as $id => $name): ?>
                                <option value="<?php echo $id; ?>"><?php echo $h($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
            </div>
            <?php echo uiModalFooter("UIHelper.closeOverlayModal('smsNumberModal')", t('common.save', 'Save')); ?>
        </form>
    </div>
</div>

<script>
(() => {
    const catalog = <?php echo json_encode($providerCatalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
    const providerModal = document.getElementById('smsProviderModal');
    const numberModal = document.getElementById('smsNumberModal');
    if (!providerModal || !numberModal) return;

    // Move modals outside .card (which sets backdrop-filter) so position:fixed covers the viewport,
    // while keeping them inside .content-area so SPA navigation cleans them up automatically.
    [providerModal, numberModal].forEach(modal => {
        const hostCard = modal.closest('.card');
        if (hostCard && hostCard.parentElement) {
            hostCard.parentElement.appendChild(modal);
        }
    });

    const providerSelect = document.getElementById('smsProviderSelect');
    const providerFields = document.getElementById('smsProviderFields');
    const providerTitle = document.getElementById('smsProviderModalTitle');
    const webhookUrlEl = document.getElementById('smsProviderWebhookUrl');
    const webhookHintEl = document.getElementById('smsProviderWebhookHint');
    const copyWebhookBtn = document.getElementById('smsProviderCopyWebhook');

    function copyText(text) {
        if (!text) return;
        if (window.UIHelper && typeof window.UIHelper.copyToClipboard === 'function') {
            window.UIHelper.copyToClipboard(text, 'Copied to clipboard');
            return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).catch(() => {});
        }
    }

    function openModal(modal) {
        if (window.UIHelper && typeof window.UIHelper.openOverlayModal === 'function') {
            window.UIHelper.openOverlayModal(modal);
        } else {
            modal.style.display = 'flex';
            modal.classList.add('active');
        }
    }

    function closeModal(modal) {
        if (window.UIHelper && typeof window.UIHelper.closeOverlayModal === 'function') {
            window.UIHelper.closeOverlayModal(modal);
        } else {
            modal.style.display = 'none';
            modal.classList.remove('active');
        }
    }

    function renderProviderFields(providerId) {
        const prov = catalog[providerId];
        providerFields.textContent = '';
        if (!prov) return;

        prov.fields.forEach(field => {
            const group = document.createElement('div');
            group.className = 'form-group';

            const label = document.createElement('label');
            label.className = 'form-label u-fw-600';
            label.htmlFor = 'sms_field_' + field.key;
            label.textContent = field.label + ' ';

            if (field.secret && field.masked) {
                const badge = document.createElement('span');
                badge.className = 'badge badge-info u-fs-11';
                badge.textContent = field.masked;
                label.appendChild(badge);
            }
            group.appendChild(label);

            if (field.type === 'select') {
                const sel = document.createElement('select');
                sel.id = 'sms_field_' + field.key;
                sel.name = field.key;
                sel.className = 'form-control';
                const current = field.value || field.default || '';
                Object.entries(field.options || {}).forEach(([val, lbl]) => {
                    const opt = document.createElement('option');
                    opt.value = val;
                    opt.textContent = String(lbl);
                    if (val === current) opt.selected = true;
                    sel.appendChild(opt);
                });
                group.appendChild(sel);
            } else {
                const input = document.createElement('input');
                input.id = 'sms_field_' + field.key;
                input.name = field.key;
                input.type = field.secret ? 'password' : 'text';
                input.className = 'form-control';
                input.autocomplete = field.secret ? 'new-password' : 'off';
                if (field.secret) {
                    input.value = '';
                    if (field.masked) {
                        input.placeholder = 'Leave blank to keep existing (' + field.masked + ')';
                    } else if (field.required) {
                        input.required = true;
                    }
                } else {
                    input.value = field.value || '';
                    if (field.required) input.required = true;
                }
                group.appendChild(input);
            }
            providerFields.appendChild(group);
        });

        webhookUrlEl.textContent = prov.webhook_url || '';
        webhookHintEl.textContent = prov.webhook_hint || '';
        webhookHintEl.hidden = !prov.webhook_hint;
        copyWebhookBtn.dataset.url = prov.webhook_url || '';
    }

    function setProviderTitle(providerId, isEdit) {
        const prov = catalog[providerId];
        providerTitle.textContent = '';
        const icon = document.createElement('i');
        icon.className = 'fas fa-server u-primary';
        providerTitle.appendChild(icon);
        const label = (isEdit && prov) ? ' Edit ' + prov.label : ' Add SMS Provider';
        providerTitle.appendChild(document.createTextNode(label));
    }

    function openProviderModal(providerId, isEdit) {
        const ids = Object.keys(catalog);
        const fallback = ids.find(id => !catalog[id].configured) || ids[0] || '';
        const chosen = (providerId && catalog[providerId]) ? providerId : fallback;
        providerSelect.value = chosen;
        setProviderTitle(chosen, isEdit);
        renderProviderFields(chosen);
        openModal(providerModal);
    }

    providerSelect.addEventListener('change', () => {
        const id = providerSelect.value;
        setProviderTitle(id, !!(catalog[id] && catalog[id].configured));
        renderProviderFields(id);
    });

    document.getElementById('smsAddProviderBtn')?.addEventListener('click', () => {
        openProviderModal('', false);
    });
    document.getElementById('smsProviderModalClose')?.addEventListener('click', () => {
        closeModal(providerModal);
    });
    copyWebhookBtn?.addEventListener('click', () => {
        copyText(copyWebhookBtn.dataset.url || '');
    });

    document.querySelectorAll('[data-sms-edit-provider]').forEach(btn => {
        btn.addEventListener('click', () => {
            openProviderModal(btn.dataset.smsEditProvider || '', true);
        });
    });

    document.querySelectorAll('[data-sms-copy]').forEach(btn => {
        btn.addEventListener('click', () => {
            copyText(btn.dataset.smsCopy || '');
        });
    });

    const numId = document.getElementById('smsNumberId');
    const numInput = document.getElementById('smsNumberInput');
    const numProvider = document.getElementById('smsNumberProvider');
    const numLabel = document.getElementById('smsNumberLabel');
    const numUsers = document.getElementById('smsNumberUsers');
    const numTitle = document.getElementById('smsNumberModalTitle');

    function openNumberModal(record) {
        const isEdit = !!(record && record.id);
        numTitle.innerHTML = '';
        const icon = document.createElement('i');
        icon.className = 'fas fa-hashtag u-primary';
        numTitle.appendChild(icon);
        numTitle.appendChild(document.createTextNode(isEdit ? ' Edit Number' : ' Add Number'));
        numId.value = isEdit ? String(record.id) : '0';
        numInput.value = isEdit ? (record.number || '') : '';
        if (isEdit && record.provider) {
            numProvider.value = record.provider;
        } else {
            const firstConfigured = Object.keys(catalog).find(id => catalog[id].configured);
            if (firstConfigured) numProvider.value = firstConfigured;
        }
        numLabel.value = isEdit ? (record.label || '') : '';
        const selectedIds = (isEdit && Array.isArray(record.user_ids) ? record.user_ids : []).map(String);
        if (window.UIHelper && typeof UIHelper.setCheckPickerValues === 'function') {
            UIHelper.setCheckPickerValues('smsNumberUsers', selectedIds);
        } else if (numUsers && numUsers.options) {
            const selected = new Set(selectedIds.map(Number));
            Array.from(numUsers.options).forEach(opt => {
                opt.selected = selected.has(Number(opt.value));
            });
        }
        openModal(numberModal);
        numInput.focus();
    }

    document.getElementById('smsAddNumberBtn')?.addEventListener('click', () => {
        openNumberModal(null);
    });
    document.getElementById('smsNumberModalClose')?.addEventListener('click', () => {
        closeModal(numberModal);
    });
    document.querySelectorAll('[data-sms-edit-number]').forEach(btn => {
        btn.addEventListener('click', () => {
            try {
                openNumberModal(JSON.parse(btn.dataset.smsEditNumber || '{}'));
            } catch (_) {
                openNumberModal(null);
            }
        });
    });
})();
</script>
