<?php

$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
echo uiPageHeader('fab fa-telegram', 'Telegram Inbox');
?>
<link rel="stylesheet" href="/api/plugins/telegram/inbox-lightbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox-lightbox.css') ?>">
<link rel="stylesheet" href="/api/plugins/telegram/inbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.css') ?>">
<section id="tg-inbox" class="tg-app" data-agent="<?= (int) $user['id'] ?>" data-csrf="<?= $h($csrf_token) ?>">
    <aside class="card tg-side">
        <?= uiTabs([
            'queued' => ['label' => 'Queue', 'icon' => 'fa-inbox'],
            'mine' => ['label' => 'Mine', 'icon' => 'fa-user'],
            'all' => ['label' => 'All', 'icon' => 'fa-layer-group'],
        ], 'queued') ?>
        <div class="u-p-16">
            <label class="form-group">Find conversations
                <input id="tg-search" type="search" class="form-control" autocomplete="off">
            </label>
            <div id="tg-threads" class="tg-thread-list"></div>
        </div>
    </aside>
    <div class="card tg-chat">
        <header class="tg-chat-head">
            <div>
                <h3 id="tg-title">Select a conversation</h3>
                <p id="tg-subtitle" class="u-muted"></p>
            </div>
            <div class="u-flex-gap u-wrap">
                <button type="button" class="btn btn-primary btn-sm" data-tg-action="claim" hidden>Claim</button>
                <button type="button" class="btn btn-secondary btn-sm" data-tg-action="release" hidden>Release</button>
                <button type="button" class="btn btn-secondary btn-sm" data-tg-action="resolve" hidden>Resolve</button>
            </div>
        </header>
        <div id="tg-feedback" role="status" aria-live="polite"></div>
        <form id="tg-transfer" class="u-flex-gap u-wrap" hidden>
            <label>Hand off to
                <select id="tg-agent" class="form-control" name="target" required></select>
            </label>
            <label>Team note
                <input class="form-control" name="note" maxlength="500">
            </label>
            <button type="submit" class="btn btn-secondary btn-sm">Transfer</button>
        </form>
        <div id="tg-history" class="tg-scroll" hidden>
            <button type="button" class="btn btn-secondary btn-sm tg-older" id="tg-older" hidden>Load earlier messages</button>
            <ol id="tg-timeline" class="tg-timeline"></ol>
        </div>
        <div id="tg-empty" class="tg-empty">
            <i class="fab fa-telegram"></i>
            <p>Select a conversation to read and answer it here.</p>
        </div>
        <form id="tg-compose" class="tg-composer" hidden>
            <input type="file" id="tg-file" name="attachment" hidden
                accept="image/jpeg,image/png,image/webp,application/pdf,audio/ogg,audio/mpeg,audio/mp4,video/mp4">
            <div id="tg-file-preview" class="tg-chip" hidden></div>
            <label class="form-group">Message or caption
                <textarea class="form-control" name="text" rows="2" maxlength="4096"></textarea>
            </label>
            <div class="tg-send-row">
                <button type="button" class="btn btn-secondary btn-sm tg-icon-btn" id="tg-attach-btn" data-tip="Attach image, video, audio or PDF" aria-label="Attach media">
                    <i class="fas fa-paperclip"></i>
                </button>
                <button type="button" class="btn btn-secondary btn-sm tg-icon-btn" id="tg-record-btn" data-tip="Record voice note" aria-label="Record voice note" hidden>
                    <i class="fas fa-microphone"></i>
                </button>
                <span id="tg-record-status" class="tg-record-status" hidden></span>
                <button type="submit" class="btn btn-primary" id="tg-send">Send</button>
                <span class="tg-send-hint">Enter sends, Shift+Enter adds a line · Paste or drop images</span>
            </div>
        </form>
    </div>
</section>
<script src="/api/plugins/telegram/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/telegram/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
