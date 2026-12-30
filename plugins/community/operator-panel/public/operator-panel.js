'use strict';

/*
 * Operator Panel: draws the live picture that /apps/operator-panel (POST opp_action=state) returns.
 * Every value from the PBX (names, caller numbers) goes into the page as textContent, never as HTML.
 * Call timers tick here every second between two answers from the server.
 * Hang up, transfer and listen go to the same address (opp_action=hangup|transfer|spy|whisper|barge)
 * with the extension and the id of the call shown; the server finds the channels and checks the role.
 */
(function () {
    // The portal swaps pages without reloading (spa_router.js) and runs this file again on each
    // visit: stop the previous copy's timers first.
    if (typeof window.__operatorPanelPluginStop === 'function') window.__operatorPanelPluginStop();
    const root = document.getElementById('opp-panel');
    if (!root) return;
    const endpoint = root.dataset.endpoint || '/apps/operator-panel';
    const timers = [];
    const cleanups = [];
    function stop() {
        timers.forEach(clearInterval); timers.length = 0;
        cleanups.forEach((f) => f()); cleanups.length = 0;
    }
    window.__operatorPanelPluginStop = stop;
    // Listeners on document outlive the page in the SPA: remove them in stop().
    function onDoc(type, fn, opts) {
        document.addEventListener(type, fn, opts);
        cleanups.push(() => document.removeEventListener(type, fn, opts));
    }

    const W = JSON.parse(root.dataset.words || '{}');
    const refreshMs = Math.max(1, Number(root.dataset.refresh) || 2) * 1000;
    const groupsEl = document.getElementById('oppGroups');
    const sideEl = document.getElementById('oppSide');
    const alertEl = document.getElementById('oppAlert');
    const searchEl = document.getElementById('oppSearch');
    const filtersEl = document.getElementById('oppFilters');
    const hideOfflineEl = document.getElementById('oppHideOffline');
    const compactEl = document.getElementById('oppCompact');
    const preview = root.dataset.preview === '1';
    const canControl = root.dataset.canControl === '1';
    const canListen = root.dataset.canListen === '1';
    const canFavorite = root.dataset.canFavorite === '1';
    const myExt = root.dataset.myExt || '';
    const canDial = () => typeof window.headerPhoneMakeCall === 'function' || preview;
    const videoAllowed = () => typeof window.headerVideoAllowed === 'function' && window.headerVideoAllowed();
    const ownInCall = () => typeof window.headerPhoneCanTransfer === 'function' && window.headerPhoneCanTransfer();
    const canConsult = () => typeof window.headerConsultStart === 'function';
    const fmt = (s, a, b) => String(s || '')
        .replace('%1', () => String(a))
        .replace('%2', () => (b === undefined ? '' : String(b)));

    const STATES = ['available', 'busy', 'ringing', 'dnd', 'offline'];
    const STORE = 'aipbx.operator-panel.';
    let filter = localStorage.getItem(STORE + 'filter') || 'all';
    hideOfflineEl.checked = localStorage.getItem(STORE + 'hideOffline') === '1';
    compactEl.checked = localStorage.getItem(STORE + 'compact') === '1';
    root.classList.toggle('opp-compact', compactEl.checked);

    let state = null;          // last answer
    let receivedAt = 0;        // performance.now() when it arrived
    let lastOk = Date.now();
    let inFlight = false;
    const tiles = new Map();   // ext -> tile element
    let dragging = null;       // {ext, id} while a call is dragged onto another tile

    // ------------------------------------------------------------ small DOM helpers
    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = String(text);
        return e;
    }
    function icon(name, title) {
        const i = el('i', 'fas ' + name);
        i.setAttribute('aria-hidden', 'true');
        if (title) i.title = title;
        return i;
    }
    function clock(seconds) {
        seconds = Math.max(0, Math.floor(seconds));
        const h = Math.floor(seconds / 3600), m = Math.floor(seconds % 3600 / 60), s = seconds % 60;
        const mm = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
        return h > 0 ? h + ':' + mm : mm;
    }
    // A timer element: its base seconds plus the time since the answer arrived.
    function timer(seconds, cls) {
        const t = el('span', 'opp-timer' + (cls ? ' ' + cls : ''));
        t.dataset.base = String(seconds || 0);
        t.textContent = clock(seconds || 0);
        return t;
    }
    function tickTimers() {
        const extra = (performance.now() - receivedAt) / 1000;
        root.querySelectorAll('.opp-timer').forEach((t) => {
            t.textContent = clock(Number(t.dataset.base) + extra);
        });
    }

    // ------------------------------------------------------------ filters
    function drawFilters(counts) {
        filtersEl.textContent = '';
        ['all'].concat(STATES).forEach((key) => {
            const b = el('button', 'opp-chip opp-chip-' + key + (filter === key ? ' active' : ''));
            b.type = 'button';
            b.setAttribute('aria-pressed', filter === key ? 'true' : 'false');
            if (key !== 'all') b.appendChild(el('span', 'opp-dot opp-' + key));
            b.appendChild(document.createTextNode(W[key] || key));
            b.appendChild(el('span', 'opp-count', counts[key] || 0));
            b.addEventListener('click', () => {
                filter = key;
                localStorage.setItem(STORE + 'filter', key);
                render();
            });
            filtersEl.appendChild(b);
        });
    }
    // "dialing" counts as in a call for the filter and the counters.
    const bucket = (s) => (s === 'dialing' ? 'busy' : s === 'unknown' ? 'offline' : s);

    function matches(x) {
        const q = searchEl.value.trim().toLowerCase();
        if (q && !(x.ext.includes(q) || (x.name || '').toLowerCase().includes(q)
            || (x.call && (x.call.other || '').includes(q)))) return false;
        if (hideOfflineEl.checked && bucket(x.state) === 'offline') return false;
        return filter === 'all' || bucket(x.state) === filter;
    }

    function dialExtension(ext, withVideo) {
        if (!ext) return;
        if (preview) {
            toast(W.preview_only + ' ' + (withVideo ? (W.video_call || 'Video') : (W.call || 'Call')) + ': ' + ext, true);
            return;
        }
        const input = document.getElementById('header-quick-dial-input');
        if (input) input.value = ext;
        if (typeof window.headerPhoneMakeCall === 'function') {
            window.headerPhoneMakeCall(!!withVideo);
        } else {
            toast(W.call_unavailable || W.err_failed, false);
        }
    }

    async function toggleFavorite(x, btn) {
        if (!x || !x.user_id) return;
        if (preview) {
            x.favorite = !x.favorite;
            render();
            return;
        }
        if (btn) btn.disabled = true;
        try {
            const body = new FormData();
            body.append('csrf_token', root.dataset.csrf || window.CSRF_TOKEN || '');
            body.append('action', 'toggle_favorite');
            body.append('target_user_id', String(x.user_id));
            const res = await fetch('/api/contacts_presence.php', { method: 'POST', body, credentials: 'same-origin' });
            const json = await res.json();
            if (!json || !json.success) {
                toast((json && json.error) || W.err_failed, false);
                return;
            }
            const nextFav = !!json.is_favorite;
            x.favorite = nextFav;
            if (state && Array.isArray(state.extensions)) {
                const match = state.extensions.find((e) => e.ext === x.ext);
                if (match) match.favorite = nextFav;
            }
            render();
        } catch (_) {
            toast(W.err_network || W.err_failed, false);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function callActionBtn(kind, ext, iconName, tip, extraCls) {
        const b = el('button', 'opp-call-btn' + (extraCls ? ' ' + extraCls : ''));
        b.type = 'button';
        b.draggable = false;
        b.dataset.oppCall = kind;
        b.dataset.ext = ext;
        b.setAttribute('data-tip', tip);
        b.setAttribute('aria-label', tip + ' — ' + ext);
        b.appendChild(icon(iconName));
        return b;
    }

    // ------------------------------------------------------------ extension tiles
    function tileFor(x) {
        let t = tiles.get(x.ext);
        if (!t) {
            t = el('div', 'opp-tile');
            t.setAttribute('role', 'listitem');
            tiles.set(x.ext, t);
        }
        // Rebuild the inside only when what it shows changed (timers keep ticking either way).
        t.oppData = x;   // the menu and drag read the latest picture of this extension
        const dialReady = canDial() && x.ext !== myExt;
        const inOwnCall = dialReady && ownInCall();
        const vidReady = dialReady && !inOwnCall && videoAllowed();
        const consultReady = inOwnCall && canConsult();
        const favReady = (canFavorite || preview) && Number(x.user_id) > 0 && x.ext !== myExt;
        const sig = JSON.stringify([
            x.state, x.name, x.dnd, x.devices, !!x.favorite, favReady, dialReady, inOwnCall, vidReady, consultReady,
            x.call && [x.call.id, x.call.dir, x.call.other, x.call.other_name, x.call.state, x.call.where],
            x.calls, x.paused, x.pause_reason,
        ]);
        if (t.dataset.sig === sig) {
            const tm = t.querySelector('.opp-timer');
            if (tm && x.call) tm.dataset.base = String(x.call.duration);
            return t;
        }
        t.dataset.sig = sig;
        t.className = 'opp-tile opp-' + x.state
            + (x.dnd ? ' opp-has-dnd' : '')
            + (x.paused ? ' opp-is-paused' : '')
            + (x.favorite ? ' opp-is-fav' : '');
        t.textContent = '';

        const statusLabel = W[x.state] || x.state;
        const head = el('div', 'opp-tile-head');
        const dot = el('span', 'opp-dot opp-' + x.state);
        dot.setAttribute('data-tip', statusLabel);
        head.appendChild(dot);
        const extEl = el('span', 'opp-ext', x.ext);
        extEl.setAttribute('data-tip', statusLabel);
        head.appendChild(extEl);
        const dev = el('span', 'opp-devices');
        dev.title = W.devices || '';
        if (x.devices.sip) dev.appendChild(icon('fa-phone', 'SIP'));
        if (x.devices.webrtc) dev.appendChild(icon('fa-globe', 'WebRTC'));
        if (x.devices.mobile) dev.appendChild(icon('fa-mobile-screen', 'Mobile'));
        head.appendChild(dev);
        if (favReady) {
            const isFav = !!x.favorite;
            const favTip = isFav ? (W.favorite_remove || 'Remove from favorites') : (W.favorite_add || 'Add to favorites');
            const star = el('button', 'opp-star' + (isFav ? ' is-favorite' : ''));
            star.type = 'button';
            star.draggable = false;
            star.setAttribute('aria-pressed', isFav ? 'true' : 'false');
            star.setAttribute('data-tip', favTip);
            star.setAttribute('aria-label', favTip + ' — ' + x.ext);
            const starIco = el('i', (isFav ? 'fas' : 'far') + ' fa-star');
            starIco.setAttribute('aria-hidden', 'true');
            star.appendChild(starIco);
            head.appendChild(star);
        }
        if (x.call && actionsFor(x).length) {
            const b = el('button', 'opp-act');
            b.type = 'button';
            b.draggable = false;
            b.setAttribute('aria-haspopup', 'menu');
            b.setAttribute('aria-label', W.actions + ' — ' + x.ext);
            b.setAttribute('data-tip', W.actions);
            b.appendChild(icon('fa-ellipsis-vertical'));
            head.appendChild(b);
        }
        t.appendChild(head);

        t.appendChild(el('div', 'opp-name', x.name || '\u00a0'));

        if (x.call) {
            const line = el('div', 'opp-line');
            const c = x.call;
            if (c.where === 'voicemail') {
                line.appendChild(icon('fa-voicemail'));
                line.appendChild(el('span', 'opp-other', W.voicemail));
            } else if (c.where.startsWith('conference:')) {
                line.appendChild(icon('fa-users'));
                line.appendChild(el('span', 'opp-other', W.conference + ' ' + c.where.slice(11)));
            } else if (c.where === 'spy') {
                line.appendChild(icon('fa-headphones'));
                line.appendChild(el('span', 'opp-other', W.spying));
            } else {
                line.appendChild(icon(c.dir === 'in' ? 'fa-arrow-down opp-dir-in' : 'fa-arrow-up opp-dir-out', c.dir === 'in' ? W.in_from : W.out_to));
                const o = el('span', 'opp-other', c.other_name || c.other || '—');
                o.title = (c.dir === 'in' ? W.in_from : W.out_to) + ' ' + (c.other_name ? c.other_name + ' (' + c.other + ')' : (c.other || ''));
                line.appendChild(o);
            }
            line.appendChild(timer(c.duration));
            if (x.calls > 1) line.appendChild(el('span', 'opp-more', '+' + (x.calls - 1)));
            t.appendChild(line);
        }

        if (x.paused || x.dnd) {
            const tags = el('div', 'opp-tags');
            if (x.dnd && x.state !== 'dnd') tags.appendChild(el('span', 'opp-tag opp-tag-dnd', W.dnd));
            if (x.paused) tags.appendChild(el('span', 'opp-tag opp-tag-pause', W.paused + (x.pause_reason ? ': ' + x.pause_reason : '')));
            t.appendChild(tags);
        }

        if (dialReady) {
            const acts = el('div', 'opp-tile-actions');
            if (inOwnCall) {
                acts.appendChild(callActionBtn('own-transfer', x.ext, 'fa-exchange-alt', W.call_transfer || W.transfer_go || 'Transfer', 'is-transfer'));
                if (consultReady) {
                    acts.appendChild(callActionBtn('own-consult', x.ext, 'fa-people-arrows', W.consult || 'Consult', 'is-consult'));
                }
            } else {
                acts.appendChild(callActionBtn('call', x.ext, 'fa-phone', W.call || 'Call', ''));
                if (vidReady) {
                    acts.appendChild(callActionBtn('video', x.ext, 'fa-video', W.video_call || 'Video call', 'opp-call-video'));
                }
            }
            t.appendChild(acts);
        }

        t.setAttribute('aria-label', x.ext + ' ' + (x.name || '') + ', ' + (W[x.state] || x.state));
        const canDrag = canControl && transferable(x);
        t.draggable = canDrag;
        t.classList.toggle('opp-draggable', canDrag);
        t.classList.toggle('opp-actionable', !!(x.call && actionsFor(x).length));
        if (canDrag) t.title = W.drag_hint; else t.removeAttribute('title');
        return t;
    }

    function appendGroupSection(frag, title, list, isFavSection) {
        if (!list.length) return 0;
        const box = el('section', 'card opp-group' + (isFavSection ? ' opp-group-favorites' : ''));
        const head = el('div', 'opp-group-head');
        if (isFavSection) {
            const starIco = el('i', 'fas fa-star opp-fav-section-ico');
            starIco.setAttribute('aria-hidden', 'true');
            head.appendChild(starIco);
        }
        head.appendChild(el('span', 'opp-group-name', title));
        const busyCount = list.filter((x) => bucket(x.state) === 'busy').length;
        head.appendChild(el('span', 'opp-group-meta', list.length + (busyCount ? ' · ' + busyCount + ' ' + (W.busy || '').toLowerCase() : '')));
        box.appendChild(head);
        const grid = el('div', 'opp-grid');
        grid.setAttribute('role', 'list');
        list.forEach((x) => grid.appendChild(tileFor(x)));
        box.appendChild(grid);
        frag.appendChild(box);
        return list.length;
    }

    function drawGroups() {
        const byExt = new Map(state.extensions.map((x) => [x.ext, x]));
        const frag = document.createDocumentFragment();
        let shown = 0;
        const favList = state.extensions.filter((x) => x.favorite && matches(x));
        const favSet = new Set(favList.map((x) => x.ext));
        if (favList.length) {
            shown += appendGroupSection(frag, W.favorites || 'Favorites', favList, true);
        }
        const many = state.groups.length > 1;
        state.groups.forEach((g) => {
            const list = g.exts.map((e) => byExt.get(e)).filter((x) => x && !favSet.has(x.ext) && matches(x));
            shown += appendGroupSection(frag, g.name || (many ? W.other : W.extensions), list, false);
        });
        if (!shown) frag.appendChild(el('div', 'card opp-empty', W.nothing));
        groupsEl.replaceChildren(frag);
    }

    // ------------------------------------------------------------ side column
    function panel(iconName, title, badge, hot) {
        const box = el('section', 'card opp-panel');
        const head = el('div', 'opp-panel-head');
        head.appendChild(icon(iconName));
        head.appendChild(el('span', 'opp-panel-title', title));
        if (badge !== undefined) head.appendChild(el('span', 'opp-badge' + (hot && badge > 0 ? ' opp-badge-hot' : ''), badge));
        box.appendChild(head);
        return box;
    }

    function drawQueues(frag) {
        if (!state.queues) return;
        const waiting = state.queues.reduce((n, q) => n + q.waiting, 0);
        const box = panel('fa-people-line', W.queues, waiting, true);
        if (!state.queues.length) box.appendChild(el('div', 'opp-muted', '—'));
        state.queues.forEach((q) => {
            const qe = el('div', 'opp-queue' + (q.waiting > 0 ? ' opp-queue-hot' : ''));
            const top = el('div', 'opp-queue-top');
            top.appendChild(el('strong', null, q.title || q.name));
            if (q.title && q.title !== q.name) top.appendChild(el('span', 'opp-muted', q.name));
            qe.appendChild(top);

            const ready = q.members.filter((m) => m.status === 'idle' && !m.paused).length;
            const stats = el('div', 'opp-queue-stats');
            stats.appendChild(el('span', 'opp-stat' + (q.waiting ? ' opp-stat-hot' : ''), q.waiting + ' ' + W.waiting));
            stats.appendChild(el('span', 'opp-stat', ready + '/' + q.members.length + ' ' + W.agents));
            stats.appendChild(el('span', 'opp-stat', q.completed + ' ' + W.answered));
            if (q.abandoned) stats.appendChild(el('span', 'opp-stat opp-stat-warn', q.abandoned + ' ' + W.abandoned));
            qe.appendChild(stats);

            if (q.callers.length) {
                const cl = el('ol', 'opp-callers');
                q.callers.forEach((c) => {
                    const li = el('li');
                    li.appendChild(el('span', 'opp-pos', c.pos));
                    li.appendChild(el('span', 'opp-cid', c.cid || '—'));
                    li.appendChild(timer(c.wait, c.wait >= 60 ? 'opp-late' : ''));
                    cl.appendChild(li);
                });
                qe.appendChild(cl);
            }
            if (q.members.length) {
                const ag = el('div', 'opp-agents');
                q.members.forEach((m) => {
                    const st = m.paused ? 'paused' : ({ idle: 'available', busy: 'busy', ringing: 'ringing', offline: 'offline' }[m.status] || 'offline');
                    const a = el('span', 'opp-agent opp-agent-' + st, m.ext);
                    a.title = (m.name || m.ext) + ' — ' + (m.paused ? W.paused + (m.reason ? ': ' + m.reason : '') : (W[st] || st))
                        + (m.taken ? ' · ' + m.taken + ' ' + W.calls : '');
                    ag.appendChild(a);
                });
                qe.appendChild(ag);
            }
            box.appendChild(qe);
        });
        frag.appendChild(box);
    }

    function drawParking(frag) {
        if (!state.parking) return;
        const box = panel('fa-square-parking', W.parking, state.parking.length, true);
        if (!state.parking.length) box.appendChild(el('div', 'opp-muted', W.no_parked));
        state.parking.forEach((p) => {
            const r = el('div', 'opp-row');
            r.appendChild(el('span', 'opp-slot', p.space));
            const who = el('span', 'opp-cid', p.cid || '—');
            if (p.from) who.title = W.by + ' ' + p.from;
            r.appendChild(who);
            r.appendChild(timer(p.duration, p.duration >= 120 ? 'opp-late' : ''));
            box.appendChild(r);
        });
        frag.appendChild(box);
    }

    function drawConferences(frag) {
        if (!state.conferences) return;
        const people = state.conferences.reduce((n, c) => n + c.members.length, 0);
        const box = panel('fa-users', W.conferences, people);
        if (!state.conferences.length) box.appendChild(el('div', 'opp-muted', W.no_conf));
        state.conferences.forEach((c) => {
            const r = el('div', 'opp-conf');
            const top = el('div', 'opp-row');
            top.appendChild(el('span', 'opp-slot', c.room));
            top.appendChild(el('span', 'opp-cid', c.title || ''));
            top.appendChild(el('span', 'opp-muted', c.members.length ? String(c.members.length) : W.empty_room));
            r.appendChild(top);
            if (c.members.length) {
                const ms = el('div', 'opp-agents');
                c.members.forEach((m) => {
                    const a = el('span', 'opp-agent opp-agent-busy', m.name || m.cid || m.ext || '?');
                    if (m.muted) a.prepend(icon('fa-microphone-slash'));
                    ms.appendChild(a);
                });
                r.appendChild(ms);
            }
            box.appendChild(r);
        });
        frag.appendChild(box);
    }

    function drawTrunks(frag) {
        if (!state.trunks) return;
        const busy = state.trunks.reduce((n, t) => n + t.calls, 0);
        const box = panel('fa-network-wired', W.trunks, busy);
        if (!state.trunks.length) box.appendChild(el('div', 'opp-muted', '—'));
        state.trunks.forEach((t) => {
            const st = !t.enabled ? 'disabled' : (t.status === 'down' ? 'down' : (t.status === 'unknown' ? 'unknown' : 'up'));
            const r = el('div', 'opp-row');
            r.appendChild(el('span', 'opp-dot opp-trunk-' + st));
            const n = el('span', 'opp-cid', t.title || t.name);
            n.title = t.name + ' — ' + (W[st] || st);
            r.appendChild(n);
            r.appendChild(el('span', 'opp-muted', t.calls + ' ' + W.calls));
            box.appendChild(r);
        });
        frag.appendChild(box);
    }

    // ------------------------------------------------------------ call actions
    // A call that can be transferred or listened to: answered, with someone on the other side.
    const transferable = (x) => !!(x.call && x.call.state === 'talking' && !x.call.where);

    /** The actions this user may take on this extension's call, in menu order. */
    function actionsFor(x) {
        if (!x.call || !x.call.id) return [];
        const out = [];
        if (canControl) out.push('hangup');
        if (canControl && transferable(x)) out.push('transfer');
        if (canListen && x.ext !== myExt && x.call.state === 'talking'
            && x.call.where !== 'voicemail' && x.call.where !== 'spy') out.push('spy', 'whisper', 'barge');
        return out;
    }

    let toastTimer = 0;
    function toast(msg, ok) {
        toastEl.textContent = msg;
        toastEl.className = 'opp-floating opp-toast ' + (ok ? 'opp-toast-ok' : 'opp-toast-err');
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toastEl.hidden = true; }, ok ? 4000 : 7000);
    }

    // The menu and the toast live in <body>: the portal's cards use backdrop-filter, which would
    // make position:fixed relative to the card instead of the window.
    function floating(cls) {
        const e = el('div', 'opp-floating ' + cls);
        e.hidden = true;
        document.body.appendChild(e);
        cleanups.push(() => e.remove());
        return e;
    }
    document.querySelectorAll('body > .opp-floating').forEach((e) => e.remove());   // left by an older copy
    const toastEl = floating('opp-toast');
    toastEl.setAttribute('role', 'status');
    toastEl.setAttribute('aria-live', 'polite');
    const menu = floating('opp-menu');
    menu.setAttribute('role', 'menu');
    let menuFor = null;        // {ext, id, tile, opener}
    let busy = false;

    function closeMenu(focusBack) {
        if (!menuFor) return;
        const opener = menuFor.opener;
        menu.hidden = true;
        menu.textContent = '';
        menuFor = null;
        if (focusBack && opener && opener.isConnected) opener.focus();
    }

    function placeMenu() {
        if (!menuFor || !menuFor.tile.isConnected) return;
        const r = menuFor.tile.getBoundingClientRect();
        const mw = menu.offsetWidth, mh = menu.offsetHeight;
        let left = Math.min(r.left, window.innerWidth - mw - 8);
        let top = r.bottom + 6;
        if (top + mh > window.innerHeight - 8) top = Math.max(8, r.top - mh - 6);
        menu.style.left = Math.max(8, left) + 'px';
        menu.style.top = top + 'px';
    }

    function item(label, iconName, cls, onClick) {
        const b = el('button', 'opp-menu-item' + (cls ? ' ' + cls : ''));
        b.type = 'button';
        b.setAttribute('role', 'menuitem');
        b.appendChild(icon(iconName));
        b.appendChild(el('span', null, label));
        b.addEventListener('click', onClick);
        return b;
    }

    function menuHead(x, text) {
        const head = el('div', 'opp-menu-head');
        head.appendChild(el('strong', null, x.ext + (x.name ? ' · ' + x.name : '')));
        head.appendChild(el('span', 'opp-muted', text));
        return head;
    }

    function otherOf(x) {
        const c = x.call;
        return c.other_name ? c.other_name + ' (' + c.other + ')' : (c.other || '');
    }

    /** Opens the action menu of a tile. focusFirst: opened from the keyboard. */
    function openMenu(tile, opener, focusFirst) {
        const x = tile.oppData;
        const acts = x ? actionsFor(x) : [];
        if (!acts.length) return;
        menuFor = { ext: x.ext, id: x.call.id, tile, opener: opener || null };
        menu.textContent = '';
        menu.setAttribute('aria-label', W.actions + ' — ' + x.ext);
        menu.appendChild(menuHead(x, (x.call.dir === 'in' ? W.in_from : W.out_to) + ' ' + otherOf(x)));

        if (acts.includes('hangup')) {
            let armed = 0;
            const b = item(W.hangup, 'fa-phone-slash', 'opp-danger', () => {
                // Two clicks: the first arms, the second hangs up (no browser dialog).
                if (Date.now() - armed < 4000) { act('hangup', x); return; }
                armed = Date.now();
                b.lastChild.textContent = W.hangup_confirm;
                b.classList.add('opp-armed');
                setTimeout(() => { if (b.isConnected) { b.lastChild.textContent = W.hangup; b.classList.remove('opp-armed'); } }, 4000);
            });
            menu.appendChild(b);
        }
        if (acts.includes('transfer')) {
            menu.appendChild(item(W.transfer, 'fa-right-left', '', () => transferForm(x, '')));
        }
        if (acts.includes('spy')) {
            menu.appendChild(el('div', 'opp-menu-sep'));
            menu.appendChild(item(W.spy, 'fa-headphones', '', () => act('spy', x)));
            menu.appendChild(item(W.whisper, 'fa-comment-dots', '', () => act('whisper', x)));
            menu.appendChild(item(W.barge, 'fa-people-arrows', '', () => act('barge', x)));
            menu.appendChild(el('div', 'opp-menu-note', W.listen_note));
        }
        menu.hidden = false;
        placeMenu();
        if (focusFirst) { const f = menu.querySelector('button'); if (f) f.focus(); }
    }

    /** Replaces the menu with the transfer form; preset and note: a number already chosen by a drop. */
    function transferForm(x, preset, note) {
        menu.textContent = '';
        menu.appendChild(menuHead(x, note || otherOf(x)));
        const form = el('form', 'opp-transfer');
        const id = 'oppTo' + x.ext;
        const lab = el('label', null, W.transfer_to);
        lab.htmlFor = id;
        const input = el('input', 'form-control');
        input.id = id;
        input.type = 'text';
        input.inputMode = 'tel';
        input.autocomplete = 'off';
        input.placeholder = W.transfer_ph;
        input.value = preset;
        input.setAttribute('list', 'oppExtList');
        const list = el('datalist');
        list.id = 'oppExtList';
        (state ? state.extensions : []).forEach((e) => {
            if (e.ext === x.ext) return;
            const o = el('option');
            o.value = e.ext;
            o.label = (e.name || '') + ' — ' + (W[e.state] || e.state);
            list.appendChild(o);
        });
        const row = el('div', 'opp-transfer-row');
        const go = el('button', 'btn btn-primary btn-sm', W.transfer_go);
        go.type = 'submit';
        const cancel = el('button', 'btn btn-secondary btn-sm', W.cancel);
        cancel.type = 'button';
        cancel.addEventListener('click', () => closeMenu(true));
        row.append(go, cancel);
        form.append(lab, input, list, row);
        form.addEventListener('submit', (ev) => {
            ev.preventDefault();
            const to = input.value.trim();
            if (!/^\+?[0-9][0-9\s\-().]*$/.test(to)) { toast(W.err_bad_target, false); input.focus(); return; }
            act('transfer', x, to);
        });
        menu.appendChild(form);
        menu.hidden = false;
        placeMenu();
        (preset ? go : input).focus();
    }

    /** After a redraw: follow the tile, or close when its call ended or changed. */
    function syncMenu() {
        if (!menuFor || busy) return;
        const x = state.extensions.find((e) => e.ext === menuFor.ext);
        if (!x || !x.call || x.call.id !== menuFor.id || !menuFor.tile.isConnected) { closeMenu(false); return; }
        placeMenu();
    }

    function act(action, x, to) {
        if (busy) return;
        const who = x.ext + (x.name ? ' (' + x.name + ')' : '');
        const done = action === 'hangup' ? fmt(W.done_hangup, who)
            : action === 'transfer' ? fmt(W.done_transfer, who, to) : fmt(W.done_listen, who);
        if (preview) { closeMenu(true); toast(W.preview_only + ' ' + done, true); return; }
        busy = true;
        menu.querySelectorAll('button, input').forEach((b) => { b.disabled = true; });
        const body = new URLSearchParams({ csrf_token: root.dataset.csrf, opp_action: action, ext: x.ext, call_id: x.call.id });
        if (to !== undefined) body.set('to', to);
        fetch(endpoint, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => {
                const json = (r.headers.get('Content-Type') || '').includes('application/json');
                if (r.redirected || (r.ok && !json)) { stop(); location.reload(); return Promise.reject('login'); }
                return r.ok ? r.json() : Promise.reject(r.status);
            })
            .then((d) => {
                busy = false;
                if (d && d.ok) {
                    closeMenu(true);
                    toast(done, true);
                    // The PBX needs a moment: ask now and once more shortly after.
                    setTimeout(poll, 300);
                    setTimeout(poll, 1500);
                    return;
                }
                const code = d && d.error ? String(d.error) : 'failed';
                toast(W['err_' + code] || W.err_failed, false);
                menu.querySelectorAll('button, input').forEach((b) => { b.disabled = false; });
                if (code === 'gone') closeMenu(true);
            })
            .catch((e) => {
                busy = false;
                if (e === 'login') return;
                toast(W.err_network, false);
                menu.querySelectorAll('button, input').forEach((b) => { b.disabled = false; });
            });
    }

    // Opening: star toggles favorite, call button dials immediately, ⋮ or tile body opens call actions.
    groupsEl.addEventListener('click', (ev) => {
        const starBtn = ev.target.closest('button.opp-star');
        if (starBtn) {
            ev.stopPropagation();
            const tile = starBtn.closest('.opp-tile');
            if (tile && tile.oppData) toggleFavorite(tile.oppData, starBtn);
            return;
        }
        const callBtn = ev.target.closest('button.opp-call-btn');
        if (callBtn) {
            ev.stopPropagation();
            const mode = callBtn.dataset.oppCall;
            const ext = callBtn.dataset.ext || '';
            if (mode === 'call') {
                dialExtension(ext, false);
            } else if (mode === 'video') {
                dialExtension(ext, true);
            } else if (mode === 'own-transfer' && typeof window.headerPhoneTransfer === 'function') {
                window.headerPhoneTransfer(ext);
            } else if (mode === 'own-consult' && typeof window.headerConsultStart === 'function') {
                window.headerConsultStart(ext);
            }
            return;
        }
        const tile = ev.target.closest('.opp-tile');
        if (!tile || !tile.classList.contains('opp-actionable')) return;
        const btn = ev.target.closest('.opp-act');
        if (menuFor && menuFor.tile === tile) { closeMenu(!!btn); return; }
        closeMenu(false);
        openMenu(tile, tile.querySelector('.opp-act'), ev.detail === 0);
    });
    onDoc('mousedown', (ev) => {
        if (menuFor && !menu.contains(ev.target) && !menuFor.tile.contains(ev.target)) closeMenu(false);
    });
    onDoc('keydown', (ev) => { if (ev.key === 'Escape' && menuFor) { ev.preventDefault(); closeMenu(true); } });
    onDoc('scroll', () => placeMenu(), true);
    window.addEventListener('resize', placeMenu);
    cleanups.push(() => window.removeEventListener('resize', placeMenu));
    // Arrow keys move between the menu's items.
    menu.addEventListener('keydown', (ev) => {
        if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
        const items = Array.from(menu.querySelectorAll('.opp-menu-item:not([disabled])'));
        const i = items.indexOf(document.activeElement);
        if (i < 0 || !items.length) return;
        ev.preventDefault();
        items[(i + (ev.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
    });

    // Drag a call onto another extension: the transfer form opens there, already filled in.
    groupsEl.addEventListener('dragstart', (ev) => {
        const tile = ev.target.closest && ev.target.closest('.opp-tile.opp-draggable');
        if (!tile || !tile.oppData) return;
        closeMenu(false);
        dragging = { ext: tile.oppData.ext, id: tile.oppData.call.id, tile };
        ev.dataTransfer.effectAllowed = 'move';
        ev.dataTransfer.setData('text/plain', tile.oppData.ext);
        tile.classList.add('opp-dragging');
    });
    groupsEl.addEventListener('dragover', (ev) => {
        const tile = ev.target.closest && ev.target.closest('.opp-tile');
        if (!dragging || !tile || tile === dragging.tile) return;
        ev.preventDefault();
        ev.dataTransfer.dropEffect = 'move';
        groupsEl.querySelectorAll('.opp-drop').forEach((t) => { if (t !== tile) t.classList.remove('opp-drop'); });
        tile.classList.add('opp-drop');
    });
    groupsEl.addEventListener('dragleave', (ev) => {
        const tile = ev.target.closest && ev.target.closest('.opp-tile');
        if (tile && !tile.contains(ev.relatedTarget)) tile.classList.remove('opp-drop');
    });
    groupsEl.addEventListener('drop', (ev) => {
        const tile = ev.target.closest && ev.target.closest('.opp-tile');
        if (!dragging || !tile || tile === dragging.tile || !tile.oppData) return;
        ev.preventDefault();
        const { tile: fromTile, id } = dragging;
        const to = tile.oppData;
        endDrag();                       // redraws: fromTile.oppData is now the latest picture
        const from = fromTile.oppData;
        if (!from || !from.call || from.call.id !== id || !transferable(from)) { toast(W.err_gone, false); return; }
        // The confirmation opens on the drop target, where the operator is looking.
        menuFor = { ext: from.ext, id, tile: tile.isConnected ? tile : fromTile, opener: null };
        transferForm(from, to.ext, fmt(W.drop_confirm, from.ext, to.ext + (to.name ? ' (' + to.name + ')' : '')));
    });
    function endDrag() {
        groupsEl.querySelectorAll('.opp-drop, .opp-dragging').forEach((t) => t.classList.remove('opp-drop', 'opp-dragging'));
        const was = dragging;
        dragging = null;
        if (was) render();
    }
    groupsEl.addEventListener('dragend', endDrag);

    // ------------------------------------------------------------ main
    function render() {
        if (!state) return;
        const counts = { all: state.extensions.length };
        state.extensions.forEach((x) => { const b = bucket(x.state); counts[b] = (counts[b] || 0) + 1; });
        drawFilters(counts);
        // Moving tiles would cancel a drag in progress: the grid waits until it ends.
        if (!dragging) drawGroups();
        syncMenu();
        const frag = document.createDocumentFragment();
        drawQueues(frag);
        drawParking(frag);
        drawConferences(frag);
        drawTrunks(frag);
        sideEl.replaceChildren(frag);
        sideEl.hidden = !sideEl.childNodes.length;
        root.classList.toggle('opp-no-side', sideEl.hidden);
        tickTimers();
    }

    function showAlert() {
        const stale = Date.now() - lastOk > refreshMs * 3 + 3000;
        const msg = stale ? W.stale : (state && !state.asterisk ? W.no_asterisk : '');
        alertEl.hidden = !msg;
        alertEl.textContent = msg;
    }

    function poll() {
        if (!root.isConnected) { stop(); return; }   // the user went to another page
        // Not while the tab is hidden, or the panel is in a hidden pane (the Settings tab of the admin page).
        if (inFlight || document.hidden || root.getClientRects().length === 0) return;
        inFlight = true;
        const body = new URLSearchParams({ csrf_token: root.dataset.csrf, opp_action: 'state' });
        fetch(endpoint, {
            method: 'POST', body, credentials: 'same-origin', redirect: 'follow',
            headers: { Accept: 'application/json' },
        })
            .then((r) => {
                // Signed out (session expired): the answer is the login page. Reload to show it.
                const json = (r.headers.get('Content-Type') || '').includes('application/json');
                if (r.redirected || (r.ok && !json)) { stop(); location.reload(); return Promise.reject('login'); }
                return r.ok ? r.json() : Promise.reject(r.status);
            })
            .then((d) => {
                if (!d || !d.ok || !Array.isArray(d.extensions)) return Promise.reject('bad');
                // Timers count from the moment the server took the picture, not from when it arrived.
                receivedAt = performance.now() - Math.max(0, (Number(d.now) - Number(d.generated_at)) * 1000);
                state = d;
                lastOk = Date.now();
                render();
            })
            .catch(() => {})
            .finally(() => { inFlight = false; showAlert(); });
    }

    searchEl.addEventListener('input', render);
    hideOfflineEl.addEventListener('change', () => { localStorage.setItem(STORE + 'hideOffline', hideOfflineEl.checked ? '1' : '0'); render(); });
    compactEl.addEventListener('change', () => {
        localStorage.setItem(STORE + 'compact', compactEl.checked ? '1' : '0');
        root.classList.toggle('opp-compact', compactEl.checked);
    });
    onDoc('visibilitychange', () => { if (!document.hidden) poll(); });
    onDoc('phone:callstate', () => { if (state) render(); });
    onDoc('tabchange', (e) => { if (e.detail === 'opp-live') setTimeout(poll, 0); });   // back to the Panel tab of the admin page

    // Tests and the preview hand a picture in directly.
    window.OperatorPanelDraw = (d) => { receivedAt = performance.now(); state = d; lastOk = Date.now(); render(); showAlert(); };
    window.OperatorPanelOpenMenu = (ext) => { const t = tiles.get(ext); if (t) openMenu(t); };
    timers.push(setInterval(() => { if (root.isConnected) tickTimers(); else stop(); }, 1000));
    if (preview) return;

    poll();
    timers.push(setInterval(poll, refreshMs));
})();
