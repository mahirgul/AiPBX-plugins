'use strict';

/**
 * Shared core of the WhatsApp and Telegram inboxes: the POST transport with the CSRF token and
 * the JSON error unwrap, polling, timeline ordering, DOM helpers, downloads and send nonces.
 * One file, symlinked into public/ of every inbox plugin and shipped inside its ZIP that way.
 *
 * Each inbox keeps its own rendering and controls on top of it: the two providers name their
 * fields differently (wa_status/state, event_type/action, conversation/thread), so a shared
 * renderer would need a per-provider config larger than the code it replaces.
 */
window.AiPBXInboxCore = {
    /**
     * Makes the request(action, params, form) function of one inbox.
     * options: {root: the #xx-inbox element (csrf_token dataset), endpoint: '/apps/<slug>',
     *           actionField: 'xx_action', errorPrefix: 'The <Provider> action failed.'}
     * An 'attachment' action that answers with a file returns the raw response instead of JSON.
     * Errors carry .confirmed = true when the server definitely rejected the request, so the
     * caller knows its send nonce can be dropped.
     */
    transport(options) {
        const root = options.root;
        return async function request(action, params = {}, form = new FormData()) {
            form.set('csrf_token', root.dataset.csrf);
            form.set(options.actionField, action);
            for (const [key, value] of Object.entries(params)) form.set(key, value);
            const response = await fetch(options.endpoint, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'application/json'}, body: form});
            if (action === 'attachment' && response.ok && response.headers.get('Content-Disposition')?.startsWith('attachment')) return response;
            let data;
            try { data = await response.json(); } catch { throw new Error('Refresh the inbox and sign in again if required.'); }
            if (!response.ok || !data.success) {
                const error = new Error(data.error || options.errorPrefix);
                error.confirmed = !data.unconfirmed && response.status < 500;
                throw error;
            }
            return data;
        };
    },

    /**
     * Run one refresh at a time. If an agent changes thread or completes an
     * action during a request, queue a single forced refresh for its result.
     */
    polling(root, refresh, dispose = () => {}) {
        const life = new AbortController();
        let timer, running = false, queued = false;
        const stopIfDetached = () => {
            if (life.signal.aborted) return true;
            if (root.isConnected) return false;
            life.abort();
            clearTimeout(timer);
            dispose();
            return true;
        };
        const schedule = () => { timer = setTimeout(poll, 3000); };

        async function poll(force = false) {
            clearTimeout(timer);
            if (stopIfDetached()) return;
            if (running) {
                if (force) queued = true;
                return;
            }
            if (document.hidden && !force) {
                schedule();
                return;
            }
            running = true;
            try {
                await refresh();
            } finally {
                running = false;
                if (!stopIfDetached()) {
                    if (queued) {
                        queued = false;
                        void poll(true);
                    } else {
                        schedule();
                    }
                }
            }
        }

        document.addEventListener('spa:pageLoaded', stopIfDetached, {signal: life.signal});
        document.addEventListener('visibilitychange', () => {
            if (!stopIfDetached() && !document.hidden) poll(true);
        }, {signal: life.signal});
        return poll;
    },

    timelineRows(messages, events) {
        const rows = [
            ...Array.from(messages.values(), row => ({kind: 'message', row})),
            ...Array.from(events.values(), row => ({kind: 'event', row})),
        ];
        return rows.sort((a, b) => a.row.created_at.localeCompare(b.row.created_at)
            || a.kind.localeCompare(b.kind) || Number(a.row.id) - Number(b.row.id));
    },

    text(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    },

    button(label, fn) {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = label;
        node.className = 'btn btn-secondary btn-sm';
        node.addEventListener('click', fn);
        return node;
    },

    /**
     * Wires a client-side `.ui-tabs` filter bar (Queue / Mine / All):
     * - opts buttons out of core ui_helper.js SPA tab reloads (which otherwise wipe live
     *   inbox state and desync the active tab from the JS filter on AiPBX 1.86.x),
     * - restores the initial mode from `?tab=` or the already-active tab button, and
     * - updates `?tab=` in place on tab switches via replaceState without reloading.
     */
    initFilterTabs(root, validTabs, defaultTab, onChange) {
        const allowed = new Set(validTabs);
        const bar = root.querySelector('.ui-tabs');
        if (!bar) return defaultTab;
        bar.setAttribute('data-no-tab-refresh', '1');
        const buttons = Array.from(bar.querySelectorAll('.ui-tab'));
        for (const btn of buttons) {
            btn.setAttribute('data-no-tab-refresh', '1');
        }
        const queryTab = new URLSearchParams(location.search).get('tab') || '';
        const activeTab = bar.querySelector('.ui-tab.active')?.dataset.tab || '';
        const initial = allowed.has(queryTab) ? queryTab : (allowed.has(activeTab) ? activeTab : defaultTab);
        for (const btn of buttons) {
            const on = btn.dataset.tab === initial;
            btn.classList.toggle('active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        }
        bar.addEventListener('tabchange', event => {
            const next = String(event.detail || '');
            if (!allowed.has(next)) return;
            try {
                const url = new URL(location.href);
                url.searchParams.set('tab', next);
                history.replaceState(history.state, '', url.pathname + url.search + url.hash);
            } catch (_) {}
            onChange(next);
        });
        return initial;
    },

    /** Save an already loaded attachment using its cached object URL. */
    saveAttachment(entry, filename = entry.filename || 'attachment') {
        const url = String(entry?.url || '');
        if (!url.startsWith('blob:')) return;
        const link = document.createElement('a');
        link.href = url;
        link.download = String(filename || 'attachment').replace(/[^\w.-]+/g, '_');
        document.body.append(link);
        link.click();
        link.remove();
    },

    attachmentIcon(name, mime) {
        const extension = String(name || '').split('.').pop().toLowerCase();
        const icons = {
            pdf: 'fa-file-pdf', jpg: 'fa-file-image', jpeg: 'fa-file-image', png: 'fa-file-image',
            ogg: 'fa-microphone', oga: 'fa-microphone', mp3: 'fa-file-audio', m4a: 'fa-file-audio', mp4: 'fa-file-video',
        };
        if (Object.hasOwn(icons, extension)) return icons[extension];
        if (mime === 'application/pdf') return 'fa-file-pdf';
        if (mime === 'video/mp4') return 'fa-file-video';
        if (String(mime || '').startsWith('audio/')) return 'fa-microphone';
        if (String(mime || '').startsWith('image/')) return 'fa-file-image';
        return 'fa-file';
    },

    attachmentSize(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    },

    /**
     * The idempotency key of a send: 32 random hex characters. Kept while the user edits the
     * same message and dropped once the server confirms the send, so a retry after a lost
     * answer cannot post the message twice.
     */
    nonce() {
        return Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
    },

    /**
     * Object-URL store for inbox media. Attachments are only reachable through the signed-in
     * POST action, so they cannot be <img src> URLs: they are fetched once as blobs and turned
     * into page-local object URLs, which are cached here per message id. Rendering the timeline
     * again then costs no new request, and saving/dropping a URL keeps it valid until clear().
     * The cache evicts the oldest entries so one thread of voice notes cannot grow without bound.
     */
    media: {
        entries: new Map(),
        pending: new Map(),
        limit: 48,
        maxBytes: 64 * 1024 * 1024,
        bytes: 0,
        generation: 0,
        /**
         * One blob per message id: concurrent callers (the timeline mounting a voice note while
         * its save button is clicked) share a single fetch, and the finished entry is cached
         * until the budget (48 entries or 64 MB) or clear() drops it.
         */
        async attachment(id, fetcher) {
            if (this.entries.has(id)) {
                return this.entries.get(id);
            }
            let load = this.pending.get(id);
            if (!load) {
                const generation = this.generation;
                load = (async () => {
                    const response = await fetcher();
                    const rawBlob = await response.blob();
                    if (generation !== this.generation) throw new DOMException('Conversation changed', 'AbortError');
                    const rawType = String(rawBlob.type || '').toLowerCase().split(';')[0].trim();
                    const safeInlineTypes = new Set([
                        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                        'audio/ogg', 'audio/mpeg', 'audio/mp4', 'video/mp4', 'application/pdf',
                    ]);
                    const blob = safeInlineTypes.has(rawType) ? rawBlob : rawBlob.slice(0, rawBlob.size, 'application/octet-stream');
                    const filename = response.headers.get('Content-Disposition')?.match(/filename="([A-Za-z0-9._-]+)"/)?.[1];
                    const entry = {url: URL.createObjectURL(blob), blob, filename};
                    this.entries.set(id, entry);
                    this.bytes += blob.size;
                    for (const [key, oldest] of this.entries) {
                        if (this.entries.size <= this.limit && this.bytes <= this.maxBytes) break;
                        URL.revokeObjectURL(oldest.url);
                        this.entries.delete(key);
                        this.bytes -= oldest.blob.size;
                    }
                    return entry;
                })();
                this.pending.set(id, load);
                load.finally(() => {
                    if (this.pending.get(id) === load) this.pending.delete(id);
                }).catch(() => {});
            }
            return load;
        },
        clear() {
            this.generation++;
            this.pending.clear();
            for (const entry of this.entries.values()) URL.revokeObjectURL(entry.url);
            this.entries.clear();
            this.bytes = 0;
        }
    },

    /**
     * Full-screen viewer for an already loaded object URL (photos, videos): the picture grows
     * to the window, the rest of the page dims, a click anywhere or Esc closes it again.
     */
    lightbox(url) {
        if (typeof url !== 'string' || !url.startsWith('blob:')) return;
        const backdrop = document.createElement('div');
        backdrop.className = 'inbox-lightbox';
        const image = document.createElement('img');
        image.src = url;
        image.alt = '';
        const previousFocus = document.activeElement;
        backdrop.tabIndex = -1;
        backdrop.setAttribute('role', 'dialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.setAttribute('aria-label', 'Attachment preview');
        const closeButton = this.button('Close preview', close);
        backdrop.append(image, closeButton);
        backdrop.addEventListener('click', close);
        backdrop.addEventListener('keydown', event => {
            if (event.key === 'Escape') close();
            if (event.key === 'Tab') {
                event.preventDefault();
                closeButton.focus();
            }
        });
        document.body.append(backdrop);
        closeButton.focus();

        function close() {
            backdrop.remove();
            previousFocus?.focus();
        }
    }
};
