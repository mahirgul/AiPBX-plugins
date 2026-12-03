<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
if (empty($plugin['enabled'])) {
    return;
}
$inbox = new WhatsAppInbox(getDB());
$numbers = $inbox->numbers();
$agents = $inbox->users();
$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$callback = WhatsAppWebhook::baseUrl() . '/api/plugins/whatsapp/webhook';
?>
<div data-messaging-admin class="card">
    <div class="ui-tabs" role="tablist" data-admin-tabs aria-label="WhatsApp settings" hidden>
        <button type="button" class="ui-tab active" id="wa-connection-tab" aria-controls="wa-connection"><i class="fas fa-plug"></i> <span>Connection</span></button>
        <button type="button" class="ui-tab" id="wa-inboxes-tab" aria-controls="wa-inboxes"><i class="fas fa-inbox"></i> <span>Inboxes &amp; agents</span></button>
    </div>
    <section id="wa-connection" class="u-p-20" data-admin-panel data-tab-pane>
        <div class="card u-mb-20" data-connection-settings hidden></div>
        <div class="card u-mb-20" id="wa-admin">
            <div class="card-header"><div class="card-title">Meta webhook</div></div>
            <div class="u-p-16">
                <label for="wa-webhook">Callback URL</label>
                <input id="wa-webhook" class="form-control" readonly value="<?= $h($callback) ?>">
                <button type="button" class="btn btn-secondary btn-sm u-mt-10" id="wa-copy" data-copy-from="wa-webhook" hidden>Copy URL</button>
            </div>
        </div>
    </section>

    <section id="wa-inboxes" class="u-p-20" data-admin-panel data-tab-pane>
        <?php foreach ([...$numbers, ['id' => 0, 'label' => '', 'phone_number_id' => '', 'waba_id' => '', 'display_number' => '', 'enabled' => 1, 'agents' => []]] as $number): ?>
            <details class="card u-mb-20" <?= $number['id'] ? '' : 'open' ?>>
                <summary class="u-p-16"><?= $number['id'] ? $h($number['label'] . ' · ' . $number['display_number']) : 'Add an inbox' ?></summary>
                <form method="post" class="u-p-16">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                    <input type="hidden" name="wa_number" value="<?= (int) $number['id'] ?>">
                    <div class="u-grid-2">
                        <?php foreach (['label' => 'Inbox name', 'display_number' => 'International phone number',
                            'phone_number_id' => 'Meta phone number ID', 'waba_id' => 'WhatsApp Business Account ID'] as $field => $label): ?>
                            <label class="form-group"><?= $h($label) ?>
                                <input class="form-control" name="<?= $h($field) ?>" value="<?= $h($number[$field]) ?>"
                                    <?= $field !== 'waba_id' ? 'required' : '' ?>
                                    <?= $field === 'phone_number_id' && $number['id'] ? 'readonly' : '' ?>>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php
                    $selectedAgents = $number['agents'];
                    require __DIR__ . '/agent-picker.php';
                    ?>
                    <label class="u-check-label"><input type="checkbox" class="u-accent" name="enabled" value="1" <?= $number['enabled'] ? 'checked' : '' ?>> Enabled</label>
                    <div class="u-flex-gap u-wrap">
                        <button type="submit" class="btn btn-primary" name="wa_admin" value="save_number">Save inbox</button>
                        <?php if ($number['id']): ?>
                            <button type="submit" class="btn btn-secondary" name="wa_admin" value="test_token" formnovalidate>Test Meta token</button>
                            <button type="submit" class="btn btn-secondary" name="wa_admin" value="refresh_templates" formnovalidate>Refresh approved templates</button>
                        <?php endif; ?>
                    </div>
                </form>
            </details>
        <?php endforeach; ?>
    </section>
</div>
<script src="/api/plugins/whatsapp/admin.js?v=0.1.4" defer></script>
