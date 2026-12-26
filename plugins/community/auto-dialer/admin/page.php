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

/** Calling window, pacing, Caller ID pool, Press-1/DTMF, smart retries, fallback, source, managers and results. */
$adExtFields = static function (array $ext) use ($h, $isTr, $adReadQueries, $adWriteQueries, $adUsers, $adRoles, $soundOptions): string {
    $querySelect = static function (string $name, string $selected, array $list) use ($h, $isTr): string {
        $o = '<select name="' . $name . '" class="form-control"><option value="">' . ($isTr ? '— Yok —' : '— None —') . '</option>';
        foreach ($list as $q) {
            $k = (string)$q['query_key'];
            $label = $k . ($q['description'] !== '' ? ' — ' . $q['description'] : '') . ' (' . $q['connection_name'] . ')';
            $o .= '<option value="' . $h($k) . '"' . ($selected === $k ? ' selected' : '') . '>' . $h($label) . '</option>';
        }
        return $o . '</select>';
    };
    $digitSelect = static function (string $name, string $selected, string $emptyLabel) use ($h): string {
        $o = '<select name="' . $name . '" class="form-control"><option value="">' . $h($emptyLabel) . '</option>';
        foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'] as $d) {
            $o .= '<option value="' . $h($d) . '"' . ($selected === $d ? ' selected' : '') . '>' . $h($d) . '</option>';
        }
        return $o . '</select>';
    };
    $mu = array_filter(explode(',', (string)$ext['manager_users']));
    $mr = array_filter(explode(',', (string)$ext['manager_roles']));
    $schedDays = array_filter(explode(',', AutoDialerCampaignPolicy::normalizeDays($ext['schedule_days'] ?? '')));
    $dayLabels = $isTr
        ? ['1' => 'Pzt', '2' => 'Sal', '3' => 'Çar', '4' => 'Per', '5' => 'Cum', '6' => 'Cmt', '7' => 'Paz']
        : ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];
    ob_start(); ?>
    <div class="u-mt-12 u-pb-12 u-border-bottom-1-solid-border-color">
        <div class="u-fw-700 u-mb-8"><i class="fas fa-calendar-clock u-primary"></i> <?php echo $isTr ? 'Çalışma Saatleri ve Zamanlama Penceresi' : 'Calling Window &amp; Schedule'; ?></div>
        <div class="form-group">
            <label class="form-label"><?php echo $isTr ? 'Arama Günleri (boş = her gün)' : 'Allowed Days (empty = every day)'; ?></label>
            <div class="u-flex-gap u-wrap">
                <?php foreach ($dayLabels as $dNum => $dLabel): ?>
                    <label class="u-d-inline-flex u-ai-center u-gap-6 u-pointer">
                        <input type="checkbox" name="schedule_days[]" value="<?php echo $dNum; ?>" <?php echo in_array((string)$dNum, $schedDays, true) ? 'checked' : ''; ?>>
                        <span><?php echo $h($dLabel); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Günlük Başlangıç Saati' : 'Daily Start Time'; ?></label>
                <input type="time" name="schedule_start_time" class="form-control" value="<?php echo $h($ext['schedule_start_time'] ?? ''); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Günlük Bitiş Saati' : 'Daily End Time'; ?></label>
                <input type="time" name="schedule_end_time" class="form-control" value="<?php echo $h($ext['schedule_end_time'] ?? ''); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Kampanya Başlangıç Tarihi' : 'Campaign Start Date'; ?></label>
                <input type="date" name="schedule_start_date" class="form-control" value="<?php echo $h($ext['schedule_start_date'] ?? ''); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Kampanya Bitiş Tarihi' : 'Campaign End Date'; ?></label>
                <input type="date" name="schedule_end_date" class="form-control" value="<?php echo $h($ext['schedule_end_date'] ?? ''); ?>">
            </div>
        </div>
    </div>

    <div class="u-mt-12 u-pb-12 u-border-bottom-1-solid-border-color">
        <div class="u-fw-700 u-mb-8"><i class="fas fa-gauge-high u-primary"></i> <?php echo $isTr ? 'Arama Hızı (CPM), Caller ID Havuzu ve Akıllı Tekrar Arama' : 'Rate Limit (CPM), Caller ID Pool &amp; Smart Retries'; ?></div>
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Dakika Başı Maks. Arama (CPM, 0 = sınırsız)' : 'Max Calls Per Minute (CPM, 0 = unlimited)'; ?></label>
                <input type="number" name="max_cpm" class="form-control" min="0" max="600" value="<?php echo (int)($ext['max_cpm'] ?? 0); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Caller ID Havuzu (Rotasyon — virgül veya satırla)' : 'Caller ID Pool (Round-robin — comma or newline separated)'; ?></label>
                <textarea name="caller_id_pool" class="form-control" rows="2" placeholder="08501234501&#10;08501234502"><?php echo $h($ext['caller_id_pool'] ?? ''); ?></textarea>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Meşgul (BUSY) Tekrar Bekleme (sn, 0 = varsayılan)' : 'Retry Delay on BUSY (sec, 0 = default)'; ?></label>
                <input type="number" name="retry_busy_sec" class="form-control" min="0" max="86400" value="<?php echo (int)($ext['retry_busy_sec'] ?? 0); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Cevapsız (NOANSWER) Tekrar Bekleme (sn, 0 = varsayılan)' : 'Retry Delay on NOANSWER (sec, 0 = default)'; ?></label>
                <input type="number" name="retry_noanswer_sec" class="form-control" min="0" max="86400" value="<?php echo (int)($ext['retry_noanswer_sec'] ?? 0); ?>">
            </div>
        </div>
        <label class="u-check-label">
            <input type="checkbox" name="retry_machine" value="1" class="u-check" <?php echo !empty($ext['retry_machine']) ? 'checked' : ''; ?>>
            <span><?php echo $isTr ? 'Telesekreter (MACHINE + Kapat) tespit edilirse tekrar dene' : 'Retry when AMD detects Answering Machine (with Hangup action)'; ?></span>
        </label>
    </div>

    <div class="u-mt-12 u-pb-12 u-border-bottom-1-solid-border-color">
        <div class="u-fw-700 u-mb-8"><i class="fas fa-hashtag u-primary"></i> <?php echo $isTr ? 'Press-1 / Etkileşimli DTMF ve Çağrı İçi DNC Çıkışı' : 'Press-1 / Interactive DTMF &amp; In-Call DNC Opt-Out'; ?></div>
        <div class="form-group">
            <label class="u-check-label">
                <input type="checkbox" name="dtmf_enabled" value="1" class="u-check" <?php echo !empty($ext['dtmf_enabled']) ? 'checked' : ''; ?>>
                <span><?php echo $isTr ? 'Canlı cevapta ses kaydı çal ve basılan tuşu kaydet (Press-1 / Anket / Opt-Out)' : 'Play prompt on human answer and capture keypress (Press-1 / Survey / Opt-Out)'; ?></span>
            </label>
        </div>
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Etkileşimli Ses Kaydı' : 'Interactive Prompt Sound'; ?></label>
                <select name="dtmf_sound" class="form-control">
                    <option value=""><?php echo $isTr ? '— Bip (Varsayılan) —' : '— Beep (Default) —'; ?></option>
                    <?php foreach ($soundOptions as $so): ?>
                        <option value="<?php echo $h($so['file']); ?>" <?php echo ((string)($ext['dtmf_sound'] ?? '') === $so['file']) ? 'selected' : ''; ?>><?php echo $h($so['title'] . ' (' . $so['file'] . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Tuş Bekleme Süresi (sn)' : 'Keypress Timeout (sec)'; ?></label>
                <input type="number" name="dtmf_timeout_sec" class="form-control" min="3" max="30" value="<?php echo (int)($ext['dtmf_timeout_sec'] ?? 8); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Hedefe Bağlama Tuşu (boş = yalnız anket/kayıt)' : 'Connect-to-Destination Digit (blank = survey-only)'; ?></label>
                <?php echo $digitSelect('dtmf_connect_digit', (string)($ext['dtmf_connect_digit'] ?? ''), $isTr ? '— Yok (Yalnız Tuş Kaydet) —' : '— None (Survey Only) —'); ?>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'DNC Kara Listeye Ekleme Tuşu (Opt-Out)' : 'DNC Opt-Out Digit'; ?></label>
                <?php echo $digitSelect('dtmf_optout_digit', (string)($ext['dtmf_optout_digit'] ?? ''), $isTr ? '— Kapalı —' : '— Disabled —'); ?>
            </div>
        </div>
    </div>

    <div class="u-mt-12 u-pb-12 u-border-bottom-1-solid-border-color">
        <div class="u-fw-700 u-mb-8"><i class="fas fa-paper-plane u-primary"></i> <?php echo $isTr ? 'Ulaşılamayan Çağrı Fallback (Webhook / SMS / WhatsApp)' : 'Unreachable Call Fallback (Webhook / SMS / WhatsApp)'; ?></div>
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Fallback Kanalı' : 'Fallback Channel'; ?></label>
                <select name="fallback_channel" class="form-control">
                    <option value=""><?php echo $isTr ? '— Kapalı —' : '— Disabled —'; ?></option>
                    <option value="webhook" <?php echo ((string)($ext['fallback_channel'] ?? '') === 'webhook') ? 'selected' : ''; ?>>Webhook (n8n / CRM)</option>
                    <option value="sms" <?php echo ((string)($ext['fallback_channel'] ?? '') === 'sms') ? 'selected' : ''; ?>>SMS (autodial.result → fallback.channel=sms)</option>
                    <option value="whatsapp" <?php echo ((string)($ext['fallback_channel'] ?? '') === 'whatsapp') ? 'selected' : ''; ?>>WhatsApp (autodial.result → fallback.channel=whatsapp)</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Fallback Mesaj Şablonu ({name}, {phone}, {notes}, {result})' : 'Fallback Message Template ({name}, {phone}, {notes}, {result})'; ?></label>
                <textarea name="fallback_template" class="form-control" rows="2" placeholder="<?php echo $isTr ? 'Merhaba {name}, size ulaşamadık. {notes}' : 'Hello {name}, we could not reach you. {notes}'; ?>"><?php echo $h($ext['fallback_template'] ?? ''); ?></textarea>
            </div>
        </div>
    </div>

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
        <small class="u-hint">:result :attempts :duration :amd :dtmf :agent :called_at :campaign :phone :name :external_id :fallback_message</small>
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
$campaignAttempts = $selectedCampaign ? AutoDialerService::listAttempts($selectedCampId, 100) : [];
$adCampaignExtMap = [];
foreach ($campaigns as $cRow) {
    $adCampaignExtMap[(int)$cRow['id']] = AutoDialerService::campaignExt((int)$cRow['id']);
}
$dncSearch = trim((string)($_GET['dnc_q'] ?? ''));
$dncEntries = !$adManagerView ? AutoDialerService::listDnc(500, $dncSearch) : [];
$dncTotal = !$adManagerView ? AutoDialerService::countDnc() : 0;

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

$amdArgsPreview = AsteriskSettingsService::amdDialplanArgs();
if (!$adManagerView) {
    $pluginTabs = [
        'ad-create' => ['label' => $isTr ? 'Yeni Kampanya' : 'New Campaign', 'icon' => 'fa-plus'],
        'ad-campaigns' => ['label' => $isTr ? 'Kampanyalar' : 'Campaigns', 'icon' => 'fa-bullhorn'],
        'ad-dnc' => ['label' => $isTr ? 'DNC Kara Liste' : 'DNC List', 'icon' => 'fa-ban'],
    ];
    if ($selectedCampaign) {
        $pluginTabs['ad-results'] = ['label' => $isTr ? 'Numaralar ve Sonuçlar' : 'Numbers & Results', 'icon' => 'fa-address-book'];
        if (isset($_GET['campaign_id'])) {
            $pluginDefaultTab = 'ad-results';
        }
    }
    $postedAction = (string)($_POST['autodial_action'] ?? '');
    if (isset($_GET['dnc_q']) || in_array($postedAction, ['add_dnc', 'import_dnc', 'delete_dnc'], true)) {
        $pluginDefaultTab = 'ad-dnc';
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
        $isTr ? 'Kampanya' : 'Campaign',
        $isTr ? 'Durum' : 'Status',
        $isTr ? 'Hedef' : 'Destination',
        'AMD',
        $isTr ? 'Kuyruk Hız Kontrolü' : 'Queue Pacing',
        $isTr ? 'İlerleme (Toplam / Bekleyen / İnsan / Telesekreter / Hata)' : 'Progress (Total / Pending / Human / Machine / Failed)',
        $isTr ? 'İşlemler' : 'Actions',
    ]); ?>
                <?php if (empty($campaigns)): ?>
                    <?php echo uiTableEmptyRow(7, $isTr ? 'Henüz oluşturulmuş bir kampanya yok.' : 'No campaigns created yet.', 'fa-phone-volume'); ?>
                <?php else: ?>
                    <?php foreach ($campaigns as $c): ?>
                        <?php
                        $cid = (int)$c['id'];
                        $st = (string)$c['status'];
                        $cext = $adCampaignExtMap[$cid] ?? AutoDialerService::campaignExt($cid);
                        $inSchedule = AutoDialerCampaignPolicy::isWithinSchedule($cext);
                        $schedLabel = AutoDialerCampaignPolicy::scheduleSummary($cext, $isTr);
                        $poolCount = count(AutoDialerCampaignPolicy::parseCallerIdPool((string)($cext['caller_id_pool'] ?? '')));
                        $badgeClass = $st === 'running' ? 'badge-success' : ($st === 'completed' ? 'badge-info' : 'badge-warning');
                        ?>
                        <tr <?php echo $cid === $selectedCampId ? 'class="active"' : ''; ?>>
                            <td>
                                <a href="<?php echo $adBase; ?>?campaign_id=<?php echo $cid; ?>#ad-results" class="u-fw-600">
                                    <?php echo $h($c['name']); ?>
                                </a>
                                <?php if (isset($adLegacyUnmatched[$cid])): ?>
                                    <span class="badge badge-warning u-ml-4"><?php echo $isTr ? 'Sorgu eşlenmedi' : 'Unmapped SQL'; ?></span>
                                <?php endif; ?>
                                <?php if (!empty($cext['dtmf_enabled'])): ?>
                                    <span class="badge badge-info u-ml-4">DTMF<?php echo ($cext['dtmf_connect_digit'] ?? '') !== '' ? ' (' . $h($cext['dtmf_connect_digit']) . ')' : ''; ?></span>
                                <?php endif; ?>
                                <div class="text-muted u-fs-11">
                                    <?php echo $isTr ? 'Eşzamanlı:' : 'Concurrent:'; ?> <?php echo (int)$c['max_concurrent']; ?> |
                                    <?php echo $isTr ? 'Tekrar:' : 'Retries:'; ?> <?php echo (int)$c['max_retries']; ?>
                                    <?php if ((int)($cext['max_cpm'] ?? 0) > 0): ?>
                                        | CPM: <?php echo (int)$cext['max_cpm']; ?>
                                    <?php endif; ?>
                                    <?php if ($poolCount > 0): ?>
                                        | CID: <?php echo $poolCount; ?>
                                    <?php endif; ?>
                                    | <?php echo $h($schedLabel); ?>
                                </div>
                            </td>
                            <td>
                                <span class="badge <?php echo $badgeClass; ?>"><?php echo $h(strtoupper($st)); ?></span>
                                <?php if ($st === 'running' && !$inSchedule): ?>
                                    <span class="badge badge-warning"><?php echo $isTr ? 'Saat dışı' : 'Outside window'; ?></span>
                                <?php endif; ?>
                            </td>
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
                                <?php if ((int)($c['dtmf_count'] ?? 0) > 0): ?>
                                    <span class="badge badge-primary" title="DTMF"><?php echo (int)$c['dtmf_count']; ?> DTMF</span>
                                <?php endif; ?>
                                <?php if ((int)($c['dnc_count'] ?? 0) > 0): ?>
                                    <span class="badge badge-secondary" title="DNC"><?php echo (int)$c['dnc_count']; ?> DNC</span>
                                <?php endif; ?>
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

<?php if (!$adManagerView): ?>
<section id="ad-dnc" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">
        <?php echo $isTr ? 'DNC (Do Not Call / Kara Liste)' : 'DNC (Do Not Call Suppression List)'; ?>
        <span class="badge badge-secondary u-fs-11 u-ml-8"><?php echo (int)$dncTotal; ?></span>
    </h2>

    <div class="u-grid-2 u-mb-16 u-pb-16 u-border-bottom-1-solid-border-color">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="autodial_action" value="add_dnc">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Tek Numara Ekle *' : 'Add Single Number *'; ?></label>
                <input type="text" name="dnc_phone" class="form-control" placeholder="+905321112233" required>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Neden (Opsiyonel)' : 'Reason (Optional)'; ?></label>
                <input type="text" name="dnc_reason" class="form-control" placeholder="<?php echo $isTr ? 'Müşteri talebi / KVKK' : 'Customer opt-out request'; ?>">
            </div>
            <button type="submit" class="btn btn-primary btn-sm">
                <i class="fas fa-ban"></i> <?php echo $isTr ? 'Ekle' : 'Add'; ?>
            </button>
        </form>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="autodial_action" value="import_dnc">
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'Toplu DNC Ekle (Numara, Neden)' : 'Bulk Import DNC (Number, Reason)'; ?></label>
                <textarea name="dnc_bulk" class="form-control" rows="2" placeholder="+905321112233, Talep&#10;+905442223344, KVKK"></textarea>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo $isTr ? 'veya CSV Dosyası' : 'or Upload CSV File'; ?></label>
                <input type="file" name="dnc_csv" accept=".csv,.txt" class="form-control">
            </div>
            <button type="submit" class="btn btn-secondary btn-sm">
                <i class="fas fa-upload"></i> <?php echo $isTr ? 'İçe Aktar' : 'Import'; ?>
            </button>
        </form>
    </div>

    <form method="GET" action="<?php echo $adBase; ?>#ad-dnc" class="u-flex-gap u-wrap u-mb-12">
        <input type="text" name="dnc_q" class="form-control u-maxw-300" value="<?php echo $h($dncSearch); ?>" placeholder="<?php echo $isTr ? 'Numara veya neden ara...' : 'Search phone or reason...'; ?>">
        <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-search"></i> <?php echo $isTr ? 'Ara' : 'Search'; ?></button>
        <?php if ($dncSearch !== ''): ?>
            <a href="<?php echo $adBase; ?>#ad-dnc" class="btn btn-secondary btn-sm"><?php echo $isTr ? 'Temizle' : 'Clear'; ?></a>
        <?php endif; ?>
    </form>

    <?php echo uiTableOpen([
        $isTr ? 'Telefon' : 'Phone',
        $isTr ? 'Neden' : 'Reason',
        $isTr ? 'Kaynak' : 'Source',
        $isTr ? 'Kampanya' : 'Campaign',
        $isTr ? 'Eklenme Tarihi' : 'Added At',
        $isTr ? 'İşlemler' : 'Actions',
    ]); ?>
        <?php if (empty($dncEntries)): ?>
            <?php echo uiTableEmptyRow(6, $isTr ? 'DNC kara listesinde kayıt yok.' : 'No numbers in the DNC suppression list.', 'fa-ban'); ?>
        <?php else: ?>
            <?php foreach ($dncEntries as $d): ?>
                <tr>
                    <td><strong><code><?php echo $h($d['phone_number']); ?></code></strong></td>
                    <td><?php echo $h($d['reason'] ?: '—'); ?></td>
                    <td><span class="badge <?php echo $d['source'] === 'opt_out' ? 'badge-warning' : 'badge-secondary'; ?>"><?php echo $h(strtoupper((string)$d['source'])); ?></span></td>
                    <td><?php echo !empty($d['campaign_id']) ? '#' . (int)$d['campaign_id'] : '—'; ?></td>
                    <td class="u-fs-12"><?php echo $h($d['created_at'] ?? '—'); ?></td>
                    <td>
                        <form method="POST" class="u-m-0" onsubmit="return confirm('<?php echo $isTr ? 'Numara DNC listesinden kaldırılsın mı?' : 'Remove number from DNC list?'; ?>');">
                            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                            <input type="hidden" name="autodial_action" value="delete_dnc">
                            <input type="hidden" name="dnc_id" value="<?php echo (int)$d['id']; ?>">
                            <button type="submit" class="btn btn-danger btn-sm" title="<?php echo $isTr ? 'Sil' : 'Delete'; ?>">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</section>
<?php endif; ?>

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
            <summary class="u-fw-700"><i class="fas fa-sliders u-primary"></i> <?php echo $isTr ? 'Zamanlama, hız, DTMF, fallback, kaynak ve yöneticiler' : 'Schedule, pacing, DTMF, fallback, source &amp; managers'; ?></summary>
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
        'DTMF',
        $isTr ? 'Temsilci' : 'Agent',
        $isTr ? 'Süre (sn)' : 'Duration (s)',
        $isTr ? 'Son Deneme' : 'Last Attempt',
    ]); ?>
                <?php if (empty($campaignNumbers)): ?>
                    <?php echo uiTableEmptyRow(12, $isTr ? 'Bu kampanyada henüz numara yok.' : 'No numbers in this campaign yet.', 'fa-list'); ?>
                <?php else: ?>
                    <?php foreach ($campaignNumbers as $n): ?>
                        <?php
                        $nSt = (string)$n['status'];
                        $nBadge = $nSt === 'completed' ? 'badge-success' : ($nSt === 'failed' ? 'badge-danger' : ($nSt === 'dnc' ? 'badge-secondary' : (in_array($nSt, ['dialing', 'answered'], true) ? 'badge-info' : 'badge-warning')));
                        $amdSt = (string)$n['amd_status'];
                        $amdBadge = $amdSt === 'HUMAN' ? 'badge-success' : ($amdSt === 'MACHINE' ? 'badge-warning' : 'badge-secondary');
                        $dtmfVal = (string)($n['dtmf_digit'] ?? '');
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
                            <td>
                                <?php if ($dtmfVal !== ''): ?>
                                    <span class="badge <?php echo $dtmfVal === 'TIMEOUT' ? 'badge-secondary' : 'badge-primary'; ?>"><?php echo $h($dtmfVal); ?></span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td><?php echo $h($n['agent'] ?: '—'); ?></td>
                            <td><?php echo (int)$n['duration']; ?>s</td>
                            <td class="u-fs-12"><?php echo $h($n['last_attempt_at'] ?: '—'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
    <?php echo uiTableClose(); ?>

    <?php if (!empty($campaignAttempts)): ?>
    <details class="u-mt-16">
        <summary class="u-fw-700"><i class="fas fa-clock-rotate-left u-primary"></i> <?php echo $isTr ? 'Arama Deneme Geçmişi (Son 100)' : 'Call Attempt History (Last 100)'; ?></summary>
        <div class="u-mt-12">
        <?php echo uiTableOpen([
            $isTr ? 'Telefon' : 'Phone',
            $isTr ? 'Deneme' : 'Attempt',
            'Caller ID',
            $isTr ? 'Durum' : 'Status',
            $isTr ? 'Sonuç' : 'Result',
            'AMD',
            'DTMF',
            $isTr ? 'Temsilci' : 'Agent',
            $isTr ? 'Süre' : 'Duration',
            $isTr ? 'Başlangıç' : 'Started',
        ]); ?>
            <?php foreach ($campaignAttempts as $att): ?>
                <tr>
                    <td><code><?php echo $h($att['phone_number'] ?? ('#' . (int)$att['number_id'])); ?></code></td>
                    <td>#<?php echo (int)$att['attempt_no']; ?></td>
                    <td><code><?php echo $h($att['caller_id_used'] ?: '—'); ?></code></td>
                    <td><span class="badge badge-secondary"><?php echo $h(strtoupper((string)$att['status'])); ?></span></td>
                    <td><code><?php echo $h($att['call_result'] ?: '—'); ?></code></td>
                    <td><?php echo $h($att['amd_status'] ?: '—'); ?></td>
                    <td><?php echo $h($att['dtmf_digit'] ?: '—'); ?></td>
                    <td><?php echo $h($att['agent'] ?: '—'); ?></td>
                    <td><?php echo (int)$att['duration']; ?>s</td>
                    <td class="u-fs-12"><?php echo $h($att['started_at'] ?? '—'); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
        </div>
    </details>
    <?php endif; ?>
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
