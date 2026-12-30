<?php

$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
echo uiPageHeader('fab fa-whatsapp', 'WhatsApp Inbox');
?>
<link rel="stylesheet" href="/api/plugins/whatsapp/inbox-lightbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox-lightbox.css') ?>">
<link rel="stylesheet" href="/api/plugins/whatsapp/inbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.css') ?>">
<section id="wa-inbox" class="wa-app" data-agent="<?= (int) $user['id'] ?>"
    data-csrf="<?= $h($csrf_token) ?>" data-contact="<?= (string) ($settings['phonebook_match'] ?? '0') === '1' ? '1' : '0' ?>">
    <aside class="card wa-side">
        <?= uiTabs([
            'queue' => ['label' => 'Queue', 'icon' => 'fa-inbox'],
            'mine' => ['label' => 'Mine', 'icon' => 'fa-user'],
            'all' => ['label' => 'All', 'icon' => 'fa-layer-group'],
        ], 'queue') ?>
        <div class="u-p-16">
            <label class="form-group">Inbox
                <select id="wa-number" class="form-control"><option value="">All available inboxes</option></select>
            </label>
            <button type="button" class="btn btn-secondary btn-sm" id="wa-new">New template conversation</button>
            <label class="form-group">Find conversations
                <input id="wa-search" type="search" class="form-control" autocomplete="off">
            </label>
            <div id="wa-list" class="wa-thread-list"></div>
        </div>
    </aside>
    <div class="card wa-chat">
        <header class="wa-chat-head">
            <div>
                <h3 id="wa-title">Select a conversation</h3>
                <p id="wa-details" class="u-muted"></p>
            </div>
            <div class="wa-chat-head-side">
                <p id="wa-window" class="wa-window-note"></p>
                <div id="wa-actions" class="u-flex-gap u-wrap" hidden>
                    <button type="button" class="btn btn-primary btn-sm" data-thread-action="claim">Claim</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-thread-action="release">Release</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-thread-action="close">Resolve</button>
                </div>
            </div>
        </header>
        <div id="wa-feedback" role="status" aria-live="polite"></div>
        <form id="wa-transfer" class="u-flex-gap u-wrap" hidden>
            <label>Hand off to
                <select id="wa-agent" class="form-control" name="target" required></select>
            </label>
            <label>Team note
                <input class="form-control" name="note" maxlength="500">
            </label>
            <button type="submit" class="btn btn-secondary btn-sm">Transfer</button>
        </form>
        <div id="wa-history" class="wa-scroll" hidden>
            <button type="button" class="btn btn-secondary btn-sm wa-older" id="wa-older" hidden>Load earlier messages</button>
            <ol id="wa-timeline" class="wa-timeline"></ol>
        </div>
        <div id="wa-empty" class="wa-empty" hidden>
            <i class="fab fa-whatsapp"></i>
            <p>Select a conversation to read and answer it here.</p>
        </div>
        <form id="wa-composer" class="wa-composer" hidden>
            <input type="hidden" id="wa-type" name="type" value="text">
            <input type="file" id="wa-file" name="attachment" hidden
                accept="image/jpeg,image/png,application/pdf,audio/ogg,audio/mpeg,audio/mp4,audio/aac,audio/wav,audio/webm,video/mp4,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav,.webm">
            <div id="wa-start" hidden>
                <label class="form-group">Recipient number
                    <input class="form-control" name="peer" type="tel" placeholder="+15551234567">
                </label>
                <label class="u-check-label"><input type="checkbox" class="u-accent" name="consent" value="1"> The customer has agreed to receive WhatsApp messages.</label>
            </div>
            <div id="wa-templates" class="inbox-mode-panel" hidden>
                <div class="inbox-mode-head">
                    <span class="inbox-mode-title"><i class="fas fa-file-alt"></i> Approved template</span>
                    <button type="button" class="inbox-mode-close" id="wa-template-close" data-tip="Back to message" aria-label="Back to message">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <label class="form-group">Template
                    <select class="form-control" id="wa-template"></select>
                </label>
                <p id="wa-template-preview" class="u-muted"></p>
                <div id="wa-variables"></div>
                <div class="inbox-mode-actions">
                    <button type="submit" class="btn btn-primary btn-sm" id="wa-send-template">Send</button>
                </div>
            </div>
            <div id="wa-record-bar" class="inbox-record-bar" hidden>
                <span class="inbox-record-dot" aria-hidden="true"></span>
                <span id="wa-record-status" class="inbox-record-time"></span>
                <div class="inbox-record-actions">
                    <button type="button" class="btn btn-secondary btn-sm btn-icon" id="wa-record-cancel" data-tip="Cancel recording" aria-label="Cancel recording">
                        <i class="fas fa-times"></i>
                    </button>
                    <button type="button" class="btn btn-danger btn-sm btn-icon" id="wa-record-stop" data-tip="Stop and attach" aria-label="Stop and attach">
                        <i class="fas fa-stop"></i>
                    </button>
                </div>
            </div>
            <div id="wa-file-preview" class="wa-chip" hidden></div>
            <div id="wa-bar" class="inbox-composer-bar">
                <div id="wa-pill" class="inbox-composer-pill">
                    <label for="wa-text" class="inbox-sr-only">Message or caption</label>
                    <textarea id="wa-text" class="inbox-composer-input" name="text" rows="1" maxlength="4096" placeholder="Write a message…"></textarea>
                    <div class="inbox-composer-tools">
                        <button type="button" class="inbox-tool-btn" id="wa-emoji-btn" data-tip="Insert emoji" aria-label="Insert emoji">
                            <i class="far fa-smile"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="wa-attach-btn" data-tip="Attach image, audio, video or PDF" aria-label="Attach media">
                            <i class="fas fa-paperclip"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="wa-record-btn" data-tip="Record voice note" aria-label="Record voice note" hidden>
                            <i class="fas fa-microphone"></i>
                        </button>
                        <button type="button" class="inbox-tool-btn" id="wa-template-btn" data-tip="Approved template" aria-label="Approved template">
                            <i class="fas fa-ellipsis-h"></i>
                        </button>
                        <button type="submit" class="inbox-send-btn" id="wa-send" data-tip="Send" aria-label="Send message">
                            <i class="fas fa-paper-plane"></i>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</section>
<script src="/api/plugins/whatsapp/inbox_core.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox_core.js') ?>" defer></script>
<script src="/api/plugins/whatsapp/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
