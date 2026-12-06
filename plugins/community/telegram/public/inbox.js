'use strict';

(() => {
    const root = document.getElementById('tg-inbox');
    if (!root) return;
    const element = id => root.querySelector('#' + id);

    // The transport, DOM helpers and the shared media cache come from the inbox core;
    // everything below it is Telegram's own rendering and controls.
    const core = window.AiPBXInboxCore;
    const {text, button} = core;
    const request = core.transport({root, endpoint: '/apps/telegram', actionField: 'tg_action',
        errorPrefix: 'The Telegram action failed.'});

    const owner = Number(root.dataset.agent);
    const threads = new Map(), messages = new Map(), events = new Map();
    const composer = element('tg-compose');
    const transfer = element('tg-transfer');
    const timelineEl = element('tg-timeline');
    let bot = '', filter = 'queued';
    let selected = Number(new URLSearchParams(location.search).get('thread')) || 0;
    let thread = null, cursor = 0, threadCursor = 0;
    let sending = false, reachedStart = false, nonce = null;

    const feedback = value => { element('tg-feedback').textContent = value; };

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
        if (!rows.length) container.append(text('p', 'No conversations in this view.'));
        for (const item of rows) {
            const row = document.createElement('p');
            const control = button(title(item), () => choose(Number(item.id)));
            if (Number(item.id) === selected) control.setAttribute('aria-current', 'true');
            row.append(control, text('span', ' · ' + item.status));
            if (item.preview) row.append(document.createElement('br'), text('span', item.preview));
            container.append(row);
        }
    }

    // --- Inline media -------------------------------------------------------
    // Attachments are served only through the signed-in POST action, so they are
    // fetched once as blobs (core.media caches the object URLs) and mounted when
    // the message scrolls into view; a long history is not downloaded up front.

    function mediaBlob(row) {
        return core.media.attachment(String(row.id), () => request('attachment', {message: row.id}));
    }

    // Playback continues when the timeline re-renders because a new message arrived.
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

    const lazy = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            lazy.unobserve(entry.target);
            mountMedia(entry.target);
        }
    }, {rootMargin: '320px'}) : null;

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

    function renderTimeline() {
        for (const media of timelineEl.querySelectorAll('audio, video')) {
            const id = media.closest('li')?.dataset.id;
            if (id && media.readyState > 0) {
                resume.set(id, {time: media.currentTime, playing: !media.paused && !media.ended});
            }
        }
        // The timeline is rebuilt on each new message; re-observe the fresh slots only.
        lazy?.disconnect();
        const nodes = [];
        for (const {kind, row} of core.timelineRows(messages, events)) {
            const line = document.createElement('li');
            if (kind === 'event') {
                const actions = {claimed:'claimed', released:'released', resolved:'resolved', reopened:'reopened', transferred:'handed off'};
                line.append(text('small', row.created_at + ' UTC · ' + (row.actor || 'System') + ' ' + actions[row.action]
                    + ' the conversation' + (row.target && row.action === 'transferred' ? ' to ' + row.target : '')));
                if (row.note) line.append(text('p', row.note));
            } else {
                const states = {sending:'Sending', sent:'Sent to Telegram', failed:'Failed', unconfirmed:'Delivery unconfirmed'};
                const label = row.direction === 'out' ? (row.sender || 'Agent') + ' · ' + states[row.state] : 'Customer';
                line.dataset.id = String(row.id);
                line.append(text('small', row.created_at + ' UTC · ' + label));
                if (row.body) line.append(text('p', row.body));
                if (row.error_message) line.append(text('small', row.error_message));
                if (Number(row.has_file)) line.append(mediaSlot(row));
            }
            nodes.push(line);
        }
        timelineEl.replaceChildren(...nodes);
        element('tg-older').hidden = messages.size < 50 || reachedStart;
    }

    function display(agents = []) {
        const owns = thread?.status === 'assigned' && Number(thread.owner_id) === owner;
        element('tg-title').textContent = thread ? title(thread) : 'Select a conversation';
        for (const action of root.querySelectorAll('[data-tg-action]')) {
            action.hidden = action.dataset.tgAction === 'claim' ? thread?.status !== 'queued' : !owns;
        }
        const eligible = agents.filter(agent => Number(agent.id) !== owner);
        composer.hidden = !owns;
        transfer.hidden = !owns || !eligible.length;
        if (!transfer.hidden) {
            const target = element('tg-agent');
            const previous = target.value;
            target.replaceChildren(...eligible.map(agent => new Option(agent.name, agent.id)));
            if (eligible.some(agent => String(agent.id) === previous)) target.value = previous;
        }
    }

    function clearThread() {
        thread = null;
        threadCursor = 0;
        reachedStart = false;
        messages.clear(); events.clear();
        core.media.clear();
        composer.reset();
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
    root.querySelector('.ui-tabs').addEventListener('tabchange', event => {
        filter = event.detail;
        renderList();
    });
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
            renderTimeline();
        } catch (error) { feedback(error.message); }
        finally { control.disabled = false; }
    });

    composer.addEventListener('input', () => { if (!sending) nonce = null; });
    composer.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending) return;
        const control = element('tg-send');
        nonce ??= core.nonce();
        sending = true;
        control.disabled = true;
        try {
            await request('send', {thread: selected, request_id: nonce}, new FormData(composer));
            composer.reset();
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
