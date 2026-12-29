<?php

require_once dirname(__DIR__) . '/lib/Webhook.php';
require_once dirname(__DIR__) . '/lib/Inbox.php';

if (empty($plugin['enabled'])) {
    return;
}
$inbox = new MessengerInbox(getDB());
$pages = $inbox->pages();
$agents = $inbox->users();
$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$callback = MessengerWebhook::baseUrl() . '/api/plugins/messenger/webhook';
?>
<div data-messaging-admin>
    <div data-admin-tabs hidden>
        <?= uiTabs([
            'msg-connection' => ['label' => 'Connection', 'icon' => 'fa-plug', 'onclick' => 'void 0'],
            'msg-pages' => ['label' => 'Pages & agents', 'icon' => 'fa-inbox', 'onclick' => 'void 0'],
        ], 'msg-connection') ?>
    </div>
    <section id="msg-connection" class="u-pt-16" data-admin-panel data-tab-pane="msg-connection">
        <div data-connection-settings hidden></div>
        <div class="u-mt-20 u-pt-16 u-border-top-1-solid-border-color" id="msg-admin">
            <h3 class="u-m-0-0-12">Meta Messenger webhook</h3>
            <label for="msg-webhook" class="form-label">Callback URL</label>
            <input id="msg-webhook" class="form-control" readonly value="<?= $h($callback) ?>">
            <button type="button" class="btn btn-secondary btn-sm u-mt-10" id="msg-copy" data-copy-from="msg-webhook" hidden>Copy URL</button>
        </div>
    </section>

    <section id="msg-pages" class="u-pt-16" data-admin-panel data-tab-pane="msg-pages" hidden>
        <?php foreach ([...$pages, ['id' => 0, 'label' => '', 'page_id' => '', 'page_name' => '', 'enabled' => 1, 'agents' => []]] as $page): ?>
            <details class="u-pb-16 u-mb-16 u-border-bottom-1-solid-border-color" <?= $page['id'] ? '' : 'open' ?>>
                <summary class="u-fw-600 u-pointer"><?= $page['id'] ? $h($page['label'] . ($page['page_name'] !== '' ? ' · ' . $page['page_name'] : ' · ' . $page['page_id'])) : 'Add a Facebook Page' ?></summary>
                <form method="post" class="u-pt-16">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                    <input type="hidden" name="msg_page" value="<?= (int) $page['id'] ?>">
                    <div class="u-grid-2">
                        <?php foreach (['label' => 'Inbox name', 'page_id' => 'Facebook Page ID', 'page_name' => 'Facebook Page name (optional)'] as $field => $label): ?>
                            <label class="form-group"><?= $h($label) ?>
                                <input class="form-control" name="<?= $h($field) ?>" value="<?= $h($page[$field]) ?>"
                                    <?= $field !== 'page_name' ? 'required' : '' ?>
                                    <?= $field === 'page_id' && $page['id'] ? 'readonly' : '' ?>>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php
                    $selectedAgents = $page['agents'];
                    require __DIR__ . '/agent-picker.php';
                    ?>
                    <label class="u-check-label"><input type="checkbox" class="u-accent" name="enabled" value="1" <?= $page['enabled'] ? 'checked' : '' ?>> Enabled</label>
                    <div class="u-flex-gap u-wrap">
                        <button type="submit" class="btn btn-primary" name="msg_admin" value="save_page">Save page</button>
                        <?php if ($page['id']): ?>
                            <button type="submit" class="btn btn-secondary" name="msg_admin" value="test_token" formnovalidate>Test Page token</button>
                        <?php endif; ?>
                    </div>
                </form>
            </details>
        <?php endforeach; ?>
    </section>
</div>
<script src="/api/plugins/messenger/admin.js?v=<?= filemtime(dirname(__DIR__) . '/public/admin.js') ?>" defer></script>
