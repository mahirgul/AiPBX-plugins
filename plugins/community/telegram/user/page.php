<?php

$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
echo uiPageHeader('fab fa-telegram', 'Telegram Inbox');
?>
<link rel="stylesheet" href="/api/plugins/telegram/inbox-lightbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox-lightbox.css') ?>">
<link rel="stylesheet" href="/api/plugins/telegram/inbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.css') ?>">
<section id="tg-inbox" class="u-grid-2" data-agent="<?= (int) $user['id'] ?>" data-csrf="<?= $h($csrf_token) ?>">
    <aside class="card">
        <?= uiTabs([
            'queued' => ['label' => 'Queue', 'icon' => 'fa-inbox'],
            'mine' => ['label' => 'Mine', 'icon' => 'fa-user'],
            'all' => ['label' => 'All', 'icon' => 'fa-layer-group'],
        ], 'queued') ?>
        <div class="u-p-16">
            <label class="form-group">Find conversations
                <input id="tg-search" type="search" class="form-control" autocomplete="off">
            </label>
            <div id="tg-threads"></div>
        </div>
    </aside>
    <div class="card u-p-16">
        <h3 id="tg-title">Select a conversation</h3>
        <p id="tg-feedback" role="status" aria-live="polite"></p>
        <div class="u-flex-gap u-wrap">
            <button type="button" class="btn btn-primary btn-sm" data-tg-action="claim" hidden>Claim</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tg-action="release" hidden>Release</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tg-action="resolve" hidden>Resolve</button>
        </div>
        <form id="tg-transfer" class="u-flex-gap u-wrap u-mt-10" hidden>
            <label>Hand off to
                <select id="tg-agent" class="form-control" name="target" required></select>
            </label>
            <label>Team note
                <input class="form-control" name="note" maxlength="500">
            </label>
            <button type="submit" class="btn btn-secondary btn-sm">Transfer</button>
        </form>
        <button type="button" class="btn btn-secondary btn-sm u-mt-10" id="tg-older" hidden>Load earlier messages</button>
        <ol id="tg-timeline"></ol>
        <form id="tg-compose" class="u-mt-10" hidden>
            <label class="form-group">Message or attachment caption
                <textarea class="form-control" name="text" rows="3" maxlength="4096"></textarea>
            </label>
            <label class="form-group">Attachment (up to 10 MB)
                <input type="file" class="form-control" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf,audio/ogg,audio/mpeg,audio/mp4,video/mp4">
            </label>
            <button type="submit" class="btn btn-primary" id="tg-send">Send</button>
        </form>
    </div>
</section>
<script src="/api/plugins/telegram/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/telegram/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
