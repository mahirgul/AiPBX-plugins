<?php

$h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section id="wa-inbox" class="u-grid-2" data-agent="<?= (int) $user['id'] ?>"
    data-csrf="<?= $h($csrf_token) ?>" data-contact="<?= (string) ($settings['phonebook_match'] ?? '0') === '1' ? '1' : '0' ?>">
    <aside class="card">
        <div class="ui-tabs" role="tablist">
            <button type="button" class="ui-tab active" data-queue="queue" role="tab" aria-selected="true" id="wa-queue"><i class="fas fa-inbox"></i> <span>Queue</span></button>
            <button type="button" class="ui-tab" data-queue="mine" role="tab" aria-selected="false"><i class="fas fa-user"></i> <span>Mine</span></button>
            <button type="button" class="ui-tab" data-queue="all" role="tab" aria-selected="false"><i class="fas fa-layer-group"></i> <span>All</span></button>
        </div>
        <div class="u-p-16">
            <label class="form-group">Inbox
                <select id="wa-number" class="form-control"><option value="">All available inboxes</option></select>
            </label>
            <button type="button" class="btn btn-secondary btn-sm u-mb-10" id="wa-new">New template conversation</button>
            <label class="form-group">Find conversations
                <input id="wa-search" type="search" class="form-control" autocomplete="off">
            </label>
            <div id="wa-list"></div>
        </div>
    </aside>
    <div class="card u-p-16">
        <h3 id="wa-title">Select a conversation</h3>
        <p id="wa-details" class="u-muted"></p>
        <div id="wa-feedback" role="status" aria-live="polite"></div>
        <div id="wa-actions" class="u-flex-gap u-wrap" hidden>
            <button type="button" class="btn btn-primary btn-sm" data-thread-action="claim">Claim</button>
            <button type="button" class="btn btn-secondary btn-sm" data-thread-action="release">Release</button>
            <button type="button" class="btn btn-secondary btn-sm" data-thread-action="close">Resolve</button>
        </div>
        <form id="wa-transfer" class="u-flex-gap u-wrap u-mt-10" hidden>
            <label>Hand off to
                <select id="wa-agent" class="form-control" name="target" required></select>
            </label>
            <label>Team note
                <input class="form-control" name="note" maxlength="500">
            </label>
            <button type="submit" class="btn btn-secondary btn-sm">Transfer</button>
        </form>
        <div id="wa-history" hidden>
            <button type="button" class="btn btn-secondary btn-sm u-mt-10" id="wa-older" hidden>Load earlier messages</button>
            <ol id="wa-timeline"></ol>
        </div>
        <form id="wa-composer" class="u-mt-10" hidden>
            <p id="wa-window"></p>
            <div id="wa-start" hidden>
                <label class="form-group">Recipient number
                    <input class="form-control" name="peer" type="tel" placeholder="+15551234567">
                </label>
                <label class="u-check-label"><input type="checkbox" class="u-accent" name="consent" value="1"> The customer has agreed to receive WhatsApp messages.</label>
            </div>
            <label class="form-group">Message type
                <select id="wa-type" class="form-control" name="type">
                    <option value="text">Text</option><option value="media">Attachment</option><option value="template">Approved template</option>
                </select>
            </label>
            <label id="wa-text-label" class="form-group">Message or caption
                <textarea class="form-control" name="text" rows="3" maxlength="4096"></textarea>
            </label>
            <label id="wa-file-label" class="form-group" hidden>Attachment (up to 10 MB)
                <input type="file" class="form-control" name="attachment" accept="image/jpeg,image/png,application/pdf,audio/ogg,audio/mpeg,audio/mp4,video/mp4">
            </label>
            <div id="wa-templates" hidden>
                <label class="form-group">Approved template
                    <select class="form-control" id="wa-template"></select>
                </label>
                <p id="wa-template-preview" class="u-muted"></p>
                <div id="wa-variables"></div>
            </div>
            <button type="submit" class="btn btn-primary" id="wa-send">Send</button>
        </form>
    </div>
</section>
<script src="/api/plugins/whatsapp/inbox.js" defer></script>
