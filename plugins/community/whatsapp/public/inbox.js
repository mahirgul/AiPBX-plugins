'use strict';

(() => {
    const root = document.getElementById('wa-inbox');
    if (!root) return;
    const byId = id => root.querySelector('#' + id);

    // The transport, the media object-URL store and the lightbox come from the shared inbox
    // core; everything below it is WhatsApp's own rendering and controls.
    const core = window.AiPBXInboxCore;
    const {node, clock, initials} = core;
    const request = core.transport({root, endpoint: '/apps/whatsapp', actionField: 'wa_action',
        errorPrefix: 'The WhatsApp action failed.'});

    const owner = Number(root.dataset.agent);
    const selectNumber = byId('wa-number');
    const composer = byId('wa-composer');
    const mode = byId('wa-type');
    const selector = byId('wa-template');
    const historyEl = byId('wa-history');
    const timelineEl = byId('wa-timeline');
    const fileInput = byId('wa-file');
    const fileChip = byId('wa-file-preview');
    const pill = byId('wa-pill');
    const bar = byId('wa-bar');
    const textInput = byId('wa-text');
    const emojiBtn = byId('wa-emoji-btn');
    const templateBtn = byId('wa-template-btn');
    const templateClose = byId('wa-template-close');
    const sendBtn = byId('wa-send');
    const sendTemplateBtn = byId('wa-send-template');
    const threads = new Map();
    const messages = new Map();
    const events = new Map();
    let numbers = [];
    let queueMode = core.initFilterTabs(root, ['queue', 'mine', 'all'], 'queue', next => {
        queueMode = next;
        list();
    });
    const query = new URLSearchParams(location.search);
    let selected = Number(query.get('conversation') || query.get('focus')) || 0;
    let thread = null;
    let opening = false;
    let templateMode = false;
    let canFreeForm = false;
    let cursor = 0;
    let threadCursor = 0;
    let sending = false;
    let pendingNonce = null;
    let templateNumber = 0;
    let templates = [];
    let oldestFirst = false;
    const attachBtn = byId('wa-attach-btn');
    const recordBtn = byId('wa-record-btn');
    const recordBar = byId('wa-record-bar');
    const recordStatus = byId('wa-record-status');
    const cancelRecordBtn = byId('wa-record-cancel');
    const stopRecordBtn = byId('wa-record-stop');

    const report = value => { byId('wa-feedback').textContent = value; };

    const receipts = { queued: 'Sending', sent: '✓ Sent', delivered: '✓✓ Delivered', read: '✓✓ Read', failed: 'Failed', unconfirmed: 'Delivery unconfirmed' };
    const autoGrow = core.autoGrowTextarea(textInput);
    const picker = core.emojiPicker({ triggerBtn: emojiBtn, textarea: textInput, container: bar });
    const attachments = core.attachmentComposer({
        prefix: 'wa',
        fileInput,
        fileChip,
        dropTarget: composer,
        composer,
        attachBtn,
        recordBtn,
        recordBar,
        recordStatus,
        cancelRecordBtn,
        stopRecordBtn,
        acceptTypes: new Set([
            'image/jpeg', 'image/png', 'application/pdf',
            'audio/ogg', 'application/ogg', 'audio/opus', 'audio/mpeg', 'audio/mp4',
            'audio/x-m4a', 'audio/aac', 'audio/x-aac', 'audio/wav', 'audio/x-wav', 'audio/webm',
            'video/mp4',
        ]),
        acceptExtensions: {
            jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', pdf: 'application/pdf',
            ogg: 'audio/ogg', oga: 'audio/ogg', opus: 'audio/ogg', mp3: 'audio/mpeg',
            m4a: 'audio/mp4', aac: 'audio/aac', wav: 'audio/wav', webm: 'audio/webm',
            mp4: 'video/mp4',
        },
        isBusy: () => sending,
        canPaste: () => canFreeForm && !templateMode,
        canDrop: () => canFreeForm && !templateMode,
        onClearNonce: () => { pendingNonce = null; },
        onReport: report,
        onStateChange: () => controls(),
        onChange: file => {
            if (file) {
                templateMode = false;
                if (isAudioAttachment(file)) {
                    textInput.value = '';
                    autoGrow.reset();
                }
            }
            controls();
            if (file) {
                if (textInput.disabled) sendBtn.focus();
                else textInput.focus();
            } else if (!textInput.disabled) {
                textInput.focus();
            }
        },
        onVoiceRecorded: () => {
            textInput.value = '';
            autoGrow.reset();
        },
        onRecordCancelled: () => {
            if (!textInput.disabled) textInput.focus();
        },
    });

    function isAudioAttachment(file) {
        return Boolean(file && (String(file.type || '').startsWith('audio/')
            || /\.(ogg|oga|opus|mp3|m4a|wav|aac|webm)$/i.test(String(file.name || ''))));
    }

    function numberId() {
        return opening ? Number(selectNumber.value || numbers[0]?.id || 0) : Number(thread?.number_id || 0);
    }

    function list() {
        const number = Number(selectNumber.value);
        const search = byId('wa-search').value.trim().toLowerCase();
        const all = [...threads.values()].filter(item => !number || Number(item.number_id) === number);
        const queueCount = all.filter(item => item.status === 'unassigned').length;
        root.querySelector('[data-tab="queue"] span').textContent = queueCount ? 'Queue (' + queueCount + ')' : 'Queue';
        const rows = all.filter(item => (queueMode === 'all' || (queueMode === 'queue' && item.status === 'unassigned')
            || (queueMode === 'mine' && Number(item.assigned_user_id) === owner))
            && (!search || [item.customer_name, item.customer_wa_id, item.last_preview].join(' ').toLowerCase().includes(search)));
        rows.sort((a, b) => String(b.last_message_at || '').localeCompare(String(a.last_message_at || '')) || Number(b.id) - Number(a.id));
        const container = byId('wa-list');
        container.replaceChildren();
        if (!rows.length) {
            container.append(node('p', 'u-muted', 'No conversations in this view.'));
            return;
        }
        for (const item of rows) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'wa-thread';
            if (Number(item.id) === selected) row.setAttribute('aria-current', 'true');
            const title = item.customer_name || '+' + item.customer_wa_id;
            const unread = Number(item.unread_count) || 0;
            const main = node('span', 'wa-thread-main');
            const top = node('span', 'wa-thread-top');
            top.append(node('span', 'wa-thread-name' + (unread ? ' wa-unread' : ''), title),
                node('span', 'wa-thread-time', clock(item.last_message_at)));
            main.append(top, node('span', 'wa-thread-preview', item.last_preview || ''));
            const side = node('span', 'wa-thread-side');
            if (unread) side.append(node('span', 'wa-thread-badge', String(unread)));
            side.append(node('span', 'wa-thread-state', item.status));
            row.append(node('span', 'wa-thread-avatar', initials(title)), main, side);
            row.addEventListener('click', () => choose(Number(item.id)));
            container.append(row);
        }
    }

    // --- Inline media -------------------------------------------------------
    // Attachments live behind the signed-in POST action, so they are fetched once as blobs
    // (core.media caches the object URLs) and mounted into the bubble when it scrolls into
    // view — a long history of voice notes is not downloaded until it is looked at.

    function mediaBlob(item) {
        return core.media.attachment(String(item.id), () => request('attachment', {message: item.id}));
    }

    async function mountMedia(slot) {
        const item = slot.item;
        try {
            const entry = await mediaBlob(item);
            if (!slot.isConnected) return;
            const media = node('div', 'wa-media');
            const type = item.msg_type;
            if (type === 'image' || type === 'sticker') {
                const image = document.createElement('img');
                image.src = entry.url;
                image.alt = item.filename || 'Photo';
                const open = node('button', 'wa-media-preview');
                open.type = 'button';
                open.setAttribute('aria-label', 'Open attachment preview');
                open.addEventListener('click', () => core.lightbox(entry.url));
                open.append(image);
                media.append(open);
            } else if (type === 'audio') {
                const audio = document.createElement('audio');
                audio.controls = true;
                audio.preload = 'metadata';
                audio.src = entry.url;
                media.append(audio);
            } else if (type === 'video') {
                const video = document.createElement('video');
                video.controls = true;
                video.preload = 'metadata';
                video.src = entry.url;
                media.append(video);
            } else {
                const row = node('div', 'wa-media-row');
                const icon = node('div', 'wa-media-icon');
                icon.append(node('i', 'fas ' + core.attachmentIcon(item.filename, entry.blob.type)));
                const info = node('div', 'wa-media-doc');
                info.append(node('span', null, item.filename || 'Document'), node('small', null, core.attachmentSize(entry.blob.size)));
                row.append(icon, info);
                media.append(row);
            }
            slot.replaceWith(media);
        } catch (error) {
            slot.classList.add('wa-error-note');
            slot.textContent = error.message;
        }
    }

    const lazy = core.lazyMediaObserver(historyEl, mountMedia);

    async function saveMedia(item) {
        try {
            const entry = await mediaBlob(item);
            const name = item.filename
                || 'whatsapp-' + item.msg_type + '.' + (String(entry.blob.type).split('/')[1] || 'bin');
            core.saveAttachment(entry, name);
        } catch (error) { report(error.message); }
    }

    // --- Timeline -----------------------------------------------------------

    function nearBottom() {
        return historyEl.scrollHeight - historyEl.scrollTop - historyEl.clientHeight < 90;
    }

    function bubble(item) {
        const line = document.createElement('li');
        line.id = 'wa-msg-' + item.id;
        line.className = 'wa-msg ' + (item.direction === 'out' ? 'wa-msg-out' : 'wa-msg-in');
        const shell = node('div', 'wa-bubble');
        shell.title = item.created_at + ' UTC';
        const hasMedia = Number(item.has_media);
        if (hasMedia) {
            const slot = node('div', 'wa-media-loading',
                item.msg_type === 'document' ? 'Loading ' + (item.filename || 'document') + '…' : 'Loading media…');
            slot.item = item;
            if (lazy) lazy.observe(slot); else mountMedia(slot);
            shell.append(slot);
        }
        if (item.body) shell.append(node('p', 'wa-bubble-text', item.body));
        if (!hasMedia && !item.body) shell.append(node('p', 'wa-bubble-text', item.msg_type));
        const meta = node('div', 'wa-meta');
        meta.append(node('span', null, clock(item.created_at)));
        if (item.direction === 'out') {
            meta.append(node('span', null, (item.sender || 'Agent') + ' · ' + (receipts[item.wa_status] || item.wa_status)));
            meta.lastChild.className = item.wa_status === 'read' ? 'wa-receipt-read'
                : (item.wa_status === 'failed' || item.wa_status === 'unconfirmed' ? 'wa-receipt-failed' : '');
        } else {
            meta.append(node('span', null, 'Customer'));
        }
        if (hasMedia) {
            const save = node('button', 'wa-media-save');
            save.type = 'button';
            save.title = 'Save attachment';
            save.append(node('i', 'fas fa-download'));
            save.addEventListener('click', () => saveMedia(item));
            meta.append(save);
        }
        line.append(shell, meta);
        if (item.error_detail) line.append(node('small', 'wa-error-note', item.error_detail));
        return line;
    }

    function event(item) {
        const line = document.createElement('li');
        line.className = 'wa-event';
        const actions = { claimed: 'claimed the conversation', released: 'released the conversation', closed: 'resolved the conversation',
            reopened: 'reopened the conversation', transferred: 'transferred the conversation to ' + (item.target || 'an agent') };
        line.append(node('small', null, clock(item.created_at) + ' · ' + (item.actor || 'System') + ' ' + actions[item.event_type]));
        if (item.note) line.append(node('p', 'wa-event-note', item.note));
        return line;
    }

    function timeline(follow = nearBottom()) {
        // Keep an audio/video element playing across the re-render.
        const playing = new Map();
        for (const media of timelineEl.querySelectorAll('audio, video')) {
            if (!media.paused) playing.set(media.closest('li')?.id, media.currentTime);
        }
        timelineEl.replaceChildren();
        for (const {kind, row} of core.timelineRows(messages, events)) {
            timelineEl.append(kind === 'event' ? event(row) : bubble(row));
        }
        if (follow) historyEl.scrollTop = historyEl.scrollHeight;
        for (const [id, at] of playing) {
            const media = document.getElementById(id)?.querySelector('audio, video');
            if (media) {
                media.currentTime = at;
                media.play().catch(() => {});
            }
        }
        byId('wa-older').hidden = messages.size < 50 || oldestFirst;
    }

    function updateNumberOptions(rows) {
        const before = numbers.map(entry => String(entry.id)).join(',');
        const after = rows.map(entry => String(entry.id)).join(',');
        const pick = selectNumber.value;
        numbers = rows;
        if (before !== after || selectNumber.options.length !== rows.length + 1
            || rows.some((row, i) => selectNumber.options[i + 1]?.textContent !== row.label + ' · ' + row.display_number)) {
            const visible = new Set(rows.map(entry => Number(entry.id)));
            for (const [key, row] of threads) {
                if (!visible.has(Number(row.number_id))) threads.delete(key);
            }
            selectNumber.replaceChildren(new Option('All available inboxes', ''),
                ...rows.map(row => new Option(row.label + ' · ' + row.display_number, row.id)));
            selectNumber.value = rows.some(row => String(row.id) === pick) ? pick : '';
        }
        return before !== after && cursor !== 0;
    }

    function display() {
        const owns = !opening && thread?.status === 'assigned' && Number(thread.assigned_user_id) === owner;
        const lastCustomer = Date.parse((thread?.last_customer_msg_at || '').replace(' ', 'T') + 'Z');
        const minutesLeft = Math.max(0, Math.ceil((lastCustomer + 86400000 - Date.now()) / 60000));
        const windowOpen = !!(thread && Number(thread.window_open)) && (!Number.isFinite(minutesLeft) || minutesLeft > 0);
        byId('wa-title').textContent = opening ? 'New template conversation' : (thread?.customer_name || (thread ? '+' + thread.customer_wa_id : 'Select a conversation'));
        if (!thread || opening) byId('wa-details').replaceChildren();
        byId('wa-actions').hidden = !thread || opening;
        root.querySelectorAll('[data-thread-action]').forEach(action => {
            action.hidden = action.dataset.threadAction === 'claim' ? thread?.status !== 'unassigned' : !owns;
        });
        byId('wa-transfer').hidden = !owns;
        if (owns) {
            const field = byId('wa-agent');
            const agents = thread.agents.filter(agent => Number(agent.id) !== owner);
            const previous = field.value;
            if (agents.map(agent => agent.id + ':' + agent.name).join('|') !== Array.from(field.options, option => option.value + ':' + option.text).join('|')) {
                field.replaceChildren(...agents.map(agent => new Option(agent.name, agent.id)));
                if (agents.some(agent => String(agent.id) === previous)) field.value = previous;
            }
            byId('wa-transfer').hidden = !agents.length;
        }
        byId('wa-history').hidden = opening || !thread;
        byId('wa-empty').hidden = opening || !!thread;
        composer.hidden = !(opening || owns);
        byId('wa-start').hidden = !opening;
        const note = byId('wa-window');
        note.textContent = opening ? 'Select an approved template for a customer who has opted in.'
            : (windowOpen && Number.isFinite(minutesLeft) ? 'Reply window closes in ' + Math.floor(minutesLeft / 60) + ' h ' + (minutesLeft % 60) + ' min.'
                : (windowOpen ? '' : 'The 24-hour reply window is closed. Use an approved template.'));
        note.classList.toggle('wa-window-soon', !opening && windowOpen && Number.isFinite(minutesLeft) && minutesLeft <= 60);
        canFreeForm = !opening && windowOpen;
        if (composer.hidden) {
            if (attachments.isRecording()) attachments.stopVoiceRecorder(true);
            picker.close();
        }
        controls();
    }

    function controls() {
        const usingTemplate = templateMode || !canFreeForm;
        if (usingTemplate) {
            if (attachments.isRecording()) attachments.stopVoiceRecorder(true);
            if (attachments.getFile()) attachments.clearChip();
        }
        const file = usingTemplate ? null : attachments.getFile();
        const audioSelected = isAudioAttachment(file);
        mode.value = usingTemplate ? 'template' : (file ? 'media' : 'text');
        pill.hidden = usingTemplate;
        byId('wa-templates').hidden = !usingTemplate;
        templateClose.hidden = !canFreeForm;
        fileInput.disabled = usingTemplate;
        textInput.disabled = usingTemplate || audioSelected;
        textInput.placeholder = audioSelected
            ? 'Voice note ready — press Send'
            : (file ? 'Add a caption (optional)…' : 'Write a message…');
        emojiBtn.disabled = usingTemplate || audioSelected;
        if (usingTemplate || audioSelected) picker.close();
        byId('wa-variables').querySelectorAll('input').forEach(input => { input.disabled = !usingTemplate; });
        if (attachBtn) attachBtn.hidden = usingTemplate;
        if (recordBtn) recordBtn.hidden = usingTemplate || !attachments.hasVoiceSupport();
        if (templateBtn) templateBtn.hidden = usingTemplate;
        sendBtn.disabled = sending || attachments.isRecording();
        sendTemplateBtn.disabled = sending || !templates.length;
        if (!composer.hidden && usingTemplate && numberId() !== templateNumber) loadTemplates(numberId());
    }

    function variables() {
        const row = templates[Number(selector.value)];
        byId('wa-template-preview').textContent = row ? row.body : '';
        const fields = byId('wa-variables');
        fields.replaceChildren();
        if (!row) return;
        for (const component of ['header', 'body']) {
            const matches = [...row[component].matchAll(/\{\{([1-9][0-9]?)\}\}/g)];
            const count = Math.min(20, Math.max(0, ...matches.map(match => Number(match[1]))));
            for (let i = 1; i <= count; i++) {
                const label = node('label', 'form-group', (component === 'header' ? 'Header ' : 'Body ') + '{{' + i + '}}');
                const input = document.createElement('input');
                input.className = 'form-control';
                input.name = 'variables[' + component + '][]';
                input.maxLength = 1024;
                input.required = true;
                input.disabled = mode.value !== 'template';
                label.append(input);
                fields.append(label);
            }
        }
    }

    async function loadTemplates(number) {
        templateNumber = number;
        templates = [];
        selector.replaceChildren(new Option('No approved templates yet', ''));
        variables();
        if (!number) return;
        try {
            const data = await request('templates', { number_id: number });
            if (templateNumber !== number || numberId() !== number) return;
            templates = data.templates;
            selector.replaceChildren(...templates.map((row, index) => new Option(row.name + ' · ' + row.language, index)));
            if (!templates.length) selector.append(new Option('No approved templates yet', ''));
            variables();
        } catch (error) { report(error.message); }
        if (templateNumber === number) controls();
    }

    function choose(id) {
        if (sending) return;
        attachments.stopVoiceRecorder(true);
        picker.close();
        selected = id;
        opening = false;
        templateMode = false;
        thread = null;
        oldestFirst = false;
        threadCursor = 0;
        messages.clear();
        events.clear();
        core.media.clear();
        attachments.clearChip();
        timeline();
        composer.reset();
        variables();
        autoGrow.reset();
        pendingNonce = null;
        report('');
        display();
        list();
        poll(true);
        if (root.dataset.contact === '1' && id) {
            request('contact', { conversation: id }).then(data => {
                if (selected !== id) return;
                const line = byId('wa-details');
                line.replaceChildren();
                if (data.name) line.append(node('span', null, data.name + ' '));
                if (data.calls) {
                    const link = node('a', null, 'Recent calls');
                    link.href = data.calls;
                    line.append(link);
                }
            }).catch(() => {});
        }
    }

    const poll = core.polling(root, async () => {
        const id = selected;
        try {
            const data = await request('poll', { since: cursor, conversation: id, thread_since: threadCursor });
            if (!root.isConnected) return;
            const membershipChanged = updateNumberOptions(data.numbers);
            cursor = membershipChanged ? 0 : data.cursor;
            for (const item of data.threads) threads.set(Number(item.id), item);
            if (selected === id && !opening) {
                if (!data.thread && thread) {
                    messages.clear();
                    events.clear();
                    threadCursor = 0;
                    core.media.clear();
                    byId('wa-details').replaceChildren();
                }
                thread = data.thread;
                if (thread) {
                    threadCursor = data.cursor;
                    for (const item of data.messages) messages.set(Number(item.id), item);
                    for (const item of data.events) events.set(Number(item.id), item);
                    if (data.messages.length || data.events.length) timeline();
                }
            }
            if (membershipChanged || data.threads.length || cursor === 0 || !byId('wa-list').children.length) list();
            display();
        } catch (error) {
            if (root.isConnected) report(error.message);
        }
    }, () => {
        attachments.stopVoiceRecorder(true);
        picker.destroy();
        core.media.clear();
        attachments.clearChip();
    });

    async function change(action, values = {}, control) {
        const conversation = selected;
        if (control) control.disabled = true;
        try {
            await request(action, { ...values, conversation });
            report('');
        } catch (error) { report(error.message); }
        finally {
            if (control) control.disabled = false;
            poll(true);
        }
    }

    root.querySelectorAll('[data-thread-action]').forEach(action => action.addEventListener('click', () => change(action.dataset.threadAction, {}, action)));
    byId('wa-transfer').addEventListener('submit', event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        change('transfer', data, event.submitter);
    });
    selectNumber.addEventListener('change', () => { list(); if (opening) controls(); });
    byId('wa-search').addEventListener('input', list);
    byId('wa-new').addEventListener('click', () => {
        if (sending || !numbers.length) return;
        attachments.stopVoiceRecorder(true);
        picker.close();
        opening = true;
        templateMode = true;
        selected = 0;
        thread = null;
        composer.reset();
        variables();
        autoGrow.reset();
        attachments.clearChip();
        pendingNonce = null;
        mode.value = 'template';
        report('');
        display();
    });
    templateBtn.addEventListener('click', () => {
        if (sending) return;
        attachments.stopVoiceRecorder(true);
        attachments.clearChip();
        picker.close();
        templateMode = true;
        pendingNonce = null;
        controls();
    });
    templateClose.addEventListener('click', () => {
        if (sending || !canFreeForm) return;
        templateMode = false;
        pendingNonce = null;
        controls();
        textInput.focus();
    });
    selector.addEventListener('change', variables);
    byId('wa-older').addEventListener('click', async event => {
        const control = event.currentTarget;
        const id = selected;
        if (!messages.size) return;
        const anchor = timelineEl.firstElementChild?.id;
        control.disabled = true;
        try {
            const data = await request('poll', { since: cursor, conversation: id, thread_since: threadCursor, before: Math.min(...messages.keys()) });
            if (selected !== id) return;
            for (const item of data.messages) messages.set(Number(item.id), item);
            oldestFirst = data.messages.length < 50;
            timeline(false);
            if (anchor) document.getElementById(anchor)?.scrollIntoView();
        } catch (error) { report(error.message); }
        finally { control.disabled = false; }
    });

    core.bindEnterSubmit(textInput, composer, () => !sending && !attachments.isRecording());

    composer.addEventListener('input', () => { if (!sending) pendingNonce = null; });
    composer.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending || attachments.isRecording()) return;
        const file = attachments.getFile();
        mode.value = (templateMode || !canFreeForm) ? 'template' : (file ? 'media' : 'text');
        const form = new FormData(composer);
        const selectedTemplate = templates[Number(selector.value)];
        // Hidden template inputs otherwise participate in form validation and serialization.
        if (mode.value !== 'template') {
            for (const key of [...form.keys()]) if (key.startsWith('variables[')) form.delete(key);
        }
        if (mode.value === 'template' && !selectedTemplate) return;
        if (mode.value === 'text' && textInput.value.trim() === '') {
            textInput.focus();
            return;
        }
        // The native picker is reset so the same file can be selected again.
        // Serialize the selected File explicitly for both picker and drag-and-drop.
        form.delete('attachment');
        if (mode.value === 'media') {
            if (!file) {
                report('Choose an attachment to send.');
                return;
            }
            if (isAudioAttachment(file)) {
                form.set('text', '');
            }
            form.set('attachment', file);
        }
        form.set('number_id', numberId());
        pendingNonce ??= core.nonce();
        sending = true;
        picker.close();
        controls();
        const conversation = selected;
        try {
            const data = await request('send', { request_id: pendingNonce, conversation,
                template: selectedTemplate?.name || '', language: selectedTemplate?.language || '' }, form);
            pendingNonce = null;
            textInput.value = '';
            autoGrow.reset();
            attachments.clearChip();
            if (opening) {
                sending = false;
                choose(Number(data.conversation));
            } else {
                if (canFreeForm) templateMode = false;
                report('');
            }
        } catch (error) {
            if (error.confirmed) pendingNonce = null;
            report(error.message);
        } finally {
            sending = false;
            controls();
            poll(true);
        }
    });

    poll(true);
})();
