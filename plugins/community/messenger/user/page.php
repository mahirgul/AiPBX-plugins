<?php

$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
echo uiPageHeader('fab fa-facebook-messenger', 'Messenger Inbox');
?>
<link rel="stylesheet" href="/api/plugins/messenger/inbox-lightbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox-lightbox.css') ?>">
<link rel="stylesheet" href="/api/plugins/messenger/inbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.css') ?>">
<section id="msg-inbox" class="msg-app" data-agent="<?= (int) $user['id'] ?>" data-csrf="<?= $h($csrf_token) ?>">
    <aside class="card msg-side">
        <?= uiTabs([
            'queue' => ['label' => 'Queue', 'icon' => 'fa-inbox'],
            'mine'  => ['label' => 'Mine', 'icon' => 'fa-user'],
            'all'   => ['label' => 'All', 'icon' => 'fa-layer-group'],
        ], 'queue') ?>
        <div class="u-p-16">
            <label class="form-group">Page
                <select id="msg-page" class="form-control"><option value="">All available pages</option></select>
            </label>
            <label class="form-group">Find conversations
                <input id="msg-search" type="search" class="form-control" autocomplete="off">
            </label>
            <div id="msg-list" class="msg-thread-list"></div>
        </div>
    </aside>
    <div class="card msg-chat">
        <header class="msg-chat-head">
            <div>
                <h3 id="msg-title">Select a conversation</h3>
                <p id="msg-details" class="u-muted"></p>
            </div>
            <div class="msg-chat-head-side">
                <p id="msg-window" class="msg-window-note"></p>
                <div id="msg-actions" class="u-flex-gap u-wrap" hidden>
                    <button type="button" class="btn btn-primary btn-sm" data-thread-action="claim">Claim</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-thread-action="release">Release</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-thread-action="close">Resolve</button>
                </div>
            </div>
        </header>
        <div id="msg-feedback" role="status" aria-live="polite"></div>
        <form id="msg-transfer" class="u-flex-gap u-wrap" hidden>
            <label>Hand off to
                <select id="msg-agent" class="form-control" name="target" required></select>
            </label>
            <label>Team note
                <input class="form-control" name="note" maxlength="500">
            </label>
            <button type="submit" class="btn btn-secondary btn-sm">Transfer</button>
        </form>
        <div id="msg-history" class="msg-scroll" hidden>
            <button type="button" class="btn btn-secondary btn-sm msg-older" id="msg-older" hidden>Load earlier messages</button>
            <ol id="msg-timeline" class="msg-timeline"></ol>
        </div>
        <div id="msg-empty" class="msg-empty" hidden>
            <i class="fab fa-facebook-messenger"></i>
            <p>Select a conversation to read and answer it here.</p>
        </div>
        <form id="msg-composer" class="msg-composer" hidden>
            <input type="hidden" id="msg-type" name="type" value="text">
            <input type="file" id="msg-file" name="attachment" hidden
                accept="image/jpeg,image/png,image/gif,image/webp,application/pdf,audio/ogg,audio/mpeg,audio/mp4,audio/aac,audio/wav,audio/webm,video/mp4,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav,.webm">
            <div id="msg-tag-wrap" class="inbox-mode-panel" hidden>
                <div class="inbox-mode-head">
                    <span class="inbox-mode-title"><i class="fas fa-tag"></i> Meta message tag</span>
                    <button type="button" class="inbox-mode-close" id="msg-tag-close" data-tip="Use standard reply" aria-label="Use standard reply">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <select id="msg-tag" class="form-control" name="tag" aria-label="Meta message tag">
                    <option value="HUMAN_AGENT">Human agent (7-day window)</option>
                    <option value="CONFIRMED_EVENT_UPDATE">Confirmed event update</option>
                    <option value="POST_PURCHASE_UPDATE">Post-purchase update</option>
                    <option value="ACCOUNT_UPDATE">Account update</option>
                </select>
            </div>
            <div id="msg-record-bar" class="inbox-record-bar" hidden>
                <span class="inbox-record-dot" aria-hidden="true"></span>
                <span id="msg-record-status" class="inbox-record-time"></span>
                <div class="inbox-record-actions">
                    <button type="button" class="btn btn-secondary btn-sm btn-icon" id="msg-record-cancel" data-tip="Cancel recording" aria-label="Cancel recording">
                        <i class="fas fa-times"></i>
                    </button>
                    <button type="button" class="btn btn-danger btn-sm btn-icon" id="msg-record-stop" data-tip="Stop and attach" aria-label="Stop and attach">
                        <i class="fas fa-stop"></i>
                    </button>
                </div>
            </div>
            <div id="msg-file-preview" class="msg-chip" hidden></div>
            <div id="msg-bar" class="inbox-composer-bar">
                <div id="msg-pill" class="inbox-composer-pill">
                    <label for="msg-text" class="inbox-sr-only">Message</label>
                    <textarea id="msg-text" class="inbox-composer-input" name="text" rows="1" maxlength="2000" placeholder="Write a message…"></textarea>
                    <div class="inbox-composer-tools">
                        <button type="button" class="inbox-tool-btn" id="msg-emoji-btn" data-tip="Insert emoji" aria-label="Insert emoji">
                            <i class="far fa-smile"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="msg-attach-btn" data-tip="Attach image, audio, video or PDF" aria-label="Attach media">
                            <i class="fas fa-paperclip"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="msg-record-btn" data-tip="Record voice note" aria-label="Record voice note" hidden>
                            <i class="fas fa-microphone"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="msg-tag-btn" data-tip="Meta message tag" aria-label="Meta message tag">
                            <i class="fas fa-ellipsis-h"></i>
                        </button>
                        <button type="submit" class="inbox-send-btn" id="msg-send" data-tip="Send" aria-label="Send message">
                            <i class="fas fa-paper-plane"></i>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</section>
<script src="/api/plugins/messenger/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/messenger/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
