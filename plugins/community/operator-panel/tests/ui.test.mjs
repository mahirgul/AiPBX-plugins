import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const JS_PATH = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../public/operator-panel.js');

function makeNode(tag) {
    const attrs = new Map();
    const listeners = new Map();
    const classes = new Set();
    const node = {
        tagName: tag.toUpperCase(),
        dataset: {},
        style: {},
        children: [],
        childNodes: [],
        parentNode: null,
        hidden: false,
        disabled: false,
        draggable: false,
        checked: false,
        value: '',
        _text: '',
        get textContent() { return this._text; },
        set textContent(v) {
            this._text = String(v ?? '');
            if (this._text === '') {
                this.children = [];
                this.childNodes = [];
            }
        },
        get className() { return [...classes].join(' '); },
        set className(v) {
            classes.clear();
            String(v || '').split(/\s+/).filter(Boolean).forEach((c) => classes.add(c));
        },
        classList: {
            add: (...cs) => cs.forEach((c) => classes.add(c)),
            remove: (...cs) => cs.forEach((c) => classes.delete(c)),
            contains: (c) => classes.has(c),
            toggle: (c, f) => {
                const on = f === undefined ? !classes.has(c) : !!f;
                if (on) classes.add(c); else classes.delete(c);
                return on;
            },
        },
        setAttribute(k, v) { attrs.set(k, String(v)); },
        getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
        removeAttribute(k) { attrs.delete(k); },
        appendChild(ch) {
            if (ch.tagName === '#FRAGMENT') {
                ch.childNodes.slice().forEach((c) => this.appendChild(c));
                ch.childNodes = [];
                ch.children = [];
                return ch;
            }
            if (ch.parentNode) {
                const p = ch.parentNode;
                p.children = p.children.filter((x) => x !== ch);
                p.childNodes = p.childNodes.filter((x) => x !== ch);
            }
            ch.parentNode = this;
            this.childNodes.push(ch);
            if (!ch.isText) this.children.push(ch);
            return ch;
        },
        append(...items) { items.forEach((i) => this.appendChild(i)); },
        prepend(ch) {
            ch.parentNode = this;
            this.childNodes.unshift(ch);
            if (!ch.isText) this.children.unshift(ch);
        },
        replaceChildren(...items) {
            this.children = [];
            this.childNodes = [];
            items.forEach((i) => this.appendChild(i));
        },
        remove() {
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((x) => x !== this);
                this.parentNode.childNodes = this.parentNode.childNodes.filter((x) => x !== this);
                this.parentNode = null;
            }
        },
        get isConnected() { return !!this.parentNode; },
        getClientRects() { return [{ width: 100, height: 100 }]; },
        getBoundingClientRect() { return { left: 10, top: 10, bottom: 50, right: 200, width: 190, height: 40 }; },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        removeEventListener(type, fn) {
            if (!listeners.has(type)) return;
            listeners.set(type, listeners.get(type).filter((x) => x !== fn));
        },
        dispatchClick() {
            const ev = {
                target: this,
                detail: 1,
                stopped: false,
                stopPropagation() { this.stopped = true; },
                preventDefault() {},
            };
            let cur = this;
            while (cur) {
                (listenersFor(cur).get('click') || []).forEach((fn) => fn(ev));
                if (ev.stopped) break;
                cur = cur.parentNode;
            }
        },
        dispatchChange() {
            const ev = { target: this, preventDefault() {} };
            (listenersFor(this).get('change') || []).forEach((fn) => fn(ev));
        },
        matches(sel) {
            if (sel === 'button.opp-star') return this.tagName === 'BUTTON' && classes.has('opp-star');
            if (sel === 'button.opp-call-btn') return this.tagName === 'BUTTON' && classes.has('opp-call-btn');
            if (sel === '.opp-tile') return classes.has('opp-tile');
            if (sel === '.opp-act') return classes.has('opp-act');
            if (sel === '.opp-timer') return classes.has('opp-timer');
            if (sel === '.opp-group') return classes.has('opp-group');
            if (sel === '.opp-group-favorites') return classes.has('opp-group-favorites');
            if (sel === '.opp-ext') return classes.has('opp-ext');
            if (sel === '.opp-line') return classes.has('opp-line');
            if (sel === '.opp-status') return classes.has('opp-status');
            if (sel === '.opp-call-video') return classes.has('opp-call-video');
            if (sel === '.opp-menu') return classes.has('opp-menu');
            if (sel === '.opp-chip') return classes.has('opp-chip');
            if (sel === '.opp-chip-offline') return classes.has('opp-chip-offline');
            if (sel === '.opp-toolbar') return classes.has('opp-toolbar');
            if (sel === 'button') return this.tagName === 'BUTTON';
            return false;
        },
        closest(sel) {
            let cur = this;
            while (cur) {
                if (cur.matches && cur.matches(sel)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(sel) {
            return this.querySelectorAll(sel)[0] || null;
        },
        querySelectorAll(sel) {
            const out = [];
            const walk = (n) => {
                for (const c of n.children || []) {
                    if (c.matches && c.matches(sel)) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        },
        contains(other) {
            let cur = other;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        },
    };
    node._listeners = listeners;
    return node;
}

function listenersFor(n) { return n._listeners || new Map(); }

function setup({ canTransfer = false, videoOn = true, fetchImpl = null, storage = {} } = {}) {
    const body = makeNode('body');
    const root = makeNode('div');
    root.dataset = {
        csrf: 'tok123',
        endpoint: '/apps/operator-panel',
        refresh: '2',
        canControl: '1',
        canListen: '1',
        canFavorite: '1',
        myExt: '100',
        preview: '1',
        words: JSON.stringify({
            all: 'All', available: 'Free', standby: 'Push standby', busy: 'In call', ringing: 'Ringing', dnd: 'DND', offline: 'Offline',
            extensions: 'Extensions', other: 'Other', favorites: 'Favorites',
            favorite_add: 'Add to favorites', favorite_remove: 'Remove from favorites',
            call: 'Call', video_call: 'Video call', consult: 'Consult', call_transfer: 'Transfer current call',
            actions: 'Call actions', nothing: 'No extension matches.', preview_only: 'Preview:',
            in_from: 'from', out_to: 'to', drag_hint: 'Drag', hangup: 'Hang up', transfer: 'Transfer',
            prev_page: 'Previous page', next_page: 'Next page',
        }),
    };
    const groupsEl = makeNode('div');
    const sideEl = makeNode('aside');
    const alertEl = makeNode('div');
    const searchEl = makeNode('input');
    const filtersEl = makeNode('div');
    const hideOfflineEl = makeNode('button');
    const compactEl = makeNode('button');
    const pageSizeEl = makeNode('select');
    pageSizeEl.value = '50';
    const prevPageEl = makeNode('button');
    const nextPageEl = makeNode('button');
    const pageInfoEl = makeNode('span');
    const pagerBottomEl = makeNode('div');
    const quickDial = makeNode('input');
    body.appendChild(root);

    const byId = {
        'opp-panel': root,
        oppGroups: groupsEl,
        oppSide: sideEl,
        oppAlert: alertEl,
        oppSearch: searchEl,
        oppFilters: filtersEl,
        oppHideOffline: hideOfflineEl,
        oppCompact: compactEl,
        oppPageSize: pageSizeEl,
        oppPrevPage: prevPageEl,
        oppNextPage: nextPageEl,
        oppPageInfo: pageInfoEl,
        oppPagerBottom: pagerBottomEl,
        'header-quick-dial-input': quickDial,
    };

    const calls = { dialed: [], transferred: [], consulted: [] };
    const docListeners = new Map();
    let inCall = canTransfer;
    const storeMap = { ...storage };

    const ctx = {
        console, JSON, Math, Date, Set, Map, Array, Object, String, Number, Promise, URLSearchParams,
        FormData: class { constructor() { this.m = {}; } append(k, v) { this.m[k] = v; } },
        performance: { now: () => 1000 },
        innerWidth: 1400,
        innerHeight: 900,
        localStorage: {
            getItem: (k) => (Object.prototype.hasOwnProperty.call(storeMap, k) ? storeMap[k] : null),
            setItem: (k, v) => { storeMap[k] = String(v); },
        },
        setInterval: () => 1,
        clearInterval() {},
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener() {},
        removeEventListener() {},
        fetch: fetchImpl || (() => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, is_favorite: true }) })),
        headerPhoneMakeCall: (withVideo) => { calls.dialed.push({ target: quickDial.value, withVideo: !!withVideo }); },
        headerVideoAllowed: () => videoOn,
        headerPhoneCanTransfer: () => inCall,
        headerPhoneTransfer: (ext) => { calls.transferred.push(ext); },
        headerConsultStart: (ext) => { calls.consulted.push(ext); },
        document: {
            hidden: false,
            body,
            getElementById: (id) => byId[id] || null,
            createElement: (tag) => makeNode(tag),
            createTextNode: (txt) => ({ isText: true, textContent: txt, parentNode: null }),
            createDocumentFragment: () => makeNode('#FRAGMENT'),
            querySelectorAll: () => [],
            addEventListener(type, fn) {
                if (!docListeners.has(type)) docListeners.set(type, []);
                docListeners.get(type).push(fn);
            },
            removeEventListener(type, fn) {
                if (!docListeners.has(type)) return;
                docListeners.set(type, docListeners.get(type).filter((x) => x !== fn));
            },
        },
    };
    ctx.window = ctx;
    // Run in non-preview mode when fetchImpl is explicitly passed so live dial/fetch paths are tested.
    if (fetchImpl) root.dataset.preview = '0';

    vm.createContext(ctx);
    vm.runInContext(fs.readFileSync(JS_PATH, 'utf8'), ctx, { filename: 'operator-panel.js' });

    const fireCallState = (next) => {
        inCall = next;
        (docListeners.get('phone:callstate') || []).forEach((fn) => fn({}));
    };

    return {
        ctx, root, groupsEl, filtersEl, body, quickDial, calls, fireCallState, storeMap,
        hideOfflineEl, compactEl, pageSizeEl, prevPageEl, nextPageEl, pageInfoEl, pagerBottomEl,
    };
}

function sampleState() {
    return {
        ok: true,
        asterisk: true,
        generated_at: 100,
        now: 100,
        extensions: [
            { user_id: 1, ext: '100', name: 'Me', state: 'available', dnd: false, devices: { sip: true, webrtc: false, mobile: false }, call: null, calls: 0, paused: false, pause_reason: '', queues: 0, favorite: false },
            { user_id: 2, ext: '101', name: 'Alice', state: 'available', dnd: false, devices: { sip: true, webrtc: false, mobile: false }, call: null, calls: 0, paused: false, pause_reason: '', queues: 0, favorite: false },
            { user_id: 3, ext: '205', name: 'Bob', state: 'busy', dnd: false, devices: { sip: true, webrtc: true, mobile: false }, call: { id: 'c1', dir: 'in', other: '07700', state: 'talking', duration: 20, where: '' }, calls: 1, paused: false, pause_reason: '', queues: 0, favorite: true },
        ],
        groups: [
            { name: 'Reception', exts: ['100', '101'] },
            { name: 'Sales', exts: ['205'] },
        ],
        queues: [], parking: [], conferences: [], trunks: [],
    };
}

test('favorites appear in a dedicated top section above groups without duplication', () => {
    const { ctx, groupsEl } = setup();
    ctx.OperatorPanelDraw(sampleState());

    const sections = groupsEl.querySelectorAll('.opp-group');
    assert.equal(sections.length, 2, 'Favorites section + Reception section (Sales emptied by favorite move)');
    assert.ok(sections[0].classList.contains('opp-group-favorites'));

    const favExts = sections[0].querySelectorAll('.opp-ext').map((e) => e.textContent);
    const otherExts = sections[1].querySelectorAll('.opp-ext').map((e) => e.textContent);
    assert.deepEqual(favExts, ['205']);
    assert.deepEqual(otherExts, ['100', '101']);
});

test('one-click call and video call dial via headerPhoneMakeCall and skip own extension', () => {
    const { ctx, groupsEl, calls } = setup({ fetchImpl: () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) }) });
    ctx.OperatorPanelDraw(sampleState());

    const tiles = groupsEl.querySelectorAll('.opp-tile');
    const ownTile = tiles.find((t) => t.oppData.ext === '100');
    assert.equal(ownTile.querySelectorAll('button.opp-call-btn').length, 0, 'own tile has no call button');
    assert.equal(ownTile.querySelectorAll('button.opp-star').length, 0, 'own tile has no favorite star');

    const aliceTile = tiles.find((t) => t.oppData.ext === '101');
    const aliceBtns = aliceTile.querySelectorAll('button.opp-call-btn');
    assert.equal(aliceBtns.length, 2, 'voice + video buttons rendered');

    aliceBtns[0].dispatchClick();
    aliceBtns[1].dispatchClick();
    assert.deepEqual(calls.dialed, [
        { target: '101', withVideo: false },
        { target: '101', withVideo: true },
    ]);
});

test('clicking call button on a busy tile dials immediately without opening the call-actions menu', () => {
    const { ctx, groupsEl, body, calls } = setup({ fetchImpl: () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) }) });
    ctx.OperatorPanelDraw(sampleState());

    const bobTile = groupsEl.querySelectorAll('.opp-tile').find((t) => t.oppData.ext === '205');
    const callBtn = bobTile.querySelector('button.opp-call-btn');
    callBtn.dispatchClick();

    assert.deepEqual(calls.dialed, [{ target: '205', withVideo: false }]);
    const menu = body.querySelector('.opp-menu');
    assert.equal(menu.hidden, true, 'call-actions menu stays closed');
});

test('in-call WebPhone state switches card buttons to Transfer and Consult', () => {
    const { ctx, groupsEl, calls, fireCallState } = setup({ canTransfer: false, fetchImpl: () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) }) });
    ctx.OperatorPanelDraw(sampleState());

    fireCallState(true);
    const aliceTile = groupsEl.querySelectorAll('.opp-tile').find((t) => t.oppData.ext === '101');
    const btns = aliceTile.querySelectorAll('button.opp-call-btn');
    assert.equal(btns.length, 2);
    assert.equal(btns[0].dataset.oppCall, 'own-transfer');
    assert.equal(btns[1].dataset.oppCall, 'own-consult');

    btns[0].dispatchClick();
    btns[1].dispatchClick();
    assert.deepEqual(calls.transferred, ['101']);
    assert.deepEqual(calls.consulted, ['101']);
});

test('starring a tile moves it into the top Favorites section immediately', async () => {
    const posted = [];
    const { ctx, groupsEl } = setup({
        fetchImpl: (url, opts) => {
            if (url === '/api/contacts_presence.php') {
                posted.push({ url, body: opts.body.m });
                return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, is_favorite: true }) });
            }
            return Promise.resolve({ ok: true, headers: { get: () => 'application/json' }, json: () => Promise.resolve({ ok: false }) });
        },
    });
    ctx.OperatorPanelDraw(sampleState());

    const aliceTile = groupsEl.querySelectorAll('.opp-tile').find((t) => t.oppData.ext === '101');
    const starBtn = aliceTile.querySelector('button.opp-star');
    starBtn.dispatchClick();
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(posted.length, 1);
    assert.equal(posted[0].url, '/api/contacts_presence.php');
    assert.equal(posted[0].body.action, 'toggle_favorite');
    assert.equal(posted[0].body.target_user_id, '2');

    const favSection = groupsEl.querySelector('.opp-group-favorites');
    const favExts = favSection.querySelectorAll('.opp-ext').map((e) => e.textContent);
    assert.deepEqual(favExts, ['101', '205']);
});

test('extension number carries status as data-tip and idle tiles omit status text row', () => {
    const { ctx, groupsEl } = setup();
    ctx.OperatorPanelDraw(sampleState());

    const tiles = groupsEl.querySelectorAll('.opp-tile');
    const aliceTile = tiles.find((t) => t.oppData.ext === '101');
    const bobTile = tiles.find((t) => t.oppData.ext === '205');

    assert.equal(aliceTile.querySelector('.opp-ext').getAttribute('data-tip'), 'Free');
    assert.equal(aliceTile.querySelector('.opp-status'), null, 'idle status text row removed');
    assert.equal(aliceTile.querySelector('.opp-line'), null, 'idle tile has no call line');

    assert.equal(bobTile.querySelector('.opp-ext').getAttribute('data-tip'), 'In call');
    assert.ok(bobTile.querySelector('.opp-line'), 'active call tile keeps live call line');
});

test('standby push-reachable extensions stay visible when Hide offline is enabled by default', () => {
    const { ctx, root, groupsEl, hideOfflineEl, compactEl } = setup();
    assert.equal(hideOfflineEl.getAttribute('aria-pressed'), 'true', 'hide offline defaults to ON');
    assert.equal(compactEl.getAttribute('aria-pressed'), 'true', 'compact layout defaults to ON');
    assert.ok(root.classList.contains('opp-compact'), 'compact class applied on first open');

    const st = sampleState();
    st.extensions.push({
        user_id: 4, ext: '301', name: 'iPhone Standby', state: 'standby', dnd: false,
        devices: { sip: false, webrtc: false, mobile: false }, push_reachable: true,
        call: null, calls: 0, paused: false, pause_reason: '', queues: 0, favorite: false,
    });
    st.extensions.push({
        user_id: 5, ext: '302', name: 'Truly Offline', state: 'offline', dnd: false,
        devices: { sip: false, webrtc: false, mobile: false }, push_reachable: false,
        call: null, calls: 0, paused: false, pause_reason: '', queues: 0, favorite: false,
    });
    st.groups.push({ name: 'Mobile', exts: ['301', '302'] });
    ctx.OperatorPanelDraw(st);

    const exts = groupsEl.querySelectorAll('.opp-ext').map((e) => e.textContent);
    assert.ok(exts.includes('301'), 'push standby extension stays visible');
    assert.ok(!exts.includes('302'), 'truly offline extension is hidden by default');
    const tile301 = groupsEl.querySelectorAll('.opp-tile').find((t) => t.oppData.ext === '301');
    assert.equal(tile301.querySelector('.opp-ext').getAttribute('data-tip'), 'Push standby');

    // Toggling hideOffline off reveals offline extensions
    hideOfflineEl.dispatchClick();
    assert.equal(hideOfflineEl.getAttribute('aria-pressed'), 'false');
    assert.ok(groupsEl.querySelectorAll('.opp-ext').map((e) => e.textContent).includes('302'));
});

test('icon-only status chips carry data-tip and clicking offline auto-unhides offline extensions', () => {
    const { ctx, groupsEl, filtersEl, hideOfflineEl } = setup();
    const st = sampleState();
    st.extensions.push({
        user_id: 5, ext: '302', name: 'Offline User', state: 'offline', dnd: false,
        devices: { sip: false, webrtc: false, mobile: false }, call: null, calls: 0,
        paused: false, pause_reason: '', queues: 0, favorite: false,
    });
    st.groups.push({ name: 'Remote', exts: ['302'] });
    ctx.OperatorPanelDraw(st);

    const offChip = filtersEl.querySelector('.opp-chip-offline');
    assert.ok(offChip, 'offline chip rendered');
    assert.equal(offChip.getAttribute('data-tip'), 'Offline (1)');
    // Icon + count badge only (no raw label text node)
    assert.equal(offChip.childNodes.filter((n) => n.isText).length, 0);

    offChip.dispatchClick();
    assert.equal(hideOfflineEl.getAttribute('aria-pressed'), 'false', 'clicking offline chip disables hideOffline');
    assert.deepEqual(groupsEl.querySelectorAll('.opp-ext').map((e) => e.textContent), ['302']);
});

test('pagination defaults to 50 per page and supports 25/50/100/200 page sizes cleanly', () => {
    const { ctx, groupsEl, pageSizeEl, prevPageEl, nextPageEl, pageInfoEl, pagerBottomEl } = setup();
    const extensions = [];
    const exts = [];
    for (let i = 1; i <= 120; i++) {
        const ext = String(1000 + i);
        exts.push(ext);
        extensions.push({
            user_id: i, ext, name: 'User ' + i, state: 'available', dnd: false,
            devices: { sip: true, webrtc: false, mobile: false }, call: null, calls: 0,
            paused: false, pause_reason: '', queues: 0, favorite: i <= 3,
        });
    }
    ctx.OperatorPanelDraw({
        ok: true, asterisk: true, generated_at: 100, now: 100,
        extensions,
        groups: [{ name: '', exts }],
        queues: [], parking: [], conferences: [], trunks: [],
    });

    assert.equal(pageSizeEl.value, '50');
    assert.equal(pageInfoEl.textContent, '1/3');
    assert.equal(prevPageEl.getAttribute('aria-disabled'), 'true');
    assert.equal(nextPageEl.getAttribute('aria-disabled'), 'false');
    assert.equal(pagerBottomEl.hidden, false);
    assert.equal(groupsEl.querySelectorAll('.opp-tile').length, 50);

    // Next page -> 50 more (page 2/3)
    nextPageEl.dispatchClick();
    assert.equal(pageInfoEl.textContent, '2/3');
    assert.equal(groupsEl.querySelectorAll('.opp-tile').length, 50);
    assert.equal(prevPageEl.getAttribute('aria-disabled'), 'false');

    // Page 3/3 -> remaining 20
    nextPageEl.dispatchClick();
    assert.equal(pageInfoEl.textContent, '3/3');
    assert.equal(groupsEl.querySelectorAll('.opp-tile').length, 20);
    assert.equal(nextPageEl.getAttribute('aria-disabled'), 'true');

    // Change page size to 25 -> resets to page 1/5
    pageSizeEl.value = '25';
    pageSizeEl.dispatchChange();
    assert.equal(pageInfoEl.textContent, '1/5');
    assert.equal(groupsEl.querySelectorAll('.opp-tile').length, 25);

    // Change page size to 200 -> all 120 on 1/1, bottom pager hidden
    pageSizeEl.value = '200';
    pageSizeEl.dispatchChange();
    assert.equal(pageInfoEl.textContent, '1/1');
    assert.equal(groupsEl.querySelectorAll('.opp-tile').length, 120);
    assert.equal(pagerBottomEl.hidden, true);
});
