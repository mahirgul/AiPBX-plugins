<?php
/**
 * Custom Admin UI for `/plugins/auto-dialer`.
 * Provides campaign creation, destination picker, AMD behavior selector,
 * queue free-agent pacing toggle, CSV upload/export, and real-time call results.
 */
require_once dirname(__DIR__) . '/AutoDialerService.php';

$isTr = (function_exists('getUserLanguage') && getUserLanguage() === 'tr');
$h = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$db = getDB();
// /apps/auto-dialer (user/page.php) shows the same screen to a campaign's managers, without creating or deleting.
$adManagerView = $adManagerView ?? false;
$adBase = $adManagerView ? '/apps/auto-dialer' : '/plugins/auto-dialer';
$adUser = isset($user) && is_array($user) ? $user : (array)(function_exists('getCurrentUser') ? getCurrentUser() : []);
$campaigns = $adManagerView ? AutoDialerService::campaignsFor($adUser) : AutoDialerService::listCampaigns();
$adIds = array_map(static fn(array $c): int => (int)$c['id'], $campaigns);
$selectedCampId = isset($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : ($adIds[0] ?? 0);
if (!in_array($selectedCampId, $adIds, true)) {
    $selectedCampId = $adIds[0] ?? 0;
}
$selectedCampaign = $selectedCampId > 0 ? AutoDialerService::getCampaign($selectedCampId) : null;
$selectedExt = $selectedCampaign ? AutoDialerService::campaignExt($selectedCampId) : null;
$adLegacyUnmatched = AutoDialerService::legacyUnmatchedCampaigns($campaigns);

// Saved queries (from Integrations -> Database Connections -> Saved Queries), users and roles for the managers list.
$adReadQueries = $adWriteQueries = [];
try {
    if (class_exists('PluginData') || is_file(dirname((string)(new ReflectionClass('PluginManager'))->getFileName()) . '/PluginData.php')) {
        require_once dirname((string)(new ReflectionClass('PluginManager'))->getFileName()) . '/PluginData.php';
        $adReadQueries = PluginData::savedQueries('auto-dialer', 'read');
        $adWriteQueries = PluginData::savedQueries('auto-dialer', 'write');
    }
} catch (\Throwable $e) {
}
$adUsers = $adRoles = [];
if (!$adManagerView) {
    try {
        $adUsers = $db->query("SELECT id, full_name, username FROM sys_users WHERE is_active = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $adRoles = $db->query("SELECT role_key FROM sys_roles WHERE role_key <> 'admin' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (\Throwable $e) {
    }
}

/** Number source, managers and result fields: the same on the new-campaign form and a campaign's settings. */
$adExtFields = static function (array $ext) use ($h, $isTr, $adReadQueries, $adWriteQueries, $adUsers, $adRoles): string {
    $querySelect = static function (string $name, string $selected, array $list) use ($h, $isTr): string {
        $o = '<select name="' . $name . '" class="form-control"><option value="">' . ($isTr ? '— Yok —' : '— None —') . '</option>';
        foreach ($list as $q) {
            $k = (string)$q['query_key'];
            $label = $k . ($q['description'] !== '' ? ' — ' . $q['description'] : '') . ' (' . $q['connection_name'] . ')';
            $o .= '<option value="' . $h($k) . '"' . ($selected === $k ? ' selected' : '') . '>' . $h($label) . '</option>';
        }
        return $o . '</select>';
    };
    $mu = array_filter(explode(',', (string)$ext['manager_users']));
    $mr = array_filter(explode(',', (string)$ext['manager_roles']));
    ob_start(); ?>
    <div class="u-grid-2 u-mt-12">
        <div class="form-group">
            <label class="form-label"><?php echo $isTr ? 'Numaralar nereden' : 'Numbers from'; ?></label>
            <select name="source_type" class="form-control">
                <option value="text"><?php echo $isTr ? 'Liste / CSV' : 'List / CSV'; ?></option>
                <option value="db" <?php echo $ext['source_type'] === 'db' ? 'selected' : ''; ?> <?php echo $adReadQueries ? '' : 'disabled'; ?>><?php echo $isTr ? 'Kayıtlı veritabanı sorgusu' : 'Saved database query'; ?></option>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label"><?php echo $isTr ? 'Kayıtlı okuma sorgusu' : 'Saved read query'; ?></label>
            <?php echo $querySelect('query_key', (string)($ext['query_key'] ?? ''), $adReadQueries); ?>
            <small class="u-hint">
                <a href="/external-dbs?tab=queries"><?php echo $isTr ? 'Entegrasyon → Veritabanı Bağlantıları → Kayıtlı Sorgular' : 'Integration → Database Connections → Saved Queries'; ?></a>
                <?php echo $isTr ? ' (sütunlar: phone, name, external_id, notes; :campaign)' : ' (columns: phone, name, external_id, notes; :campaign)'; ?>
            </small>
        </div>
    </div>
    <div class="form-group">
        <label class="form-label"><?php echo $isTr ? 'Çalışırken yeniden oku (dakika, 0 = yalnız başlatırken)' : 'Read again while running (minutes, 0 = only at start)'; ?></label>
        <input type="number" name="refresh_min" class="form-control u-maxw-200" min="0" max="1440" value="<?php echo (int)$ext['refresh_min']; ?>">
    </div>
    <div class="u-grid-2">
        <div class="form-group">
            <label class="form-label"><?php echo $isTr ? 'Yönetebilecek kullanıcılar' : 'Users who manage it'; ?></label>
            <select name="manager_users[]" class="form-control" multiple size="4">
                <?php foreach ($adUsers as $u): ?>
                    <option value="<?php echo (int)$u['id']; ?>" <?php echo in_array((string)$u['id'], $mu, true) ? 'selected' : ''; ?>><?php echo $h(($u['full_name'] ?: $u['username'])); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label"><?php echo $isTr ? 'Yönetebilecek roller' : 'Roles that manage it'; ?></label>
            <select name="manager_roles[]" class="form-control" multiple size="4">
                <?php foreach ($adRoles as $r): ?>
                    <option value="<?php echo $h($r); ?>" <?php echo in_array((string)$r, $mr, true) ? 'selected' : ''; ?>><?php echo $h($r); ?></option>
                <?php endforeach; ?>
            </select>
            <small class="u-hint"><?php echo $isTr ? 'Seçilenler kampanyayı Uygulamalar → Kampanyalar\'dan görür, başlatır, duraklatır ve sonuçlarını indirir. Yönetici her zaman görür.' : 'They see, start, pause and download it under Apps → Campaigns. Administrators always see it.'; ?></small>
        </div>
    </div>
    <div class="form-group">
        <label class="u-check-label">
            <input type="checkbox" name="webhook" value="1" class="u-check" <?php echo !empty($ext['webhook']) ? 'checked' : ''; ?>>
            <span><?php echo $isTr ? 'Her sonucu webhook olarak gönder (autodial.result; Bağlantılar / n8n / CRM)' : 'Send each result as a webhook (autodial.result; Connections / n8n / CRM)'; ?></span>
        </label>
    </div>
    <div class="form-group">
        <label class="form-label"><?php echo $isTr ? 'Sonucu geri yaz: kayıtlı yazma sorgusu (opsiyonel)' : 'Write the result back: saved write query (optional)'; ?></label>
        <?php echo $querySelect('writeback_key', (string)($ext['writeback_key'] ?? ''), $adWriteQueries); ?>
        <small class="u-hint">:result :attempts :duration :amd :agent :called_at :campaign :phone :name :external_id</small>
    </div>
    <?php if (!empty($ext['legacy_read_unmatched']) || !empty($ext['legacy_write_unmatched'])): ?>
        <div class="alert alert-warning u-mb-12 u-fs-12">
            <strong><?php echo $isTr ? 'Eski sürüm (1.3.x) SQL sorgusu korunuyor — Kayıtlı Sorgular ile eşleştirin:' : 'Legacy (1.3.x) SQL query preserved — map it to Saved Queries:'; ?></strong>
            <?php if (!empty($ext['legacy_read_unmatched'])): ?>
                <div class="u-mt-8">
                    <?php echo $isTr ? 'Okuma (Bağlantı #' . (int)$ext['legacy_db_id'] . '):' : 'Read (Connection #' . (int)$ext['legacy_db_id'] . '):'; ?>
                    <pre class="u-mono u-mt-8"><?php echo $h($ext['legacy_query_sql']); ?></pre>
                </div>
            <?php endif; ?>
            <?php if (!empty($ext['legacy_write_unmatched'])): ?>
                <div class="u-mt-8">
                    <?php echo $isTr ? 'Geri Yazma (Bağlantı #' . (int)$ext['legacy_writeback_db_id'] . '):' : 'Write-back (Connection #' . (int)$ext['legacy_writeback_db_id'] . '):'; ?>
                    <pre class="u-mono u-mt-8"><?php echo $h($ext['legacy_writeback_sql']); ?></pre>
                </div>
            <?php endif; ?>
            <div class="u-mt-8">
                <a href="/external-dbs?tab=queries"><?php echo $isTr ? 'Entegrasyon → Veritabanı Bağlantıları → Kayıtlı Sorgular sayfasında oluşturun' : 'Create it under Integration → Database Connections → Saved Queries'; ?></a>
            </div>
        </div>
    <?php endif; ?>
    <?php return (string)ob_get_clean();
};
$campaignNumbers = $selectedCampaign ? AutoDialerService::listNumbers($selectedCampId, reviewFirst: true) : [];

// Load destination options from PBX tables
$destOptions = [
    'queue'        => [],
    'ivr'          => [],
    'extension'    => [],
    'ring_group'   => [],
    'announcement' => [],
    'ai_app'       => [],
];

try {
    foreach ($db->query("SELECT id, queue_name, title FROM pbx_queues ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $q) {
        $destOptions['queue'][] = ['id' => (string)$q['id'], 'label' => ($q['title'] ?: $q['queue_name']) . ' (' . $q['queue_name'] . ')'];
    }
} catch (\Throwable $e) {
}
try {
    foreach ($db->query("SELECT id, title FROM pbx_ivrs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $ivr) {
        $destOptions['ivr'][] = ['id' => (string)$ivr['id'], 'label' => $ivr['title'] . ' (#' . $ivr['id'] . ')'];
    }
} catch (\Throwable $e) {
}
try {
    foreach ($db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 ORDER BY extension ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
        $destOptions['extension'][] = ['id' => (string)$u['extension'], 'label' => $u['extension'] . ' — ' . $u['full_name']];
    }
} catch (\Throwable $e) {
}
try {
    foreach ($db->query("SELECT id, name, group_number FROM pbx_ring_groups ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rg) {
        $destOptions['ring_group'][] = ['id' => (string)$rg['id'], 'label' => $rg['name'] . ' (' . $rg['group_number'] . ')'];
    }
} catch (\Throwable $e) {
}
try {
    foreach ($db->query("SELECT id, title FROM pbx_announcements ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $an) {
        $destOptions['announcement'][] = ['id' => (string)$an['id'], 'label' => $an['title']];
    }
} catch (\Throwable $e) {
}
try {
    foreach ($db->query("SELECT id, title, internal_number FROM pbx_ai_apps ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $ai) {
        $destOptions['ai_app'][] = ['id' => (string)$ai['id'], 'label' => $ai['title'] . (!empty($ai['internal_number']) ? ' (' . $ai['internal_number'] . ')' : '')];
    }
} catch (\Throwable $e) {
}

$soundOptions = [];
try {
    foreach ($db->query("SELECT title, audio_file FROM pbx_announcements WHERE audio_file IS NOT NULL AND audio_file != '' ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $snd) {
        $soundOptions[] = [
            'file'  => str_replace('custom/', '', (string)$snd['audio_file']),
            'title' => (string)$snd['title'],
        ];
    }
} catch (\Throwable $e) {
}

$amdArgsPreview = AsteriskSettingsService::amdDialplanArgs();
if (!$adManagerView) {
    $pluginTabs = [
        'ad-create' => ['label' => $isTr ? 'Yeni Kampanya' : 'New Campaign', 'icon' => 'fa-plus'],
        'ad-campaigns' => ['label' => $isTr ? 'Kampanyalar' : 'Campaigns', 'icon' => 'fa-bullhorn'],
    ];
    if ($selectedCampaign) {
        $pluginTabs['ad-results'] = ['label' => $isTr ? 'Numaralar ve Sonuçlar' : 'Numbers & Results', 'icon' => 'fa-address-book'];
        if (isset($_GET['campaign_id'])) {
            $pluginDefaultTab = 'ad-results';
        }
    }
}
?>

<?php if (!empty($adLegacyUnmatched)): ?>
<div class="alert alert-warning u-mb-16">
    <i class="fas fa-triangle-exclamation"></i>
    <strong><?php echo $isTr ? 'Bazı kampanyalar eski 1.3.x veritabanı sorgularını bekliyor:' : 'Some campaigns still have unmapped legacy 1.3.x SQL queries:'; ?></strong>
    <?php echo $isTr ? 'Yeni sürüm güvenliği için sorguları' : 'Save matching queries under'; ?>
    <a href="/external-dbs?tab=queries"><strong><?php echo $isTr ? 'Entegrasyon → Veritabanı Bağlantıları → Kayıtlı Sorgular' : 'Integration → Database Connections → Saved Queries'; ?></strong></a>
    <?php echo $isTr ? 'altında oluşturun:' : 'to resume DB import/write-back:'; ?>
    <ul class="u-mt-8 u-mb-0">
        <?php foreach ($adLegacyUnmatched as $ucid => $uext): ?>
            <li><a href="<?php echo $adBase; ?>?campaign_id=<?php echo (int)$ucid; ?>#ad-results"><strong>#<?php echo (int)$ucid; ?> · <?php echo $h($uext['campaign_name']); ?></strong></a></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (!$adManagerView): ?>
<section id="ad-create" class="u-pt-16 u-mb-20">
<div class="alert alert-info u-mb-20 u-flex-gap u-wrap u-ai-center u-jc-space-between">
    <div>
        <i class="fas fa-robot"></i>
        <strong><?php echo $isTr ? 'Global AMD Parametreleri:' : 'Global AMD Parameters:'; ?></strong>
        <code>AMD(<?php echo $h($amdArgsPreview); ?>)</code>
        <span class="text-muted u-fs-12">
            (<?php echo $isTr ? 'Sistem → Santral Ayarları → AMD sekmesinden düzenlenebilir' : 'Configurable under System → PBX Settings → AMD tab'; ?>)
        </span>
    </div>
    <div class="u-flex-gap u-wrap">
        <a href="/asterisk-settings" class="btn btn-secondary btn-sm">
            <i class="fas fa-sliders"></i> <?php echo $isTr ? 'Global AMD Ayarları' : 'Global AMD Settings'; ?>
        </a>
        <form method="POST" class="u-m-0">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="autodial_action" value="tick_now">
            <button type="submit" class="btn btn-primary btn-sm">
                <i class="fas fa-bolt"></i> <?php echo $isTr ? 'Arama Döngüsünü Şimdi Tetikle' : 'Run Dialer Cycle Now'; ?>
            </button>
        </form>
    </div>
</div>

    <h2 class="u-fs-16 u-m-0-0-12">
        <?php echo $isTr ? 'Yeni Otomatik Arama Kampanyası Oluştur' : 'Create Outbound Auto-Dial Campaign'; ?>
    </h2>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
        <input type="hidden" name="autodial_action" value="create_campaign">

        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Kampanya Adı *' : 'Campaign Name *'; ?></label>
                <input type="text" name="name" class="form-control" placeholder="<?php echo $isTr ? 'Örn: Ekim Tahsilat / Randevu Teyit' : 'e.g. October Survey Campaign'; ?>" required>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Canlı Kişi (HUMAN) Hedef Tipi *' : 'Target Destination Type (HUMAN) *'; ?></label>
                <select name="dest_type" id="ad_dest_type" class="form-control" onchange="updateAutoDialDestOptions()">
                    <option value="queue"><?php echo $isTr ? 'Çağrı Kuyruğu (Queue)' : 'Call Queue'; ?></option>
                    <option value="ivr"><?php echo $isTr ? 'IVR (Sesli Yanıt)' : 'IVR Menu'; ?></option>
                    <option value="extension"><?php echo $isTr ? 'Dahili Abone (Extension)' : 'Extension'; ?></option>
                    <option value="ring_group"><?php echo $isTr ? 'Çağrı Grubu (Ring Group)' : 'Ring Group'; ?></option>
                    <option value="announcement"><?php echo $isTr ? 'Anons (Announcement)' : 'Announcement'; ?></option>
                    <option value="ai_app"><?php echo $isTr ? 'AI Uygulaması (Sesli Bot)' : 'AI Application'; ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Aktarılacak Hedef *' : 'Target Destination *'; ?></label>
                <select name="dest_id" id="ad_dest_id" class="form-control" required></select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Kampanya Caller ID (Opsiyonel)' : 'Campaign Caller ID (Optional)'; ?></label>
                <input type="text" name="caller_id" class="form-control" placeholder="<?php echo $isTr ? 'Boş = Varsayılan Caller ID' : 'Blank = Default Caller ID'; ?>">
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Maks. Eşzamanlı Çağrı' : 'Max Concurrent Calls'; ?></label>
                <input type="number" name="max_concurrent" class="form-control" value="2" min="1" max="50" required>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Tekrar Deneme Sayısı (Meşgul/Cevapsız)' : 'Max Retries (Busy/No Answer)'; ?></label>
                <input type="number" name="max_retries" class="form-control" value="2" min="0" max="10" required>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Tekrar Deneme Aralığı (Saniye)' : 'Retry Interval (Seconds)'; ?></label>
                <input type="number" name="retry_interval_sec" class="form-control" value="300" min="30" max="86400" required>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Telesekreter (MACHINE) Çıkarsa' : 'On Answering Machine (MACHINE)'; ?></label>
                <select name="amd_machine_action" id="ad_machine_action" class="form-control" onchange="toggleMachineSoundField()">
                    <option value="hangup"><?php echo $isTr ? 'Doğrudan Kapat (Hangup)' : 'Hangup Immediately'; ?></option>
                    <option value="play_sound"><?php echo $isTr ? 'Bip Bekle & Sesli Mesaj Bırak (Playback)' : 'Wait for Beep & Leave Audio Message'; ?></option>
                </select>
            </div>

            <div class="form-group" id="ad_machine_sound_wrap" style="display: none;">
                <label class="form-label"><?php echo $isTr ? 'Telesekretere Bırakılacak Ses Kaydı' : 'Voicemail Drop Sound File'; ?></label>
                <select name="amd_machine_sound" class="form-control">
                    <option value=""><?php echo $isTr ? '— Ses Dosyası Seçin —' : '— Select Sound File —'; ?></option>
                    <?php foreach ($soundOptions as $so): ?>
                        <option value="<?php echo $h($so['file']); ?>"><?php echo $h($so['title'] . ' (' . $so['file'] . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="u-flex-gap u-wrap u-mt-12">
            <label class="u-d-inline-flex u-ai-center u-gap-8 u-pointer u-fw-600">
                <input type="checkbox" name="amd_enabled" value="1" checked>
                <span><?php echo $isTr ? 'AMD (Telesekreter Tespiti) Aktif' : 'Enable Answering Machine Detection (AMD)'; ?></span>
            </label>

            <label class="u-d-inline-flex u-ai-center u-gap-8 u-pointer u-fw-600">
                <input type="checkbox" name="queue_free_agent_pacing" value="1" checked>
                <span><?php echo $isTr ? 'Kuyruk Boşta Operatör Kontrolü (Hedef Kuyruk ise sadece boşta operatör sayısı kadar arama başlat)' : 'Queue Free-Agent Pacing (Only dial when free queue agents are available)'; ?></span>
            </label>
        </div>

        <div class="form-group u-mt-12">
            <label class="form-label"><?php echo $isTr ? 'Başlangıç Numara Listesi (Her satıra: Numara, İsim, Not)' : 'Initial Phone Numbers (One per line: Number, Name, Notes)'; ?></label>
            <textarea name="numbers_bulk" class="form-control" rows="4" placeholder="05321112233, Ahmet Yılmaz, Ekim Faturası&#10;05442223344, Ayşe Demir, Randevu Teyit"></textarea>
        </div>

        <?php echo $adExtFields(AutoDialerService::campaignExt(0)); ?>

        <div class="u-mt-16 u-d-flex u-jc-flex-end">
            <button type="submit" class="btn btn-primary">
                <i class="fas fa-plus"></i> <?php echo $isTr ? 'Kampanyayı Oluştur' : 'Create Campaign'; ?>
            </button>
        </div>
    </form>
</section>

<?php endif; ?>

<section id="ad-campaigns" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">
        <?php echo $isTr ? 'Kampanyalar' : 'Campaigns'; ?>
        <span class="badge badge-secondary u-fs-11 u-ml-8"><?php echo count($campaigns); ?></span>
    </h2>
    <?php echo uiTableOpen([
        'ID',
        $isTr ? 'Kampanya' : 'Campaign',
        $isTr ? 'Durum' : 'Status',
        $isTr ? 'Hedef' : 'Destination',
        'AMD',
        $isTr ? 'Kuyruk Hız Kontrolü' : 'Queue Pacing',
        $isTr ? 'İlerleme (Toplam / Bekleyen / İnsan / Telesekreter / Hata)' : 'Progress (Total / Pending / Human / Machine / Failed)',
        $isTr ? 'İşlemler' : 'Actions',
    ]); ?>
                <?php if (empty($campaigns)): ?>
                    <?php echo uiTableEmptyRow(8, $isTr ? 'Henüz oluşturulmuş bir kampanya yok.' : 'No campaigns created yet.', 'fa-phone-volume'); ?>
                <?php else: ?>
                    <?php foreach ($campaigns as $c): ?>
                        <?php
                        $cid = (int)$c['id'];
                        $st = (string)$c['status'];
                        $badgeClass = $st === 'running' ? 'badge-success' : ($st === 'completed' ? 'badge-info' : 'badge-warning');
                        ?>
                        <tr <?php echo $cid === $selectedCampId ? 'class="active"' : ''; ?>>
                            <td><strong>#<?php echo $cid; ?></strong></td>
                            <td>
                                <a href="<?php echo $adBase; ?>?campaign_id=<?php echo $cid; ?>#ad-results" class="u-fw-600">
                                    <?php echo $h($c['name']); ?>
                                </a>
                                <?php if (isset($adLegacyUnmatched[$cid])): ?>
                                    <span class="badge badge-warning u-ml-4"><?php echo $isTr ? 'Sorgu eşlenmedi' : 'Unmapped SQL'; ?></span>
                                <?php endif; ?>
                                <div class="text-muted u-fs-11">
                                    <?php echo $isTr ? 'Eşzamanlı:' : 'Concurrent:'; ?> <?php echo (int)$c['max_concurrent']; ?> |
                                    <?php echo $isTr ? 'Tekrar:' : 'Retries:'; ?> <?php echo (int)$c['max_retries']; ?>
                                </div>
                            </td>
                            <td><span class="badge <?php echo $badgeClass; ?>"><?php echo $h(strtoupper($st)); ?></span></td>
                            <td><code><?php echo $h($c['dest_type'] . ':' . $c['dest_id']); ?></code></td>
                            <td>
                                <?php if (!empty($c['amd_enabled'])): ?>
                                    <span class="badge badge-info">ON (<?php echo $h($c['amd_machine_action']); ?>)</span>
                                <?php else: ?>
                                    <span class="badge badge-secondary">OFF</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($c['dest_type'] === 'queue' && !empty($c['queue_free_agent_pacing'])): ?>
                                    <span class="badge badge-success">
                                        <?php echo $isTr ? 'Aktif (Boşta: ' : 'On (Free: '; ?><?php echo AutoDialerService::countAvailableQueueAgents((string)$c['dest_id']); ?>)
                                    </span>
                                <?php else: ?>
                                    <span class="badge badge-secondary">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge badge-secondary" title="Total"><?php echo (int)$c['total_numbers']; ?></span>
                                <span class="badge badge-warning" title="Pending"><?php echo (int)$c['pending_count']; ?> <?php echo $isTr ? 'bekleyen' : 'pending'; ?></span>
                                <span class="badge badge-info"><?php echo (int)$c['dialing_count']; ?> <?php echo $isTr ? 'aktif deneme' : 'active attempts'; ?></span>
                                <?php if ((int) $c['ami_unconfirmed_count'] > 0): ?>
                                    <span class="badge badge-warning"><?php echo (int) $c['ami_unconfirmed_count']; ?> <?php echo $isTr ? 'AMI yanıtı doğrulanmadı' : 'AMI reply unconfirmed'; ?></span>
                                <?php endif; ?>
                                <?php if ((int) $c['ami_unavailable_count'] > 0): ?>
                                    <span class="badge badge-danger"><?php echo (int) $c['ami_unavailable_count']; ?> <?php echo $isTr ? 'AMI erişim hatası' : 'AMI unavailable'; ?></span>
                                <?php endif; ?>
                                <?php if ((int) $c['review_count'] > 0): ?>
                                    <a class="badge badge-warning" href="<?php echo $adBase; ?>?campaign_id=<?php echo $cid; ?>#ad-results"><?php echo (int) $c['review_count']; ?> <?php echo $isTr ? 'inceleme bekliyor' : 'awaiting review'; ?></a>
                                <?php endif; ?>
                                <span class="badge badge-success" title="Human"><?php echo (int)$c['human_count']; ?> HUMAN</span>
                                <span class="badge badge-info" title="Machine"><?php echo (int)$c['machine_count']; ?> MACHINE</span>
                                <span class="badge badge-danger" title="Failed"><?php echo (int)$c['failed_count']; ?> <?php echo $isTr ? 'hata' : 'failed'; ?></span>
                            </td>
                            <td>
                                <div class="u-flex-gap u-wrap">
                                    <form method="POST" class="u-m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="set_status">
                                        <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                                        <?php if ($st === 'running'): ?>
                                            <input type="hidden" name="new_status" value="paused">
                                            <button type="submit" class="btn btn-warning btn-sm" title="<?php echo $isTr ? 'Duraklat' : 'Pause'; ?>">
                                                <i class="fas fa-pause"></i>
                                            </button>
                                        <?php else: ?>
                                            <input type="hidden" name="new_status" value="running">
                                            <button type="submit" class="btn btn-success btn-sm" title="<?php echo $isTr ? 'Başlat' : 'Start'; ?>">
                                                <i class="fas fa-play"></i>
                                            </button>
                                        <?php endif; ?>
                                    </form>

                                    <a href="<?php echo $adBase; ?>?campaign_id=<?php echo $cid; ?>#ad-results" class="btn btn-secondary btn-sm" title="<?php echo $isTr ? 'Numaralar & Sonuçlar' : 'Numbers & Results'; ?>">
                                        <i class="fas fa-list-ol"></i>
                                    </a>

                                    <form method="POST" class="u-m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="export_csv">
                                        <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm" title="CSV"><i class="fas fa-file-csv"></i></button>
                                    </form>

                                    <form method="POST" class="u-m-0">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="reset_numbers">
                                        <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                                        <input type="hidden" name="only_failed" value="1">
                                        <button type="submit" class="btn btn-secondary btn-sm" title="<?php echo $isTr ? 'Başarısızları Tekrar Sıraya Al' : 'Retry Failed Numbers'; ?>">
                                            <i class="fas fa-rotate-right"></i>
                                        </button>
                                    </form>

                                    <?php if (!$adManagerView): ?>
                                    <form method="POST" class="u-m-0" onsubmit="return confirm('<?php echo $isTr ? 'Kampanya ve tüm arama kayıtları silinsin mi?' : 'Delete campaign and all its numbers?'; ?>');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="delete_campaign">
                                        <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="<?php echo $isTr ? 'Sil' : 'Delete'; ?>">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
    <?php echo uiTableClose(); ?>
</section>

<?php if ($selectedCampaign): ?>
<section id="ad-results" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">
        <?php echo $isTr ? 'Kampanya Numaraları ve Arama Sonuçları:' : 'Campaign Numbers &amp; Call Results:'; ?>
        #<?php echo (int)$selectedCampaign['id']; ?> · <?php echo $h($selectedCampaign['name']); ?>
    </h2>
    <div class="u-flex-gap u-wrap u-mb-12">
            <?php if ($selectedExt['source_type'] === 'db'): ?>
                <form method="POST" class="u-m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                    <input type="hidden" name="autodial_action" value="import_db">
                    <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                    <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-database"></i> <?php echo $isTr ? 'Kaynağı şimdi oku' : 'Read the source now'; ?></button>
                </form>
            <?php endif; ?>
            <form method="POST" class="u-m-0">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="autodial_action" value="export_csv">
                <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-download"></i> <?php echo $isTr ? 'Sonuçları CSV İndir' : 'Export Results CSV'; ?></button>
            </form>
    </div>

    <?php if ($selectedExt['source_type'] === 'db'): ?>
        <div class="u-p-12 u-fs-12">
            <i class="fas fa-database"></i>
            <?php echo $isTr ? 'Son okuma:' : 'Last read:'; ?> <?php echo $h($selectedExt['last_refresh_at'] ?? '—'); ?>
            <?php if ((string)$selectedExt['last_error'] !== ''): ?>
                <span class="badge badge-danger"><?php echo $h($selectedExt['last_error']); ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (!$adManagerView): ?>
        <details class="u-p-12"<?php echo (!empty($selectedExt['legacy_read_unmatched']) || !empty($selectedExt['legacy_write_unmatched'])) ? ' open' : ''; ?>>
            <summary class="u-fw-700"><i class="fas fa-sliders u-primary"></i> <?php echo $isTr ? 'Kaynak, yöneticiler ve sonuçlar' : 'Source, managers and results'; ?></summary>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                <input type="hidden" name="autodial_action" value="save_campaign_ext">
                <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                <?php echo $adExtFields($selectedExt); ?>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> <?php echo $isTr ? 'Kaydet' : 'Save'; ?></button>
            </form>
        </details>
    <?php endif; ?>
    <form method="POST" enctype="multipart/form-data" class="u-pb-16 u-border-bottom-1-solid-border-color u-mb-16">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
        <input type="hidden" name="autodial_action" value="add_numbers">
        <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">

        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Yeni Numara Ekle (Numara, İsim, Not)' : 'Add Numbers (Number, Name, Notes)'; ?></label>
                <textarea name="numbers_bulk" class="form-control" rows="2" placeholder="05321112233, Mehmet Kaya, Not"></textarea>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'veya CSV Dosyası Yükle' : 'or Upload CSV File'; ?></label>
                <input type="file" name="numbers_csv" accept=".csv,.txt" class="form-control">
                <div class="u-mt-10 u-d-flex u-jc-flex-end">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="fas fa-upload"></i> <?php echo $isTr ? 'Numaraları Kampanyaya Ekle' : 'Add Numbers to Campaign'; ?>
                    </button>
                </div>
            </div>
        </div>
    </form>

    <?php echo uiTableOpen([
        'ID',
        $isTr ? 'Telefon' : 'Phone',
        $isTr ? 'Kişi / Not' : 'Contact / Notes',
        $isTr ? 'Durum' : 'Status',
        $isTr ? 'Deneme' : 'Attempts',
        $isTr ? 'Çağrı Sonucu' : 'Call Result',
        $isTr ? 'AMD Sonucu' : 'AMD Status',
        $isTr ? 'AMD Nedeni' : 'AMD Cause',
        $isTr ? 'Temsilci' : 'Agent',
        $isTr ? 'Süre (sn)' : 'Duration (s)',
        $isTr ? 'Son Deneme' : 'Last Attempt',
    ]); ?>
                <?php if (empty($campaignNumbers)): ?>
                    <?php echo uiTableEmptyRow(11, $isTr ? 'Bu kampanyada henüz numara yok.' : 'No numbers in this campaign yet.', 'fa-list'); ?>
                <?php else: ?>
                    <?php foreach ($campaignNumbers as $n): ?>
                        <?php
                        $nSt = (string)$n['status'];
                        $nBadge = $nSt === 'completed' ? 'badge-success' : ($nSt === 'failed' ? 'badge-danger' : (in_array($nSt, ['dialing', 'answered'], true) ? 'badge-info' : 'badge-warning'));
                        $amdSt = (string)$n['amd_status'];
                        $amdBadge = $amdSt === 'HUMAN' ? 'badge-success' : ($amdSt === 'MACHINE' ? 'badge-warning' : 'badge-secondary');
                        ?>
                        <tr>
                            <td>#<?php echo (int)$n['id']; ?></td>
                            <td>
                                <strong><code><?php echo $h($n['phone_number']); ?></code></strong>
                                <?php if ($n['external_id'] !== ''): ?><div class="text-muted u-fs-11">ID <?php echo $h($n['external_id']); ?></div><?php endif; ?>
                                <?php if ($n['report_error'] !== ''): ?><div class="u-fs-11 u-danger" title="<?php echo $h($n['report_error']); ?>"><i class="fas fa-triangle-exclamation"></i> <?php echo $isTr ? 'Geri yazılamadı' : 'Write-back failed'; ?></div><?php endif; ?>
                            </td>
                            <td>
                                <?php echo $h($n['contact_name']); ?>
                                <?php if (!empty($n['notes'])): ?>
                                    <div class="text-muted u-fs-11"><?php echo $h($n['notes']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?php echo $nBadge; ?>"><?php echo $h(strtoupper($nSt)); ?></span></td>
                            <td><?php echo (int)$n['attempts']; ?></td>
                            <td>
                                <code><?php echo $h($n['call_result'] ?: '—'); ?></code>
                                <?php if ($nSt === 'review'): ?>
                                    <form method="POST" class="u-mt-8">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="close_attempt_review">
                                        <input type="hidden" name="campaign_id" value="<?php echo $selectedCampId; ?>">
                                        <input type="hidden" name="number_id" value="<?php echo (int) $n['id']; ?>">
                                        <input type="hidden" name="attempt" value="<?php echo (int) $n['attempts']; ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm"><?php echo $isTr ? 'Yeniden aramadan kapat' : 'Close without redial'; ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($amdSt !== ''): ?>
                                    <span class="badge <?php echo $amdBadge; ?>"><?php echo $h($amdSt); ?></span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td class="u-fs-11"><code><?php echo $h($n['amd_cause'] ?: '—'); ?></code></td>
                            <td><?php echo $h($n['agent'] ?: '—'); ?></td>
                            <td><?php echo (int)$n['duration']; ?>s</td>
                            <td class="u-fs-12"><?php echo $h($n['last_attempt_at'] ?: '—'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
    <?php echo uiTableClose(); ?>
</section>
<?php endif; ?>

<script>
const AUTO_DIAL_DEST_OPTIONS = <?php echo json_encode($destOptions, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;

function updateAutoDialDestOptions() {
    const typeSel = document.getElementById('ad_dest_type');
    const idSel = document.getElementById('ad_dest_id');
    if (!typeSel || !idSel) return;
    const list = AUTO_DIAL_DEST_OPTIONS[typeSel.value] || [];
    idSel.innerHTML = '';
    if (list.length === 0) {
        const opt = document.createElement('option');
        opt.value = '';
        opt.textContent = '—';
        idSel.appendChild(opt);
        return;
    }
    list.forEach(item => {
        const opt = document.createElement('option');
        opt.value = item.id;
        opt.textContent = item.label;
        idSel.appendChild(opt);
    });
}

function toggleMachineSoundField() {
    const actSel = document.getElementById('ad_machine_action');
    const wrap = document.getElementById('ad_machine_sound_wrap');
    if (!actSel || !wrap) return;
    wrap.style.display = (actSel.value === 'play_sound') ? 'block' : 'none';
}

document.addEventListener('DOMContentLoaded', () => {
    updateAutoDialDestOptions();
    toggleMachineSoundField();
});
updateAutoDialDestOptions();
</script>
