'use strict';

(() => {
    const root = document.querySelector('[data-messaging-admin]');
    if (!root) return;

    // Keep using the portal's existing settings form and secret handling inside the same card as the header.
    const hostCard = document.querySelector('input[name="save_plugin_settings"][value="1"]')?.form?.closest('.card') || root.previousElementSibling;
    const settings = hostCard?.querySelector('input[name="save_plugin_settings"][value="1"]')?.form;
    const connection = root.querySelector('[data-connection-settings]');
    if (hostCard?.classList.contains('card') && settings && connection) {
        settings.classList.remove('u-p-20');
        const fields = settings.querySelector('.u-gtc-repeat-auto-fit-minmax-280-1fr');
        fields?.classList.remove('u-d-grid', 'u-gtc-repeat-auto-fit-minmax-280-1fr', 'u-gap-16');
        fields?.classList.add('u-grid-2');
        connection.replaceWith(settings);
        hostCard.classList.add('tabbed-page');
        hostCard.append(root);
    }

    const tabList = root.querySelector('[data-admin-tabs]');
    const tabs = Array.from(tabList.querySelectorAll('button'));
    const panels = Array.from(root.querySelectorAll('[data-admin-panel]'));

    for (const [index, panel] of panels.entries()) {
        const tab = tabs[index];
        if (!tab) continue;
        tab.id = panel.id + '-tab';
        tab.setAttribute('aria-controls', panel.id);
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tab.id);
        for (const form of panel.querySelectorAll('form')) {
            const action = new URL(form.getAttribute('action') || location.pathname + location.search, location.href);
            action.hash = panel.id;
            form.action = action.href;
        }
    }

    function activate(index) {
        for (const [position, tab] of tabs.entries()) {
            const selected = index === position;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            tab.classList.toggle('active', selected);
            panels[position].hidden = !selected;
        }
    }

    function restoreTab() {
        const targetId = location.hash ? location.hash.slice(1) : new URLSearchParams(location.search).get('tab');
        const index = targetId ? panels.findIndex(panel => panel.id === targetId) : 0;
        activate(Math.max(0, index));
    }

    function chooseTab(index) {
        activate(index);
        const hash = '#' + panels[index].id;
        if (location.hash !== hash) history.replaceState(history.state, '', hash);
    }

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => chooseTab(index));
        tab.addEventListener('keydown', event => {
            let next;
            switch (event.key) {
                case 'ArrowRight': next = (index + 1) % tabs.length; break;
                case 'ArrowLeft': next = (index + tabs.length - 1) % tabs.length; break;
                case 'Home': next = 0; break;
                case 'End': next = tabs.length - 1; break;
                default: return;
            }
            event.preventDefault();
            chooseTab(next);
            tabs[next].focus();
        });
    });
    restoreTab();
    window.addEventListener('hashchange', restoreTab);
    tabList.classList.add('u-mt-16');
    tabList.hidden = false;

    for (const picker of root.querySelectorAll('[data-agent-picker]')) {
        const controls = picker.querySelector('[data-agent-controls]');
        if (!controls) continue;
        const search = picker.querySelector('[data-agent-search]');
        const selectedOnly = picker.querySelector('[data-selected-only]');
        const count = picker.querySelector('[data-agent-count]');
        const empty = picker.querySelector('[data-agent-empty]');
        const rows = Array.from(picker.querySelectorAll('[data-agent-row]'), element => ({
            element,
            checkbox: element.querySelector('input'),
            name: element.querySelector('span').textContent.toLocaleLowerCase(),
        }));

        function updatePicker() {
            const query = search.value.trim().toLocaleLowerCase();
            let selected = 0;
            let visible = 0;
            for (const { element, checkbox, name } of rows) {
                if (checkbox.checked) selected++;
                element.hidden = !name.includes(query) || (selectedOnly.checked && !checkbox.checked);
                if (!element.hidden) visible++;
            }
            const status = selected + ' selected';
            if (count.textContent !== status) count.textContent = status;
            empty.hidden = visible > 0;
        }

        search.addEventListener('input', updatePicker);
        picker.addEventListener('change', updatePicker);
        window.addEventListener('pageshow', updatePicker);
        updatePicker();
        controls.hidden = false;
    }

    for (const button of root.querySelectorAll('[data-copy-from]')) {
        const input = document.getElementById(button.dataset.copyFrom);
        if (!input) continue;
        button.addEventListener('click', () => {
            if (window.UIHelper && typeof window.UIHelper.copyToClipboard === 'function') {
                window.UIHelper.copyToClipboard(input.value, 'Copied to clipboard');
                return;
            }
            input.select();
            if (window.isSecureContext && navigator.clipboard) {
                navigator.clipboard.writeText(input.value).catch(() => input.select());
            }
        });
        button.hidden = false;
    }
})();
