<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';
if (empty($plugin['enabled'])) {
    return;
}
$inbox = new WhatsAppInbox(getDB());
$numbers = $inbox->numbers();
$agents = $inbox->users();
$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$callback = WhatsAppWebhook::baseUrl() . '/api/plugins/whatsapp/webhook';
?>
<div data-messaging-admin>
    <div data-admin-tabs hidden>
        <?= uiTabs([
            'wa-connection' => ['label' => 'Connection', 'icon' => 'fa-plug', 'onclick' => 'void 0'],
            'wa-inboxes' => ['label' => 'Inboxes & agents', 'icon' => 'fa-inbox', 'onclick' => 'void 0'],
        ], 'wa-connection') ?>
    </div>
    <section id="wa-connection" class="u-pt-16" data-admin-panel data-tab-pane="wa-connection">
        <div data-connection-settings hidden></div>
        <div class="u-mt-20 u-pt-16 u-border-top-1-solid-border-color" id="wa-admin">
            <h3 class="u-m-0-0-12">Meta webhook</h3>
            <label for="wa-webhook" class="form-label">Callback URL</label>
            <input id="wa-webhook" class="form-control" readonly value="<?= $h($callback) ?>">
            <button type="button" class="btn btn-secondary btn-sm u-mt-10" id="wa-copy" data-copy-from="wa-webhook" hidden>Copy URL</button>
        </div>
    </section>

    <section id="wa-inboxes" class="u-pt-16" data-admin-panel data-tab-pane="wa-inboxes" hidden>
        <?php foreach ([...$numbers, ['id' => 0, 'label' => '', 'phone_number_id' => '', 'waba_id' => '', 'display_number' => '', 'enabled' => 1, 'agents' => []]] as $number): ?>
            <details class="u-pb-16 u-mb-16 u-border-bottom-1-solid-border-color" <?= $number['id'] ? '' : 'open' ?>>
                <summary class="u-fw-600 u-pointer"><?= $number['id'] ? $h($number['label'] . ' · ' . $number['display_number']) : 'Add an inbox' ?></summary>
                <form method="post" class="u-pt-16">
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
<script src="/api/plugins/whatsapp/admin.js?v=<?= filemtime(dirname(__DIR__) . '/public/admin.js') ?>" defer></script>
