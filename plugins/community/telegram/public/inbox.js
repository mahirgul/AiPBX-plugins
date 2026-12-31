'use strict';

(() => {
    const root = document.getElementById('tg-inbox');
    if (!root) return;
    const element = id => root.querySelector('#' + id);

    // The transport, DOM helpers and the shared media cache come from the inbox core;
    // everything below it is Telegram's own rendering and controls.
    const core = window.AiPBXInboxCore;
    const {text, node, clock, initials} = core;
    const request = core.transport({root, endpoint: '/apps/telegram', actionField: 'tg_action',
        errorPrefix: 'The Telegram action failed.'});

    const owner = Number(root.dataset.agent);
    const threads = new Map(), messages = new Map(), events = new Map();
    const composer = element('tg-compose');
    const transfer = element('tg-transfer');
    const historyEl = element('tg-history');
    const emptyEl = element('tg-empty');
    const timelineEl = element('tg-timeline');
    const fileInput = element('tg-file');
    const fileChip = element('tg-file-preview');
    const bar = element('tg-bar');
    const textInput = element('tg-text');
    const emojiBtn = element('tg-emoji-btn');
    const attachBtn = element('tg-attach-btn');
    const recordBtn = element('tg-record-btn');
    const recordBar = element('tg-record-bar');
    const recordStatus = element('tg-record-status');
    const cancelRecordBtn = element('tg-record-cancel');
    const stopRecordBtn = element('tg-record-stop');

    const acceptTypes = new Set([
        'image/jpeg', 'image/png', 'image/webp', 'application/pdf',
        'audio/ogg', 'application/ogg', 'audio/opus', 'audio/mpeg', 'audio/mp4',
        'audio/x-m4a', 'audio/aac', 'audio/x-aac', 'audio/wav', 'audio/x-wav', 'audio/webm',
        'video/mp4',
    ]);
    const acceptExtensions = {
        jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', pdf: 'application/pdf',
        ogg: 'audio/ogg', oga: 'audio/ogg', opus: 'audio/ogg', mp3: 'audio/mpeg',
        m4a: 'audio/mp4', aac: 'audio/aac', wav: 'audio/wav', webm: 'audio/webm',
        mp4: 'video/mp4',
    };

    let bot = '';
    let filter = core.initFilterTabs(root, ['queued', 'mine', 'all'], 'queued', next => {
        filter = next;
        renderList();
    });
    const query = new URLSearchParams(location.search);
    let selected = Number(query.get('thread') || query.get('focus')) || 0;
    let thread = null, cursor = 0, threadCursor = 0;
    let sending = false, reachedStart = false, nonce = null;

    const feedback = value => { element('tg-feedback').textContent = value; };

    const autoGrow = core.autoGrowTextarea(textInput);
    const picker = core.emojiPicker({ triggerBtn: emojiBtn, textarea: textInput, container: bar });
    const attachments = core.attachmentComposer({
        prefix: 'tg',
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
        acceptTypes,
        acceptExtensions,
        unsupportedMessage: 'Unsupported attachment. Use an image, voice note, video or PDF.',
        clearOnInvalidInput: false,
        isBusy: () => sending,
        onClearNonce: () => { nonce = null; },
        onReport: feedback,
        onChange: file => {
            textInput.placeholder = file ? 'Add a caption (optional)…' : 'Write a message…';
            textInput.focus();
        },
        onRecordCancelled: () => {
            textInput.focus();
        },
        onStateChange: () => { element('tg-send').disabled = sending || attachments.isRecording(); },
    });

    const title = entry => entry.customer_name || (entry.username ? '@' + entry.username : 'Telegram conversation ' + entry.id);

    function renderList() {
        const search = element('tg-search').value.trim().toLowerCase();
        const all = [...threads.values()];
        const count = all.filter(item => item.status === 'queued').length;
        root.querySelector('[data-tab="queued"] span').textContent = count ? 'Queue (' + count + ')' : 'Queue';
        const rows = all.filter(item => (filter === 'all' || (filter === 'queued' && item.status === 'queued')
            || (filter === 'mine' && Number(item.owner_id) === owner))
            && (!search || [title(item), item.username, item.preview].join(' ').toLowerCase().includes(search)));
        rows.sort((a, b) => String(b.last_activity || '').localeCompare(String(a.last_activity || '')) || Number(b.id) - Number(a.id));
        const container = element('tg-threads');
        container.replaceChildren();
        if (!rows.length) {
            container.append(node('p', 'u-muted', 'No conversations in this view.'));
            return;
        }
        for (const item of rows) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'tg-thread';
            if (Number(item.id) === selected) row.setAttribute('aria-current', 'true');
            const label = title(item);
            const main = node('span', 'tg-thread-main');
            const top = node('span', 'tg-thread-top');
            top.append(node('span', 'tg-thread-name', label), node('span', 'tg-thread-time', clock(item.last_activity)));
            main.append(top, node('span', 'tg-thread-preview', item.preview || ''));
            row.append(node('span', 'tg-thread-avatar', initials(label)), main, node('span', 'tg-thread-state', item.status));
            row.addEventListener('click', () => choose(Number(item.id)));
            container.append(row);
        }
    }

    // --- Inline media -------------------------------------------------------

    function mediaBlob(row) {
        return core.media.attachment(String(row.id), () => request('attachment', {message: row.id}));
    }

    const resume = new Map();

    function player(kind, row, entry) {
        const media = document.createElement(kind);
        media.controls = true;
        media.preload = 'metadata';
        media.src = entry.url;
        const state = resume.get(String(row.id));
        if (state) {
            media.addEventListener('loadedmetadata', () => {
                media.currentTime = state.time;
                if (state.playing) media.play().catch(() => {});
            }, {once: true});
        }
        return media;
    }

    function mediaNode(row, entry) {
        const media = document.createElement('div');
        media.className = 'tg-media';
        const name = entry.filename || row.file_name || 'Attachment';
        const kind = String(entry.blob.type || '').split('/')[0];
        if (kind === 'image') {
            const image = document.createElement('img');
            image.src = entry.url;
            image.alt = name;
            const open = document.createElement('button');
            open.type = 'button';
            open.className = 'tg-media-preview';
            open.setAttribute('aria-label', 'Open attachment preview');
            open.addEventListener('click', () => core.lightbox(entry.url));
            open.append(image);
            media.append(open);
        } else if (kind === 'audio' || kind === 'video') {
            media.append(player(kind, row, entry));
        } else {
            const wrap = document.createElement('div');
            wrap.className = 'tg-media-row';
            const icon = document.createElement('div');
            icon.className = 'tg-media-icon';
            const glyph = document.createElement('i');
            glyph.className = 'fas ' + core.attachmentIcon(name, entry.blob.type);
            icon.append(glyph);
            const info = document.createElement('div');
            info.className = 'tg-media-doc';
            info.append(text('span', name), text('small', core.attachmentSize(entry.blob.size)));
            wrap.append(icon, info);
            media.append(wrap);
        }
        const save = document.createElement('button');
        save.type = 'button';
        save.className = 'tg-media-save';
        save.title = 'Save attachment';
        save.setAttribute('aria-label', 'Save ' + name);
        const download = document.createElement('i');
        download.className = 'fas fa-download';
        save.append(download);
        save.addEventListener('click', () => core.saveAttachment(entry));
        media.append(save);
        return media;
    }

    const lazy = core.lazyMediaObserver(historyEl, mountMedia);

    async function mountMedia(slot) {
        const row = slot.item;
        try {
            const entry = await mediaBlob(row);
            if (!slot.isConnected) return;
            slot.replaceWith(mediaNode(row, entry));
        } catch (error) {
            if (!slot.isConnected) return;
            slot.className = 'tg-media-error';
            slot.textContent = error.message;
        }
    }

    function mediaSlot(row) {
        const slot = document.createElement('div');
        slot.className = 'tg-media-loading';
        slot.textContent = 'Loading ' + (row.file_name || 'attachment') + '…';
        slot.item = row;
        if (lazy) lazy.observe(slot); else mountMedia(slot);
        return slot;
    }

    function nearBottom() {
        return !historyEl || (historyEl.scrollHeight - historyEl.scrollTop - historyEl.clientHeight < 90);
    }

    function renderTimeline(follow = nearBottom()) {
        for (const media of timelineEl.querySelectorAll('audio, video')) {
            const id = media.closest('li')?.dataset.id;
            if (id && media.readyState > 0) {
                resume.set(id, {time: media.currentTime, playing: !media.paused && !media.ended});
            }
        }
        lazy?.disconnect();
        const nodes = [];
        for (const {kind, row} of core.timelineRows(messages, events)) {
            const line = document.createElement('li');
            if (kind === 'event') {
                line.className = 'tg-event';
                const actions = {claimed:'claimed', released:'released', resolved:'resolved', reopened:'reopened', transferred:'handed off'};
                line.append(text('small', clock(row.created_at) + ' · ' + (row.actor || 'System') + ' ' + actions[row.action]
                    + ' the conversation' + (row.target && row.action === 'transferred' ? ' to ' + row.target : '')));
                if (row.note) line.append(core.eventNote(row.note));
            } else {
                line.className = 'tg-msg ' + (row.direction === 'out' ? 'tg-msg-out' : 'tg-msg-in');
                line.dataset.id = String(row.id);
                const shell = node('div', 'tg-bubble');
                shell.title = row.created_at + ' UTC';
                if (Number(row.has_file)) shell.append(mediaSlot(row));
                if (row.body) shell.append(node('p', 'tg-bubble-text', row.body));
                const states = {sending:'Sending', sent:'✓ Sent', failed:'Failed', unconfirmed:'Delivery unconfirmed'};
                const label = row.direction === 'out' ? (row.sender || 'Agent') + ' · ' + (states[row.state] || row.state) : 'Customer';
                const meta = node('div', 'tg-meta');
                meta.append(text('span', clock(row.created_at)), text('span', label));
                line.append(shell, meta);
                if (row.error_message) line.append(node('small', 'tg-media-error', row.error_message));
            }
            nodes.push(line);
        }
        timelineEl.replaceChildren(...nodes);
        if (follow && historyEl) historyEl.scrollTop = historyEl.scrollHeight;
        element('tg-older').hidden = messages.size < 50 || reachedStart;
    }

    function display(agents = []) {
        const owns = thread?.status === 'assigned' && Number(thread.owner_id) === owner;
        element('tg-title').textContent = thread ? title(thread) : 'Select a conversation';
        const sub = element('tg-subtitle');
        if (sub) sub.textContent = thread ? (thread.username ? '@' + thread.username : 'Status: ' + thread.status) : '';
        for (const action of root.querySelectorAll('[data-tg-action]')) {
            action.hidden = action.dataset.tgAction === 'claim' ? thread?.status !== 'queued' : !owns;
        }
        const eligible = agents.filter(agent => Number(agent.id) !== owner);
        if (historyEl) historyEl.hidden = !thread;
        if (emptyEl) emptyEl.hidden = !!thread;
        composer.hidden = !owns;
        if (composer.hidden) {
            if (attachments.isRecording()) attachments.stopVoiceRecorder(true);
            picker.close();
        }
        if (recordBtn) recordBtn.hidden = !attachments.hasVoiceSupport();
        transfer.hidden = !owns || !eligible.length;
        if (!transfer.hidden) {
            const target = element('tg-agent');
            const previous = target.value;
            const nextKey = eligible.map(agent => agent.id + ':' + agent.name).join('|');
            const curKey = Array.from(target.options, option => option.value + ':' + option.text).join('|');
            if (nextKey !== curKey) {
                target.replaceChildren(...eligible.map(agent => new Option(agent.name, agent.id)));
                if (eligible.some(agent => String(agent.id) === previous)) target.value = previous;
            }
        }
    }

    core.bindEnterSubmit(textInput, composer, () => !sending && !attachments.isRecording());

    function clearThread() {
        attachments.stopVoiceRecorder(true);
        attachments.clearChip();
        picker.close();
        thread = null;
        threadCursor = 0;
        reachedStart = false;
        messages.clear(); events.clear();
        core.media.clear();
        composer.reset();
        autoGrow.reset();
        textInput.placeholder = 'Write a message…';
        transfer.reset();
        nonce = null;
        display();
        renderTimeline();
        resume.clear();
    }

    function choose(id) {
        if (sending) return;
        selected = id;
        clearThread();
        renderList();
        feedback('');
        poll(true);
    }

    const poll = core.polling(root, async () => {
        const id = selected;
        try {
            const data = await request('poll', {since: cursor, thread: id, thread_since: threadCursor});
            if (!root.isConnected) return;
            if (bot && bot !== data.bot) {
                bot = data.bot;
                cursor = 0;
                selected = 0;
                threads.clear();
                clearThread();
                renderList();
                return;
            }
            bot = data.bot;
            cursor = data.cursor;
            for (const row of data.threads) threads.set(Number(row.id), row);
            if (data.threads.length || !element('tg-threads').children.length) renderList();
            if (id === selected) {
                if (!data.thread && thread) clearThread();
                thread = data.thread;
                if (thread) {
                    threadCursor = data.cursor;
                    for (const row of data.messages) messages.set(Number(row.id), row);
                    for (const row of data.events) events.set(Number(row.id), row);
                    if (data.messages.length || data.events.length) renderTimeline();
                }
                display(data.agents);
            }
        } catch (error) {
            if (!root.isConnected) return;
            if (error.confirmed) {
                cursor = 0;
                threads.clear();
                clearThread();
                renderList();
            }
            feedback(error.message);
        }
    }, () => {
        attachments.stopVoiceRecorder(true);
        attachments.clearChip();
        picker.destroy();
        lazy?.disconnect();
        core.media.clear();
        resume.clear();
    });

    async function change(action, control, form) {
        control.disabled = true;
        try { await request(action, {thread: selected}, form); feedback(''); }
        catch (error) { feedback(error.message); }
        finally { control.disabled = false; poll(true); }
    }

    for (const control of root.querySelectorAll('[data-tg-action]')) {
        control.addEventListener('click', () => change(control.dataset.tgAction, control));
    }
    element('tg-search').addEventListener('input', renderList);
    transfer.addEventListener('submit', event => {
        event.preventDefault();
        change('transfer', event.submitter || transfer.querySelector('button'), new FormData(transfer));
    });

    element('tg-older').addEventListener('click', async event => {
        const id = selected;
        const control = event.currentTarget;
        control.disabled = true;
        try {
            const data = await request('poll', {since: cursor, thread: id, thread_since: threadCursor, before: Math.min(...messages.keys())});
            if (id !== selected) return;
            for (const row of data.messages) messages.set(Number(row.id), row);
            reachedStart = data.messages.length < 50;
            renderTimeline(false);
        } catch (error) { feedback(error.message); }
        finally { control.disabled = false; }
    });

    composer.addEventListener('input', () => { if (!sending) nonce = null; });
    composer.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending || attachments.isRecording()) return;
        const selectedFile = attachments.getFile();
        if (!selectedFile && textInput.value.trim() === '') {
            textInput.focus();
            return;
        }
        const control = element('tg-send');
        const form = new FormData(composer);
        form.delete('attachment');
        if (selectedFile) form.set('attachment', selectedFile);
        nonce ??= core.nonce();
        sending = true;
        picker.close();
        control.disabled = true;
        try {
            await request('send', {thread: selected, request_id: nonce}, form);
            composer.reset();
            autoGrow.reset();
            textInput.placeholder = 'Write a message…';
            attachments.clearChip();
            nonce = null;
            feedback('');
        } catch (error) {
            if (error.confirmed) nonce = null;
            feedback(error.message);
        } finally {
            sending = false;
            control.disabled = false;
            poll(true);
        }
    });

    poll(true);
})();
