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
                accept="image/jpeg,image/png,image/webp,application/pdf,audio/ogg,audio/mpeg,audio/mp4,audio/aac,audio/wav,audio/webm,video/mp4,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav,.webm">
            <div id="tg-record-bar" class="inbox-record-bar" hidden>
                <span class="inbox-record-dot" aria-hidden="true"></span>
                <span id="tg-record-status" class="inbox-record-time"></span>
                <div class="inbox-record-actions">
                    <button type="button" class="btn btn-secondary btn-sm btn-icon" id="tg-record-cancel" data-tip="Cancel recording" aria-label="Cancel recording">
                        <i class="fas fa-times"></i>
                    </button>
                    <button type="button" class="btn btn-danger btn-sm btn-icon" id="tg-record-stop" data-tip="Stop and attach" aria-label="Stop and attach">
                        <i class="fas fa-stop"></i>
                    </button>
                </div>
            </div>
            <div id="tg-file-preview" class="tg-chip" hidden></div>
            <div id="tg-bar" class="inbox-composer-bar">
                <div id="tg-pill" class="inbox-composer-pill">
                    <label for="tg-text" class="inbox-sr-only">Message or caption</label>
                    <textarea id="tg-text" class="inbox-composer-input" name="text" rows="1" maxlength="4096" placeholder="Write a message…"></textarea>
                    <div class="inbox-composer-tools">
                        <button type="button" class="inbox-tool-btn" id="tg-emoji-btn" data-tip="Insert emoji" aria-label="Insert emoji">
                            <i class="far fa-smile"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="tg-attach-btn" data-tip="Attach image, audio, video or PDF" aria-label="Attach media">
                            <i class="fas fa-paperclip"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="tg-record-btn" data-tip="Record voice note" aria-label="Record voice note" hidden>
                            <i class="fas fa-microphone"></i>
                        </button>
                        <button type="submit" class="inbox-send-btn" id="tg-send" data-tip="Send" aria-label="Send message">
                            <i class="fas fa-paper-plane"></i>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</section>
<script src="/api/plugins/telegram/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/telegram/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
