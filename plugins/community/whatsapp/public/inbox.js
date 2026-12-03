'use strict';

(() => {
    const byId = id => document.getElementById(id);
    byId('wa-copy')?.addEventListener('click', () => {
        const input = byId('wa-webhook');
        input.select();
        if (window.isSecureContext && navigator.clipboard) {
            navigator.clipboard.writeText(input.value).catch(() => input.select());
        }
    });
    const root = byId('wa-inbox');
    if (!root) return;

    const owner = Number(root.dataset.agent);
    const selectNumber = byId('wa-number');
    const composer = byId('wa-composer');
    const mode = byId('wa-type');
    const selector = byId('wa-template');
    const threads = new Map();
    const messages = new Map();
    const events = new Map();
    let numbers = [];
    let queueMode = 'queue';
    let selected = Number(new URLSearchParams(location.search).get('conversation')) || 0;
    let thread = null;
    let opening = false;
    let cursor = 0;
    let threadCursor = 0;
    let busy = false;
    let sending = false;
    let pendingNonce = null;
    let timer;
    let templateNumber = 0;
    let templates = [];
    let oldestFirst = false;

    const report = text => { byId('wa-feedback').textContent = text; };

    async function request(action, values = {}, form = new FormData()) {
        form.set('csrf_token', root.dataset.csrf);
        form.set('wa_action', action);
        for (const [key, value] of Object.entries(values)) form.set(key, value);
        const response = await fetch('/apps/whatsapp', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json' }, body: form
        });
        if (action === 'attachment' && response.ok && response.headers.get('Content-Disposition')?.startsWith('attachment')) {
            return response;
        }
        let data;
        try { data = await response.json(); } catch { throw new Error('Refresh the inbox and sign in again if required.'); }
        if (!response.ok || !data.success) {
            const error = new Error(data.error || 'The WhatsApp action failed.');
            error.confirmed = !data.unconfirmed && response.status < 500;
            throw error;
        }
        return data;
    }

    function text(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    }

    function button(label, fn) {
        const node = text('button', label);
        node.type = 'button';
        node.className = 'btn btn-secondary btn-sm';
        node.addEventListener('click', fn);
        return node;
    }

    function numberId() {
        return opening ? Number(selectNumber.value || numbers[0]?.id || 0) : Number(thread?.number_id || 0);
    }

    function list() {
        const number = Number(selectNumber.value);
        const search = byId('wa-search').value.trim().toLowerCase();
        const all = [...threads.values()].filter(item => !number || Number(item.number_id) === number);
        const queueCount = all.filter(item => item.status === 'unassigned').length;
        byId('wa-queue').textContent = queueCount ? 'Queue (' + queueCount + ')' : 'Queue';
        const rows = all.filter(item => (queueMode === 'all' || (queueMode === 'queue' && item.status === 'unassigned')
            || (queueMode === 'mine' && Number(item.assigned_user_id) === owner))
            && (!search || [item.customer_name, item.customer_wa_id, item.last_preview].join(' ').toLowerCase().includes(search)));
        rows.sort((a, b) => String(b.last_message_at || '').localeCompare(String(a.last_message_at || '')) || Number(b.id) - Number(a.id));
        const container = byId('wa-list');
        container.replaceChildren();
        if (!rows.length) container.append(text('p', 'No conversations in this view.'));
        for (const item of rows) {
            const row = document.createElement('p');
            const title = item.customer_name || '+' + item.customer_wa_id;
            const unread = Number(item.unread_count) ? ' (' + item.unread_count + ')' : '';
            const open = button(title + unread, () => choose(Number(item.id)));
            if (Number(item.id) === selected) open.setAttribute('aria-current', 'true');
            row.append(open, text('span', ' · ' + item.status));
            if (item.last_preview) row.append(document.createElement('br'), text('span', item.last_preview));
            container.append(row);
        }
    }

    async function attachment(item) {
        try {
            const response = await request('attachment', { message: item.id });
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = response.headers.get('Content-Disposition').match(/filename="([A-Za-z0-9._-]+)"/)?.[1] || 'attachment';
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        } catch (error) { report(error.message); }
    }

    function timeline() {
        const known = [...messages.values()].map(item => ({ ...item, entry: 'message' }))
            .concat([...events.values()].map(item => ({ ...item, entry: 'event' })));
        known.sort((a, b) => a.created_at.localeCompare(b.created_at) || a.entry.localeCompare(b.entry) || Number(a.id) - Number(b.id));
        const view = byId('wa-timeline');
        view.replaceChildren();
        const receipts = { queued: 'Sending', sent: '✓ Sent', delivered: '✓✓ Delivered', read: '✓✓ Read', failed: 'Failed' };
        for (const item of known) {
            const line = document.createElement('li');
            if (item.entry === 'event') {
                const actions = { claimed: 'claimed the conversation', released: 'released the conversation', closed: 'resolved the conversation',
                    reopened: 'reopened the conversation', transferred: 'transferred the conversation to ' + (item.target || 'an agent') };
                line.append(text('small', item.created_at + ' UTC · ' + (item.actor || 'System') + ' ' + actions[item.event_type]));
                if (item.note) line.append(text('p', item.note));
            } else {
                const label = item.direction === 'out' ? (item.sender || 'Agent') + ' · ' + receipts[item.wa_status] : 'Customer';
                const stamp = text('small', item.created_at + ' UTC · ' + label);
                if (item.wa_status === 'read') stamp.className = 'u-primary';
                line.append(stamp, text('p', item.body || item.msg_type));
                if (item.error_detail) line.append(text('small', item.error_detail));
                if (Number(item.has_media)) line.append(button(item.filename || 'Download attachment', () => attachment(item)));
            }
            view.append(line);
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
        const windowOpen = !!(thread && Number(thread.window_open));
        byId('wa-title').textContent = opening ? 'New template conversation' : (thread?.customer_name || (thread ? '+' + thread.customer_wa_id : 'Select a conversation'));
        if (!thread || opening) byId('wa-details').replaceChildren();
        byId('wa-actions').hidden = !thread || opening;
        root.querySelectorAll('[data-thread-action]').forEach(node => {
            node.hidden = node.dataset.threadAction === 'claim' ? thread?.status !== 'unassigned' : !owns;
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
        composer.hidden = !(opening || owns);
        byId('wa-start').hidden = !opening;
        byId('wa-window').textContent = opening ? 'Select an approved template for a customer who has opted in.'
            : (windowOpen ? '' : 'The 24-hour reply window is closed. Use an approved template.');
        for (const option of mode.options) option.disabled = option.value !== 'template' && (opening || !windowOpen);
        if (mode.selectedOptions[0]?.disabled) mode.value = 'template';
        controls();
    }

    function controls() {
        const usingTemplate = mode.value === 'template';
        byId('wa-text-label').hidden = usingTemplate;
        byId('wa-file-label').hidden = mode.value !== 'media';
        byId('wa-templates').hidden = !usingTemplate;
        byId('wa-variables').querySelectorAll('input').forEach(input => { input.disabled = !usingTemplate; });
        byId('wa-send').disabled = sending || (usingTemplate && !templates.length);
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
                const label = text('label', (component === 'header' ? 'Header ' : 'Body ') + '{{' + i + '}}');
                label.className = 'form-group';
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
        selected = id;
        opening = false;
        thread = null;
        oldestFirst = false;
        threadCursor = 0;
        messages.clear();
        events.clear();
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
                if (data.name) line.append(text('span', data.name + ' '));
                if (data.calls) {
                    const link = text('a', 'Recent calls');
                    link.href = data.calls;
                    line.append(link);
                }
            }).catch(() => {});
        }
    }

    async function poll(force = false) {
        clearTimeout(timer);
        if (document.hidden && !force) {
            timer = setTimeout(poll, 3000);
            return;
        }
        if (busy) {
            timer = setTimeout(poll, 3000);
            return;
        }
        busy = true;
        const id = selected;
        try {
            const data = await request('poll', { since: cursor, conversation: id, thread_since: threadCursor });
            const membershipChanged = updateNumberOptions(data.numbers);
            cursor = membershipChanged ? 0 : data.cursor;
            for (const item of data.threads) threads.set(Number(item.id), item);
            if (selected === id && !opening) {
                if (!data.thread && thread) {
                    messages.clear();
                    events.clear();
                    threadCursor = 0;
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
        } catch (error) { report(error.message); }
        finally {
            busy = false;
            clearTimeout(timer);
            timer = setTimeout(poll, 3000);
        }
    }

    root.querySelectorAll('[data-queue]').forEach(node => node.addEventListener('click', () => {
        queueMode = node.dataset.queue;
        root.querySelectorAll('[data-queue]').forEach(tab => {
            const active = tab === node;
            tab.setAttribute('aria-pressed', String(active));
            tab.classList.toggle('btn-primary', active);
            tab.classList.toggle('btn-secondary', !active);
        });
        list();
    }));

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

    root.querySelectorAll('[data-thread-action]').forEach(node => node.addEventListener('click', () => change(node.dataset.threadAction, {}, node)));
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
        control.disabled = true;
        try {
            const data = await request('poll', { since: cursor, conversation: id, thread_since: threadCursor, before: Math.min(...messages.keys()) });
            if (selected !== id) return;
            for (const item of data.messages) messages.set(Number(item.id), item);
            oldestFirst = data.messages.length < 50;
            timeline();
        } catch (error) { report(error.message); }
        finally { control.disabled = false; }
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
        form.set('number_id', numberId());
        pendingNonce ??= Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        sending = true;
        controls();
        const conversation = selected;
        try {
            const data = await request('send', { request_id: pendingNonce, conversation,
                template: selectedTemplate?.name || '', language: selectedTemplate?.language || '' }, form);
            pendingNonce = null;
            composer.elements.text.value = '';
            composer.elements.attachment.value = '';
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

    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(true); });
    poll(true);
})();
