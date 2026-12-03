<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';
$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if (empty($plugin['enabled'])) {
    return;
}
$inbox = new TelegramInbox(getDB());
$bot = $inbox->activeBot((string) ($settings['bot_token'] ?? ''), (string) ($settings['webhook_secret'] ?? ''));
$base = TelegramClient::origin();
?>
<div data-messaging-admin class="card">
    <div class="ui-tabs" role="tablist" data-admin-tabs aria-label="Telegram settings" hidden>
        <button type="button" class="ui-tab active" id="tg-connection-tab" aria-controls="tg-connection"><i class="fas fa-plug"></i> <span>Connection</span></button>
        <button type="button" class="ui-tab" id="tg-agents-tab" aria-controls="tg-agents"><i class="fas fa-users"></i> <span>Agents</span></button>
    </div>
    <section id="tg-connection" class="u-p-16" data-admin-panel data-tab-pane>
        <div class="card u-mb-20" data-connection-settings hidden></div>
        <div class="card u-mb-20">
            <div class="card-header"><div class="card-title">Telegram connection</div></div>
            <div class="u-p-16">
                <p>Save the BotFather token and webhook secret before registering.</p>
                <?php if ($base !== ''): ?>
                    <label for="tg-webhook">Webhook URL</label>
                    <input id="tg-webhook" class="form-control" readonly value="<?= $h($base . '/api/plugins/telegram/webhook') ?>">
                    <button type="button" class="btn btn-secondary btn-sm u-mt-10" data-copy-from="tg-webhook" hidden>Copy URL</button>
                <?php else: ?>
                    <p>Set the public portal domain before registering.</p>
                <?php endif; ?>
                <?php if ($bot): ?>
                    <p>Registered bot <a href="https://t.me/<?= $h($bot['username']) ?>" target="_blank" rel="noopener noreferrer">@<?= $h($bot['username']) ?></a></p>
                <?php endif; ?>
                <form method="post" class="u-flex-gap u-wrap u-mt-10">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                    <button type="submit" class="btn btn-secondary" name="tg_admin" value="test_bot">Test bot token</button>
                    <button type="submit" class="btn btn-primary" name="tg_admin" value="register">Register webhook</button>
                </form>
            </div>
        </div>
    </section>

    <section id="tg-agents" class="u-p-16" data-admin-panel data-tab-pane>
        <div class="card">
            <div class="card-header"><div class="card-title">Telegram agents</div></div>
            <form method="post" class="u-p-16">
                <input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>">
                <?php
                $agents = $inbox->users();
                $selectedAgents = array_column(array_filter($agents, static fn (array $agent): bool => (bool) $agent['selected']), 'id');
                require __DIR__ . '/agent-picker.php';
                ?>
                <button type="submit" class="btn btn-primary" name="tg_admin" value="save_agents">Save agents</button>
            </form>
        </div>
    </section>
</div>
<script src="/api/plugins/telegram/admin.js?v=0.1.2" defer></script>
