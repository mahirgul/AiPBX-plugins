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
            <label class="form-group">Message type
                <select id="msg-type" class="form-control" name="type">
                    <option value="text">Text</option>
                    <option value="media">Attachment</option>
                    <option value="tag">Meta message tag (outside 24h)</option>
                </select>
            </label>
            <div id="msg-tag-wrap" hidden>
                <label class="form-group">Message tag
                    <select id="msg-tag" class="form-control" name="tag">
                        <option value="HUMAN_AGENT">Human agent (7-day window)</option>
                        <option value="CONFIRMED_EVENT_UPDATE">Confirmed event update</option>
                        <option value="POST_PURCHASE_UPDATE">Post-purchase update</option>
                        <option value="ACCOUNT_UPDATE">Account update</option>
                    </select>
                </label>
            </div>
            <label id="msg-text-label" class="form-group">Message
                <textarea class="form-control" name="text" rows="3" maxlength="2000"></textarea>
            </label>
            <div id="msg-file-label" hidden>
                <div id="msg-drop" class="msg-drop">
                    <i class="fas fa-paperclip"></i>
                    <span>Choose a file or drop it here — pictures, voice notes, video or PDF, up to 10 MB</span>
                    <input type="file" id="msg-file" name="attachment"
                        accept="image/jpeg,image/png,image/gif,image/webp,application/pdf,audio/ogg,audio/mpeg,audio/mp4,video/mp4">
                </div>
                <div id="msg-file-preview" class="msg-chip" hidden></div>
            </div>
            <div class="msg-send-row">
                <button type="submit" class="btn btn-primary" id="msg-send">Send</button>
                <span class="msg-send-hint">Enter sends, Shift+Enter adds a line</span>
            </div>
        </form>
    </div>
</section>
<script src="/api/plugins/messenger/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/messenger/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
