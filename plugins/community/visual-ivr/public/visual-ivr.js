(function () {
    'use strict';

    const bootEl = document.getElementById('vivrBootConfig');
    if (!bootEl) return;

    let CFG;
    try {
        CFG = JSON.parse(bootEl.dataset.config || '{}');
    } catch (e) {
        return;
    }

    const IS_TR = CFG.lang === 'tr';
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const NODE_WIDTH = 218;
    const SNAP = 16;

    const L = {
        cat: {
            speech:  IS_TR ? 'Ses & Anons' : 'Speech',
            input:   IS_TR ? 'Tuş & Dizin' : 'Input',
            data:    IS_TR ? 'API & Veri' : 'API & Data',
            logic:   IS_TR ? 'Mantık' : 'Logic',
            control: IS_TR ? 'Kontrol' : 'Control',
            routing: IS_TR ? 'Yönlendirme' : 'Routing',
        },
        node: {
            start:          IS_TR ? 'Başlangıç' : 'Start',
            announce:       IS_TR ? 'Anons / Ses' : 'Announce',
            tts:            IS_TR ? 'Metin Oku (TTS)' : 'Text to Speech',
            menu:           IS_TR ? 'IVR Menü' : 'IVR Menu',
            get_key:        IS_TR ? 'Tuş Al (PIN)' : 'Get Key',
            directory:      IS_TR ? 'İsim Dizini (T9)' : 'Directory (T9)',
            api:            IS_TR ? 'API İsteği' : 'API Request',
            db_query:       IS_TR ? 'DB Sorgusu' : 'DB Query',
            condition:      IS_TR ? 'Koşul (If)' : 'Condition (If)',
            time_condition: IS_TR ? 'Zaman / Takvim' : 'Schedule',
            set_var:        IS_TR ? 'Değişken Ata' : 'Set Variable',
            caller_id:      IS_TR ? 'Caller ID / CDR' : 'Caller ID / CDR',
            wait:           IS_TR ? 'Bekle / MOH' : 'Wait / MOH',
            language:       IS_TR ? 'Dil Değiştir' : 'Language',
            subflow:        IS_TR ? 'Alt Akış' : 'Subflow',
            transfer:       IS_TR ? 'Aktar' : 'Transfer',
            queue:          IS_TR ? 'Kuyruk' : 'Queue',
            ai_agent:       IS_TR ? 'AI Asistan' : 'AI Agent',
            voicemail:      IS_TR ? 'Sesli Mesaj' : 'Voicemail',
            hangup:         IS_TR ? 'Kapat' : 'Hangup',
        },
        blurb: {
            start:          IS_TR ? 'Çağrı bu noktadan akışa girer (caller, did, time hazır).' : 'Call enters here (caller, did, time variables ready).',
            announce:       IS_TR ? 'Kayıtlı ses dosyası çalar veya TTS okur.' : 'Plays a saved audio prompt or speaks text.',
            tts:            IS_TR ? 'Değişken ve konuşma filtreli ({{var|tl}}, {{var|il}}) metin okur.' : 'Speaks dynamic text with {{var|filter}} speech filters.',
            menu:           IS_TR ? 'Anons çalar ve tuşlamaya göre dallanır (tekrar + zaman aşımı).' : 'Plays prompt and routes by DTMF key with retries and timeout.',
            get_key:        IS_TR ? 'Çok haneli tuşlama (PIN, abone no) alıp değişkene yazar.' : 'Collects multi-digit DTMF code into a named variable.',
            directory:      IS_TR ? 'Arayan soyadı T9 tuşlayarak dahili bulur (Türkçe destekli).' : 'Dial-by-name T9 keypad search across active extensions.',
            api:            IS_TR ? 'HTTP isteği gönderir (şifreli Secret destekli) ve JSON alanlarını değişkene yazar.' : 'Calls an HTTP API (with encrypted Secrets) and maps JSON fields to variables.',
            db_query:       IS_TR ? 'AiPBX Kayıtlı Veritabanı Sorgusunu çalıştırır.' : 'Executes a configured AiPBX Read-Only Saved DB Query.',
            condition:      IS_TR ? 'Değişkeni 13 operatörle karşılaştırıp true/false dallanır.' : 'Branches true / false using 13 comparison operators.',
            time_condition: IS_TR ? 'Mevcut AiPBX Zaman Koşulu veya satır içi mesai/öğle/tatil takvimi.' : 'Evaluates an AiPBX Time Condition or inline open/lunch/closed/holiday schedule.',
            set_var:        IS_TR ? 'Şablon ve filtrelerle yeni değişken oluşturur veya günceller.' : 'Writes a variable using templates and speech filters.',
            caller_id:      IS_TR ? 'Arayan adını (CALLERID) ve CDR etiketini günceller.' : 'Updates Caller ID name (prefix/replace) and CDR userfield tag.',
            wait:           IS_TR ? '1–600 sn sessizlikte veya bekleme müziğiyle (MOH) bekler.' : 'Waits 1–600 seconds in silence or with Music-on-Hold.',
            language:       IS_TR ? 'Sonraki anonslar ve TTS için kanal dilini ayarlar.' : 'Sets channel language for subsequent prompts and TTS.',
            subflow:        IS_TR ? 'Başka bir yayınlanmış Görsel IVR akışını çağırıp geri döner.' : 'Executes another published Visual IVR flow and returns.',
            transfer:       IS_TR ? 'Dahili (meşgul kontrollü) veya herhangi bir AiPBX hedefine aktarır.' : 'Transfers to an extension (with busy pre-check) or any AiPBX destination.',
            queue:          IS_TR ? 'Öncelikli kuyruğa alır; timeout / full / no_agents dallanır.' : 'Enters a queue with priority and QUEUESTATUS overflow exits.',
            ai_agent:       IS_TR ? 'Çağrıyı yerleşik AiPBX AI Sesli Asistana devreder.' : 'Hands off the call to a built-in AiPBX AI Voice Agent.',
            voicemail:      IS_TR ? 'Çağrıyı dahili sesli mesaj kutusuna gönderir.' : 'Routes caller to an extension voicemail box.',
            hangup:         IS_TR ? 'Çağrıyı sonlandırır (Normal / Meşgul / Meşguliyet).' : 'Ends the call (Normal / Busy / Congestion).',
        },
    };

    const state = {
        flowId: 0,
        flowMeta: null,
        nodes: [],
        edges: [],
        variables: ['caller', 'did', 'time', 'lang'],
        versions: [],
        secrets: Array.isArray(CFG.secrets) ? CFG.secrets : [],
        publishedFlows: Array.isArray(CFG.pbx && CFG.pbx.published_flows) ? CFG.pbx.published_flows : [],
        dirty: false,
        listStale: false,
        needsFit: false,
        selectedNodeId: null,
        selectedEdgeId: null,
        viewport: { x: 40, y: 40, zoom: 1 },
        history: [],
        historyIdx: -1,
        // Interactive drag states
        draggingNode: null,
        panning: null,
        connecting: null,
        // Simulation playback state
        simSteps: [],
        simIdx: -1,
        simTimer: null,
    };

    // DOM refs
    const els = {
        emptyBanner:   document.getElementById('vivrNoFlowSelected'),
        workspace:     document.getElementById('vivrWorkspace'),
        nameInput:     document.getElementById('vivrFlowNameInput'),
        numInput:      document.getElementById('vivrIntNumInput'),
        pubBadge:      document.getElementById('vivrPubBadge'),
        dirtyBadge:    document.getElementById('vivrDirtyBadge'),
        verSelect:     document.getElementById('vivrVersionSelect'),
        valBar:        document.getElementById('vivrValidationBar'),
        palette:       document.getElementById('vivrPalette'),
        canvasWrap:    document.getElementById('vivrCanvasWrap'),
        viewport:      document.getElementById('vivrViewport'),
        edgesSvg:      document.getElementById('vivrEdgesSvg'),
        nodesLayer:    document.getElementById('vivrNodesLayer'),
        zoomLabel:     document.getElementById('vivrZoomLabel'),
        simDrawer:     document.getElementById('vivrSimDrawer'),
        simResults:    document.getElementById('vivrSimResults'),
        simSteps:      document.getElementById('vivrSimSteps'),
        simVars:       document.getElementById('vivrSimVars'),
        simCounter:    document.getElementById('vivrSimCounter'),
        toast:         document.getElementById('vivrToast'),
        newDialog:     document.getElementById('vivrNewFlowDialog'),
        newForm:       document.getElementById('vivrNewFlowForm'),
        nodeDialog:    document.getElementById('vivrNodeDialog'),
        nodeForm:      document.getElementById('vivrNodeForm'),
        nodeFields:    document.getElementById('vivrNodeFields'),
        nodeTitle:     document.getElementById('vivrNodeDialogTitle'),
        nodeSub:       document.getElementById('vivrNodeDialogSub'),
        secretDialog:  document.getElementById('vivrSecretDialog'),
        importDialog:  document.getElementById('vivrImportDialog'),
        importForm:    document.getElementById('vivrImportForm'),
        importText:    document.getElementById('vivrImportText'),
        importFile:    document.getElementById('vivrImportFile'),
    };

    let toastTimer = null;
    function showToast(msg, kind) {
        if (!els.toast) return;
        els.toast.textContent = msg;
        els.toast.className = 'vivr-toast' + (kind ? ' is-' + kind : '');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            els.toast.classList.add('is-hidden');
        }, 3800);
    }

    async function apiCall(action, data) {
        const body = Object.assign({ csrf_token: CFG.csrf, vivr_action: action }, data || {});
        const resp = await fetch(CFG.endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': CFG.csrf,
            },
            body: JSON.stringify(body),
            credentials: 'same-origin',
        });
        const json = await resp.json().catch(function () { return { success: false, error: 'HTTP ' + resp.status }; });
        if (!resp.ok && json.success !== false) {
            json.success = false;
            json.error = json.error || ('HTTP ' + resp.status);
        }
        return json;
    }

    function activateTab(tabKey) {
        const tabBtn = document.querySelector('.ui-tabs [data-tab="' + tabKey + '"]');
        if (tabBtn) {
            tabBtn.click();
            return;
        }
        document.querySelectorAll('[data-tab-pane]').forEach(function (p) {
            p.style.display = p.getAttribute('data-tab-pane') === tabKey ? '' : 'none';
        });
    }

    // Native <dialog> light-dismiss fallback for browsers without closedby="any" (modern-web-guidance)
    function initDialogs() {
        document.querySelectorAll('dialog.vivr-dialog').forEach(function (dlg) {
            dlg.addEventListener('close', function () {
                dlg.returnValue = '';
            });
            dlg.querySelectorAll('.vivr-dialog-close').forEach(function (btn) {
                btn.addEventListener('click', function () { dlg.close(); });
            });
            if (!('closedBy' in HTMLDialogElement.prototype)) {
                let pressedOutside = false;
                const isOutside = function (e) {
                    const r = dlg.getBoundingClientRect();
                    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
                };
                dlg.addEventListener('pointerdown', function (e) { pressedOutside = isOutside(e); });
                dlg.addEventListener('pointerup', function (e) { if (pressedOutside && isOutside(e)) dlg.close(); });
            }
        });
    }

    function exitsForNode(type, data) {
        data = data || {};
        switch (type) {
            case 'start':
            case 'announce':
            case 'tts':
            case 'set_var':
            case 'caller_id':
            case 'wait':
            case 'language':
                return ['next'];
            case 'get_key':
                return ['next', 'timeout'];
            case 'directory':
                return ['found', 'not_found'];
            case 'subflow':
                return ['return'];
            case 'menu': {
                const digits = Array.isArray(data.digits) && data.digits.length ? data.digits.map(String) : ['1', '2', '3'];
                return digits.concat(['timeout', 'invalid']);
            }
            case 'api':
                return ['success', 'error'];
            case 'db_query':
                return ['found', 'not_found', 'error'];
            case 'condition':
                return ['true', 'false'];
            case 'time_condition':
                return (data.mode || 'pbx') === 'inline' ? ['open', 'lunch', 'closed', 'holiday'] : ['match', 'nomatch'];
            case 'transfer':
                return (data.destType || 'extension') === 'extension' ? ['noanswer', 'busy', 'chanunavail'] : [];
            case 'queue':
                return ['timeout', 'full', 'no_agents'];
            case 'ai_agent':
            case 'voicemail':
            case 'hangup':
                return [];
            default:
                return ['next'];
        }
    }

    function defaultDataForType(type) {
        const lang = CFG.defaultLang || 'tr';
        switch (type) {
            case 'announce': return { label: L.node.announce, promptMode: 'sound', soundFile: '', text: '', language: lang, voice: '' };
            case 'tts':      return { label: L.node.tts, text: IS_TR ? 'Merhaba, aradığınız için teşekkürler.' : 'Hello, thank you for calling.', language: lang, voice: '' };
            case 'menu':     return { label: L.node.menu, promptMode: 'tts', soundFile: '', text: IS_TR ? '1 veya 2 tuşlayınız.' : 'Press 1 or 2.', language: lang, digits: ['1', '2'], maxDigits: 1, timeoutSec: 10, retries: 2 };
            case 'get_key':  return { label: L.node.get_key, name: 'pin', promptMode: 'tts', soundFile: '', text: IS_TR ? 'Kodunuzu tuşlayınız.' : 'Please enter your code.', language: lang, minDigits: 1, maxDigits: 4, timeoutSec: 10 };
            case 'directory':return { label: L.node.directory, soundFile: '', text: IS_TR ? 'Aramak istediğiniz kişinin soyadını tuşlayınız.' : 'Enter the surname on your keypad.', maxDigits: 8, timeoutSec: 10 };
            case 'api':      return { label: L.node.api, method: 'GET', url: '', authType: 'none', secretId: '', authHeader: 'X-Api-Key', headers: {}, body: '', timeoutMs: CFG.defaultTimeout || 3000, retry: 0, mappings: [{ path: '$.data', var: 'result' }] };
            case 'db_query': return { label: L.node.db_query, savedQueryId: '' };
            case 'condition':return { label: L.node.condition, variable: 'caller', op: '=', value: '' };
            case 'time_condition': return { label: L.node.time_condition, mode: 'pbx', timeConditionId: '', days: ['1', '2', '3', '4', '5'], openStart: '09:00', openEnd: '18:00', lunchStart: '', lunchEnd: '', holidays: '' };
            case 'set_var':  return { label: L.node.set_var, name: 'my_var', value: '' };
            case 'caller_id':return { label: L.node.caller_id, mode: 'prefix', nameTemplate: 'VIP', cdrTag: '' };
            case 'wait':     return { label: L.node.wait, seconds: 5, moh: '' };
            case 'language': return { label: L.node.language, language: lang };
            case 'subflow':  return { label: L.node.subflow, flowId: '' };
            case 'transfer': return { label: L.node.transfer, destType: 'extension', destId: '', timeout: 30 };
            case 'queue':    return { label: L.node.queue, queueName: '', timeout: 120, priority: '0' };
            case 'ai_agent': return { label: L.node.ai_agent, appId: '' };
            case 'voicemail':return { label: L.node.voicemail, extension: '' };
            case 'hangup':   return { label: L.node.hangup, cause: 'normal' };
            default:         return { label: L.node[type] || type };
        }
    }

    function summarizeNode(n) {
        const d = n.data || {};
        switch (n.type) {
            case 'start':     return 'caller · did · time · lang';
            case 'announce':  return (d.promptMode === 'sound' && d.soundFile) ? d.soundFile : (d.text || '—');
            case 'tts':       return d.text || '—';
            case 'menu':      return (d.digits ? d.digits.join(', ') : '1, 2') + ' · ' + (d.text || d.soundFile || '');
            case 'get_key':   return '$' + (d.name || 'pin') + ' (' + (d.minDigits ?? 1) + '–' + (d.maxDigits ?? 4) + ')';
            case 'directory': return 'T9 (' + (d.maxDigits || 8) + ' max)';
            case 'api':       return (d.method || 'GET') + ' ' + (d.url || 'https://...');
            case 'db_query':  return d.savedQueryId ? ('Query #' + d.savedQueryId) : '—';
            case 'condition': return (d.variable || 'var') + ' ' + (d.op || '=') + ' ' + (d.value || '');
            case 'time_condition': return (d.mode === 'inline') ? ((d.openStart || '09:00') + '–' + (d.openEnd || '18:00')) : ('TC #' + (d.timeConditionId || '?'));
            case 'set_var':   return '$' + (d.name || 'var') + ' = ' + (d.value || '');
            case 'caller_id': return (d.mode === 'prefix' ? '+ ' : '= ') + (d.nameTemplate || d.cdrTag || '—');
            case 'wait':      return (d.seconds || 5) + 's' + (d.moh ? (' · ' + d.moh) : '');
            case 'language':  return (d.language || 'tr').toUpperCase();
            case 'subflow':   return d.flowId ? ('Flow #' + d.flowId) : '—';
            case 'transfer':  return (d.destType || 'extension') + ':' + (d.destId || '?');
            case 'queue':     return (d.queueName || '—') + (d.priority && d.priority !== '0' ? (' · prio ' + d.priority) : '');
            case 'ai_agent':  return d.appId ? ('Agent #' + d.appId) : '—';
            case 'voicemail': return d.extension ? ('VM ' + d.extension) : '—';
            case 'hangup':    return d.cause || 'normal';
            default:          return '';
        }
    }

    function pushHistory() {
        const snap = JSON.stringify({ nodes: state.nodes, edges: state.edges });
        if (state.historyIdx >= 0 && state.history[state.historyIdx] === snap) return;
        state.history = state.history.slice(0, state.historyIdx + 1);
        state.history.push(snap);
        if (state.history.length > 40) state.history.shift();
        state.historyIdx = state.history.length - 1;
    }

    function setDirty(flag) {
        state.dirty = flag;
        if (els.dirtyBadge) els.dirtyBadge.classList.toggle('is-hidden', !flag);
    }

    function currentFlowJson() {
        return { nodes: state.nodes, edges: state.edges, variables: state.variables };
    }

    // Build Left Palette
    function buildPalette() {
        if (!els.palette) return;
        els.palette.replaceChildren();
        const groups = {
            speech:  ['announce', 'tts'],
            input:   ['menu', 'get_key', 'directory'],
            data:    ['api', 'db_query'],
            logic:   ['condition', 'time_condition', 'set_var', 'caller_id'],
            control: ['wait', 'language', 'subflow'],
            routing: ['transfer', 'queue', 'ai_agent', 'voicemail', 'hangup'],
        };
        const cat = CFG.catalog || {};
        Object.keys(groups).forEach(function (gk) {
            const sec = document.createElement('div');
            const title = document.createElement('div');
            title.className = 'vivr-pal-group-title';
            title.textContent = L.cat[gk] || gk;
            sec.appendChild(title);

            const grid = document.createElement('div');
            grid.className = 'vivr-pal-grid';
            groups[gk].forEach(function (type) {
                const meta = cat[type] || { color: '#64748b', icon: 'fa-cube' };
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'vivr-pal-chip';
                btn.style.setProperty('--vivr-accent', meta.color);
                btn.draggable = true;

                const icon = document.createElement('i');
                icon.className = 'fas ' + meta.icon;
                icon.setAttribute('aria-hidden', 'true');
                const span = document.createElement('span');
                span.textContent = L.node[type] || type;
                btn.appendChild(icon);
                btn.appendChild(span);

                btn.addEventListener('click', function () { addNode(type); });
                btn.addEventListener('dragstart', function (e) {
                    e.dataTransfer.setData('text/plain', type);
                });
                grid.appendChild(btn);
            });
            sec.appendChild(grid);
            els.palette.appendChild(sec);
        });
    }

    function nextNodePosition() {
        const z = state.viewport.zoom || 1;
        const baseX = Math.round((80 - state.viewport.x) / z / SNAP) * SNAP;
        const baseY = Math.round((60 - state.viewport.y) / z / SNAP) * SNAP;
        for (let i = 0; i < 16; i++) {
            const x = baseX + (i % 4) * 48;
            const y = baseY + Math.floor(i / 4) * 48;
            const clash = state.nodes.some(function (n) {
                return Math.abs(n.position.x - x) < 36 && Math.abs(n.position.y - y) < 36;
            });
            if (!clash) return { x: x, y: y };
        }
        return { x: baseX + 40, y: baseY + 40 };
    }

    function addNode(type, pos) {
        if (!state.flowId) {
            showToast(IS_TR ? 'Önce bir akış açın veya oluşturun.' : 'Open or create a flow first.', 'warn');
            return;
        }
        const id = type + '_' + Math.random().toString(36).slice(2, 7);
        const p = pos || nextNodePosition();
        const node = {
            id: id,
            type: type,
            position: { x: Math.round(p.x / SNAP) * SNAP, y: Math.round(p.y / SNAP) * SNAP },
            data: defaultDataForType(type),
        };
        state.nodes.push(node);
        state.selectedNodeId = id;
        state.selectedEdgeId = null;
        pushHistory();
        setDirty(true);
        renderCanvas();
        openNodeSettings(id);
    }

    function deleteNode(nodeId) {
        const n = state.nodes.find(function (x) { return x.id === nodeId; });
        if (!n || n.type === 'start') return;
        state.nodes = state.nodes.filter(function (x) { return x.id !== nodeId; });
        state.edges = state.edges.filter(function (e) { return e.source !== nodeId && e.target !== nodeId; });
        if (state.selectedNodeId === nodeId) state.selectedNodeId = null;
        pushHistory();
        setDirty(true);
        renderCanvas();
    }

    function duplicateNode(nodeId) {
        const n = state.nodes.find(function (x) { return x.id === nodeId; });
        if (!n || n.type === 'start') return;
        const copy = {
            id: n.type + '_' + Math.random().toString(36).slice(2, 7),
            type: n.type,
            position: { x: n.position.x + 32, y: n.position.y + 32 },
            data: JSON.parse(JSON.stringify(n.data || {})),
        };
        state.nodes.push(copy);
        state.selectedNodeId = copy.id;
        pushHistory();
        setDirty(true);
        renderCanvas();
    }

    function deleteEdge(edgeId) {
        state.edges = state.edges.filter(function (e) { return e.id !== edgeId; });
        if (state.selectedEdgeId === edgeId) state.selectedEdgeId = null;
        pushHistory();
        setDirty(true);
        renderEdges();
    }

    // Viewport Transform
    function applyViewport() {
        if (!els.viewport) return;
        els.viewport.style.transform = 'translate(' + state.viewport.x + 'px, ' + state.viewport.y + 'px) scale(' + state.viewport.zoom + ')';
        if (els.zoomLabel) els.zoomLabel.textContent = Math.round(state.viewport.zoom * 100) + '%';
    }

    function fitToView() {
        if (!els.canvasWrap || state.nodes.length === 0) return;
        const rect = els.canvasWrap.getBoundingClientRect();
        if (rect.width < 50 || rect.height < 50) return;
        let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
        state.nodes.forEach(function (n) {
            minX = Math.min(minX, n.position.x);
            minY = Math.min(minY, n.position.y);
            maxX = Math.max(maxX, n.position.x + NODE_WIDTH);
            maxY = Math.max(maxY, n.position.y + 150);
        });
        const pad = 60;
        const w = Math.max(200, maxX - minX + pad * 2);
        const h = Math.max(150, maxY - minY + pad * 2);
        const zoom = Math.min(1.15, Math.max(0.35, Math.min(rect.width / w, rect.height / h)));
        state.viewport.zoom = zoom;
        state.viewport.x = Math.round((rect.width - (maxX - minX) * zoom) / 2 - minX * zoom);
        state.viewport.y = Math.round((rect.height - (maxY - minY) * zoom) / 2 - minY * zoom);
        applyViewport();
    }

    // Auto-layout (BFS layers from start)
    function autoLayout() {
        const start = state.nodes.find(function (n) { return n.type === 'start'; }) || state.nodes[0];
        if (!start) return;
        const depth = {};
        const q = [start.id];
        depth[start.id] = 0;
        while (q.length) {
            const u = q.shift();
            state.edges.forEach(function (e) {
                if (e.source === u && depth[e.target] === undefined) {
                    depth[e.target] = depth[u] + 1;
                    q.push(e.target);
                }
            });
        }
        let maxD = 0;
        Object.keys(depth).forEach(function (k) { if (depth[k] > maxD) maxD = depth[k]; });
        state.nodes.forEach(function (n) {
            if (depth[n.id] === undefined) depth[n.id] = maxD + 1;
        });
        const cols = {};
        state.nodes.forEach(function (n) {
            const d = depth[n.id];
            if (!cols[d]) cols[d] = [];
            cols[d].push(n);
        });
        Object.keys(cols).forEach(function (dKey) {
            const d = Number(dKey);
            cols[dKey].forEach(function (n, idx) {
                n.position.x = 64 + d * 288;
                n.position.y = 48 + idx * 176;
            });
        });
        pushHistory();
        setDirty(true);
        renderCanvas();
        fitToView();
    }

    // Render Nodes + Edges
    function portClass(handle) {
        if (['success', 'found', 'true', 'open', 'match', 'next', 'return'].includes(handle)) return 'is-ok';
        if (['error', 'not_found', 'false', 'closed', 'nomatch', 'busy', 'chanunavail', 'full', 'no_agents'].includes(handle)) return 'is-err';
        if (['timeout', 'invalid', 'lunch', 'holiday', 'noanswer'].includes(handle)) return 'is-warn';
        return '';
    }

    function simNodeState(nodeId) {
        if (state.simIdx < 0 || !state.simSteps.length) return '';
        const cur = state.simSteps[state.simIdx];
        if (cur && cur.nodeId === nodeId) return 'is-sim-current';
        for (let i = 0; i < state.simIdx; i++) {
            if (state.simSteps[i].nodeId === nodeId) return 'is-sim-done';
        }
        return '';
    }

    function simEdgeState(edgeId) {
        if (state.simIdx < 0 || !state.simSteps.length) return '';
        const cur = state.simSteps[state.simIdx];
        if (cur && cur.edgeId === edgeId) return 'is-sim-active';
        for (let i = 0; i < state.simIdx; i++) {
            if (state.simSteps[i].edgeId === edgeId) return 'is-sim-done';
        }
        return '';
    }

    function renderCanvas() {
        renderNodes();
        renderEdges();
        applyViewport();
    }

    function renderNodes() {
        if (!els.nodesLayer) return;
        els.nodesLayer.replaceChildren();
        const cat = CFG.catalog || {};

        state.nodes.forEach(function (n) {
            const meta = cat[n.type] || { color: '#64748b', icon: 'fa-cube', shape: 'rect' };
            const card = document.createElement('div');
            card.className = 'vivr-node shape-' + (meta.shape || 'rect');
            if (state.selectedNodeId === n.id) card.classList.add('is-selected');
            const simCls = simNodeState(n.id);
            if (simCls) card.classList.add(simCls);
            card.dataset.nodeId = n.id;
            card.style.left = n.position.x + 'px';
            card.style.top = n.position.y + 'px';
            card.style.setProperty('--vivr-accent', meta.color);

            if (n.type !== 'start') {
                const inPort = document.createElement('div');
                inPort.className = 'vivr-node-in-port';
                card.appendChild(inPort);
            }

            const head = document.createElement('div');
            head.className = 'vivr-node-head';

            const titleWrap = document.createElement('div');
            titleWrap.className = 'vivr-node-title-wrap';
            const ico = document.createElement('i');
            ico.className = 'fas ' + meta.icon + ' vivr-node-icon';
            ico.setAttribute('aria-hidden', 'true');
            const ttl = document.createElement('div');
            ttl.className = 'vivr-node-title';
            ttl.textContent = (n.data && n.data.label) || L.node[n.type] || n.type;
            titleWrap.appendChild(ico);
            titleWrap.appendChild(ttl);
            head.appendChild(titleWrap);

            const acts = document.createElement('div');
            acts.className = 'vivr-node-actions';
            if (n.type !== 'start') {
                const editBtn = document.createElement('button');
                editBtn.type = 'button';
                editBtn.className = 'vivr-node-btn';
                editBtn.setAttribute('data-tip', IS_TR ? 'Ayarlar' : 'Settings');
                editBtn.setAttribute('aria-label', IS_TR ? 'Ayarlar' : 'Settings');
                editBtn.innerHTML = '<i class="fas fa-pen" aria-hidden="true"></i>';
                editBtn.addEventListener('click', function (e) { e.stopPropagation(); openNodeSettings(n.id); });
                acts.appendChild(editBtn);

                const dupBtn = document.createElement('button');
                dupBtn.type = 'button';
                dupBtn.className = 'vivr-node-btn';
                dupBtn.setAttribute('data-tip', IS_TR ? 'Kopyala' : 'Duplicate');
                dupBtn.setAttribute('aria-label', IS_TR ? 'Kopyala' : 'Duplicate');
                dupBtn.innerHTML = '<i class="fas fa-copy" aria-hidden="true"></i>';
                dupBtn.addEventListener('click', function (e) { e.stopPropagation(); duplicateNode(n.id); });
                acts.appendChild(dupBtn);

                const delBtn = document.createElement('button');
                delBtn.type = 'button';
                delBtn.className = 'vivr-node-btn is-danger';
                delBtn.setAttribute('data-tip', IS_TR ? 'Sil' : 'Delete');
                delBtn.setAttribute('aria-label', IS_TR ? 'Sil' : 'Delete');
                delBtn.innerHTML = '<i class="fas fa-trash" aria-hidden="true"></i>';
                delBtn.addEventListener('click', function (e) { e.stopPropagation(); deleteNode(n.id); });
                acts.appendChild(delBtn);
            }
            head.appendChild(acts);
            card.appendChild(head);

            const sum = document.createElement('div');
            sum.className = 'vivr-node-summary';
            sum.textContent = summarizeNode(n);
            card.appendChild(sum);

            const exits = exitsForNode(n.type, n.data);
            if (exits.length) {
                const ports = document.createElement('div');
                ports.className = 'vivr-node-ports';
                exits.forEach(function (handle) {
                    const row = document.createElement('div');
                    row.className = 'vivr-port-row';
                    const lbl = document.createElement('span');
                    lbl.className = 'vivr-port-label ' + portClass(handle);
                    lbl.textContent = handle;
                    const dot = document.createElement('div');
                    dot.className = 'vivr-port-dot';
                    dot.dataset.nodeId = n.id;
                    dot.dataset.handle = handle;
                    dot.setAttribute('data-tip', (IS_TR ? 'Bağla: ' : 'Connect: ') + handle);
                    dot.addEventListener('pointerdown', function (e) {
                        e.stopPropagation();
                        startConnect(n.id, handle, e);
                    });
                    row.appendChild(lbl);
                    row.appendChild(dot);
                    ports.appendChild(row);
                });
                card.appendChild(ports);
            }

            card.addEventListener('pointerdown', function (e) {
                if (e.target.closest('button') || e.target.closest('.vivr-port-dot')) return;
                e.stopPropagation();
                state.selectedNodeId = n.id;
                state.selectedEdgeId = null;
                state.draggingNode = {
                    id: n.id,
                    startX: e.clientX,
                    startY: e.clientY,
                    origX: n.position.x,
                    origY: n.position.y,
                    moved: false,
                };
                document.querySelectorAll('.vivr-node.is-selected').forEach(function (el) { el.classList.remove('is-selected'); });
                card.classList.add('is-selected');
                renderEdges();
            });

            card.addEventListener('dblclick', function (e) {
                e.stopPropagation();
                if (n.type !== 'start') openNodeSettings(n.id);
            });

            els.nodesLayer.appendChild(card);
        });
    }

    function getPortCoords(nodeId, handle) {
        const node = state.nodes.find(function (x) { return x.id === nodeId; });
        if (!node) return { x: 0, y: 0 };
        const card = els.nodesLayer ? els.nodesLayer.querySelector('.vivr-node[data-node-id="' + CSS.escape(nodeId) + '"]') : null;
        if (handle === '__in__') {
            return { x: node.position.x, y: node.position.y + 32 };
        }
        if (card && card.offsetParent !== null) {
            const dot = card.querySelector('.vivr-port-dot[data-handle="' + CSS.escape(handle) + '"]');
            if (dot && dot.offsetParent !== null) {
                let top = 0;
                let el = dot;
                while (el && el !== card) {
                    top += el.offsetTop;
                    el = el.offsetParent;
                }
                if (top > 0) {
                    return { x: node.position.x + NODE_WIDTH, y: node.position.y + top + 6 };
                }
            }
        }
        const exits = exitsForNode(node.type, node.data);
        const idx = Math.max(0, exits.indexOf(handle));
        return { x: node.position.x + NODE_WIDTH, y: node.position.y + 78 + idx * 24 };
    }

    function bezierPath(x1, y1, x2, y2) {
        const dx = Math.max(60, Math.abs(x2 - x1) * 0.5);
        return 'M ' + x1 + ' ' + y1 + ' C ' + (x1 + dx) + ' ' + y1 + ', ' + (x2 - dx) + ' ' + y2 + ', ' + x2 + ' ' + y2;
    }

    function renderEdges() {
        if (!els.edgesSvg) return;
        const OFF = 4000;
        els.edgesSvg.replaceChildren();

        // Arrowhead marker defs
        const defs = document.createElementNS(SVG_NS, 'defs');
        const marker = document.createElementNS(SVG_NS, 'marker');
        marker.setAttribute('id', 'vivr-arrow');
        marker.setAttribute('viewBox', '0 0 10 10');
        marker.setAttribute('refX', '9');
        marker.setAttribute('refY', '5');
        marker.setAttribute('markerWidth', '7');
        marker.setAttribute('markerHeight', '7');
        marker.setAttribute('orient', 'auto-start-reverse');
        const poly = document.createElementNS(SVG_NS, 'path');
        poly.setAttribute('d', 'M 0 1 L 10 5 L 0 9 z');
        poly.setAttribute('fill', 'currentColor');
        marker.appendChild(poly);
        defs.appendChild(marker);
        els.edgesSvg.appendChild(defs);

        state.edges.forEach(function (edge) {
            const p1 = getPortCoords(edge.source, edge.sourceHandle || 'next');
            const p2 = getPortCoords(edge.target, '__in__');
            const x1 = p1.x + OFF, y1 = p1.y + OFF;
            const x2 = p2.x + OFF, y2 = p2.y + OFF;

            const path = document.createElementNS(SVG_NS, 'path');
            let cls = 'vivr-edge-path';
            if (state.selectedEdgeId === edge.id) cls += ' is-selected';
            const simCls = simEdgeState(edge.id);
            if (simCls) cls += ' ' + simCls;
            path.setAttribute('class', cls);
            path.setAttribute('d', bezierPath(x1, y1, x2, y2));
            path.setAttribute('marker-end', 'url(#vivr-arrow)');
            path.addEventListener('click', function (e) {
                e.stopPropagation();
                state.selectedEdgeId = edge.id;
                state.selectedNodeId = null;
                renderCanvas();
            });
            els.edgesSvg.appendChild(path);

            // Midpoint label + delete button when selected
            const mx = (x1 + x2) / 2;
            const my = (y1 + y2) / 2;
            const lblText = edge.sourceHandle || 'next';
            const grp = document.createElementNS(SVG_NS, 'g');
            grp.setAttribute('class', 'vivr-edge-label-group' + (state.selectedEdgeId === edge.id ? ' is-selected' : ''));
            const w = Math.max(30, lblText.length * 6.5 + 12);
            const rect = document.createElementNS(SVG_NS, 'rect');
            rect.setAttribute('class', 'vivr-edge-label-bg');
            rect.setAttribute('x', String(mx - w / 2));
            rect.setAttribute('y', String(my - 9));
            rect.setAttribute('width', String(w));
            rect.setAttribute('height', '18');
            rect.setAttribute('rx', '5');
            const txt = document.createElementNS(SVG_NS, 'text');
            txt.setAttribute('class', 'vivr-edge-label-text');
            txt.setAttribute('x', String(mx));
            txt.setAttribute('y', String(my + 3.5));
            txt.setAttribute('text-anchor', 'middle');
            txt.textContent = lblText;
            grp.appendChild(rect);
            grp.appendChild(txt);
            grp.addEventListener('click', function (e) {
                e.stopPropagation();
                state.selectedEdgeId = edge.id;
                state.selectedNodeId = null;
                renderCanvas();
            });

            if (state.selectedEdgeId === edge.id) {
                const delC = document.createElementNS(SVG_NS, 'circle');
                delC.setAttribute('class', 'vivr-edge-del-bg');
                delC.setAttribute('cx', String(mx + w / 2 + 10));
                delC.setAttribute('cy', String(my));
                delC.setAttribute('r', '9');
                const delT = document.createElementNS(SVG_NS, 'text');
                delT.setAttribute('class', 'vivr-edge-del-text');
                delT.setAttribute('x', String(mx + w / 2 + 10));
                delT.setAttribute('y', String(my + 3.5));
                delT.setAttribute('text-anchor', 'middle');
                delT.textContent = '×';
                const delG = document.createElementNS(SVG_NS, 'g');
                delG.appendChild(delC);
                delG.appendChild(delT);
                delG.addEventListener('click', function (e) {
                    e.stopPropagation();
                    deleteEdge(edge.id);
                });
                grp.appendChild(delG);
            }
            els.edgesSvg.appendChild(grp);
        });

        if (state.connecting) {
            const c = state.connecting;
            const prev = document.createElementNS(SVG_NS, 'path');
            prev.setAttribute('class', 'vivr-edge-preview');
            prev.setAttribute('d', bezierPath(c.x1 + OFF, c.y1 + OFF, c.x2 + OFF, c.y2 + OFF));
            els.edgesSvg.appendChild(prev);
        }
    }

    function screenToFlow(clientX, clientY) {
        const r = els.canvasWrap.getBoundingClientRect();
        return {
            x: (clientX - r.left - state.viewport.x) / state.viewport.zoom,
            y: (clientY - r.top - state.viewport.y) / state.viewport.zoom,
        };
    }

    function startConnect(sourceId, handle, e) {
        const p1 = getPortCoords(sourceId, handle);
        const cur = screenToFlow(e.clientX, e.clientY);
        state.connecting = { source: sourceId, handle: handle, x1: p1.x, y1: p1.y, x2: cur.x, y2: cur.y };
        renderEdges();
    }

    function initCanvasInteractions() {
        if (!els.canvasWrap) return;

        // Drop from palette
        els.canvasWrap.addEventListener('dragover', function (e) { e.preventDefault(); });
        els.canvasWrap.addEventListener('drop', function (e) {
            e.preventDefault();
            const type = e.dataTransfer.getData('text/plain');
            if (type && CFG.catalog && CFG.catalog[type]) {
                addNode(type, screenToFlow(e.clientX, e.clientY));
            }
        });

        // Pan canvas
        els.canvasWrap.addEventListener('pointerdown', function (e) {
            if (e.target.closest('.vivr-node') || e.target.closest('.vivr-zoom-hud') || e.target.closest('.vivr-edge-label-group')) return;
            state.selectedNodeId = null;
            state.selectedEdgeId = null;
            state.panning = { startX: e.clientX, startY: e.clientY, origX: state.viewport.x, origY: state.viewport.y };
            els.canvasWrap.classList.add('is-panning');
            renderCanvas();
        });

        const onPointerMove = function (e) {
            if (state.draggingNode) {
                const d = state.draggingNode;
                const node = state.nodes.find(function (x) { return x.id === d.id; });
                if (node) {
                    const dx = (e.clientX - d.startX) / state.viewport.zoom;
                    const dy = (e.clientY - d.startY) / state.viewport.zoom;
                    node.position.x = Math.round((d.origX + dx) / SNAP) * SNAP;
                    node.position.y = Math.round((d.origY + dy) / SNAP) * SNAP;
                    d.moved = true;
                    const card = els.nodesLayer.querySelector('.vivr-node[data-node-id="' + CSS.escape(d.id) + '"]');
                    if (card) {
                        card.style.left = node.position.x + 'px';
                        card.style.top = node.position.y + 'px';
                    }
                    renderEdges();
                }
            } else if (state.panning) {
                state.viewport.x = state.panning.origX + (e.clientX - state.panning.startX);
                state.viewport.y = state.panning.origY + (e.clientY - state.panning.startY);
                applyViewport();
            } else if (state.connecting) {
                const pt = screenToFlow(e.clientX, e.clientY);
                state.connecting.x2 = pt.x;
                state.connecting.y2 = pt.y;
                document.querySelectorAll('.vivr-node.is-connect-target').forEach(function (el) { el.classList.remove('is-connect-target'); });
                const over = document.elementFromPoint(e.clientX, e.clientY);
                const targetCard = over && over.closest('.vivr-node');
                if (targetCard && targetCard.dataset.nodeId !== state.connecting.source && targetCard.dataset.nodeId !== 'start') {
                    targetCard.classList.add('is-connect-target');
                }
                renderEdges();
            }
        };
        window.addEventListener('pointermove', onPointerMove);

        const onPointerUp = function (e) {
            if (state.draggingNode) {
                if (state.draggingNode.moved) {
                    pushHistory();
                    setDirty(true);
                }
                state.draggingNode = null;
            }
            if (state.panning) {
                state.panning = null;
                els.canvasWrap.classList.remove('is-panning');
            }
            if (state.connecting) {
                const conn = state.connecting;
                state.connecting = null;
                document.querySelectorAll('.vivr-node.is-connect-target').forEach(function (el) { el.classList.remove('is-connect-target'); });
                const over = document.elementFromPoint(e.clientX, e.clientY);
                const targetCard = over && over.closest('.vivr-node');
                if (targetCard && targetCard.dataset.nodeId && targetCard.dataset.nodeId !== conn.source) {
                    const targetNode = state.nodes.find(function (x) { return x.id === targetCard.dataset.nodeId; });
                    if (targetNode && targetNode.type !== 'start') {
                        // Replace any existing edge from the same (source, sourceHandle)
                        state.edges = state.edges.filter(function (ed) {
                            return !(ed.source === conn.source && (ed.sourceHandle || 'next') === conn.handle);
                        });
                        state.edges.push({
                            id: 'e_' + conn.source + '_' + conn.handle + '_' + targetNode.id + '_' + Date.now().toString(36),
                            source: conn.source,
                            target: targetNode.id,
                            sourceHandle: conn.handle,
                            label: conn.handle,
                        });
                        pushHistory();
                        setDirty(true);
                    }
                }
                renderEdges();
            }
        };
        window.addEventListener('pointerup', onPointerUp);

        // Mouse-wheel zoom centered at cursor
        els.canvasWrap.addEventListener('wheel', function (e) {
            e.preventDefault();
            const r = els.canvasWrap.getBoundingClientRect();
            const mx = e.clientX - r.left;
            const my = e.clientY - r.top;
            const oldZoom = state.viewport.zoom;
            const factor = e.deltaY < 0 ? 1.1 : 0.9;
            const newZoom = Math.min(2.0, Math.max(0.3, oldZoom * factor));
            state.viewport.x = mx - (mx - state.viewport.x) * (newZoom / oldZoom);
            state.viewport.y = my - (my - state.viewport.y) * (newZoom / oldZoom);
            state.viewport.zoom = newZoom;
            applyViewport();
        }, { passive: false });

        // Keyboard shortcuts: Delete edge/node, Ctrl+Z / Ctrl+Y, Ctrl+S
        const onKeyDown = function (e) {
            if (!state.flowId || document.querySelector('dialog[open]')) return;
            const designerPane = document.getElementById('vivr-designer');
            if (designerPane && designerPane.hidden) return;
            const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
            if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
                e.preventDefault();
                doUndo();
            } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y') {
                e.preventDefault();
                doRedo();
            } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                saveDraft();
            } else if (e.key === 'Delete' || e.key === 'Backspace') {
                if (state.selectedEdgeId) {
                    e.preventDefault();
                    deleteEdge(state.selectedEdgeId);
                } else if (state.selectedNodeId) {
                    e.preventDefault();
                    deleteNode(state.selectedNodeId);
                }
            }
        };
        document.addEventListener('keydown', onKeyDown);

        function spaReload(url) {
            const link = document.createElement('a');
            link.href = url;
            link.hidden = true;
            document.body.appendChild(link);
            link.click();
            link.remove();
        }

        const tabBar = document.querySelector('[data-plugin-tab-bar] .ui-tabs');
        const onTabChange = function (ev) {
            if (ev.detail === 'vivr-designer' && state.flowId) {
                requestAnimationFrame(function () {
                    renderEdges();
                    if (state.needsFit) {
                        state.needsFit = false;
                        fitToView();
                    }
                });
            } else if (ev.detail === 'vivr-flows' && state.listStale) {
                state.listStale = false;
                spaReload(CFG.endpoint + '#vivr-flows');
            }
        };
        if (tabBar) tabBar.addEventListener('tabchange', onTabChange);

        if (typeof window.registerSpaCleanup === 'function') {
            window.registerSpaCleanup(function () {
                clearInterval(state.simTimer);
                clearTimeout(toastTimer);
                document.querySelectorAll('dialog.vivr-dialog[open]').forEach(function (dlg) {
                    try { dlg.close(); } catch (_) {}
                });
                window.removeEventListener('pointermove', onPointerMove);
                window.removeEventListener('pointerup', onPointerUp);
                document.removeEventListener('keydown', onKeyDown);
                if (tabBar) tabBar.removeEventListener('tabchange', onTabChange);
            });
        }
    }

    function doUndo() {
        if (state.historyIdx <= 0) return;
        state.historyIdx--;
        const snap = JSON.parse(state.history[state.historyIdx]);
        state.nodes = snap.nodes;
        state.edges = snap.edges;
        setDirty(true);
        renderCanvas();
    }

    function doRedo() {
        if (state.historyIdx >= state.history.length - 1) return;
        state.historyIdx++;
        const snap = JSON.parse(state.history[state.historyIdx]);
        state.nodes = snap.nodes;
        state.edges = snap.edges;
        setDirty(true);
        renderCanvas();
    }

    // Node Settings Modal Builder (supports all 20 node types!)
    let editingNodeId = null;

    function fieldGroup(labelText, inputEl, hintText) {
        const g = document.createElement('div');
        g.className = 'form-group';
        const lbl = document.createElement('label');
        lbl.className = 'form-label';
        lbl.textContent = labelText;
        if (hintText) {
            const hb = document.createElement('button');
            hb.type = 'button';
            hb.className = 'ui-hint-icon';
            hb.setAttribute('data-tip', hintText);
            hb.setAttribute('aria-label', hintText);
            hb.innerHTML = '<i class="fas fa-info-circle" aria-hidden="true"></i>';
            lbl.appendChild(document.createTextNode(' '));
            lbl.appendChild(hb);
        }
        g.appendChild(lbl);
        g.appendChild(inputEl);
        return g;
    }

    function mkInput(name, value, type, placeholder, extraClass) {
        const el = document.createElement('input');
        el.type = type || 'text';
        el.name = name;
        el.className = 'form-control' + (extraClass ? ' ' + extraClass : '');
        el.value = value !== undefined && value !== null ? String(value) : '';
        if (placeholder) el.placeholder = placeholder;
        return el;
    }

    function mkTextarea(name, value, rows, placeholder, extraClass) {
        const el = document.createElement('textarea');
        el.name = name;
        el.className = 'form-control' + (extraClass ? ' ' + extraClass : '');
        el.rows = rows || 3;
        el.value = value !== undefined && value !== null ? String(value) : '';
        if (placeholder) el.placeholder = placeholder;
        return el;
    }

    function mkSelect(name, options, selected) {
        const el = document.createElement('select');
        el.name = name;
        el.className = 'form-control';
        options.forEach(function (opt) {
            const o = document.createElement('option');
            o.value = String(opt.value);
            o.textContent = String(opt.label);
            if (String(opt.value) === String(selected !== undefined && selected !== null ? selected : '')) {
                o.selected = true;
            }
            el.appendChild(o);
        });
        return el;
    }

    function mkFilterBar(targetTextarea) {
        const bar = document.createElement('div');
        bar.className = 'vivr-filter-bar';
        const chips = [
            { code: '{{caller}}', tip: 'Caller ID' },
            { code: '{{var|il}}', tip: IS_TR ? 'Plaka → İl (06 → Ankara)' : 'Plate → TR Province' },
            { code: '{{var|rakam}}', tip: IS_TR ? 'Rakamları tek tek oku' : 'Read digits one by one' },
            { code: '{{var|tamsayi}}', tip: IS_TR ? 'Tam sayıya yuvarla' : 'Round to integer' },
            { code: '{{var|tl}}', tip: IS_TR ? 'Türkçe tutar okunuşu' : 'Turkish currency words' },
            { code: '{{var|amount_en}}', tip: 'English number words' },
            { code: '{{var|ascii}}', tip: IS_TR ? 'URL uyumlu ASCII' : 'URL-safe ASCII' },
        ];
        chips.forEach(function (c) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'vivr-filter-chip';
            b.textContent = c.code;
            b.setAttribute('data-tip', c.tip);
            b.addEventListener('click', function () {
                const start = targetTextarea.selectionStart || targetTextarea.value.length;
                const end = targetTextarea.selectionEnd || targetTextarea.value.length;
                targetTextarea.value = targetTextarea.value.slice(0, start) + c.code + targetTextarea.value.slice(end);
                targetTextarea.focus();
            });
            bar.appendChild(b);
        });
        return bar;
    }

    function openNodeSettings(nodeId) {
        const node = state.nodes.find(function (x) { return x.id === nodeId; });
        if (!node || !els.nodeDialog || !els.nodeFields) return;
        editingNodeId = nodeId;
        const d = node.data || {};
        els.nodeTitle.textContent = L.node[node.type] || node.type;
        els.nodeSub.textContent = L.blurb[node.type] || '';
        els.nodeFields.replaceChildren();

        const langOpts = ['tr', 'en', 'de', 'es', 'fr', 'it', 'ru'].map(function (c) { return { value: c, label: c.toUpperCase() }; });
        const soundOpts = [{ value: '', label: IS_TR ? '— Seçiniz —' : '— Select —' }].concat(
            ((CFG.pbx && CFG.pbx.sounds) || []).map(function (s) { return { value: s.id, label: s.name }; })
        );

        // Common Label
        const lblInput = mkInput('label', d.label || L.node[node.type] || node.type, 'text', '');
        lblInput.autofocus = true;
        els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Düğüm Adı' : 'Node Label', lblInput));

        const addPromptFields = function (allowSound) {
            if (allowSound) {
                const modeSel = mkSelect('promptMode', [
                    { value: 'sound', label: IS_TR ? 'Ses Dosyası' : 'Audio File' },
                    { value: 'tts',   label: IS_TR ? 'Metin Oku (TTS)' : 'Text to Speech (TTS)' },
                ], d.promptMode || 'sound');
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Anons Tipi' : 'Prompt Source', modeSel));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Ses Dosyası' : 'Audio File', mkSelect('soundFile', soundOpts, d.soundFile || '')));
            }
            const ta = mkTextarea('text', d.text || '', 3, IS_TR ? 'Merhaba {{customer_name}}, bakiyeniz {{amount|tl}} TL.' : 'Hello {{customer_name}}, balance is {{amount|amount_en}}.');
            const fg = fieldGroup(IS_TR ? 'Konuşma Metni (TTS)' : 'Speech Text (TTS)', ta, IS_TR ? '{{degisken|filtre}} kullanabilirsiniz.' : 'Supports {{var|filter}} templates.');
            fg.appendChild(mkFilterBar(ta));
            els.nodeFields.appendChild(fg);

            const row = document.createElement('div');
            row.className = 'u-grid-2';
            row.appendChild(fieldGroup(IS_TR ? 'Dil' : 'Language', mkSelect('language', langOpts, d.language || CFG.defaultLang || 'tr')));
            row.appendChild(fieldGroup(IS_TR ? 'TTS Sesi (opsiyonel)' : 'TTS Voice (optional)', mkInput('voice', d.voice || '', 'text', 'local:voice veya openai:alloy')));
            els.nodeFields.appendChild(row);
        };

        switch (node.type) {
            case 'announce':
                addPromptFields(true);
                break;

            case 'tts':
                addPromptFields(false);
                break;

            case 'menu': {
                addPromptFields(true);
                const row1 = document.createElement('div');
                row1.className = 'u-grid-2';
                row1.appendChild(fieldGroup(
                    IS_TR ? 'Tuşlar (virgülle)' : 'Menu Digits (comma)',
                    mkInput('digits', (Array.isArray(d.digits) ? d.digits.join(',') : '1,2'), 'text', '1,2,3,0,*', 'u-mono')
                ));
                row1.appendChild(fieldGroup(IS_TR ? 'Maks. Hane' : 'Max Digits', mkInput('maxDigits', d.maxDigits || 1, 'number')));
                els.nodeFields.appendChild(row1);
                const row2 = document.createElement('div');
                row2.className = 'u-grid-2';
                row2.appendChild(fieldGroup(IS_TR ? 'Zaman Aşımı (sn)' : 'Timeout (sec)', mkInput('timeoutSec', d.timeoutSec || 10, 'number')));
                row2.appendChild(fieldGroup(IS_TR ? 'Tekrar Sayısı' : 'Retries', mkInput('retries', d.retries !== undefined ? d.retries : 2, 'number')));
                els.nodeFields.appendChild(row2);
                break;
            }

            case 'get_key': {
                addPromptFields(true);
                const row1 = document.createElement('div');
                row1.className = 'u-grid-2';
                row1.appendChild(fieldGroup(IS_TR ? 'Değişken Adı' : 'Variable Name', mkInput('name', d.name || 'pin', 'text', 'pin', 'u-mono')));
                row1.appendChild(fieldGroup(IS_TR ? 'Zaman Aşımı (sn)' : 'Timeout (sec)', mkInput('timeoutSec', d.timeoutSec || 10, 'number')));
                els.nodeFields.appendChild(row1);
                const row2 = document.createElement('div');
                row2.className = 'u-grid-2';
                row2.appendChild(fieldGroup(IS_TR ? 'Min Hane' : 'Min Digits', mkInput('minDigits', d.minDigits !== undefined ? d.minDigits : 1, 'number')));
                row2.appendChild(fieldGroup(IS_TR ? 'Maks Hane' : 'Max Digits', mkInput('maxDigits', d.maxDigits || 4, 'number')));
                els.nodeFields.appendChild(row2);
                break;
            }

            case 'directory': {
                addPromptFields(true);
                const row = document.createElement('div');
                row.className = 'u-grid-2';
                row.appendChild(fieldGroup(IS_TR ? 'Maks Hane' : 'Max Digits', mkInput('maxDigits', d.maxDigits || 8, 'number')));
                row.appendChild(fieldGroup(IS_TR ? 'Zaman Aşımı (sn)' : 'Timeout (sec)', mkInput('timeoutSec', d.timeoutSec || 10, 'number')));
                els.nodeFields.appendChild(row);
                break;
            }

            case 'api': {
                const row1 = document.createElement('div');
                row1.className = 'u-grid-2';
                row1.appendChild(fieldGroup('HTTP Method', mkSelect('method', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].map(function (m) { return { value: m, label: m }; }), d.method || 'GET')));
                row1.appendChild(fieldGroup(IS_TR ? 'Zaman Aşımı (ms)' : 'Timeout (ms)', mkInput('timeoutMs', d.timeoutMs || CFG.defaultTimeout || 3000, 'number')));
                els.nodeFields.appendChild(row1);

                const urlIn = mkInput('url', d.url || '', 'url', 'https://api.example.com/v1/lookup?phone={{caller}}', 'u-mono');
                els.nodeFields.appendChild(fieldGroup('URL', urlIn, IS_TR ? '{{caller}}, {{pin}}, {{var|ascii}} destekler.' : 'Supports {{caller}}, {{pin}}, {{var|ascii}}.'));

                const secretOpts = [{ value: '', label: IS_TR ? '— Secret Seçiniz —' : '— Select Secret —' }].concat(
                    state.secrets.map(function (s) { return { value: String(s.id), label: s.name }; })
                );
                const row2 = document.createElement('div');
                row2.className = 'u-grid-2';
                row2.appendChild(fieldGroup(IS_TR ? 'Kimlik Doğrulama' : 'Authentication', mkSelect('authType', [
                    { value: 'none',   label: IS_TR ? 'Yok' : 'None' },
                    { value: 'bearer', label: 'Bearer Token' },
                    { value: 'basic',  label: 'Basic Auth' },
                    { value: 'header', label: 'Custom Header' },
                ], d.authType || 'none')));
                row2.appendChild(fieldGroup(IS_TR ? 'Şifreli Secret' : 'Encrypted Secret', mkSelect('secretId', secretOpts, d.secretId || '')));
                els.nodeFields.appendChild(row2);

                const row3 = document.createElement('div');
                row3.className = 'u-grid-2';
                row3.appendChild(fieldGroup(IS_TR ? 'Özel Header Adı' : 'Custom Auth Header', mkInput('authHeader', d.authHeader || 'X-Api-Key', 'text', 'X-Api-Key', 'u-mono')));
                row3.appendChild(fieldGroup(IS_TR ? 'Tekrar (0 veya 1)' : 'Retry (0 or 1)', mkSelect('retry', [{ value: '0', label: '0' }, { value: '1', label: '1' }], String(d.retry || 0))));
                els.nodeFields.appendChild(row3);

                const hdrText = (d.headers && typeof d.headers === 'object')
                    ? Object.keys(d.headers).map(function (k) { return k + ': ' + d.headers[k]; }).join('\n')
                    : '';
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Ek Headerlar (Ad: Değer)' : 'Extra Headers (Name: Value)', mkTextarea('headersText', hdrText, 2, 'Accept: application/json', 'u-mono')));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'İstek Gövdesi (Body)' : 'Request Body', mkTextarea('body', d.body || '', 3, '{"caller":"{{caller}}","pin":"{{pin}}"}', 'u-mono')));

                // Response JSONPath mappings
                const mapWrap = document.createElement('div');
                mapWrap.className = 'form-group';
                const mapLbl = document.createElement('div');
                mapLbl.className = 'u-flex-between u-mb-4';
                const mapTxt = document.createElement('label');
                mapTxt.className = 'form-label';
                mapTxt.textContent = IS_TR ? 'JSON Yanıt Eşleme (JSONPath → Değişken)' : 'Response Mapping (JSONPath → Variable)';
                const addMapBtn = document.createElement('button');
                addMapBtn.type = 'button';
                addMapBtn.className = 'btn btn-icon btn-secondary btn-sm';
                const addMapTip = IS_TR ? 'Eşleme Ekle' : 'Add mapping';
                addMapBtn.setAttribute('data-tip', addMapTip);
                addMapBtn.setAttribute('aria-label', addMapTip);
                addMapBtn.innerHTML = '<i class="fas fa-plus" aria-hidden="true"></i>';
                mapLbl.appendChild(mapTxt);
                mapLbl.appendChild(addMapBtn);
                mapWrap.appendChild(mapLbl);

                const mapList = document.createElement('div');
                mapList.className = 'vivr-kv-list';
                mapList.id = 'vivrApiMapList';
                const addMapRow = function (pathVal, varVal) {
                    const r = document.createElement('div');
                    r.className = 'vivr-kv-row';
                    const pIn = mkInput('map_path[]', pathVal || '', 'text', '$.result.0.selling', 'u-mono');
                    const vIn = mkInput('map_var[]', varVal || '', 'text', 'gold_price', 'u-mono');
                    const rm = document.createElement('button');
                    rm.type = 'button';
                    rm.className = 'btn btn-icon btn-danger btn-sm';
                    const rmTip = IS_TR ? 'Satırı Sil' : 'Remove mapping';
                    rm.setAttribute('data-tip', rmTip);
                    rm.setAttribute('aria-label', rmTip);
                    rm.innerHTML = '<i class="fas fa-trash" aria-hidden="true"></i>';
                    rm.addEventListener('click', function () { r.remove(); });
                    r.appendChild(pIn);
                    r.appendChild(vIn);
                    r.appendChild(rm);
                    mapList.appendChild(r);
                };
                const existingMaps = Array.isArray(d.mappings) && d.mappings.length ? d.mappings : [{ path: '$.data', var: 'result' }];
                existingMaps.forEach(function (m) { addMapRow(m.path, m.var); });
                addMapBtn.addEventListener('click', function () { addMapRow('', ''); });
                mapWrap.appendChild(mapList);
                els.nodeFields.appendChild(mapWrap);

                // Live Test API Panel
                const testBox = document.createElement('div');
                testBox.className = 'vivr-api-test-box';
                const testHead = document.createElement('div');
                testHead.className = 'u-flex-between';
                const testTitle = document.createElement('span');
                testTitle.className = 'u-fw-600 u-fs-12';
                testTitle.textContent = IS_TR ? 'Canlı API Testi' : 'Live API Test';
                const testBtn = document.createElement('button');
                testBtn.type = 'button';
                testBtn.className = 'btn btn-info btn-sm';
                testBtn.innerHTML = '<i class="fas fa-paper-plane" aria-hidden="true"></i> ' + (IS_TR ? 'Test' : 'Test');
                testHead.appendChild(testTitle);
                testHead.appendChild(testBtn);
                const testOut = document.createElement('pre');
                testOut.className = 'vivr-api-test-out u-mono';
                testOut.textContent = IS_TR ? 'Örnek istek göndermek için Test düğmesine tıklayın.' : 'Click Test to send a sample request using your encrypted secret.';
                testBtn.addEventListener('click', async function () {
                    testOut.textContent = IS_TR ? 'Gönderiliyor…' : 'Sending…';
                    const previewData = collectNodeFormData('api');
                    const res = await apiCall('test_api_node', { node_data: previewData });
                    if (!res.success) {
                        testOut.textContent = 'ERROR: ' + (res.error || 'failed');
                        return;
                    }
                    const r = res.result || {};
                    testOut.textContent =
                        'HTTP ' + (r.status || 0) + ' (' + (r.ms || 0) + ' ms) · ' + (r.ok ? 'OK' : ('ERROR: ' + (r.error || ''))) +
                        '\n\nMapped vars:\n' + JSON.stringify(r.mapped || {}, null, 2) +
                        '\n\nRaw body:\n' + (r.raw || '');
                });
                testBox.appendChild(testHead);
                testBox.appendChild(testOut);
                els.nodeFields.appendChild(testBox);
                break;
            }

            case 'db_query': {
                const qOpts = [{ value: '', label: IS_TR ? '— Kayıtlı Sorgu Seçin —' : '— Select Saved Query —' }].concat(
                    ((CFG.pbx && CFG.pbx.saved_queries) || []).map(function (q) { return { value: String(q.id), label: q.name }; })
                );
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Kayıtlı Veritabanı Sorgusu' : 'Saved Read-Only DB Query', mkSelect('savedQueryId', qOpts, d.savedQueryId || '')));
                break;
            }

            case 'condition': {
                const row = document.createElement('div');
                row.className = 'u-grid-2';
                row.appendChild(fieldGroup(IS_TR ? 'Değişken' : 'Variable', mkInput('variable', d.variable || 'caller', 'text', 'caller / tier / pin', 'u-mono')));
                row.appendChild(fieldGroup(IS_TR ? 'Operatör' : 'Operator', mkSelect('op', (CFG.conditionOps || ['=']).map(function (op) { return { value: op, label: op }; }), d.op || '=')));
                els.nodeFields.appendChild(row);
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Karşılaştırma Değeri' : 'Compare Value', mkInput('value', d.value || '', 'text', 'VIP / 212 / TR / ^5\\d{9}$', 'u-mono')));
                break;
            }

            case 'time_condition': {
                const modeSel = mkSelect('mode', [
                    { value: 'pbx',    label: IS_TR ? 'AiPBX Zaman Koşulu (match / nomatch)' : 'AiPBX Time Condition (match / nomatch)' },
                    { value: 'inline', label: IS_TR ? 'Satır İçi Takvim (open / lunch / closed / holiday)' : 'Inline Schedule (open / lunch / closed / holiday)' },
                ], d.mode || 'pbx');
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Mod' : 'Schedule Mode', modeSel));

                const tcOpts = [{ value: '', label: IS_TR ? '— Zaman Koşulu Seçin —' : '— Select Time Condition —' }].concat(
                    ((CFG.pbx && CFG.pbx.time_conditions) || []).map(function (t) { return { value: String(t.id), label: t.name }; })
                );
                const pbxBox = fieldGroup(IS_TR ? 'Zaman Koşulu' : 'Time Condition', mkSelect('timeConditionId', tcOpts, d.timeConditionId || ''));
                els.nodeFields.appendChild(pbxBox);

                const inlBox = document.createElement('div');
                const daysRow = document.createElement('div');
                daysRow.className = 'vivr-days-row';
                const dayNames = IS_TR ? ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'] : ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
                const selDays = Array.isArray(d.days) ? d.days.map(String) : ['1', '2', '3', '4', '5'];
                dayNames.forEach(function (dn, idx) {
                    const lb = document.createElement('label');
                    lb.className = 'vivr-day-check';
                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.name = 'days[]';
                    cb.value = String(idx + 1);
                    cb.checked = selDays.includes(String(idx + 1));
                    lb.appendChild(cb);
                    lb.appendChild(document.createTextNode(dn));
                    daysRow.appendChild(lb);
                });
                inlBox.appendChild(fieldGroup(IS_TR ? 'Çalışma Günleri' : 'Working Days', daysRow));
                const rOpen = document.createElement('div');
                rOpen.className = 'u-grid-2';
                rOpen.appendChild(fieldGroup(IS_TR ? 'Açılış' : 'Open Start', mkInput('openStart', d.openStart || '09:00', 'time')));
                rOpen.appendChild(fieldGroup(IS_TR ? 'Kapanış' : 'Open End', mkInput('openEnd', d.openEnd || '18:00', 'time')));
                inlBox.appendChild(rOpen);
                const rLunch = document.createElement('div');
                rLunch.className = 'u-grid-2';
                rLunch.appendChild(fieldGroup(IS_TR ? 'Öğle Başlangıç' : 'Lunch Start', mkInput('lunchStart', d.lunchStart || '', 'time')));
                rLunch.appendChild(fieldGroup(IS_TR ? 'Öğle Bitiş' : 'Lunch End', mkInput('lunchEnd', d.lunchEnd || '', 'time')));
                inlBox.appendChild(rLunch);
                inlBox.appendChild(fieldGroup(IS_TR ? 'Tatil Tarihleri (YYYY-AA-GG veya AA-GG)' : 'Holidays (YYYY-MM-DD or MM-DD)', mkTextarea('holidays', d.holidays || '', 2, '01-01, 04-23, 05-19, 10-29', 'u-mono')));
                els.nodeFields.appendChild(inlBox);

                const toggleTcMode = function () {
                    const isInline = modeSel.value === 'inline';
                    pbxBox.style.display = isInline ? 'none' : '';
                    inlBox.style.display = isInline ? '' : 'none';
                };
                modeSel.addEventListener('change', toggleTcMode);
                toggleTcMode();
                break;
            }

            case 'set_var': {
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Değişken Adı' : 'Variable Name', mkInput('name', d.name || 'my_var', 'text', 'city', 'u-mono')));
                const ta = mkTextarea('value', d.value || '', 2, '{{plate|il}}');
                const fg = fieldGroup(IS_TR ? 'Değer Şablonu' : 'Value Template', ta);
                fg.appendChild(mkFilterBar(ta));
                els.nodeFields.appendChild(fg);
                break;
            }

            case 'caller_id': {
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Ad Modu' : 'Caller Name Mode', mkSelect('mode', [
                    { value: 'prefix',  label: IS_TR ? 'Ön Ek Ekle (Prefix)' : 'Prefix' },
                    { value: 'replace', label: IS_TR ? 'Değiştir (Replace)' : 'Replace' },
                ], d.mode || 'prefix')));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Caller ID Ad Şablonu' : 'Caller ID Name Template', mkInput('nameTemplate', d.nameTemplate || '', 'text', '[{{tier}}] {{customer_name}}')));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'CDR Etiketi (userfield)' : 'CDR Tag (userfield)', mkInput('cdrTag', d.cdrTag || '', 'text', 'CRM:{{tier}}', 'u-mono')));
                break;
            }

            case 'wait': {
                const mohOpts = [{ value: '', label: IS_TR ? '— Sessizlik —' : '— Silence —' }].concat(
                    ((CFG.pbx && CFG.pbx.moh) || ['default']).map(function (m) { return { value: m, label: m }; })
                );
                const row = document.createElement('div');
                row.className = 'u-grid-2';
                row.appendChild(fieldGroup(IS_TR ? 'Süre (1–600 sn)' : 'Seconds (1–600)', mkInput('seconds', d.seconds || 5, 'number')));
                row.appendChild(fieldGroup(IS_TR ? 'Bekleme Müziği (MOH)' : 'Music on Hold', mkSelect('moh', mohOpts, d.moh || '')));
                els.nodeFields.appendChild(row);
                break;
            }

            case 'language':
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Dil' : 'Language', mkSelect('language', langOpts, d.language || CFG.defaultLang || 'tr')));
                break;

            case 'subflow': {
                const sfOpts = [{ value: '', label: IS_TR ? '— Yayınlanmış Akış Seçin —' : '— Select Published Flow —' }].concat(
                    state.publishedFlows.filter(function (f) { return Number(f.id) !== Number(state.flowId); })
                        .map(function (f) { return { value: String(f.id), label: f.name }; })
                );
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Hedef Alt Akış' : 'Target Subflow', mkSelect('flowId', sfOpts, d.flowId || '')));
                break;
            }

            case 'transfer': {
                const destMods = [{ value: 'extension', label: IS_TR ? 'Dahili (Meşgul Kontrollü)' : 'Extension (Busy Pre-check)' }, { value: 'external', label: IS_TR ? 'Dış Numara' : 'External Number' }].concat(
                    ((CFG.pbx && CFG.pbx.dest_modules) || [])
                        .filter(function (m) { return m.key !== 'extension' && m.key !== 'hangup'; })
                        .map(function (m) { return { value: m.key, label: m.name }; })
                );
                const dtSel = mkSelect('destType', destMods, d.destType || 'extension');
                const diIn = mkInput('destId', d.destId || '', 'text', '1001 veya {{agent}}', 'u-mono');
                const diPicker = mkSelect('destIdPicker', [{ value: '', label: '—' }], '');
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Hedef Türü' : 'Destination Type', dtSel));
                const pickWrap = fieldGroup(IS_TR ? 'Kayıtlı Hedef Seç' : 'Pick Existing Target', diPicker);
                els.nodeFields.appendChild(pickWrap);
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Hedef ID / Numara / {{var}}' : 'Target ID / Number / {{var}}', diIn));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Çaldırma Süresi (sn)' : 'Ring Timeout (sec)', mkInput('timeout', d.timeout || 30, 'number')));

                const loadPicker = async function (modKey, curVal) {
                    if (modKey === 'external') {
                        pickWrap.style.display = 'none';
                        return;
                    }
                    pickWrap.style.display = '';
                    diPicker.replaceChildren(new Option(IS_TR ? 'Yükleniyor…' : 'Loading…', ''));
                    try {
                        const r = await fetch('/api/destinations.php?module=' + encodeURIComponent(modKey), { credentials: 'same-origin' });
                        const j = await r.json();
                        diPicker.replaceChildren(new Option(IS_TR ? '— Listeden Seçin —' : '— Pick from list —', ''));
                        if (j && j.success && Array.isArray(j.options)) {
                            j.options.forEach(function (opt) {
                                diPicker.appendChild(new Option(opt.name, opt.id, false, String(opt.id) === String(curVal)));
                            });
                        }
                    } catch (e) {
                        diPicker.replaceChildren(new Option('—', ''));
                    }
                };
                diPicker.addEventListener('change', function () {
                    if (diPicker.value) diIn.value = diPicker.value;
                });
                dtSel.addEventListener('change', function () { loadPicker(dtSel.value, ''); });
                loadPicker(dtSel.value, d.destId || '');
                break;
            }

            case 'queue': {
                const qOpts = [{ value: '', label: IS_TR ? '— Kuyruk Seçin —' : '— Select Queue —' }].concat(
                    ((CFG.pbx && CFG.pbx.queues) || []).map(function (q) { return { value: q.id, label: q.name }; })
                );
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Kuyruk' : 'Queue', mkSelect('queueName', qOpts, d.queueName || '')));
                const row = document.createElement('div');
                row.className = 'u-grid-2';
                row.appendChild(fieldGroup(IS_TR ? 'Bekleme Süresi (sn)' : 'Max Wait (sec)', mkInput('timeout', d.timeout || 120, 'number')));
                row.appendChild(fieldGroup(IS_TR ? 'Öncelik (sayı veya {{var}})' : 'Priority (number or {{var}})', mkInput('priority', d.priority || '0', 'text', '0 veya {{prio}}', 'u-mono')));
                els.nodeFields.appendChild(row);
                break;
            }

            case 'ai_agent': {
                const aiOpts = [{ value: '', label: IS_TR ? '— AI Asistan Seçin —' : '— Select AI Agent —' }].concat(
                    ((CFG.pbx && CFG.pbx.ai_agents) || []).map(function (a) { return { value: String(a.id), label: a.name }; })
                );
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'AI Sesli Asistan' : 'AI Voice Agent', mkSelect('appId', aiOpts, d.appId || '')));
                break;
            }

            case 'voicemail': {
                const extOpts = [{ value: '', label: IS_TR ? '— Dahili Seçin —' : '— Select Extension —' }].concat(
                    ((CFG.pbx && CFG.pbx.extensions) || []).map(function (ex) { return { value: ex.number, label: ex.number + ' — ' + ex.name }; })
                );
                const extPick = mkSelect('extPicker', extOpts, d.extension || '');
                const extIn = mkInput('extension', d.extension || '', 'text', '1001 veya {{agent}}', 'u-mono');
                extPick.addEventListener('change', function () { if (extPick.value) extIn.value = extPick.value; });
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Dahili Listesi' : 'Extension List', extPick));
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Sesli Mesaj Kutusu' : 'Mailbox Extension', extIn));
                break;
            }

            case 'hangup':
                els.nodeFields.appendChild(fieldGroup(IS_TR ? 'Kapatma Sebebi' : 'Disconnect Cause', mkSelect('cause', [
                    { value: 'normal',     label: IS_TR ? 'Normal Bitir (Alt Akışsa Dön)' : 'Normal End (Returns if Subflow)' },
                    { value: 'hangup_all', label: IS_TR ? 'Çağrıyı Zorla Kapat' : 'Force Hangup Call' },
                    { value: 'busy',       label: IS_TR ? 'Meşgul Tonu (Busy)' : 'Busy Tone' },
                    { value: 'congestion', label: IS_TR ? 'Hat Yoğun (Congestion)' : 'Congestion' },
                ], d.cause || 'normal')));
                break;
        }

        els.nodeDialog.showModal();
    }

    function collectNodeFormData(type) {
        const fd = new FormData(els.nodeForm);
        const out = { label: String(fd.get('label') || '').trim() };
        const str = function (k, def) { const v = fd.get(k); return v === null ? (def || '') : String(v); };
        const num = function (k, def) { const n = Number(fd.get(k)); return Number.isFinite(n) ? n : def; };

        switch (type) {
            case 'announce':
                Object.assign(out, { promptMode: str('promptMode', 'sound'), soundFile: str('soundFile'), text: str('text'), language: str('language', 'tr'), voice: str('voice') });
                break;
            case 'tts':
                Object.assign(out, { text: str('text'), language: str('language', 'tr'), voice: str('voice') });
                break;
            case 'menu': {
                const digits = str('digits', '1,2').split(',').map(function (x) { return x.replace(/[^0-9*#]/g, '').trim(); }).filter(Boolean);
                Object.assign(out, {
                    promptMode: str('promptMode', 'tts'), soundFile: str('soundFile'), text: str('text'),
                    language: str('language', 'tr'), voice: str('voice'),
                    digits: digits.length ? digits : ['1', '2'],
                    maxDigits: Math.max(1, Math.min(12, num('maxDigits', 1))),
                    timeoutSec: Math.max(2, Math.min(30, num('timeoutSec', 10))),
                    retries: Math.max(0, Math.min(5, num('retries', 2))),
                });
                break;
            }
            case 'get_key':
                Object.assign(out, {
                    promptMode: str('promptMode', 'tts'), soundFile: str('soundFile'), text: str('text'),
                    language: str('language', 'tr'), voice: str('voice'),
                    name: str('name', 'pin').replace(/[^A-Za-z0-9_]/g, '') || 'pin',
                    minDigits: Math.max(0, Math.min(30, num('minDigits', 1))),
                    maxDigits: Math.max(1, Math.min(30, num('maxDigits', 4))),
                    timeoutSec: Math.max(1, Math.min(30, num('timeoutSec', 10))),
                });
                break;
            case 'directory':
                Object.assign(out, {
                    promptMode: str('promptMode', 'tts'), soundFile: str('soundFile'), text: str('text'),
                    language: str('language', 'tr'), voice: str('voice'),
                    maxDigits: Math.max(2, Math.min(12, num('maxDigits', 8))),
                    timeoutSec: Math.max(2, Math.min(20, num('timeoutSec', 10))),
                });
                break;
            case 'api': {
                const hdrs = {};
                str('headersText').split(/\r?\n/).forEach(function (line) {
                    const idx = line.indexOf(':');
                    if (idx > 0) {
                        const k = line.slice(0, idx).trim();
                        const v = line.slice(idx + 1).trim();
                        if (k) hdrs[k] = v;
                    }
                });
                const paths = fd.getAll('map_path[]');
                const vars = fd.getAll('map_var[]');
                const mappings = [];
                for (let i = 0; i < Math.max(paths.length, vars.length); i++) {
                    const p = String(paths[i] || '').trim();
                    const v = String(vars[i] || '').trim().replace(/[^A-Za-z0-9_]/g, '');
                    if (p && v) mappings.push({ path: p, var: v });
                }
                Object.assign(out, {
                    method: str('method', 'GET'), url: str('url').trim(),
                    authType: str('authType', 'none'), secretId: str('secretId'),
                    authHeader: str('authHeader', 'X-Api-Key').trim(),
                    headers: hdrs, body: str('body'),
                    timeoutMs: Math.max(500, Math.min(10000, num('timeoutMs', 3000))),
                    retry: Math.max(0, Math.min(1, num('retry', 0))),
                    mappings: mappings,
                });
                break;
            }
            case 'db_query':
                out.savedQueryId = str('savedQueryId');
                break;
            case 'condition':
                Object.assign(out, { variable: str('variable', 'caller').trim(), op: str('op', '='), value: str('value') });
                break;
            case 'time_condition':
                Object.assign(out, {
                    mode: str('mode', 'pbx'),
                    timeConditionId: str('timeConditionId'),
                    days: fd.getAll('days[]').map(String),
                    openStart: str('openStart', '09:00'),
                    openEnd: str('openEnd', '18:00'),
                    lunchStart: str('lunchStart'),
                    lunchEnd: str('lunchEnd'),
                    holidays: str('holidays'),
                });
                break;
            case 'set_var':
                Object.assign(out, { name: str('name', 'my_var').replace(/[^A-Za-z0-9_]/g, '') || 'my_var', value: str('value') });
                break;
            case 'caller_id':
                Object.assign(out, { mode: str('mode', 'prefix'), nameTemplate: str('nameTemplate'), cdrTag: str('cdrTag') });
                break;
            case 'wait':
                Object.assign(out, { seconds: Math.max(1, Math.min(600, num('seconds', 5))), moh: str('moh') });
                break;
            case 'language':
                out.language = str('language', 'tr');
                break;
            case 'subflow':
                out.flowId = str('flowId');
                break;
            case 'transfer':
                Object.assign(out, { destType: str('destType', 'extension'), destId: str('destId').trim(), timeout: Math.max(5, Math.min(120, num('timeout', 30))) });
                break;
            case 'queue':
                Object.assign(out, { queueName: str('queueName'), timeout: Math.max(5, Math.min(3600, num('timeout', 120))), priority: str('priority', '0').trim() });
                break;
            case 'ai_agent':
                out.appId = str('appId');
                break;
            case 'voicemail':
                out.extension = str('extension').trim();
                break;
            case 'hangup':
                out.cause = str('cause', 'normal');
                break;
        }
        return out;
    }

    // Flow Lifecycle: Load / Save / Validate / Publish / Rollback / Simulate
    function applyLoadedFlow(flow, validation) {
        state.flowId = Number(flow.id);
        state.flowMeta = flow;
        const draft = flow.draft || { nodes: [], edges: [], variables: ['caller', 'did', 'time', 'lang'] };
        state.nodes = Array.isArray(draft.nodes) ? draft.nodes : [];
        state.edges = Array.isArray(draft.edges) ? draft.edges : [];
        state.variables = Array.isArray(draft.variables) ? draft.variables : ['caller', 'did', 'time', 'lang'];
        state.versions = Array.isArray(flow.versions) ? flow.versions : [];
        state.selectedNodeId = null;
        state.selectedEdgeId = null;
        state.history = [];
        state.historyIdx = -1;
        clearSimulation();

        els.emptyBanner.classList.add('is-hidden');
        els.workspace.classList.remove('is-hidden');
        els.nameInput.value = flow.name || '';
        els.numInput.value = flow.internal_number || '';

        if (flow.published_version_id) {
            els.pubBadge.className = 'badge badge-success';
            els.pubBadge.textContent = 'v' + flow.published_version_num;
        } else {
            els.pubBadge.className = 'badge badge-warning';
            els.pubBadge.textContent = IS_TR ? 'Taslak' : 'Draft';
        }

        // Populate rollback version picker
        els.verSelect.replaceChildren();
        els.verSelect.appendChild(new Option(IS_TR ? 'Versiyonlar (' + state.versions.length + ')' : 'Versions (' + state.versions.length + ')', ''));
        state.versions.forEach(function (v) {
            const lbl = 'v' + v.version_num + (v.published_at ? (' · ' + String(v.published_at).slice(0, 16)) : '');
            els.verSelect.appendChild(new Option(lbl, String(v.id)));
        });

        pushHistory();
        setDirty(false);
        state.needsFit = true;
        renderValidation(validation);
        renderCanvas();
        setTimeout(function () {
            renderEdges();
            fitToView();
        }, 60);
    }

    function renderValidation(val) {
        if (!els.valBar) return;
        if (!val || (!val.errors.length && !val.warnings.length)) {
            els.valBar.classList.add('is-hidden');
            els.valBar.replaceChildren();
            return;
        }
        els.valBar.replaceChildren();
        els.valBar.classList.remove('is-hidden', 'is-ok');
        (val.errors || []).forEach(function (msg) {
            const row = document.createElement('div');
            row.className = 'vivr-validation-item is-err';
            row.innerHTML = '<i class="fas fa-circle-xmark" aria-hidden="true"></i> ';
            row.appendChild(document.createTextNode(msg));
            els.valBar.appendChild(row);
        });
        (val.warnings || []).forEach(function (msg) {
            const row = document.createElement('div');
            row.className = 'vivr-validation-item is-warn';
            row.innerHTML = '<i class="fas fa-triangle-exclamation" aria-hidden="true"></i> ';
            row.appendChild(document.createTextNode(msg));
            els.valBar.appendChild(row);
        });
    }

    async function openFlow(id) {
        activateTab('vivr-designer');
        const res = await apiCall('load_flow', { id: id });
        if (!res.success) {
            showToast(res.error || 'Load failed', 'err');
            return;
        }
        if (Array.isArray(res.secrets)) state.secrets = res.secrets;
        if (Array.isArray(res.published_flows)) state.publishedFlows = res.published_flows;
        applyLoadedFlow(res.flow, res.validation);
    }

    async function saveDraft() {
        if (!state.flowId) return;
        const res = await apiCall('save_draft', {
            id: state.flowId,
            name: els.nameInput.value.trim(),
            internal_number: els.numInput.value.trim(),
            flow: currentFlowJson(),
        });
        if (!res.success) {
            showToast(res.error || 'Save failed', 'err');
            return;
        }
        setDirty(false);
        state.listStale = true;
        renderValidation(res.validation);
        if (res.route_warning) {
            showToast(res.route_warning, 'warn');
        } else {
            showToast(IS_TR ? 'Taslak kaydedildi.' : 'Draft saved.', 'ok');
        }
    }

    async function validateCurrent() {
        if (!state.flowId) return;
        const res = await apiCall('validate_flow', { id: state.flowId, flow: currentFlowJson() });
        if (!res.success) {
            showToast(res.error || 'Validation failed', 'err');
            return;
        }
        renderValidation(res.validation);
        if (res.validation && res.validation.ok) {
            showToast(IS_TR ? 'Akış doğrulandı — yayına hazır!' : 'Flow valid — ready to publish!', 'ok');
        } else {
            showToast(IS_TR ? 'Doğrulama hataları bulundu.' : 'Validation errors found.', 'err');
        }
    }

    async function publishFlow() {
        if (!state.flowId) return;
        const res = await apiCall('publish_flow', {
            id: state.flowId,
            name: els.nameInput.value.trim(),
            internal_number: els.numInput.value.trim(),
            flow: currentFlowJson(),
        });
        if (!res.success) {
            if (res.validation) renderValidation(res.validation);
            showToast(res.error || 'Publish failed', 'err');
            return;
        }
        state.listStale = true;
        applyLoadedFlow(res.flow, { ok: true, errors: [], warnings: res.warnings || [] });
        if (res.sync_warning) {
            showToast((IS_TR ? 'Yayınlandı (v' : 'Published (v') + res.version_num + ') — sync queued', 'warn');
        } else {
            showToast((IS_TR ? 'Yayınlandı ve Asterisk güncellendi: v' : 'Published & synced to Asterisk: v') + res.version_num, 'ok');
        }
    }

    async function rollbackFlow(versionId) {
        if (!state.flowId || !versionId) return;
        const res = await apiCall('rollback_flow', { id: state.flowId, version_id: Number(versionId) });
        els.verSelect.value = '';
        if (!res.success) {
            showToast(res.error || 'Rollback failed', 'err');
            return;
        }
        applyLoadedFlow(res.flow, { ok: true, errors: [], warnings: [] });
        showToast((IS_TR ? 'Geri alındı: v' : 'Rolled back to v') + res.version_num, 'ok');
    }

    // Call Simulation
    function clearSimulation() {
        clearInterval(state.simTimer);
        state.simTimer = null;
        state.simSteps = [];
        state.simIdx = -1;
        if (els.simResults) els.simResults.classList.add('is-hidden');
        if (els.simSteps) els.simSteps.replaceChildren();
        renderCanvas();
    }

    function setSimIndex(idx) {
        if (!state.simSteps.length) return;
        state.simIdx = Math.max(0, Math.min(state.simSteps.length - 1, idx));
        els.simCounter.textContent = (state.simIdx + 1) + ' / ' + state.simSteps.length;
        const step = state.simSteps[state.simIdx];
        els.simVars.textContent = JSON.stringify(step.variables || {}, null, 2);

        els.simSteps.querySelectorAll('.vivr-sim-step-btn').forEach(function (btn, i) {
            btn.classList.toggle('is-current', i === state.simIdx);
            btn.classList.toggle('is-done', i < state.simIdx);
        });
        renderCanvas();
    }

    function replaySimulation() {
        if (!state.simSteps.length) return;
        clearInterval(state.simTimer);
        setSimIndex(0);
        state.simTimer = setInterval(function () {
            if (state.simIdx >= state.simSteps.length - 1) {
                clearInterval(state.simTimer);
                state.simTimer = null;
                return;
            }
            setSimIndex(state.simIdx + 1);
        }, 650);
    }

    async function runSimulation() {
        if (!state.flowId) return;
        const res = await apiCall('simulate_flow', {
            flow: currentFlowJson(),
            caller: document.getElementById('vivrSimCaller').value.trim(),
            did: document.getElementById('vivrSimDid').value.trim(),
            time: document.getElementById('vivrSimTime').value.trim(),
            schedule_override: document.getElementById('vivrSimSchedule').value,
            dtmf: document.getElementById('vivrSimDtmf').value.trim(),
            mock_api: document.getElementById('vivrSimMock').value.trim(),
        });
        if (!res.success) {
            showToast(res.error || 'Simulation failed', 'err');
            return;
        }
        const sim = res.simulation || {};
        state.simSteps = Array.isArray(sim.steps) ? sim.steps : [];
        els.simSteps.replaceChildren();
        state.simSteps.forEach(function (s, idx) {
            const li = document.createElement('li');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'vivr-sim-step-btn';
            btn.textContent = (idx + 1) + '. [' + s.label + '] ' + s.message;
            btn.addEventListener('click', function () {
                clearInterval(state.simTimer);
                setSimIndex(idx);
            });
            li.appendChild(btn);
            els.simSteps.appendChild(li);
        });
        els.simResults.classList.remove('is-hidden');
        if (state.simSteps.length) {
            replaySimulation();
        } else {
            showToast(sim.terminatedReason || 'No steps executed', 'warn');
        }
    }

    // Export / Import JSON
    function exportJson() {
        if (!state.flowId) return;
        const payload = {
            schema: 'aipbx-visual-ivr-v1',
            name: els.nameInput.value.trim(),
            exportedAt: new Date().toISOString(),
            flow: currentFlowJson(),
        };
        const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = (els.nameInput.value.trim().toLowerCase().replace(/[^a-z0-9_-]+/g, '-') || 'visual-ivr') + '.json';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }

    let importTargetFlowId = 0;

    // Bind UI Controls
    function bindControls() {
        // Open flow buttons in Flows table
        document.querySelectorAll('.vivr-open-designer-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                openFlow(Number(btn.dataset.flowId || 0));
            });
        });

        // Confirm delete forms
        document.querySelectorAll('.vivr-delete-flow-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                const msg = form.dataset.confirmMsg || 'Confirm?';
                if (!window.confirm(msg)) e.preventDefault();
            });
        });

        // New Flow modal
        const openNewFlow = function () {
            els.newForm.reset();
            els.newDialog.showModal();
        };
        const b1 = document.getElementById('vivrOpenNewFlowBtn');
        const b2 = document.getElementById('vivrEmptyNewBtn');
        if (b1) b1.addEventListener('click', openNewFlow);
        if (b2) b2.addEventListener('click', openNewFlow);

        els.newForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const fd = new FormData(els.newForm);
            const res = await apiCall('create_flow', {
                name: String(fd.get('name') || ''),
                description: String(fd.get('description') || ''),
                internal_number: String(fd.get('internal_number') || ''),
                template: String(fd.get('template') || 'blank'),
            });
            if (!res.success) {
                showToast(res.error || 'Create failed', 'err');
                return;
            }
            els.newDialog.close();
            state.listStale = true;
            if (res.route_warning) showToast(res.route_warning, 'warn');
            else showToast(IS_TR ? 'Akış oluşturuldu.' : 'Flow created.', 'ok');
            activateTab('vivr-designer');
            applyLoadedFlow(res.flow, { ok: true, errors: [], warnings: [] });
        });

        // Node settings submit
        els.nodeForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const node = state.nodes.find(function (x) { return x.id === editingNodeId; });
            if (node) {
                node.data = collectNodeFormData(node.type);
                // Prune edges whose sourceHandle no longer exists on this node
                const validExits = exitsForNode(node.type, node.data);
                state.edges = state.edges.filter(function (ed) {
                    return ed.source !== node.id || validExits.includes(ed.sourceHandle || 'next');
                });
                pushHistory();
                setDirty(true);
                renderCanvas();
            }
            els.nodeDialog.close();
        });

        // Secret modal
        const newSecBtn = document.getElementById('vivrOpenNewSecretBtn');
        if (newSecBtn) {
            newSecBtn.addEventListener('click', function () {
                document.getElementById('vivrSecretId').value = '';
                document.getElementById('vivrSecretName').value = '';
                document.getElementById('vivrSecretDesc').value = '';
                document.getElementById('vivrSecretValue').value = '';
                document.getElementById('vivrSecretValue').required = true;
                els.secretDialog.showModal();
            });
        }
        document.querySelectorAll('.vivr-edit-secret-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.getElementById('vivrSecretId').value = btn.dataset.secretId || '';
                document.getElementById('vivrSecretName').value = btn.dataset.secretName || '';
                document.getElementById('vivrSecretDesc').value = btn.dataset.secretDesc || '';
                document.getElementById('vivrSecretValue').value = '';
                document.getElementById('vivrSecretValue').required = false;
                els.secretDialog.showModal();
            });
        });

        // Import JSON modal
        const openImport = function (targetId) {
            importTargetFlowId = targetId;
            els.importText.value = '';
            els.importFile.value = '';
            els.importDialog.showModal();
        };
        const impNew = document.getElementById('vivrOpenImportNewBtn');
        const impCur = document.getElementById('vivrImportBtn');
        if (impNew) impNew.addEventListener('click', function () { openImport(0); });
        if (impCur) impCur.addEventListener('click', function () { openImport(state.flowId); });

        els.importFile.addEventListener('change', function () {
            const f = els.importFile.files && els.importFile.files[0];
            if (!f) return;
            const reader = new FileReader();
            reader.onload = function () { els.importText.value = String(reader.result || ''); };
            reader.readAsText(f);
        });

        els.importForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const res = await apiCall('import_flow', { id: importTargetFlowId, json: els.importText.value });
            if (!res.success) {
                showToast(res.error || 'Import failed', 'err');
                return;
            }
            els.importDialog.close();
            state.listStale = true;
            activateTab('vivr-designer');
            applyLoadedFlow(res.flow, { ok: true, errors: [], warnings: [] });
            showToast(IS_TR ? 'JSON akış içe aktarıldı.' : 'Flow JSON imported.', 'ok');
        });

        // Toolbar actions
        document.getElementById('vivrBackBtn').addEventListener('click', function () {
            activateTab('vivr-flows');
        });
        els.nameInput.addEventListener('input', function () { setDirty(true); });
        els.numInput.addEventListener('input', function () { setDirty(true); });
        document.getElementById('vivrSaveBtn').addEventListener('click', saveDraft);
        document.getElementById('vivrValidateBtn').addEventListener('click', validateCurrent);
        document.getElementById('vivrPublishBtn').addEventListener('click', publishFlow);
        document.getElementById('vivrUndoBtn').addEventListener('click', doUndo);
        document.getElementById('vivrRedoBtn').addEventListener('click', doRedo);
        document.getElementById('vivrAutoLayoutBtn').addEventListener('click', autoLayout);
        document.getElementById('vivrFitBtn').addEventListener('click', fitToView);
        document.getElementById('vivrExportBtn').addEventListener('click', exportJson);
        document.getElementById('vivrZoomInBtn').addEventListener('click', function () {
            state.viewport.zoom = Math.min(2.0, state.viewport.zoom * 1.15);
            applyViewport();
        });
        document.getElementById('vivrZoomOutBtn').addEventListener('click', function () {
            state.viewport.zoom = Math.max(0.3, state.viewport.zoom * 0.85);
            applyViewport();
        });
        els.verSelect.addEventListener('change', function () {
            const vid = els.verSelect.value;
            if (!vid) return;
            const msg = IS_TR ? 'Seçilen versiyona geri dönülsün mü? (Taslak ve yayın güncellenir)' : 'Roll back draft & published flow to this version?';
            if (window.confirm(msg)) rollbackFlow(vid);
            else els.verSelect.value = '';
        });

        // Simulator drawer
        document.getElementById('vivrToggleSimBtn').addEventListener('click', function () {
            els.simDrawer.classList.toggle('is-hidden');
        });
        document.getElementById('vivrCloseSimBtn').addEventListener('click', function () {
            els.simDrawer.classList.add('is-hidden');
        });
        document.getElementById('vivrRunSimBtn').addEventListener('click', runSimulation);
        document.getElementById('vivrSimPrevBtn').addEventListener('click', function () { clearInterval(state.simTimer); setSimIndex(state.simIdx - 1); });
        document.getElementById('vivrSimNextBtn').addEventListener('click', function () { clearInterval(state.simTimer); setSimIndex(state.simIdx + 1); });
        document.getElementById('vivrSimReplayBtn').addEventListener('click', replaySimulation);
        document.getElementById('vivrSimClearBtn').addEventListener('click', clearSimulation);
    }

    initDialogs();
    buildPalette();
    initCanvasInteractions();
    bindControls();

    if (CFG.selectedFlowId && Number(CFG.selectedFlowId) > 0) {
        openFlow(Number(CFG.selectedFlowId));
    }
})();
