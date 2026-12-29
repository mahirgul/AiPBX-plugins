'use strict';

(() => {
    const root = document.getElementById('msg-inbox');
    if (!root) return;
    const byId = id => root.querySelector('#' + id);

    const core = window.AiPBXInboxCore;
    const request = core.transport({
        root,
        endpoint: '/apps/messenger',
        actionField: 'msg_action',
        errorPrefix: 'The Messenger action failed.',
    });

    const node = (tag, className, value) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (value !== undefined) element.textContent = value;
        return element;
    };

    const owner = Number(root.dataset.agent);
    const selectPage = byId('msg-page');
    const composer = byId('msg-composer');
    const mode = byId('msg-type');
    const tagWrap = byId('msg-tag-wrap');
    const tagSelect = byId('msg-tag');
    const historyEl = byId('msg-history');
    const timelineEl = byId('msg-timeline');
    const fileInput = byId('msg-file');
    const fileChip = byId('msg-file-preview');
    const drop = byId('msg-drop');
    const threads = new Map();
    const messages = new Map();
    const events = new Map();
    let pages = [];
    let queueMode = core.initFilterTabs(root, ['queue', 'mine', 'all'], 'queue', next => {
        queueMode = next;
        list();
    });
    const query = new URLSearchParams(location.search);
    let selected = Number(query.get('conversation') || query.get('focus')) || 0;
    let thread = null;
    let cursor = 0;
    let threadCursor = 0;
    let sending = false;
    let pendingNonce = null;
    let oldestFirst = false;
    let currentFile = null;
    let chipUrl = null;

    const report = value => { byId('msg-feedback').textContent = value; };

    const receipts = {
        queued: 'Sending',
        sent: '✓ Sent',
        delivered: '✓✓ Delivered',
        read: '✓✓ Read',
        failed: 'Failed',
        unconfirmed: 'Delivery unconfirmed',
    };
    const acceptTypes = new Set([
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'application/pdf', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'video/mp4',
    ]);
    const acceptExtensions = {
        jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp',
        pdf: 'application/pdf', ogg: 'audio/ogg', oga: 'audio/ogg', mp3: 'audio/mpeg', m4a: 'audio/mp4', mp4: 'video/mp4',
    };

    function clock(stamp) {
        if (!stamp) return '';
        const date = new Date(String(stamp).replace(' ', 'T') + 'Z');
        if (Number.isNaN(date.getTime())) return '';
        const time = date.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
        return date.toDateString() === new Date().toDateString() ? time
            : date.toLocaleDateString([], {day: 'numeric', month: 'short'}) + ' ' + time;
    }

    function initials(value) {
        const parts = String(value || '').split(/\s+/).filter(Boolean);
        return ((parts.length > 1 ? parts[0][0] + parts[1][0] : (parts[0] || '?').slice(0, 2))).toUpperCase();
    }

    function list() {
        const page = Number(selectPage.value);
        const search = byId('msg-search').value.trim().toLowerCase();
        const all = [...threads.values()].filter(item => !page || Number(item.page_row_id) === page);
        const queueCount = all.filter(item => item.status === 'unassigned').length;
        root.querySelector('[data-tab="queue"] span').textContent = queueCount ? 'Queue (' + queueCount + ')' : 'Queue';
        const rows = all.filter(item => (queueMode === 'all' || (queueMode === 'queue' && item.status === 'unassigned')
            || (queueMode === 'mine' && Number(item.assigned_user_id) === owner))
            && (!search || [item.customer_name, item.customer_psid, item.last_preview].join(' ').toLowerCase().includes(search)));
        rows.sort((a, b) => String(b.last_message_at || '').localeCompare(String(a.last_message_at || '')) || Number(b.id) - Number(a.id));
        const container = byId('msg-list');
        container.replaceChildren();
        if (!rows.length) {
            container.append(node('p', 'u-muted', 'No conversations in this view.'));
            return;
        }
        for (const item of rows) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'msg-thread';
            if (Number(item.id) === selected) row.setAttribute('aria-current', 'true');
            const title = item.customer_name || 'Messenger #' + item.customer_psid;
            const unread = Number(item.unread_count) || 0;
            const main = node('span', 'msg-thread-main');
            const top = node('span', 'msg-thread-top');
            top.append(node('span', 'msg-thread-name' + (unread ? ' msg-unread' : ''), title),
                node('span', 'msg-thread-time', clock(item.last_message_at)));
            main.append(top, node('span', 'msg-thread-preview', item.last_preview || ''));
            const side = node('span', 'msg-thread-side');
            if (unread) side.append(node('span', 'msg-thread-badge', String(unread)));
            side.append(node('span', 'msg-thread-state', item.status));
            row.append(node('span', 'msg-thread-avatar', initials(title)), main, side);
            row.addEventListener('click', () => choose(Number(item.id)));
            container.append(row);
        }
    }

    function mediaBlob(item) {
        return core.media.attachment(String(item.id), () => request('attachment', {message: item.id}));
    }

    async function mountMedia(slot) {
        const item = slot.item;
        try {
            const entry = await mediaBlob(item);
            if (!slot.isConnected) return;
            const media = node('div', 'msg-media');
            const type = item.msg_type;
            if (type === 'image') {
                const image = document.createElement('img');
                image.src = entry.url;
                image.alt = item.filename || 'Photo';
                const open = node('button', 'msg-media-preview');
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
                const row = node('div', 'msg-media-row');
                const icon = node('div', 'msg-media-icon');
                icon.append(node('i', 'fas ' + core.attachmentIcon(item.filename, entry.blob.type)));
                const info = node('div', 'msg-media-doc');
                info.append(node('span', null, item.filename || 'Document'), node('small', null, core.attachmentSize(entry.blob.size)));
                row.append(icon, info);
                media.append(row);
            }
            slot.replaceWith(media);
        } catch (error) {
            slot.classList.add('msg-error-note');
            slot.textContent = error.message;
        }
    }

    const lazy = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            lazy.unobserve(entry.target);
            mountMedia(entry.target);
        }
    }, {root: historyEl, rootMargin: '320px'}) : null;

    async function saveMedia(item) {
        try {
            const entry = await mediaBlob(item);
            const name = item.filename
                || 'messenger-' + item.msg_type + '.' + (String(entry.blob.type).split('/')[1] || 'bin');
            core.saveAttachment(entry, name);
        } catch (error) { report(error.message); }
    }

    function nearBottom() {
        return historyEl.scrollHeight - historyEl.scrollTop - historyEl.clientHeight < 90;
    }

    function bubble(item) {
        const line = document.createElement('li');
        line.id = 'msg-msg-' + item.id;
        line.className = 'msg-msg ' + (item.direction === 'out' ? 'msg-msg-out' : 'msg-msg-in');
        const shell = node('div', 'msg-bubble');
        shell.title = item.created_at + ' UTC';
        const hasMedia = Number(item.has_media);
        if (hasMedia) {
            const slot = node('div', 'msg-media-loading',
                item.msg_type === 'document' ? 'Loading ' + (item.filename || 'document') + '…' : 'Loading media…');
            slot.item = item;
            if (lazy) lazy.observe(slot); else mountMedia(slot);
            shell.append(slot);
        }
        if (item.body) shell.append(node('p', 'msg-bubble-text', item.body));
        if (!hasMedia && !item.body) shell.append(node('p', 'msg-bubble-text', item.msg_type));
        const meta = node('div', 'msg-meta');
        meta.append(node('span', null, clock(item.created_at)));
        if (item.direction === 'out') {
            meta.append(node('span', null, (item.sender || 'Agent') + ' · ' + (receipts[item.msg_status] || item.msg_status)));
            meta.lastChild.className = item.msg_status === 'read' ? 'msg-receipt-read'
                : (item.msg_status === 'failed' || item.msg_status === 'unconfirmed' ? 'msg-receipt-failed' : '');
        } else {
            meta.append(node('span', null, 'Customer'));
        }
        if (hasMedia) {
            const save = node('button', 'msg-media-save');
            save.type = 'button';
            save.title = 'Save attachment';
            save.append(node('i', 'fas fa-download'));
            save.addEventListener('click', () => saveMedia(item));
            meta.append(save);
        }
        line.append(shell, meta);
        if (item.error_detail) line.append(node('small', 'msg-error-note', item.error_detail));
        return line;
    }

    function event(item) {
        const line = document.createElement('li');
        line.className = 'msg-event';
        const actions = {
            claimed: 'claimed the conversation',
            released: 'released the conversation',
            closed: 'resolved the conversation',
            reopened: 'reopened the conversation',
            transferred: 'transferred the conversation to ' + (item.target || 'an agent'),
        };
        line.append(node('small', null, clock(item.created_at) + ' · ' + (item.actor || 'System') + ' ' + actions[item.event_type]));
        if (item.note) line.append(node('p', 'msg-event-note', item.note));
        return line;
    }

    function timeline(follow = nearBottom()) {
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
        byId('msg-older').hidden = messages.size < 50 || oldestFirst;
    }

    function updatePageOptions(rows) {
        const before = pages.map(entry => String(entry.id)).join(',');
        const after = rows.map(entry => String(entry.id)).join(',');
        const pick = selectPage.value;
        pages = rows;
        if (before !== after || selectPage.options.length !== rows.length + 1
            || rows.some((row, i) => selectPage.options[i + 1]?.textContent !== row.label + (row.page_name ? ' · ' + row.page_name : ''))) {
            const visible = new Set(rows.map(entry => Number(entry.id)));
            for (const [key, row] of threads) {
                if (!visible.has(Number(row.page_row_id))) threads.delete(key);
            }
            selectPage.replaceChildren(new Option('All available pages', ''),
                ...rows.map(row => new Option(row.label + (row.page_name ? ' · ' + row.page_name : ''), row.id)));
            selectPage.value = rows.some(row => String(row.id) === pick) ? pick : '';
        }
        return before !== after && cursor !== 0;
    }

    function display() {
        const owns = thread?.status === 'assigned' && Number(thread.assigned_user_id) === owner;
        const lastCustomer = Date.parse((thread?.last_customer_msg_at || '').replace(' ', 'T') + 'Z');
        const minutesLeft = Math.max(0, Math.ceil((lastCustomer + 86400000 - Date.now()) / 60000));
        const windowOpen = !!(thread && Number(thread.window_open)) && (!Number.isFinite(minutesLeft) || minutesLeft > 0);
        byId('msg-title').textContent = thread ? (thread.customer_name || 'Messenger #' + thread.customer_psid) : 'Select a conversation';
        byId('msg-details').textContent = thread ? (thread.label + ' · PSID ' + thread.customer_psid) : '';
        byId('msg-actions').hidden = !thread;
        root.querySelectorAll('[data-thread-action]').forEach(action => {
            action.hidden = action.dataset.threadAction === 'claim' ? thread?.status !== 'unassigned' : !owns;
        });
        byId('msg-transfer').hidden = !owns;
        if (owns) {
            const field = byId('msg-agent');
            const agents = thread.agents.filter(agent => Number(agent.id) !== owner);
            const previous = field.value;
            if (agents.map(agent => agent.id + ':' + agent.name).join('|') !== Array.from(field.options, option => option.value + ':' + option.text).join('|')) {
                field.replaceChildren(...agents.map(agent => new Option(agent.name, agent.id)));
                if (agents.some(agent => String(agent.id) === previous)) field.value = previous;
            }
            byId('msg-transfer').hidden = !agents.length;
        }
        byId('msg-history').hidden = !thread;
        byId('msg-empty').hidden = !!thread;
        composer.hidden = !owns;
        const note = byId('msg-window');
        note.textContent = !thread ? ''
            : (windowOpen && Number.isFinite(minutesLeft) ? 'Reply window closes in ' + Math.floor(minutesLeft / 60) + ' h ' + (minutesLeft % 60) + ' min.'
                : (windowOpen ? '' : 'The 24-hour reply window is closed. Select a Meta message tag.'));
        note.classList.toggle('msg-window-soon', windowOpen && Number.isFinite(minutesLeft) && minutesLeft <= 60);
        for (const option of mode.options) option.disabled = option.value !== 'tag' && !windowOpen;
        if (mode.selectedOptions[0]?.disabled) mode.value = 'tag';
        controls();
    }

    function controls() {
        const usingTag = mode.value === 'tag';
        const usingMedia = mode.value === 'media';
        tagWrap.hidden = !usingTag;
        tagSelect.disabled = !usingTag;
        byId('msg-text-label').hidden = usingMedia;
        composer.elements.text.required = !usingMedia;
        byId('msg-file-label').hidden = !usingMedia;
        fileInput.disabled = !usingMedia;
        byId('msg-send').disabled = sending;
    }

    function choose(id) {
        if (sending) return;
        selected = id;
        thread = null;
        oldestFirst = false;
        threadCursor = 0;
        messages.clear();
        events.clear();
        core.media.clear();
        clearChip();
        timeline();
        composer.reset();
        pendingNonce = null;
        report('');
        display();
        list();
        poll(true);
    }

    const poll = core.polling(root, async () => {
        const id = selected;
        try {
            const data = await request('poll', { since: cursor, conversation: id, thread_since: threadCursor });
            if (!root.isConnected) return;
            const membershipChanged = updatePageOptions(data.pages);
            cursor = membershipChanged ? 0 : data.cursor;
            for (const item of data.threads) threads.set(Number(item.id), item);
            if (selected === id) {
                if (!data.thread && thread) {
                    messages.clear();
                    events.clear();
                    threadCursor = 0;
                    core.media.clear();
                }
                thread = data.thread;
                if (thread) {
                    threadCursor = data.cursor;
                    for (const item of data.messages) messages.set(Number(item.id), item);
                    for (const item of data.events) events.set(Number(item.id), item);
                    if (data.messages.length || data.events.length) timeline();
                }
            }
            if (membershipChanged || data.threads.length || cursor === 0 || !byId('msg-list').children.length) list();
            display();
        } catch (error) {
            if (root.isConnected) report(error.message);
        }
    }, () => {
        core.media.clear();
        clearChip();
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
    byId('msg-transfer').addEventListener('submit', event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        change('transfer', data, event.submitter);
    });
    selectPage.addEventListener('change', list);
    byId('msg-search').addEventListener('input', list);
    mode.addEventListener('change', controls);
    byId('msg-older').addEventListener('click', async event => {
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

    function clearChip() {
        currentFile = null;
        if (chipUrl) {
            URL.revokeObjectURL(chipUrl);
            chipUrl = null;
        }
        fileChip.hidden = true;
        fileChip.replaceChildren();
        fileInput.value = '';
    }

    function fileProblem(file) {
        const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
        const type = acceptTypes.has(file.type) ? file.type : acceptExtensions[extension];
        if (!type) return 'Unsupported attachment. Use a picture, voice note, video or PDF.';
        if (file.size > 10 * 1024 * 1024) return 'The attachment is larger than 10 MB.';
        return '';
    }

    function showChip(file) {
        clearChip();
        currentFile = file;
        if (file.type.startsWith('image/')) {
            chipUrl = URL.createObjectURL(file);
            const image = document.createElement('img');
            image.src = chipUrl;
            image.alt = '';
            fileChip.append(image);
        } else {
            const icon = node('div', 'msg-media-icon');
            icon.append(node('i', 'fas ' + core.attachmentIcon(file.name, file.type)));
            fileChip.append(icon);
        }
        const info = node('div', 'msg-media-doc');
        info.append(node('span', null, file.name), node('small', null, core.attachmentSize(file.size)));
        const remove = node('button', null);
        remove.type = 'button';
        remove.title = 'Remove attachment';
        remove.append(node('i', 'fas fa-times'));
        remove.addEventListener('click', () => {
            if (sending) return;
            pendingNonce = null;
            clearChip();
        });
        fileChip.append(info, remove);
        fileChip.hidden = false;
    }

    fileInput.addEventListener('change', () => {
        if (sending) return;
        pendingNonce = null;
        const file = fileInput.files[0];
        if (!file) {
            clearChip();
            return;
        }
        const problem = fileProblem(file);
        if (problem) {
            report(problem);
            clearChip();
            return;
        }
        report('');
        showChip(file);
    });

    ['dragenter', 'dragover'].forEach(name => drop.addEventListener(name, event => {
        event.preventDefault();
        drop.classList.add('msg-drop-over');
    }));
    ['dragleave', 'drop'].forEach(name => drop.addEventListener(name, event => {
        event.preventDefault();
        drop.classList.remove('msg-drop-over');
    }));
    drop.addEventListener('drop', event => {
        const file = event.dataTransfer?.files[0];
        if (!file) return;
        if (mode.value !== 'media') {
            mode.value = 'media';
            mode.dispatchEvent(new Event('change'));
        }
        const problem = fileProblem(file);
        if (problem) {
            report(problem);
            return;
        }
        report('');
        if (sending) return;
        pendingNonce = null;
        showChip(file);
    });

    composer.elements.text.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            if (!sending) composer.requestSubmit();
        }
    });

    composer.addEventListener('input', () => { if (!sending) pendingNonce = null; });
    composer.addEventListener('submit', async event => {
        event.preventDefault();
        const form = new FormData(composer);
        form.delete('attachment');
        if (mode.value === 'media') {
            if (!currentFile) {
                report('Choose an attachment to send.');
                return;
            }
            form.set('attachment', currentFile);
        }
        pendingNonce ??= core.nonce();
        sending = true;
        controls();
        try {
            await request('send', { request_id: pendingNonce, conversation: selected }, form);
            pendingNonce = null;
            composer.elements.text.value = '';
            clearChip();
            report('');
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
