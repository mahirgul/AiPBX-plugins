'use strict';

// New messages appear by themselves: every 5 s the page asks for the newest id, and when it changed
// it fetches itself and swaps in the conversation list and the messages; a reply being written stays.
(function () {
    const root = document.getElementById('smsInbox');
    if (!root) return;
    const form = document.getElementById('smsSendForm');
    const sendButton = document.getElementById('smsSendButton');
    if (form && sendButton) {
        const idleLabel = sendButton.innerHTML;
        let sending = false;
        form.addEventListener('submit', function (event) {
            if (sending) { event.preventDefault(); return; }
            sending = true;
            sendButton.disabled = true;
            sendButton.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Sending…';
            form.setAttribute('aria-busy', 'true');
        });
        // A failed POST renders a fresh form. Back/forward cache restores this one.
        window.addEventListener('pageshow', function () {
            sending = false;
            sendButton.disabled = false;
            sendButton.innerHTML = idleLabel;
            form.removeAttribute('aria-busy');
        });
    }
    const box = document.getElementById('smsMsgs');
    if (box) { box.scrollTop = box.scrollHeight; }
    let last = Number(root.dataset.last);
    const swap = (doc, id) => {
        const now = document.getElementById(id), fresh = doc.getElementById(id);
        if (now && fresh) { now.innerHTML = fresh.innerHTML; }
    };
    setInterval(function () {
        if (document.hidden) { return; }
        const body = new URLSearchParams({ csrf_token: root.dataset.csrf, sms_action: 'poll' });
        fetch(location.href, { method: 'POST', body: body, credentials: 'same-origin' })
            .then((r) => r.json())
            .then((d) => {
                if (!(d.last > last)) { return; }
                last = d.last;
                return fetch(location.href, { credentials: 'same-origin' }).then((r) => r.text()).then((html) => {
                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    const atEnd = !box || box.scrollHeight - box.scrollTop - box.clientHeight < 40;
                    swap(doc, 'smsThreads');
                    swap(doc, 'smsMsgs');
                    if (box && atEnd) { box.scrollTop = box.scrollHeight; }
                });
            })
            .catch(() => {});
    }, 5000);
})();
