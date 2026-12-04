'use strict';

(() => {
    const root = document.getElementById('tg-inbox');
    if (!root) return;
    const element = id => root.querySelector('#' + id);

    // The transport, DOM helpers and the attachment download come from the shared inbox core;
    // everything below it is Telegram's own rendering and controls.
    const core = window.AiPBXInboxCore;
    const {text, button} = core;
    const request = core.transport({root, endpoint: '/apps/telegram', actionField: 'tg_action',
        errorPrefix: 'The Telegram action failed.'});

    const owner = Number(root.dataset.agent);
    const threads = new Map(), messages = new Map(), events = new Map();
    const composer = element('tg-compose');
    const transfer = element('tg-transfer');
    let bot = '', filter = 'queued';
    let selected = Number(new URLSearchParams(location.search).get('thread')) || 0;
    let thread = null, cursor = 0, threadCursor = 0, timer;
    let polling = false, sending = false, reachedStart = false, nonce = null;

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

    async function attachment(id) {
        try {
            await core.download(await request('attachment', {message: id}));
        } catch (error) { feedback(error.message); }
    }

    function renderTimeline() {
        const rows = [...messages.values()].map(item => ({...item, kind: 'message'}))
            .concat([...events.values()].map(item => ({...item, kind: 'event'})));
        rows.sort((a,b) => a.created_at.localeCompare(b.created_at) || a.kind.localeCompare(b.kind) || Number(a.id) - Number(b.id));
        const nodes = [];
        for (const row of rows) {
            const line = document.createElement('li');
            if (row.kind === 'event') {
                const actions = {claimed:'claimed', released:'released', resolved:'resolved', reopened:'reopened', transferred:'handed off'};
                line.append(text('small', row.created_at + ' UTC · ' + (row.actor || 'System') + ' ' + actions[row.action]
                    + ' the conversation' + (row.target && row.action === 'transferred' ? ' to ' + row.target : '')));
                if (row.note) line.append(text('p', row.note));
            } else {
                const states = {sending:'Sending', sent:'Sent to Telegram', failed:'Failed', unconfirmed:'Delivery unconfirmed'};
                const label = row.direction === 'out' ? (row.sender || 'Agent') + ' · ' + states[row.state] : 'Customer';
                line.append(text('small', row.created_at + ' UTC · ' + label), text('p', row.body || row.file_name));
                if (row.error_message) line.append(text('small', row.error_message));
                if (Number(row.has_file)) line.append(button('Download ' + (row.file_name || 'attachment'), () => attachment(row.id)));
            }
            nodes.push(line);
        }
        element('tg-timeline').replaceChildren(...nodes);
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
        composer.reset();
        transfer.reset();
        nonce = null;
        display();
        renderTimeline();
    }

    function choose(id) {
        if (sending) return;
        selected = id;
        clearThread();
        renderList();
        feedback('');
        poll(true);
    }

    async function poll(force = false) {
        clearTimeout(timer);
        if (!root.isConnected) return;
        if (polling || (document.hidden && !force)) {
            timer = setTimeout(poll, 3000);
            return;
        }
        polling = true;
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
            if (error.confirmed) {
                cursor = 0;
                threads.clear();
                clearThread();
                renderList();
            }
            feedback(error.message);
        } finally {
            polling = false;
            clearTimeout(timer);
            if (root.isConnected) timer = setTimeout(poll, 3000);
        }
    }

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

    core.watchPage(root, poll, () => clearTimeout(timer));
    poll(true);
})();
