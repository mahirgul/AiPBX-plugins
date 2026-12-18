<?php
/**
 * Available here: $plugin, $settings, $csrf_token and the portal helpers. Escape everything printed:
 * template texts come from contributors.
 */
require_once dirname(__DIR__) . '/lib/Templates.php';
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$catalog = ProviderTemplates::scan(dirname(__DIR__) . '/templates');
$templates = $catalog['templates'];
$input = array_filter($_POST, 'is_string');
$requested = $input['provider_template'] ?? $_GET['template'] ?? '';
$chosen = is_string($requested) ? $requested : '';
$template = $templates[$chosen] ?? null;
$preview = null;
$needsLogin = false;
if ($template !== null) {
    $data = ProviderTemplates::trunkData($template, $input);
    $needsLogin = !empty($template['needs_login']) || (int) ($data['registration_enabled'] ?? 0) === 1;
    if (isset($input['provider_template']) && ProviderTemplates::reviewed($template, $data, $_SESSION['provider_template_preview'] ?? null)) {
        $preview = ProviderTemplates::previewRows($template, $data);
    }
}
$countries = class_exists('DialplanRuleService') ? DialplanRuleService::getAllCountries() : [];
uasort($countries, static fn(array $a, array $b): int => strcmp((string) ($a['name_en'] ?? ''), (string) ($b['name_en'] ?? '')));

$pluginTabs = [
    'pt-templates' => ['label' => 'Templates', 'icon' => 'fa-network-wired'],
];
if ($template !== null) {
    $pluginTabs['pt-create'] = ['label' => 'New Trunk', 'icon' => 'fa-plus'];
    $pluginDefaultTab = 'pt-create';
}
if ($catalog['errors'] !== []) {
    $pluginTabs['pt-errors'] = [
        'label' => 'Errors',
        'icon' => 'fa-exclamation-triangle',
        'badge' => (string) count($catalog['errors']),
        'badge_class' => 'badge-danger',
    ];
}
?>
<section id="pt-templates" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-6">
            <?= uiHint('Templates are written by the community. Only those marked as tested have been used with real calls. Preview the settings for a new trunk before creating it; existing trunks keep their own settings.') ?>
        </div>
        <a class="btn btn-secondary btn-sm" href="https://github.com/mahirgul/AiPBX-plugins/tree/main/plugins/community/provider-templates#adding-a-provider" target="_blank" rel="noopener noreferrer">
            <i class="fas fa-code-branch" aria-hidden="true"></i> Contribute a Provider
        </a>
    </div>
    <?php echo uiTableOpen(['Provider', 'Country', 'Tested', ['label' => t('common.actions', 'Actions'), 'class' => 'u-ta-right']]); ?>
        <?php if ($templates === []): ?>
            <?= uiTableEmptyRow(4, 'No usable provider templates found.', 'fa-network-wired') ?>
        <?php endif; ?>
        <?php foreach ($templates as $id => $t): ?>
            <tr>
                <td><strong><?php echo $h($t['name']); ?></strong></td>
                <td><?php echo $h($t['country']); ?></td>
                <td><?php if (!empty($t['tested'])): ?>
                    <span class="badge badge-success"><?php echo $h($t['tested']['date']); ?>, AiPBX <?php echo $h($t['tested']['aipbx']); ?>, @<?php echo $h($t['tested']['by']); ?></span>
                <?php else: ?>
                    <span class="badge badge-warning">Not tested with real calls</span>
                <?php endif; ?></td>
                <td class="u-ta-right">
                    <div class="table-actions-cell">
                        <a class="btn btn-sm btn-secondary" href="/plugins/provider-templates?template=<?php echo $h($id); ?>#pt-create">
                            <i class="fas fa-plus" aria-hidden="true"></i> Use
                        </a>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</section>

<?php if ($template !== null): ?>
<section id="pt-create" class="u-pt-16 u-mb-20">
    <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
        <div class="u-d-inline-flex u-ai-center u-gap-8">
            <span class="u-fw-700 u-fs-15"><?php echo $h($template['name']); ?></span>
            <?php if (!empty($template['country'])): ?>
                <span class="badge badge-secondary"><?php echo $h($template['country']); ?></span>
            <?php endif; ?>
        </div>
        <?php if (!empty($template['docs_url'])): ?>
            <a class="btn btn-secondary btn-sm" href="<?php echo $h($template['docs_url']); ?>" target="_blank" rel="noopener noreferrer">
                <i class="fas fa-book" aria-hidden="true"></i> Provider Docs
            </a>
        <?php endif; ?>
    </div>

    <div class="u-pb-16">
        <?php if (empty($template['tested'])): ?>
            <div class="alert alert-warning">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <span>This template comes from <?php echo $h($template['source']); ?> and was not tested with real calls.</span>
            </div>
        <?php endif; ?>
        <?php if (!empty($template['notes'])): ?>
            <div class="ui-callout-info u-mb-16"><?php echo $h($template['notes']); ?></div>
        <?php endif; ?>

        <form method="POST" autocomplete="off" action="/plugins/provider-templates?template=<?php echo $h($chosen); ?>#pt-create">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="provider_template" value="<?php echo $h($chosen); ?>">
            <div class="u-grid-2">
                <div class="form-group">
                    <label class="form-label" for="ptTrunkName">Trunk name</label>
                    <input type="text" id="ptTrunkName" name="trunk_name" class="form-control" required maxlength="40" pattern="[a-zA-Z0-9_\-]+" value="<?php echo $h($input['trunk_name'] ?? $chosen); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="ptHost">
                        SIP server
                        <?php if (!empty($template['host_hint'])): ?><?php echo uiHint((string) $template['host_hint']); ?><?php endif; ?>
                    </label>
                    <input type="text" id="ptHost" name="host" class="form-control" required maxlength="253" value="<?php echo $h($input['host'] ?? ($template['host'] ?? '')); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="ptFromDomain">
                        SIP domain (optional) <?php echo uiHint('Only if your provider gave you a domain for your account.'); ?>
                    </label>
                    <input type="text" id="ptFromDomain" name="from_domain" class="form-control" maxlength="253" value="<?php echo $h($input['from_domain'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="ptAuthUsername">User name</label>
                    <input type="text" id="ptAuthUsername" name="auth_username" class="form-control" maxlength="80" autocomplete="off" <?php echo $needsLogin ? 'required' : ''; ?> value="<?php echo $h($input['auth_username'] ?? ''); ?>">
                </div>
                <?php if (!empty($template['send_e164'])): ?>
                <div class="form-group">
                    <label class="form-label" for="ptCountryCode">
                        Your country <?php echo uiHint("Numbers are converted to E.164 with this country's dialling plan."); ?>
                    </label>
                    <select id="ptCountryCode" name="country_code" class="form-control" required>
                        <option value=""></option>
                        <?php foreach ($countries as $cc => $country): if (!isset($country['trunk_prefix'], $country['intl_prefix'])) { continue; } ?>
                            <option value="<?php echo $h($cc); ?>" <?php echo (string) ($input['country_code'] ?? '') === (string) $cc ? 'selected' : ''; ?>><?php echo $h($country['name_en'] ?? $cc); ?> (+<?php echo $h($cc); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label class="form-label" for="ptOutboundCid">Outbound caller ID (optional)</label>
                    <input type="text" id="ptOutboundCid" name="outbound_caller_id" class="form-control" maxlength="30" placeholder="+43..." value="<?php echo $h($input['outbound_caller_id'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="ptCidKeepLast">Caller ID: keep the last digits (optional)</label>
                    <input type="number" id="ptCidKeepLast" name="cid_keep_last" class="form-control" min="0" max="20" value="<?php echo $h($input['cid_keep_last'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="ptCidPrepend">Caller ID: prepend (optional)</label>
                    <input type="text" id="ptCidPrepend" name="cid_prepend" class="form-control" maxlength="30" placeholder="+1" value="<?php echo $h($input['cid_prepend'] ?? ''); ?>">
                </div>
            </div>

            <?php if ($preview === null): ?>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" name="provider_action" value="preview">
                        <i class="fas fa-list-check" aria-hidden="true"></i> Preview settings
                    </button>
                </div>
            <?php else: ?>
                <div class="u-mt-20 u-pt-16 u-border-top-1-solid-border-color">
                    <div class="u-d-inline-flex u-ai-center u-gap-6 u-mb-12">
                        <span class="u-fw-700 u-fs-15">Review new trunk settings</span>
                        <?= uiHint('The proposed values include your overrides. Any field absent from the table uses the PBX default.') ?>
                    </div>
                    <?= uiTableOpen(['Field', 'Template value', 'Proposed value'], ['search' => false]) ?>
                        <?php foreach ($preview as $field => [$original, $proposed]): ?>
                            <tr>
                                <td><code><?= $h($field) ?></code></td>
                                <td><?= $original === '' ? '—' : '<code>' . $h($original) . '</code>' ?></td>
                                <td><code><?= $h($proposed) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    <?= uiTableClose() ?>
                    <?php
                    $plan = !empty($data['carrier_e164_country']) && function_exists('trunkE164Plan')
                        ? trunkE164Plan($data['carrier_e164_country']) : null;
                    if ($plan !== null && function_exists('e164DialNumber')):
                        $sample = $plan['trunk'] . '6501234567';
                        $formatted = e164DialNumber($sample, $plan['cc'], $plan['trunk'], $plan['intl']);
                    ?>
                        <div class="ui-callout-info u-mt-12 u-mb-12">E.164 example: <code><?= $h($sample) ?></code> → <code><?= $h($formatted) ?></code></div>
                    <?php endif; ?>
                    <div class="form-group u-mt-16">
                        <label class="form-label" for="provider-password">SIP password</label>
                        <input type="password" id="provider-password" name="auth_password" class="form-control" maxlength="120" autocomplete="new-password" <?= $needsLogin ? 'required' : '' ?>>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-secondary" name="provider_action" value="preview" formnovalidate>
                            <i class="fas fa-sync" aria-hidden="true"></i> Refresh preview
                        </button>
                        <button type="submit" class="btn btn-primary" name="provider_action" value="create">
                            <i class="fas fa-plus" aria-hidden="true"></i> Create the trunk
                        </button>
                    </div>
                </div>
            <?php endif; ?>
        </form>
    </div>
</section>
<?php endif; ?>

<?php if ($catalog['errors'] !== []): ?>
<section id="pt-errors" class="u-pt-16 u-mb-20">
    <?= uiTableOpen(['File', 'Reason'], ['search' => false]) ?>
        <?php foreach ($catalog['errors'] as $file => $problems): ?>
            <tr>
                <td><code><?= $h($file) ?></code></td>
                <td>
                    <ul class="u-m-0 u-pl-20">
                        <?php foreach ($problems as $problem): ?><li><?= $h($problem) ?></li><?php endforeach; ?>
                    </ul>
                </td>
            </tr>
        <?php endforeach; ?>
    <?= uiTableClose() ?>
</section>
<?php endif; ?>
