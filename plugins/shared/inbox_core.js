'use strict';

/**
 * Shared core of the WhatsApp and Telegram inboxes: the POST transport with the CSRF token and
 * the JSON error unwrap, the small DOM helpers, the attachment download and the send nonce.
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

    watchPage(root, refresh, dispose) {
        const life = new AbortController();
        const check = () => {
            if (root.isConnected) return true;
            life.abort();
            dispose();
            return false;
        };
        document.addEventListener('spa:pageLoaded', check, {signal: life.signal});
        document.addEventListener('visibilitychange', () => {
            if (check() && !document.hidden) refresh(true);
        }, {signal: life.signal});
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
     * Saves an attachment response as a download: a blob URL clicked programmatically and
     * revoked ten seconds later, with the file name the server sent.
     */
    async download(response) {
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = response.headers.get('Content-Disposition')?.match(/filename="([A-Za-z0-9._-]+)"/)?.[1] || 'attachment';
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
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
     * trim() evicts the oldest entries so one thread of voice notes cannot grow without bound.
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
        async blob(id, fetcher) {
            if (this.entries.has(id)) {
                return this.entries.get(id);
            }
            let load = this.pending.get(id);
            if (!load) {
                const generation = this.generation;
                load = (async () => {
                    const blob = await fetcher();
                    if (generation !== this.generation) throw new DOMException('Conversation changed', 'AbortError');
                    const entry = {url: URL.createObjectURL(blob), blob};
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
