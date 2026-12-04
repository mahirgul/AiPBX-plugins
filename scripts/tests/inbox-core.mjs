import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const browser = {
    window: {},
    FormData,
    DOMException,
    AbortController,
    document: new EventTarget(),
    URL,
    fetch: async (_url, { body }) => {
        assert.equal(body.get('csrf_token'), 'fixture');
        assert.equal(body.get('wa_action'), 'send');
        assert.equal(body.get('request_id'), 'same-draft');
        return new Response(JSON.stringify({ success: false, error: 'Try again', unconfirmed: true }), { status: 502 });
    },
};
const source = await readFile(new URL('../../plugins/shared/inbox_core.js', import.meta.url), 'utf8');
vm.runInNewContext(source, browser);
const { transport, media } = browser.window.AiPBXInboxCore;
const request = transport({
    root: { dataset: { csrf: 'fixture' } },
    endpoint: '/apps/whatsapp',
    actionField: 'wa_action',
});
await assert.rejects(request('send', { request_id: 'same-draft' }),
    error => error.message === 'Try again' && error.confirmed === false);

let finish;
const old = media.blob('42', () => new Promise(resolve => { finish = resolve; }));
media.clear();
const current = media.blob('42', async () => new Blob(['current conversation']));
finish(new Blob(['previous conversation']));
await assert.rejects(old, { name: 'AbortError' });
assert.equal(await (await current).blob.text(), 'current conversation');
media.clear();
const page = { isConnected: true };
let refreshes = 0;
let disposed = 0;
browser.window.AiPBXInboxCore.watchPage(page, () => refreshes++, () => disposed++);
browser.document.dispatchEvent(new Event('visibilitychange'));
page.isConnected = false;
browser.document.dispatchEvent(new Event('spa:pageLoaded'));
browser.document.dispatchEvent(new Event('visibilitychange'));
assert.equal(refreshes, 1);
assert.equal(disposed, 1);
console.log('Inbox transport and attachment cache tests passed.');
