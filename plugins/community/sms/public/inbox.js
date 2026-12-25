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
    const timer = setInterval(function () {
        if (!root.isConnected) { clearInterval(timer); return; }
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

(() => {
    const input = document.getElementById('smsText');
    const output = document.getElementById('sms-segments');
    if (!input || !output) return;
    const basic = new Set(Array.from("@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà"));
    const extension = new Set(Array.from("^{}\\[~]|€\f"));
    const estimate = () => {
        const value = input.value;
        const chars = Array.from(value);
        const gsm = chars.every(char => basic.has(char) || extension.has(char));
        const units = gsm ? chars.reduce((total, char) => total + (extension.has(char) ? 2 : 1), 0) : value.length;
        const segments = units <= (gsm ? 160 : 70) ? 1 : Math.ceil(units / (gsm ? 153 : 67));
        output.textContent = units ? 'Estimated SMS segments: ' + segments + ' (' + (gsm ? 'GSM-7' : 'Unicode') + ')' : '';
    };
    input.addEventListener('input', estimate);
    estimate();
})();
