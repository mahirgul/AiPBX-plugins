import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const timers = new Map();
let timerId = 0;
const browser = {
    window: {},
    Event,
    FormData,
    DOMException,
    AbortController,
    document: new EventTarget(),
    URL,
    setTimeout: (callback, delay) => {
        timers.set(++timerId, {callback, delay});
        return timerId;
    },
    clearTimeout: id => timers.delete(id),
    fetch: async (_url, { body }) => {
        assert.equal(body.get('csrf_token'), 'fixture');
        assert.equal(body.get('wa_action'), 'send');
        assert.equal(body.get('request_id'), 'same-draft');
        return new Response(JSON.stringify({ success: false, error: 'Try again', unconfirmed: true }), { status: 502 });
    },
};
const source = await readFile(new URL('../../plugins/shared/inbox_core.js', import.meta.url), 'utf8');
vm.runInNewContext(source, browser);
const { transport, media, polling, timelineRows } = browser.window.AiPBXInboxCore;
const request = transport({
    root: { dataset: { csrf: 'fixture' } },
    endpoint: '/apps/whatsapp',
    actionField: 'wa_action',
});
await assert.rejects(request('send', { request_id: 'same-draft' }),
    error => error.message === 'Try again' && error.confirmed === false);

const downloads = [];
browser.document.createElement = () => ({
    click() { downloads.push(this.download); },
    remove() {},
});
browser.document.body = { append() {} };

let finish;
const old = media.attachment('42', () => new Promise(resolve => { finish = resolve; }));
media.clear();
const current = media.attachment('42', async () => new Response('current conversation', {
    headers: {'Content-Disposition': 'attachment; filename="voice.ogg"'},
}));
finish(new Response('previous conversation'));
await assert.rejects(old, { name: 'AbortError' });
const entry = await current;
assert.equal(await entry.blob.text(), 'current conversation');
assert.equal(entry.filename, 'voice.ogg');
assert.equal(await media.attachment('42', () => assert.fail('cached response fetched again')), entry);
browser.window.AiPBXInboxCore.saveAttachment(entry);
assert.deepEqual(downloads, ['voice.ogg']);
// Active HTML/SVG attachments must be neutralized to application/octet-stream, and non-blob URLs rejected.
const activeEntry = await media.attachment('99', async () => new Response('<svg onload="alert(1)"/>', {
    headers: {'Content-Type': 'image/svg+xml', 'Content-Disposition': 'attachment; filename="pic.svg"'},
}));
assert.equal(activeEntry.blob.type, 'application/octet-stream');
browser.window.AiPBXInboxCore.saveAttachment({url: 'javascript:alert(1)', filename: 'x.html'});
assert.deepEqual(downloads, ['voice.ogg']);
media.clear();
const events = new Map([[4, {id: 4, created_at: '2026-01-02 01:00:00'}]]);
const messages = new Map([
    [3, {id: 3, created_at: '2026-01-02 01:00:00'}],
    [1, {id: 1, created_at: '2026-01-01 01:00:00'}],
    [2, {id: 2, created_at: '2026-01-02 01:00:00'}],
]);
assert.equal(JSON.stringify(timelineRows(messages, events).map(({kind, row}) => [kind, row.id])),
    '[["message",1],["event",4],["message",2],["message",3]]');
assert.equal(messages.get(3).kind, undefined);

const page = {isConnected: true};
let disposed = 0;
const refreshes = [];
const poll = polling(page, () => new Promise(resolve => refreshes.push(resolve)), () => disposed++);
const firstPass = poll(true);
await poll(true);
await poll(true);
assert.equal(refreshes.length, 1, 'a pending request must not overlap');
refreshes[0]();
await firstPass;
assert.equal(refreshes.length, 2, 'forced updates during the first request are coalesced');
const flush = () => new Promise(resolve => setImmediate(resolve));
refreshes[1]();
await flush();
assert.equal(timers.size, 1);
const [timer] = timers.values();
assert.equal(timer.delay, 3000);

browser.document.hidden = true;
await timer.callback();
assert.equal(refreshes.length, 2, 'background tab skips timed refresh');
assert.equal(timers.size, 1);
browser.document.hidden = false;
browser.document.dispatchEvent(new Event('visibilitychange'));
assert.equal(refreshes.length, 3, 'visible page refreshes immediately');

await poll(true);
page.isConnected = false;
browser.document.dispatchEvent(new Event('spa:pageLoaded'));
refreshes[2]();
await flush();
browser.document.dispatchEvent(new Event('visibilitychange'));
assert.equal(refreshes.length, 3, 'no queued refresh after the page is detached');
assert.equal(timers.size, 0);
assert.equal(disposed, 1);

const { initials, clock, attachmentIcon, bindEnterSubmit, autoGrowTextarea, emojiPicker } = browser.window.AiPBXInboxCore;
assert.equal(initials('Jane Doe'), 'JD');
assert.equal(initials('+43690104846'), '43');
assert.equal(initials('@alice_bot'), 'AL');
assert.equal(initials(''), '?');
assert.equal(clock(''), '');
assert.equal(clock('invalid-date'), '');
assert.equal(typeof clock('2026-01-15 12:30:00'), 'string');
assert.equal(attachmentIcon('note.webm', 'audio/webm'), 'fa-microphone');
assert.equal(attachmentIcon('clip.wav', 'audio/wav'), 'fa-file-audio');
assert.equal(attachmentIcon('clip.aac', 'audio/aac'), 'fa-file-audio');

// IME-safe Enter-to-submit: plain Enter submits; Shift+Enter, isComposing, and Safari keyCode 229 do not.
function makeMockEl(tag) {
    const et = new EventTarget();
    const classes = new Set();
    const attrs = new Map();
    const children = [];
    return Object.assign(et, {
        tagName: tag.toUpperCase(),
        className: '',
        textContent: '',
        hidden: false,
        disabled: false,
        value: '',
        style: {},
        scrollHeight: 64,
        selectionStart: 0,
        selectionEnd: 0,
        children,
        classList: {
            add: (...c) => c.forEach(x => classes.add(x)),
            remove: (...c) => c.forEach(x => classes.delete(x)),
            toggle: (c, f) => { if (f === undefined ? !classes.has(c) : f) classes.add(c); else classes.delete(c); },
            contains: c => classes.has(c),
        },
        setAttribute: (k, v) => attrs.set(k, String(v)),
        getAttribute: k => attrs.get(k) ?? null,
        append: (...nodes) => { children.push(...nodes); },
        replaceChildren: (...nodes) => { children.length = 0; children.push(...nodes); },
        contains(target) { return target === this || children.some(ch => ch.contains?.(target)); },
        setSelectionRange(s, e) { this.selectionStart = s; this.selectionEnd = e; },
        focus() { this.focused = true; },
        remove() { this.removed = true; },
    });
}
browser.document.createElement = tag => makeMockEl(tag);
const mockTa = makeMockEl('textarea');
let submits = 0;
const mockForm = { requestSubmit() { submits++; } };
bindEnterSubmit(mockTa, mockForm);

const sendKey = (opts) => {
    const ev = Object.assign(new Event('keydown', { cancelable: true }), opts);
    mockTa.dispatchEvent(ev);
    return ev;
};
sendKey({ key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13 });
assert.equal(submits, 1, 'plain Enter submits');
sendKey({ key: 'Enter', shiftKey: true, isComposing: false, keyCode: 13 });
assert.equal(submits, 1, 'Shift+Enter must not submit');
sendKey({ key: 'Enter', shiftKey: false, isComposing: true, keyCode: 13 });
assert.equal(submits, 1, 'IME isComposing must not submit');
sendKey({ key: 'Enter', shiftKey: false, isComposing: false, keyCode: 229 });
assert.equal(submits, 1, 'Safari IME keyCode 229 must not submit');

// Auto-grow fallback when CSS.supports is unavailable
const ag = autoGrowTextarea(mockTa, 120);
mockTa.scrollHeight = 88;
mockTa.dispatchEvent(new Event('input'));
assert.equal(mockTa.style.height, '88px');
ag.reset();
assert.equal(mockTa.style.height, '');

// Emoji picker opens, inserts at caret, dispatches input, closes on pick/Escape, and destroys cleanly
const triggerBtn = makeMockEl('button');
const container = makeMockEl('div');
mockTa.value = 'Hi ';
mockTa.selectionStart = 3;
mockTa.selectionEnd = 3;
let inputEvents = 0;
mockTa.addEventListener('input', () => { inputEvents++; });
const picker = emojiPicker({ triggerBtn, textarea: mockTa, container });
assert.equal(container.children.length, 1);
const popover = container.children[0];
assert.equal(popover.hidden, true);
triggerBtn.dispatchEvent(new Event('click'));
assert.equal(popover.hidden, false);
assert.equal(triggerBtn.getAttribute('aria-expanded'), 'true');
const firstEmojiBtn = popover.children[1].children[0];
firstEmojiBtn.dispatchEvent(new Event('click'));
assert.equal(popover.hidden, true);
assert.equal(mockTa.value, 'Hi 😀');
assert.equal(inputEvents, 1);
triggerBtn.dispatchEvent(new Event('click'));
assert.equal(popover.hidden, false);
browser.document.dispatchEvent(Object.assign(new Event('keydown', { cancelable: true }), { key: 'Escape' }));
assert.equal(popover.hidden, true);
picker.destroy();
assert.equal(popover.removed, true);

// Highlighted transfer / handoff note element (accessible icon + note text)
const noteEl = browser.window.AiPBXInboxCore.eventNote('Vedi se riesci');
assert.equal(noteEl.tagName, 'P');
assert.equal(noteEl.className, 'inbox-event-note');
assert.equal(noteEl.children.length, 2);
assert.equal(noteEl.children[0].getAttribute('aria-hidden'), 'true');
assert.equal(noteEl.children[1].textContent, 'Vedi se riesci');

console.log('Inbox transport, media cache, timeline ordering, composer helpers and refresh lifecycle tests passed.');
