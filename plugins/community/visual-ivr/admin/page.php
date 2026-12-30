<?php

declare(strict_types=1);

/**
 * Admin UI for `/plugins/visual-ivr`.
 *
 * Strictly adheres to AiPBX UI Design Standard & check_plugins.py markup rules:
 * - uiTableOpen() / uiTableClose() (UI Kit tables only)
 * - uiStatusToggleForm() inside Actions column (no separate Status / # columns)
 * - Native <dialog> modals (zero legacy modal classes, zero fixed inline styles)
 * - uiHint() dark tooltips (zero verbose inline descriptions)
 */
require_once dirname(__DIR__) . '/lib/FlowSchema.php';
require_once dirname(__DIR__) . '/lib/SecretVault.php';
require_once dirname(__DIR__) . '/lib/FlowRepository.php';
require_once dirname(__DIR__) . '/lib/FlowRuntime.php';

$isTr = function_exists('getUserLanguage') && getUserLanguage() === 'tr';
$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$flows = VisualIvrFlowRepository::listFlows();
$secrets = VisualIvrSecretVault::listAll();
$templates = VisualIvrFlowSchema::starterTemplates($isTr ? 'tr' : 'en');
$selectedFlowId = isset($_GET['flow_id']) ? (int) $_GET['flow_id'] : 0;

$pluginTabs = [
    'vivr-flows'    => ['label' => $isTr ? 'Akışlar' : 'Flows', 'icon' => 'fa-list'],
    'vivr-designer' => ['label' => $isTr ? 'Tasarımcı' : 'Designer', 'icon' => 'fa-diagram-project'],
    'vivr-secrets'  => ['label' => $isTr ? 'Secret Kasası' : 'Secrets', 'icon' => 'fa-key'],
];
$pluginDefaultTab = $selectedFlowId > 0 ? 'vivr-designer' : 'vivr-flows';
if (isset($_POST['vivr_action']) && in_array((string) $_POST['vivr_action'], ['save_secret', 'delete_secret'], true)) {
    $pluginDefaultTab = 'vivr-secrets';
}

// Collect live PBX dropdown context for the node settings modal.
$db = getDB();
$pbxCtx = [
    'sounds' => [],
    'moh' => [],
    'queues' => [],
    'extensions' => VisualIvrFlowRuntime::loadActiveExtensions(),
    'time_conditions' => [],
    'saved_queries' => [],
    'ai_agents' => [],
    'dest_modules' => [],
    'published_flows' => [],
];

try {
    foreach ($db->query("SELECT title, audio_file FROM pbx_announcements WHERE audio_file IS NOT NULL AND audio_file <> '' ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $pbxCtx['sounds'][] = ['id' => (string) $r['audio_file'], 'name' => (string) $r['title'] . ' (' . (string) $r['audio_file'] . ')'];
    }
    $customDir = defined('SOUNDS_CUSTOM_DIR') ? rtrim((string) SOUNDS_CUSTOM_DIR, '/') : '/var/lib/asterisk/sounds/custom';
    if (is_dir($customDir)) {
        $seenSnd = array_column($pbxCtx['sounds'], 'id');
        foreach (glob($customDir . '/*.{wav,gsm,ulaw,alaw,sln}', GLOB_BRACE) ?: [] as $f) {
            $base = 'custom/' . pathinfo($f, PATHINFO_FILENAME);
            if (!in_array($base, $seenSnd, true)) {
                $pbxCtx['sounds'][] = ['id' => $base, 'name' => $base];
            }
        }
    }
} catch (\Throwable $e) {
}

try {
    foreach ($db->query('SELECT name FROM pbx_moh_classes ORDER BY name ASC')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $m) {
        $pbxCtx['moh'][] = (string) $m;
    }
} catch (\Throwable $e) {
}
if ($pbxCtx['moh'] === []) {
    $pbxCtx['moh'] = ['default'];
}

try {
    foreach ($db->query('SELECT queue_name, title FROM pbx_queues WHERE is_active = 1 ORDER BY title ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $q) {
        $pbxCtx['queues'][] = ['id' => (string) $q['queue_name'], 'name' => (string) $q['title'] . ' (' . (string) $q['queue_name'] . ')'];
    }
} catch (\Throwable $e) {
}

try {
    foreach ($db->query('SELECT id, title FROM pbx_time_conditions WHERE is_active = 1 ORDER BY title ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $tc) {
        $pbxCtx['time_conditions'][] = ['id' => (int) $tc['id'], 'name' => (string) $tc['title']];
    }
} catch (\Throwable $e) {
}

try {
    foreach ($db->query("SELECT id, title FROM pbx_ai_apps WHERE is_active = 1 ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $ai) {
        $pbxCtx['ai_agents'][] = ['id' => (int) $ai['id'], 'name' => (string) $ai['title']];
    }
} catch (\Throwable $e) {
}

try {
    if (class_exists('PluginData') || is_file(dirname((string) (new ReflectionClass('PluginManager'))->getFileName()) . '/PluginData.php')) {
        require_once dirname((string) (new ReflectionClass('PluginManager'))->getFileName()) . '/PluginData.php';
        foreach (PluginData::savedQueries('visual-ivr', 'public') as $sq) {
            $qId = (int) ($sq['id'] ?? 0);
            if ($qId <= 0) {
                continue;
            }
            $pbxCtx['saved_queries'][] = [
                'id' => $qId,
                'name' => (string) ($sq['query_key'] ?? '') . ' (' . (string) ($sq['connection_name'] ?? '') . ')',
            ];
        }
    }
} catch (\Throwable $e) {
}

try {
    if (class_exists('\PBX\Destinations\DestinationRegistry')) {
        foreach (\PBX\Destinations\DestinationRegistry::getModuleList() as $dm) {
            if ($dm['key'] !== 'visual_ivr') {
                $pbxCtx['dest_modules'][] = $dm;
            }
        }
    }
} catch (\Throwable $e) {
}

foreach (VisualIvrFlowRepository::listPublishedActive() as $pf) {
    $pbxCtx['published_flows'][] = [
        'id' => (int) $pf['id'],
        'name' => (string) $pf['name'] . ' (v' . (int) $pf['published_version_num'] . ')',
    ];
}

$assetDir = dirname(__DIR__) . '/public';
$cssVer = is_file($assetDir . '/visual-ivr.css') ? (string) filemtime($assetDir . '/visual-ivr.css') : '1';
$jsVer = is_file($assetDir . '/visual-ivr.js') ? (string) filemtime($assetDir . '/visual-ivr.js') : '1';

$bootConfig = [
    'endpoint'       => '/plugins/visual-ivr',
    'csrf'           => $csrf_token,
    'lang'           => $isTr ? 'tr' : 'en',
    'defaultLang'    => (string) ($settings['default_language'] ?? 'tr'),
    'defaultTimeout' => max(500, min(10000, (int) ($settings['api_default_timeout_ms'] ?? 3000))),
    'selectedFlowId' => $selectedFlowId,
    'catalog'        => VisualIvrFlowSchema::nodeCatalog(),
    'conditionOps'   => VisualIvrFlowSchema::CONDITION_OPS,
    'secrets'        => $secrets,
    'pbx'            => $pbxCtx,
];
?>
<link rel="stylesheet" href="/api/plugins/visual-ivr/visual-ivr.css?v=<?php echo $h($cssVer); ?>">
<div id="vivrBootConfig" hidden data-config="<?php echo $h((string) json_encode($bootConfig, JSON_UNESCAPED_UNICODE)); ?>"></div>

<!-- TAB 1: FLOWS LIST -->
<section id="vivr-flows" class="u-pt-16">
    <div data-dt-after="vivrFlowsTable" class="u-d-flex u-ai-center u-gap-6">
        <?php echo uiHint($isTr
            ? 'Yayınlanan akışlar Gelen Çağrı, Zaman Koşulu ve Klasik IVR hedeflerinde "Görsel IVR" olarak görünür. İsteğe bağlı dahili numara atanabilir.'
            : 'Published flows appear as "Visual IVR" destinations in Inbound Routes, Time Conditions and Classic IVRs. Optional internal numbers are dialable directly.'); ?>
        <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrOpenImportNewBtn"
            data-tip="<?php echo $h($isTr ? 'JSON İçe Aktar' : 'Import JSON'); ?>"
            aria-label="<?php echo $h($isTr ? 'JSON İçe Aktar' : 'Import JSON'); ?>">
            <i class="fas fa-file-import" aria-hidden="true"></i>
        </button>
        <button type="button" class="btn btn-icon btn-primary btn-sm" id="vivrOpenNewFlowBtn"
            data-tip="<?php echo $h($isTr ? 'Yeni Akış' : 'New Flow'); ?>"
            aria-label="<?php echo $h($isTr ? 'Yeni Akış' : 'New Flow'); ?>">
            <i class="fas fa-plus" aria-hidden="true"></i>
        </button>
    </div>
    <?php echo uiTableOpen([
        $isTr ? 'Akış Adı' : 'Flow Name',
        $isTr ? 'Dahili No' : 'Internal No',
        $isTr ? 'Yayın Durumu' : 'Publication',
        $isTr ? 'Düğümler' : 'Nodes',
        $isTr ? 'Kullanım' : 'Usage',
        ['label' => t('common.actions'), 'class' => 'u-text-right'],
    ], ['id' => 'vivrFlowsTable']); ?>
            <?php if ($flows === []): ?>
                <tr>
                    <td colspan="6" class="u-text-center u-muted u-py-24">
                        <?php echo $h($isTr
                            ? 'Henüz görsel IVR akışı yok. Sağ üstteki + butonuyla boş veya hazır şablondan oluşturabilirsiniz.'
                            : 'No visual IVR flows yet. Click + above to create one from scratch or a starter template.'); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($flows as $fl): ?>
                    <tr>
                        <td>
                            <div class="u-fw-600"><?php echo $h($fl['name']); ?></div>
                            <?php if (!empty($fl['description'])): ?>
                                <div class="u-fs-12 u-muted"><?php echo $h($fl['description']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($fl['internal_number'])): ?>
                                <span class="badge badge-info u-mono"><?php echo $h($fl['internal_number']); ?></span>
                            <?php else: ?>
                                <span class="u-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($fl['published_version_id'] !== null): ?>
                                <span class="badge badge-success">v<?php echo (int) $fl['published_version_num']; ?></span>
                            <?php else: ?>
                                <span class="badge badge-warning"><?php echo $h($isTr ? 'Taslak' : 'Draft'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge badge-secondary"><?php echo (int) $fl['node_count']; ?> / <?php echo (int) $fl['edge_count']; ?></span>
                        </td>
                        <td>
                            <span class="badge <?php echo ((int) $fl['usage_count']) > 0 ? 'badge-primary' : 'badge-secondary'; ?>">
                                <?php echo (int) $fl['usage_count']; ?>
                            </span>
                        </td>
                        <td class="u-text-right">
                            <div class="table-actions-cell">
                                <?php echo uiStatusToggleForm((int) $fl['id'], (int) $fl['is_active'], 'id', 'vivr_action', 'toggle_flow'); ?>
                                <button type="button" class="btn btn-icon btn-compact-icon btn-primary vivr-open-designer-btn"
                                    data-flow-id="<?php echo (int) $fl['id']; ?>"
                                    data-tip="<?php echo $h($isTr ? 'Tasarımcıyı Aç' : 'Open Designer'); ?>"
                                    aria-label="<?php echo $h($isTr ? 'Tasarımcıyı Aç' : 'Open Designer'); ?>">
                                    <i class="fas fa-diagram-project" aria-hidden="true"></i>
                                </button>
                                <form method="POST" class="u-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                    <input type="hidden" name="vivr_action" value="duplicate_flow">
                                    <input type="hidden" name="id" value="<?php echo (int) $fl['id']; ?>">
                                    <button type="submit" class="btn btn-icon btn-compact-icon btn-secondary"
                                        data-tip="<?php echo $h($isTr ? 'Kopyala' : 'Duplicate'); ?>"
                                        aria-label="<?php echo $h($isTr ? 'Kopyala' : 'Duplicate'); ?>">
                                        <i class="fas fa-copy" aria-hidden="true"></i>
                                    </button>
                                </form>
                                <form method="POST" class="u-inline vivr-delete-flow-form"
                                    data-confirm-msg="<?php echo $h($isTr ? 'Bu akış ve tüm versiyon geçmişi silinsin mi?' : 'Delete this flow and all its version history?'); ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                    <input type="hidden" name="vivr_action" value="delete_flow">
                                    <input type="hidden" name="id" value="<?php echo (int) $fl['id']; ?>">
                                    <button type="submit" class="btn btn-icon btn-compact-icon btn-danger"
                                        data-tip="<?php echo $h(t('common.delete')); ?>"
                                        aria-label="<?php echo $h(t('common.delete')); ?>">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php echo uiTableClose(); ?>
</section>

<!-- TAB 2: VISUAL DESIGNER CANVAS -->
<section id="vivr-designer" class="u-pt-16">
    <div class="vivr-empty-banner card" id="vivrNoFlowSelected">
        <div class="card-body u-text-center u-py-24">
            <i class="fas fa-diagram-project u-purple vivr-empty-icon" aria-hidden="true"></i>
            <div class="u-fw-600 u-mt-8">
                <?php echo $h($isTr ? 'Düzenlemek için Akışlar sekmesinden bir akış seçin veya yeni akış oluşturun.' : 'Select a flow from the Flows tab or create a new one to open the visual designer.'); ?>
            </div>
            <div class="u-mt-12">
                <button type="button" class="btn btn-primary btn-sm" id="vivrEmptyNewBtn">
                    <i class="fas fa-plus" aria-hidden="true"></i> <?php echo $h($isTr ? 'Yeni' : 'New'); ?>
                </button>
            </div>
        </div>
    </div>

    <div class="vivr-workspace is-hidden" id="vivrWorkspace">
        <!-- Top Designer Toolbar -->
        <div class="vivr-toolbar">
            <div class="vivr-toolbar-left">
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrBackBtn"
                    data-tip="<?php echo $h($isTr ? 'Akış Listesi' : 'Flows List'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Akış Listesi' : 'Flows List'); ?>">
                    <i class="fas fa-arrow-left" aria-hidden="true"></i>
                </button>
                <input type="text" id="vivrFlowNameInput" class="form-control vivr-name-input"
                    aria-label="<?php echo $h($isTr ? 'Akış Adı' : 'Flow Name'); ?>"
                    placeholder="<?php echo $h($isTr ? 'Akış Adı' : 'Flow Name'); ?>">
                <input type="text" id="vivrIntNumInput" class="form-control vivr-num-input u-mono"
                    maxlength="6" inputmode="numeric"
                    aria-label="<?php echo $h($isTr ? 'Dahili No' : 'Internal No'); ?>"
                    placeholder="<?php echo $h($isTr ? 'No (örn. 8001)' : 'Ext (e.g. 8001)'); ?>"
                    data-tip="<?php echo $h($isTr ? 'İsteğe bağlı 2–6 haneli dahili test/arama numarası' : 'Optional 2–6 digit internal dial number'); ?>">
                <span class="badge badge-secondary" id="vivrPubBadge">Draft</span>
                <span class="badge badge-warning is-hidden" id="vivrDirtyBadge"><?php echo $h($isTr ? 'Kaydedilmedi' : 'Unsaved'); ?></span>
            </div>

            <div class="vivr-toolbar-right">
                <select id="vivrVersionSelect" class="form-control vivr-ver-select"
                    aria-label="<?php echo $h($isTr ? 'Versiyon Geri Al' : 'Rollback Version'); ?>"></select>

                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrUndoBtn"
                    data-tip="<?php echo $h($isTr ? 'Geri Al (Ctrl+Z)' : 'Undo (Ctrl+Z)'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Geri Al' : 'Undo'); ?>">
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrRedoBtn"
                    data-tip="<?php echo $h($isTr ? 'Yinele (Ctrl+Y)' : 'Redo (Ctrl+Y)'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Yinele' : 'Redo'); ?>">
                    <i class="fas fa-rotate-right" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrAutoLayoutBtn"
                    data-tip="<?php echo $h($isTr ? 'Otomatik Hizala' : 'Auto Layout'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Otomatik Hizala' : 'Auto Layout'); ?>">
                    <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrFitBtn"
                    data-tip="<?php echo $h($isTr ? 'Ekrana Sığdır' : 'Fit to View'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Ekrana Sığdır' : 'Fit to View'); ?>">
                    <i class="fas fa-maximize" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrExportBtn"
                    data-tip="<?php echo $h($isTr ? 'JSON Dışa Aktar' : 'Export JSON'); ?>"
                    aria-label="<?php echo $h($isTr ? 'JSON Dışa Aktar' : 'Export JSON'); ?>">
                    <i class="fas fa-file-export" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrImportBtn"
                    data-tip="<?php echo $h($isTr ? 'JSON İçe Aktar' : 'Import JSON'); ?>"
                    aria-label="<?php echo $h($isTr ? 'JSON İçe Aktar' : 'Import JSON'); ?>">
                    <i class="fas fa-file-import" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrValidateBtn"
                    data-tip="<?php echo $h($isTr ? 'Akışı Doğrula' : 'Validate Flow'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Akışı Doğrula' : 'Validate Flow'); ?>">
                    <i class="fas fa-check-double" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-icon btn-info btn-sm" id="vivrToggleSimBtn"
                    data-tip="<?php echo $h($isTr ? 'Çağrı Simülatörü' : 'Call Simulator'); ?>"
                    aria-label="<?php echo $h($isTr ? 'Çağrı Simülatörü' : 'Call Simulator'); ?>">
                    <i class="fas fa-flask" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="vivrSaveBtn">
                    <i class="fas fa-floppy-disk" aria-hidden="true"></i> <?php echo $h($isTr ? 'Kaydet' : 'Save'); ?>
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="vivrPublishBtn">
                    <i class="fas fa-rocket" aria-hidden="true"></i> <?php echo $h($isTr ? 'Yayınla' : 'Publish'); ?>
                </button>
            </div>
        </div>

        <!-- Validation Banner -->
        <div class="vivr-validation-bar is-hidden" id="vivrValidationBar"></div>

        <!-- Main 3-Column Designer Body -->
        <div class="vivr-body">
            <!-- Left Node Palette -->
            <aside class="vivr-palette" id="vivrPalette" aria-label="<?php echo $h($isTr ? 'Düğüm Paleti' : 'Node Palette'); ?>"></aside>

            <!-- Center Interactive SVG/HTML Canvas -->
            <div class="vivr-canvas-wrap" id="vivrCanvasWrap">
                <div class="vivr-canvas-viewport" id="vivrViewport">
                    <svg class="vivr-edges-svg" id="vivrEdgesSvg" xmlns="http://www.w3.org/2000/svg"></svg>
                    <div class="vivr-nodes-layer" id="vivrNodesLayer"></div>
                </div>
                <div class="vivr-zoom-hud">
                    <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrZoomOutBtn"
                        data-tip="<?php echo $h($isTr ? 'Uzaklaştır' : 'Zoom Out'); ?>" aria-label="<?php echo $h($isTr ? 'Uzaklaştır' : 'Zoom Out'); ?>">
                        <i class="fas fa-minus" aria-hidden="true"></i>
                    </button>
                    <span class="vivr-zoom-label u-mono" id="vivrZoomLabel">100%</span>
                    <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrZoomInBtn"
                        data-tip="<?php echo $h($isTr ? 'Yakınlaştır' : 'Zoom In'); ?>" aria-label="<?php echo $h($isTr ? 'Yakınlaştır' : 'Zoom In'); ?>">
                        <i class="fas fa-plus" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <!-- Right Call Simulator Drawer -->
            <aside class="vivr-sim-drawer is-hidden" id="vivrSimDrawer">
                <div class="vivr-sim-head">
                    <div class="u-fw-700"><i class="fas fa-flask u-info" aria-hidden="true"></i> <?php echo $h($isTr ? 'Çağrı Simülasyonu' : 'Call Simulation'); ?></div>
                    <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrCloseSimBtn"
                        data-tip="<?php echo $h(t('common.close', 'Close')); ?>" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
                        <i class="fas fa-times" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="vivr-sim-form">
                    <div class="form-group">
                        <label class="form-label" for="vivrSimCaller"><?php echo $h($isTr ? 'Arayan Numara' : 'Caller ID'); ?></label>
                        <input type="text" id="vivrSimCaller" class="form-control u-mono" value="05551234567">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="vivrSimDid">DID</label>
                        <input type="text" id="vivrSimDid" class="form-control u-mono" value="8501234567">
                    </div>
                    <div class="u-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="vivrSimTime"><?php echo $h($isTr ? 'Tarih / Saat' : 'Date / Time'); ?></label>
                            <input type="datetime-local" id="vivrSimTime" class="form-control">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="vivrSimSchedule"><?php echo $h($isTr ? 'Takvim' : 'Schedule'); ?></label>
                            <select id="vivrSimSchedule" class="form-control">
                                <option value="auto"><?php echo $h($isTr ? 'Otomatik' : 'Auto'); ?></option>
                                <option value="open"><?php echo $h($isTr ? 'Açık / Eşleşti' : 'Open / Match'); ?></option>
                                <option value="lunch"><?php echo $h($isTr ? 'Öğle Arası' : 'Lunch'); ?></option>
                                <option value="closed"><?php echo $h($isTr ? 'Kapalı / Mesai Dışı' : 'Closed / No Match'); ?></option>
                                <option value="holiday"><?php echo $h($isTr ? 'Tatil' : 'Holiday'); ?></option>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="vivrSimDtmf">
                            <?php echo $h($isTr ? 'DTMF Sırası' : 'DTMF Sequence'); ?>
                            <?php echo uiHint($isTr ? 'Virgülle ayırın: Menü için tek tuş, Tuş Al için tam kod (örn. 1,1234,timeout)' : 'Comma-separated: single digit for Menu, full code for Get Key (e.g. 1,1234,timeout)'); ?>
                        </label>
                        <input type="text" id="vivrSimDtmf" class="form-control u-mono" value="1,timeout" placeholder="1,1234,timeout">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="vivrSimMock">
                            <?php echo $h($isTr ? 'Mock API JSON' : 'Mock API JSON'); ?>
                            <?php echo uiHint($isTr ? 'Boş bırakırsanız API düğümleri şifreli secret ile gerçek isteği gönderir. Örn: {"api_1":{"tier":"VIP"}}' : 'Leave empty to hit the real API with encrypted secrets. E.g. {"api_1":{"tier":"VIP"}}'); ?>
                        </label>
                        <textarea id="vivrSimMock" class="form-control u-mono" rows="3" placeholder='{"api_1":{"tier":"VIP"}}'></textarea>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm vivr-full-btn" id="vivrRunSimBtn">
                        <i class="fas fa-play" aria-hidden="true"></i> <?php echo $h($isTr ? 'Çalıştır' : 'Run'); ?>
                    </button>
                </div>

                <div class="vivr-sim-results is-hidden" id="vivrSimResults">
                    <div class="vivr-sim-controls">
                        <span class="u-mono u-fs-12" id="vivrSimCounter">0 / 0</span>
                        <div class="vivr-sim-btns">
                            <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrSimPrevBtn" data-tip="<?php echo $h($isTr ? 'Önceki' : 'Previous'); ?>" aria-label="<?php echo $h($isTr ? 'Önceki' : 'Previous'); ?>"><i class="fas fa-step-backward" aria-hidden="true"></i></button>
                            <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrSimNextBtn" data-tip="<?php echo $h($isTr ? 'Sonraki' : 'Next'); ?>" aria-label="<?php echo $h($isTr ? 'Sonraki' : 'Next'); ?>"><i class="fas fa-step-forward" aria-hidden="true"></i></button>
                            <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrSimReplayBtn" data-tip="<?php echo $h($isTr ? 'Tekrar Oynat' : 'Replay'); ?>" aria-label="<?php echo $h($isTr ? 'Tekrar Oynat' : 'Replay'); ?>"><i class="fas fa-rotate-right" aria-hidden="true"></i></button>
                            <button type="button" class="btn btn-icon btn-secondary btn-sm" id="vivrSimClearBtn" data-tip="<?php echo $h($isTr ? 'Temizle' : 'Clear'); ?>" aria-label="<?php echo $h($isTr ? 'Temizle' : 'Clear'); ?>"><i class="fas fa-eraser" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <ol class="vivr-sim-steps" id="vivrSimSteps"></ol>
                    <div class="vivr-sim-vars-box">
                        <div class="u-fw-600 u-fs-12 u-mb-4"><?php echo $h($isTr ? 'Değişkenler' : 'Variables'); ?></div>
                        <pre class="vivr-sim-vars u-mono" id="vivrSimVars">{}</pre>
                    </div>
                </div>
            </aside>
        </div>
    </div>
</section>

<!-- TAB 3: ENCRYPTED SECRETS VAULT -->
<section id="vivr-secrets" class="u-pt-16">
    <div data-dt-after="vivrSecretsTable" class="u-d-flex u-ai-center u-gap-6">
        <?php echo uiHint($isTr
            ? 'SecretBox (AES-256) ile şifrelenir. API düğümlerinde yalnızca ID ile referanslanır; dışa aktarılan JSON’a asla yazılmaz.'
            : 'Encrypted with SecretBox (AES-256). Referenced by ID in API nodes and never exported in flow JSON.'); ?>
        <button type="button" class="btn btn-icon btn-primary btn-sm" id="vivrOpenNewSecretBtn"
            data-tip="<?php echo $h($isTr ? 'Yeni Secret' : 'Add Secret'); ?>"
            aria-label="<?php echo $h($isTr ? 'Yeni Secret' : 'Add Secret'); ?>">
            <i class="fas fa-plus" aria-hidden="true"></i>
        </button>
    </div>
    <?php echo uiTableOpen([
        $isTr ? 'Ad' : 'Name',
        $isTr ? 'Açıklama' : 'Description',
        $isTr ? 'Güncelleme' : 'Updated',
        ['label' => t('common.actions'), 'class' => 'u-text-right'],
    ], ['id' => 'vivrSecretsTable']); ?>
            <?php if ($secrets === []): ?>
                <tr>
                    <td colspan="4" class="u-text-center u-muted u-py-24">
                        <?php echo $h($isTr
                            ? 'Henüz şifreli secret eklenmedi. API anahtarlarınızı güvenle saklamak için + düğmesine tıklayın.'
                            : 'No encrypted secrets stored yet. Click + to store API tokens securely.'); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($secrets as $sec): ?>
                    <tr>
                        <td class="u-fw-600 u-mono"><?php echo $h($sec['name']); ?></td>
                        <td class="u-muted"><?php echo $h($sec['description'] !== '' ? $sec['description'] : '—'); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo $h($sec['updated_at']); ?></td>
                        <td class="u-text-right">
                            <div class="table-actions-cell">
                                <button type="button" class="btn btn-icon btn-compact-icon btn-secondary vivr-edit-secret-btn"
                                    data-secret-id="<?php echo (int) $sec['id']; ?>"
                                    data-secret-name="<?php echo $h($sec['name']); ?>"
                                    data-secret-desc="<?php echo $h($sec['description']); ?>"
                                    data-tip="<?php echo $h(t('common.edit')); ?>"
                                    aria-label="<?php echo $h(t('common.edit')); ?>">
                                    <i class="fas fa-edit" aria-hidden="true"></i>
                                </button>
                                <form method="POST" class="u-inline vivr-delete-flow-form"
                                    data-confirm-msg="<?php echo $h($isTr ? 'Bu secret silinsin mi?' : 'Delete this secret?'); ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                    <input type="hidden" name="vivr_action" value="delete_secret">
                                    <input type="hidden" name="secret_id" value="<?php echo (int) $sec['id']; ?>">
                                    <button type="submit" class="btn btn-icon btn-compact-icon btn-danger"
                                        data-tip="<?php echo $h(t('common.delete')); ?>"
                                        aria-label="<?php echo $h(t('common.delete')); ?>">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php echo uiTableClose(); ?>
</section>

<!-- NATIVE <dialog> MODALS (modern-web-guidance compliant) -->
<dialog id="vivrNewFlowDialog" class="vivr-dialog" closedby="any" aria-labelledby="vivrNewFlowTitle">
    <div class="vivr-dialog-head">
        <h1 id="vivrNewFlowTitle" class="vivr-dialog-title"><?php echo $h($isTr ? 'Yeni Görsel IVR Akışı' : 'New Visual IVR Flow'); ?></h1>
        <button type="button" class="btn btn-icon btn-secondary btn-sm vivr-dialog-close" data-tip="<?php echo $h(t('common.close', 'Close')); ?>" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </div>
    <form id="vivrNewFlowForm" class="vivr-dialog-body">
        <div class="form-group">
            <label class="form-label" for="vivrNewName"><?php echo $h($isTr ? 'Akış Adı' : 'Flow Name'); ?></label>
            <input type="text" id="vivrNewName" name="name" class="form-control" required maxlength="120" autofocus>
        </div>
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label" for="vivrNewIntNum">
                    <?php echo $h($isTr ? 'Dahili Numara' : 'Internal Number'); ?>
                    <?php echo uiHint($isTr ? 'İsteğe bağlı 2–6 haneli numara; iç telefonlardan aranabilir.' : 'Optional 2–6 digit number dialable from extensions.'); ?>
                </label>
                <input type="text" id="vivrNewIntNum" name="internal_number" class="form-control u-mono" maxlength="6" inputmode="numeric" placeholder="8001">
            </div>
            <div class="form-group">
                <label class="form-label" for="vivrNewTemplate"><?php echo $h($isTr ? 'Başlangıç Şablonu' : 'Starter Template'); ?></label>
                <select id="vivrNewTemplate" name="template" class="form-control">
                    <?php foreach ($templates as $tk => $tpl): ?>
                        <option value="<?php echo $h($tk); ?>"><?php echo $h($isTr ? $tpl['name_tr'] : $tpl['name_en']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="vivrNewDesc"><?php echo $h($isTr ? 'Açıklama' : 'Description'); ?></label>
            <input type="text" id="vivrNewDesc" name="description" class="form-control" maxlength="255">
        </div>
        <div class="vivr-dialog-actions">
            <button type="button" class="btn btn-secondary vivr-dialog-close"><?php echo $h(t('common.cancel')); ?></button>
            <button type="submit" class="btn btn-primary"><?php echo $h($isTr ? 'Oluştur' : 'Create'); ?></button>
        </div>
    </form>
</dialog>

<dialog id="vivrNodeDialog" class="vivr-dialog vivr-dialog-lg" closedby="any" aria-labelledby="vivrNodeDialogTitle">
    <div class="vivr-dialog-head">
        <div>
            <h1 id="vivrNodeDialogTitle" class="vivr-dialog-title">Node</h1>
            <div id="vivrNodeDialogSub" class="u-fs-12 u-muted"></div>
        </div>
        <button type="button" class="btn btn-icon btn-secondary btn-sm vivr-dialog-close" data-tip="<?php echo $h(t('common.close', 'Close')); ?>" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </div>
    <form id="vivrNodeForm" class="vivr-dialog-body">
        <div id="vivrNodeFields"></div>
        <div class="vivr-dialog-actions">
            <button type="button" class="btn btn-secondary vivr-dialog-close"><?php echo $h(t('common.cancel')); ?></button>
            <button type="submit" class="btn btn-primary"><?php echo $h($isTr ? 'Uygula' : 'Apply'); ?></button>
        </div>
    </form>
</dialog>

<dialog id="vivrSecretDialog" class="vivr-dialog" closedby="any" aria-labelledby="vivrSecretDialogTitle">
    <div class="vivr-dialog-head">
        <h1 id="vivrSecretDialogTitle" class="vivr-dialog-title"><?php echo $h($isTr ? 'Secret Kaydet' : 'Save Secret'); ?></h1>
        <button type="button" class="btn btn-icon btn-secondary btn-sm vivr-dialog-close" data-tip="<?php echo $h(t('common.close', 'Close')); ?>" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </div>
    <form method="POST" id="vivrSecretForm" class="vivr-dialog-body">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
        <input type="hidden" name="vivr_action" value="save_secret">
        <input type="hidden" name="secret_id" id="vivrSecretId" value="">
        <div class="form-group">
            <label class="form-label" for="vivrSecretName"><?php echo $h($isTr ? 'Ad' : 'Name'); ?></label>
            <input type="text" id="vivrSecretName" name="secret_name" class="form-control u-mono" required maxlength="100" placeholder="crm_api_token" autofocus>
        </div>
        <div class="form-group">
            <label class="form-label" for="vivrSecretDesc"><?php echo $h($isTr ? 'Açıklama' : 'Description'); ?></label>
            <input type="text" id="vivrSecretDesc" name="secret_description" class="form-control" maxlength="255">
        </div>
        <div class="form-group">
            <label class="form-label" for="vivrSecretValue">
                <?php echo $h($isTr ? 'Değer' : 'Value'); ?>
                <?php echo uiHint($isTr ? 'Güncellerken boş bırakırsanız mevcut şifreli değer korunur.' : 'Leave blank when updating to keep the existing encrypted value.'); ?>
            </label>
            <input type="password" id="vivrSecretValue" name="secret_value" class="form-control u-mono" autocomplete="new-password">
        </div>
        <div class="vivr-dialog-actions">
            <button type="button" class="btn btn-secondary vivr-dialog-close"><?php echo $h(t('common.cancel')); ?></button>
            <button type="submit" class="btn btn-primary"><?php echo $h(t('common.save')); ?></button>
        </div>
    </form>
</dialog>

<dialog id="vivrImportDialog" class="vivr-dialog" closedby="any" aria-labelledby="vivrImportDialogTitle">
    <div class="vivr-dialog-head">
        <h1 id="vivrImportDialogTitle" class="vivr-dialog-title"><?php echo $h($isTr ? 'JSON Akış İçe Aktar' : 'Import Flow JSON'); ?></h1>
        <button type="button" class="btn btn-icon btn-secondary btn-sm vivr-dialog-close" data-tip="<?php echo $h(t('common.close', 'Close')); ?>" aria-label="<?php echo $h(t('common.close', 'Close')); ?>">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </div>
    <form id="vivrImportForm" class="vivr-dialog-body">
        <div class="form-group">
            <label class="form-label" for="vivrImportFile"><?php echo $h($isTr ? 'JSON Dosyası Seç' : 'Choose JSON File'); ?></label>
            <input type="file" id="vivrImportFile" accept=".json,application/json" class="form-control">
        </div>
        <div class="form-group">
            <label class="form-label" for="vivrImportText"><?php echo $h($isTr ? 'veya JSON Yapıştır' : 'or Paste JSON'); ?></label>
            <textarea id="vivrImportText" class="form-control u-mono" rows="8" required></textarea>
        </div>
        <div class="vivr-dialog-actions">
            <button type="button" class="btn btn-secondary vivr-dialog-close"><?php echo $h(t('common.cancel')); ?></button>
            <button type="submit" class="btn btn-primary"><?php echo $h($isTr ? 'Aktar' : 'Import'); ?></button>
        </div>
    </form>
</dialog>

<div id="vivrToast" class="vivr-toast is-hidden" role="status" aria-live="polite"></div>

<script src="/api/plugins/visual-ivr/visual-ivr.js?v=<?php echo $h($jsVer); ?>" defer></script>
