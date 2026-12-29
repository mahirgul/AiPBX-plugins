'use strict';

(() => {
    const root = document.getElementById('wa-inbox');
    if (!root) return;
    const byId = id => root.querySelector('#' + id);

    // The transport, the media object-URL store and the lightbox come from the shared inbox
    // core; everything below it is WhatsApp's own rendering and controls.
    const core = window.AiPBXInboxCore;
    const request = core.transport({root, endpoint: '/apps/whatsapp', actionField: 'wa_action',
        errorPrefix: 'The WhatsApp action failed.'});

    const node = (tag, className, value) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (value !== undefined) element.textContent = value;
        return element;
    };

    const owner = Number(root.dataset.agent);
    const selectNumber = byId('wa-number');
    const composer = byId('wa-composer');
    const mode = byId('wa-type');
    const selector = byId('wa-template');
    const historyEl = byId('wa-history');
    const timelineEl = byId('wa-timeline');
    const fileInput = byId('wa-file');
    const fileChip = byId('wa-file-preview');
    const drop = byId('wa-drop');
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
    let cursor = 0;
    let threadCursor = 0;
    let sending = false;
    let pendingNonce = null;
    let templateNumber = 0;
    let templates = [];
    let oldestFirst = false;
    let currentFile = null;
    let chipUrl = null;
    const recordBtn = byId('wa-record-btn');
    const recordStatus = byId('wa-record-status');
    const recordMime = (typeof window.MediaRecorder !== 'undefined' && typeof window.MediaRecorder.isTypeSupported === 'function')
        ? (window.MediaRecorder.isTypeSupported('audio/ogg;codecs=opus') ? 'audio/ogg;codecs=opus'
            : (window.MediaRecorder.isTypeSupported('audio/mp4') ? 'audio/mp4' : ''))
        : '';
    let recorder = null;
    let recordStream = null;
    let recordChunks = [];
    let recordTimer = null;
    let recordStartedAt = 0;
    let recording = false;

    const report = value => { byId('wa-feedback').textContent = value; };

    const receipts = { queued: 'Sending', sent: '✓ Sent', delivered: '✓✓ Delivered', read: '✓✓ Read', failed: 'Failed', unconfirmed: 'Delivery unconfirmed' };
    const acceptTypes = new Set(['image/jpeg', 'image/png', 'application/pdf', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'video/mp4']);
    const acceptExtensions = {jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', pdf: 'application/pdf',
        ogg: 'audio/ogg', oga: 'audio/ogg', mp3: 'audio/mpeg', m4a: 'audio/mp4', mp4: 'video/mp4'};

    function clock(stamp) {
        if (!stamp) return '';
        const date = new Date(String(stamp).replace(' ', 'T') + 'Z');
        if (Number.isNaN(date.getTime())) return '';
        const time = date.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
        return date.toDateString() === new Date().toDateString() ? time
            : date.toLocaleDateString([], {day: 'numeric', month: 'short'}) + ' ' + time;
    }

    function initials(value) {
        const parts = String(value || '').replace(/^\+/, '').split(/\s+/).filter(Boolean);
        return ((parts.length > 1 ? parts[0][0] + parts[1][0] : (parts[0] || '?').slice(0, 2))).toUpperCase();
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
        for (const option of mode.options) option.disabled = option.value !== 'template' && (opening || !windowOpen);
        if (mode.selectedOptions[0]?.disabled) mode.value = 'template';
        controls();
    }

    function controls() {
        const usingTemplate = mode.value === 'template';
        byId('wa-text-label').hidden = usingTemplate;
        byId('wa-file-label').hidden = mode.value !== 'media';
        fileInput.disabled = mode.value !== 'media';
        byId('wa-templates').hidden = !usingTemplate;
        byId('wa-variables').querySelectorAll('input').forEach(input => { input.disabled = !usingTemplate; });
        const attachBtn = byId('wa-attach-btn');
        if (attachBtn) attachBtn.hidden = usingTemplate;
        if (recordBtn) recordBtn.hidden = usingTemplate || !recordMime;
        byId('wa-send').disabled = sending || recording || (usingTemplate && !templates.length);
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
        stopVoiceRecorder(true);
        selected = id;
        opening = false;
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
        stopVoiceRecorder(true);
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
    byId('wa-transfer').addEventListener('submit', event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        change('transfer', data, event.submitter);
    });
    selectNumber.addEventListener('change', () => { list(); if (opening) controls(); });
    byId('wa-search').addEventListener('input', list);
    byId('wa-new').addEventListener('click', () => {
        if (sending || !numbers.length) return;
        opening = true;
        selected = 0;
        thread = null;
        composer.reset();
        clearChip();
        pendingNonce = null;
        mode.value = 'template';
        report('');
        display();
    });
    mode.addEventListener('change', controls);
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

    // --- Composer attachments & live voice note ------------------------------

    function stopVoiceRecorder(discard = true) {
        if (recordTimer) { clearInterval(recordTimer); recordTimer = null; }
        const active = recorder;
        recorder = null;
        recording = false;
        if (recordBtn) {
            recordBtn.classList.remove('wa-recording');
            recordBtn.innerHTML = '<i class="fas fa-microphone"></i>';
        }
        if (recordStatus) { recordStatus.hidden = true; recordStatus.textContent = ''; }
        if (active && active.state !== 'inactive') {
            if (discard) active.onstop = null;
            try { active.stop(); } catch (_) {}
        }
        if (recordStream) {
            for (const track of recordStream.getTracks()) track.stop();
            recordStream = null;
        }
        if (discard) recordChunks = [];
        controls();
    }

    function attachFile(file) {
        if (!file || sending) return;
        const problem = fileProblem(file);
        if (problem) {
            report(problem);
            return;
        }
        if (mode.value !== 'media') {
            mode.value = 'media';
            controls();
        }
        pendingNonce = null;
        report('');
        showChip(file);
    }

    const attachBtn = byId('wa-attach-btn');
    if (attachBtn) {
        attachBtn.addEventListener('click', () => {
            if (sending || recording) return;
            if (mode.value !== 'media') {
                mode.value = 'media';
                controls();
            }
            fileInput.click();
        });
    }

    if (recordBtn && recordMime) {
        recordBtn.addEventListener('click', async () => {
            if (sending) return;
            if (recording) {
                stopVoiceRecorder(false);
                return;
            }
            if (!navigator.mediaDevices?.getUserMedia) {
                report('Microphone access is not available in this browser.');
                return;
            }
            try {
                recordStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                recordChunks = [];
                const active = new MediaRecorder(recordStream, { mimeType: recordMime });
                recorder = active;
                recording = true;
                recordStartedAt = Date.now();
                recordBtn.classList.add('wa-recording');
                recordBtn.innerHTML = '<i class="fas fa-stop"></i>';
                if (recordStatus) {
                    recordStatus.hidden = false;
                    recordStatus.textContent = 'Recording 00:00';
                }
                recordTimer = setInterval(() => {
                    const sec = Math.max(0, Math.floor((Date.now() - recordStartedAt) / 1000));
                    const mm = String(Math.floor(sec / 60)).padStart(2, '0');
                    const ss = String(sec % 60).padStart(2, '0');
                    if (recordStatus) recordStatus.textContent = 'Recording ' + mm + ':' + ss;
                }, 500);
                active.ondataavailable = e => { if (e.data && e.data.size > 0) recordChunks.push(e.data); };
                active.onstop = () => {
                    const isOgg = recordMime.startsWith('audio/ogg');
                    const baseMime = isOgg ? 'audio/ogg' : 'audio/mp4';
                    const ext = isOgg ? 'ogg' : 'm4a';
                    const blob = new Blob(recordChunks, { type: baseMime });
                    recordChunks = [];
                    if (blob.size < 256) return;
                    const file = new File([blob], 'voice-' + Date.now() + '.' + ext, { type: baseMime });
                    composer.elements.text.value = '';
                    attachFile(file);
                };
                active.start();
                controls();
            } catch (_) {
                stopVoiceRecorder(true);
                report('Microphone permission was denied.');
            }
        });
    }

    composer.addEventListener('paste', event => {
        if (sending || mode.value === 'template') return;
        const items = event.clipboardData?.items;
        if (!items) return;
        for (const item of items) {
            if (item.kind === 'file') {
                const file = item.getAsFile();
                if (file) {
                    event.preventDefault();
                    attachFile(file);
                    return;
                }
            }
        }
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
            const icon = node('div', 'wa-media-icon');
            icon.append(node('i', 'fas ' + core.attachmentIcon(file.name, file.type)));
            fileChip.append(icon);
        }
        const info = node('div', 'wa-media-doc');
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
        drop.classList.add('wa-drop-over');
    }));
    ['dragleave', 'drop'].forEach(name => drop.addEventListener(name, event => {
        event.preventDefault();
        drop.classList.remove('wa-drop-over');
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
        const selectedTemplate = templates[Number(selector.value)];
        // Hidden template inputs otherwise participate in form validation and serialization.
        if (mode.value !== 'template') {
            for (const key of [...form.keys()]) if (key.startsWith('variables[')) form.delete(key);
        }
        if (mode.value === 'template' && !selectedTemplate) return;
        // The native picker is reset so the same file can be selected again.
        // Serialize the selected File explicitly for both picker and drag-and-drop.
        form.delete('attachment');
        if (mode.value === 'media') {
            if (!currentFile) {
                report('Choose an attachment to send.');
                return;
            }
            if (String(currentFile.type).startsWith('audio/') && composer.elements.text.value.trim() !== '') {
                report('Voice notes cannot carry a caption. Send the text as its own message.');
                return;
            }
            form.set('attachment', currentFile);
        }
        form.set('number_id', numberId());
        pendingNonce ??= core.nonce();
        sending = true;
        controls();
        const conversation = selected;
        try {
            const data = await request('send', { request_id: pendingNonce, conversation,
                template: selectedTemplate?.name || '', language: selectedTemplate?.language || '' }, form);
            pendingNonce = null;
            composer.elements.text.value = '';
            clearChip();
            if (opening) {
                sending = false;
                choose(Number(data.conversation));
            }
            else report('');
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
