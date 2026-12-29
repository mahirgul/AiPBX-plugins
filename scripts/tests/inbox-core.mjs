import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const timers = new Map();
let timerId = 0;
const browser = {
    window: {},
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

const { initials, clock } = browser.window.AiPBXInboxCore;
assert.equal(initials('Jane Doe'), 'JD');
assert.equal(initials('+43690104846'), '43');
assert.equal(initials('@alice_bot'), 'AL');
assert.equal(initials(''), '?');
assert.equal(clock(''), '');
assert.equal(clock('invalid-date'), '');
assert.equal(typeof clock('2026-01-15 12:30:00'), 'string');
console.log('Inbox transport, media cache, timeline ordering, UI helpers and refresh lifecycle tests passed.');
