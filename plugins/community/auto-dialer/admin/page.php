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
        $adUsers = $db->query("SELECT id, full_name, username, extension FROM sys_users WHERE is_active = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $adRoles = $db->query("SELECT role_key, role_name FROM sys_roles WHERE role_key <> 'admin' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (function_exists('localizeRoles')) {
            $adRoles = localizeRoles($adRoles);
        }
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
            <?php if (function_exists('uiCheckPicker')): ?>
                <?php
                $adUserItems = [];
                foreach ($adUsers as $u) {
                    $full = trim((string) ($u['full_name'] ?? ''));
                    $uname = trim((string) ($u['username'] ?? ''));
                    $extNum = trim((string) ($u['extension'] ?? ''));
                    $adUserItems[] = [
                        'value' => (string) ((int) $u['id']),
                        'label' => $full !== '' ? $full : $uname,
                        'sub' => $extNum !== '' ? $extNum : $uname,
                    ];
                }
                echo uiCheckPicker([
                    'name' => 'manager_users[]',
                    'items' => $adUserItems,
                    'selected' => $mu,
                    'columns' => 'compact',
                    'max_height' => 170,
                ]);
                ?>
            <?php else: ?>
                <select name="manager_users[]" class="form-control" multiple size="4">
                    <?php foreach ($adUsers as $u): ?>
                        <option value="<?php echo (int)$u['id']; ?>" <?php echo in_array((string)$u['id'], $mu, true) ? 'selected' : ''; ?>><?php echo $h(($u['full_name'] ?: $u['username'])); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label class="form-label">
                <?php echo $isTr ? 'Yönetebilecek roller' : 'Roles that manage it'; ?>
                <?php if (function_exists('uiHint')): ?>
                    <?php echo uiHint($isTr ? 'Seçilenler kampanyayı Uygulamalar → Kampanyalar\'dan görür, başlatır, duraklatır ve sonuçlarını indirir. Yönetici her zaman görür.' : 'They see, start, pause and download it under Apps → Campaigns. Administrators always see it.'); ?>
                <?php endif; ?>
            </label>
            <?php if (function_exists('uiCheckPicker')): ?>
                <?php
                $adRoleItems = [];
                foreach ($adRoles as $r) {
                    $rk = is_array($r) ? (string) ($r['role_key'] ?? '') : (string) $r;
                    $rn = is_array($r) ? (string) ($r['role_name'] ?? $rk) : $rk;
                    if ($rk === '') continue;
                    $adRoleItems[] = [
                        'value' => $rk,
                        'label' => $rn !== '' ? $rn : $rk,
                        'sub' => $rk,
                    ];
                }
                echo uiCheckPicker([
                    'name' => 'manager_roles[]',
                    'items' => $adRoleItems,
                    'selected' => $mr,
                    'columns' => 'compact',
                    'max_height' => 170,
                ]);
                ?>
            <?php else: ?>
                <select name="manager_roles[]" class="form-control" multiple size="4">
                    <?php foreach ($adRoles as $r): $rk = is_array($r) ? (string) ($r['role_key'] ?? '') : (string) $r; ?>
                        <option value="<?php echo $h($rk); ?>" <?php echo in_array($rk, $mr, true) ? 'selected' : ''; ?>><?php echo $h(is_array($r) ? (string) ($r['role_name'] ?? $rk) : $rk); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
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
        <small class="u-hint">:result :attempts :duration :ring_sec :hangup_cause :sip_code :amd :dtmf :agent :called_at :campaign :phone :name :external_id :fallback_message</small>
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
$campaignNumbers = $selectedCampaign ? AutoDialerService::listNumbers($selectedCampId, 500, reviewFirst: true) : [];
$displayedNumberIds = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $campaignNumbers);
$campaignAttempts = $selectedCampaign ? AutoDialerService::listAttempts($selectedCampId, 100) : [];
$attemptsByNumber = ($selectedCampaign && $displayedNumberIds !== [])
    ? AutoDialerService::attemptsGroupedByNumber($selectedCampId, 5000, $displayedNumberIds)
    : [];
$adUniqueIds = [];
foreach ($campaignNumbers as $cn) {
    if (!empty($cn['uniqueid'])) {
        $adUniqueIds[] = (string)$cn['uniqueid'];
    }
}
foreach ($attemptsByNumber as $attList) {
    foreach ($attList as $attRow) {
        if (!empty($attRow['uniqueid'])) {
            $adUniqueIds[] = (string)$attRow['uniqueid'];
        }
    }
}
$adRecordingMap = $selectedCampaign ? AutoDialerService::recordingMapForUniqueIds($adUniqueIds, $adUser) : [];
$adStats = $selectedCampaign
    ? AutoDialerService::campaignOutcomeStats($selectedCampId)
    : [
        'total' => 0, 'processed' => 0, 'answered' => 0, 'machine' => 0,
        'noanswer' => 0, 'rejected' => 0, 'busy' => 0, 'invalid' => 0,
        'dnc' => 0, 'dialing' => 0, 'review' => 0, 'pending' => 0,
    ];
$adActiveChannels = [];
$adNumberDetails = [];
foreach ($campaignNumbers as $cn) {
    $nid = (int)$cn['id'];
    $cat = AutoDialerDisposition::outcomeCategory($cn);
    if (in_array((string)$cn['status'], ['dialing', 'answered'], true)) {
        $adActiveChannels[] = $cn;
    }
    $hc = (int)($cn['hangup_cause'] ?? 0);
    $uid = (string)($cn['uniqueid'] ?? '');
    $numAtts = [];
    foreach ($attemptsByNumber[$nid] ?? [] as $ar) {
        $ahc = (int)($ar['hangup_cause'] ?? 0);
        $auid = (string)($ar['uniqueid'] ?? '');
        $numAtts[] = [
            'attempt_no' => (int)($ar['attempt_no'] ?? 0),
            'caller_id' => (string)($ar['caller_id_used'] ?? ''),
            'status' => strtoupper((string)($ar['status'] ?? '')),
            'call_result' => (string)($ar['call_result'] ?? ''),
            'sip_code' => (string)($ar['sip_code'] ?? ''),
            'hangup_cause' => $ahc,
            'q850_label' => $ahc > 0 ? AutoDialerDisposition::q850Label($ahc, $isTr) : '',
            'amd_status' => (string)($ar['amd_status'] ?? ''),
            'dtmf_digit' => (string)($ar['dtmf_digit'] ?? ''),
            'agent' => (string)($ar['agent'] ?? ''),
            'ring_sec' => (int)($ar['ring_sec'] ?? 0),
            'duration' => (int)($ar['duration'] ?? 0),
            'started_at' => (string)($ar['started_at'] ?? ''),
            'ended_at' => (string)($ar['ended_at'] ?? ''),
            'cdr_id' => ($auid !== '' && isset($adRecordingMap[$auid])) ? (int)$adRecordingMap[$auid] : 0,
        ];
    }
    $recCdrId = ($uid !== '' && isset($adRecordingMap[$uid])) ? (int)$adRecordingMap[$uid] : 0;
    if ($recCdrId === 0) {
        for ($ai = count($numAtts) - 1; $ai >= 0; $ai--) {
            if ($numAtts[$ai]['cdr_id'] > 0) {
                $recCdrId = $numAtts[$ai]['cdr_id'];
                break;
            }
        }
    }
    $adNumberDetails[(string)$nid] = [
        'id' => $nid,
        'phone' => (string)$cn['phone_number'],
        'name' => (string)($cn['contact_name'] ?? ''),
        'notes' => (string)($cn['notes'] ?? ''),
        'external_id' => (string)($cn['external_id'] ?? ''),
        'status' => strtoupper((string)$cn['status']),
        'category' => $cat,
        'call_result' => (string)($cn['call_result'] ?? ''),
        'sip_code' => (string)($cn['sip_code'] ?? ''),
        'hangup_cause' => $hc,
        'q850_label' => $hc > 0 ? AutoDialerDisposition::q850Label($hc, $isTr) : '',
        'amd_status' => (string)($cn['amd_status'] ?? ''),
        'amd_cause' => (string)($cn['amd_cause'] ?? ''),
        'dtmf_digit' => (string)($cn['dtmf_digit'] ?? ''),
        'agent' => (string)($cn['agent'] ?? ''),
        'attempts' => (int)$cn['attempts'],
        'ring_sec' => (int)($cn['ring_sec'] ?? 0),
        'duration' => (int)$cn['duration'],
        'last_attempt_at' => (string)($cn['last_attempt_at'] ?? ''),
        'report_error' => (string)($cn['report_error'] ?? ''),
        'cdr_id' => $recCdrId,
        'timeline' => $numAtts,
    ];
}
$adProgressPct = $adStats['total'] > 0 ? min(100, (int)round(($adStats['processed'] / $adStats['total']) * 100)) : 0;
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
        'ad-campaigns' => ['label' => $isTr ? 'Kampanyalar' : 'Campaigns', 'icon' => 'fa-bullhorn'],
        'ad-create' => ['label' => $isTr ? 'Yeni Kampanya' : 'New Campaign', 'icon' => 'fa-plus'],
        'ad-dnc' => ['label' => $isTr ? 'DNC Kara Liste' : 'DNC List', 'icon' => 'fa-ban'],
    ];
    $pluginDefaultTab = 'ad-campaigns';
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
<style>
.ad-overview-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 12px; margin-bottom: 14px; }
@media (max-width: 900px) { .ad-overview-grid { grid-template-columns: 1fr; } }
.ad-panel { background: var(--card-bg, #fff); border: 1px solid var(--border-color, #e2e8f0); border-radius: 10px; padding: 14px; }
.ad-progress-track { height: 8px; border-radius: 999px; background: var(--bg-secondary, rgba(148,163,184,0.2)); overflow: hidden; margin-top: 8px; }
.ad-progress-fill { height: 100%; border-radius: 999px; background: var(--primary, #2563eb); transition: width 0.25s ease; }
.ad-live-list { display: flex; flex-direction: column; gap: 6px; max-height: 92px; overflow-y: auto; margin-top: 8px; }
.ad-live-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 5px 8px; border-radius: 6px; background: var(--bg-secondary, rgba(148,163,184,0.12)); font-size: 12px; }
.ad-kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 8px; margin-bottom: 14px; }
.ad-kpi-card { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border-color, #e2e8f0); background: var(--card-bg, #fff); color: var(--text-primary, inherit); cursor: pointer; text-align: left; transition: border-color 0.15s ease, box-shadow 0.15s ease; }
.ad-kpi-card:hover { border-color: var(--primary, #2563eb); }
.ad-kpi-card.is-selected { border-color: var(--primary, #2563eb); box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.22); }
.ad-kpi-label { font-size: 11px; color: var(--text-muted, #64748b); display: flex; align-items: center; gap: 6px; font-weight: 600; }
.ad-kpi-count { font-size: 20px; font-weight: 700; line-height: 1.1; }
.ad-kpi-answered .ad-kpi-label i { color: #10b981; }
.ad-kpi-machine .ad-kpi-label i { color: #8b5cf6; }
.ad-kpi-noanswer .ad-kpi-label i { color: #f59e0b; }
.ad-kpi-rejected .ad-kpi-label i { color: #e11d48; }
.ad-kpi-busy .ad-kpi-label i { color: #ea580c; }
.ad-kpi-invalid .ad-kpi-label i { color: #64748b; }
.ad-kpi-dnc .ad-kpi-label i { color: #94a3b8; }
.ad-filter-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
#ad-numbers-table tbody tr[data-ad-num-id] { cursor: pointer; }
.ad-modal-backdrop { position: fixed; inset: 0; z-index: 9990; background: rgba(15, 23, 42, 0.62); display: none; align-items: center; justify-content: center; padding: 16px; }
.ad-modal-backdrop.is-open { display: flex; }
.ad-modal { width: 100%; max-width: 680px; max-height: 86vh; display: flex; flex-direction: column; border-radius: 12px; border: 1px solid var(--border-color, #e2e8f0); background: var(--card-bg, #fff); color: var(--text-primary, inherit); box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35); overflow: hidden; }
.ad-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border-color, #e2e8f0); }
.ad-modal-body { padding: 16px 18px; overflow-y: auto; display: flex; flex-direction: column; gap: 14px; }
.ad-modal-foot { padding: 10px 18px; border-top: 1px solid var(--border-color, #e2e8f0); display: flex; justify-content: flex-end; gap: 8px; }
.ad-tech-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
@media (max-width: 600px) { .ad-tech-grid { grid-template-columns: 1fr; } }
.ad-tech-box { border: 1px solid var(--border-color, #e2e8f0); border-radius: 8px; padding: 9px 12px; background: var(--bg-secondary, rgba(148,163,184,0.08)); }
.ad-tech-k { font-size: 11px; color: var(--text-muted, #64748b); display: block; margin-bottom: 2px; }
.ad-tech-v { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; font-weight: 600; word-break: break-word; }
.ad-rec-box { border: 1px solid var(--border-color, #e2e8f0); border-radius: 8px; padding: 12px; background: var(--bg-secondary, rgba(37,99,235,0.06)); display: flex; flex-direction: column; gap: 8px; }
.ad-timeline { border-left: 2px solid var(--border-color, #cbd5e1); margin-left: 6px; padding-left: 14px; display: flex; flex-direction: column; gap: 10px; }
.ad-tl-item { position: relative; font-size: 12px; }
.ad-tl-dot { position: absolute; left: -20px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: var(--primary, #2563eb); }
</style>

<section id="ad-results" class="u-pt-16 u-mb-20">
    <?php
    $selSt = (string)$selectedCampaign['status'];
    $selBadge = $selSt === 'running' ? 'badge-success' : ($selSt === 'completed' ? 'badge-info' : 'badge-warning');
    ?>
    <div class="ad-overview-grid">
        <div class="ad-panel">
            <div class="u-d-flex u-ai-center u-jc-space-between u-wrap u-flex-gap">
                <div>
                    <strong class="u-fs-15"><?php echo $h($selectedCampaign['name']); ?></strong>
                    <span class="badge <?php echo $selBadge; ?> u-ml-8"><?php echo $h(strtoupper($selSt)); ?></span>
                </div>
                <span class="u-fs-12 u-fw-700">
                    <?php echo (int)$adStats['processed']; ?> / <?php echo (int)$adStats['total']; ?>
                    (<?php echo $adProgressPct; ?>%)
                </span>
            </div>
            <div class="ad-progress-track">
                <div class="ad-progress-fill" style="width: <?php echo $adProgressPct; ?>%"></div>
            </div>
            <div class="u-flex-gap u-wrap u-mt-10 u-ai-center">
                <form method="POST" class="u-m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                    <input type="hidden" name="autodial_action" value="set_status">
                    <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                    <?php if ($selSt === 'running'): ?>
                        <input type="hidden" name="new_status" value="paused">
                        <button type="submit" class="btn btn-icon btn-compact-icon btn-warning" data-tip="<?php echo $isTr ? 'Duraklat' : 'Pause'; ?>" aria-label="<?php echo $isTr ? 'Duraklat' : 'Pause'; ?>"><i class="fas fa-pause"></i></button>
                    <?php else: ?>
                        <input type="hidden" name="new_status" value="running">
                        <button type="submit" class="btn btn-icon btn-compact-icon btn-success" data-tip="<?php echo $isTr ? 'Başlat' : 'Start'; ?>" aria-label="<?php echo $isTr ? 'Başlat' : 'Start'; ?>"><i class="fas fa-play"></i></button>
                    <?php endif; ?>
                </form>
                <?php if ($selectedExt['source_type'] === 'db'): ?>
                    <form method="POST" class="u-m-0">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                        <input type="hidden" name="autodial_action" value="import_db">
                        <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                        <button type="submit" class="btn btn-icon btn-compact-icon btn-secondary" data-tip="<?php echo $isTr ? 'Veritabanı kaynağını şimdi oku' : 'Read database source now'; ?>" aria-label="<?php echo $isTr ? 'Veritabanı kaynağını şimdi oku' : 'Read database source now'; ?>"><i class="fas fa-database"></i></button>
                    </form>
                <?php endif; ?>
                <form method="POST" class="u-m-0" id="ad-export-csv-form">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                    <input type="hidden" name="autodial_action" value="export_csv">
                    <input type="hidden" name="campaign_id" value="<?php echo (int)$selectedCampaign['id']; ?>">
                    <input type="hidden" name="filter_category" id="ad-export-filter-cat" value="all">
                    <button type="submit" class="btn btn-icon btn-compact-icon btn-secondary" id="ad-export-csv-btn" data-tip="<?php echo $isTr ? 'Filtrelenmiş sonuçları CSV indir' : 'Export filtered results as CSV'; ?>" aria-label="<?php echo $isTr ? 'Filtrelenmiş sonuçları CSV indir' : 'Export filtered results as CSV'; ?>"><i class="fas fa-file-csv"></i></button>
                </form>
                <span class="text-muted u-fs-12">
                    <i class="fas fa-gauge-high"></i>
                    <?php echo (int)$selectedCampaign['max_concurrent']; ?> <?php echo $isTr ? 'kanal' : 'ch'; ?>
                    <?php if (!empty($selectedExt['max_cpm'])): ?> · <?php echo (int)$selectedExt['max_cpm']; ?> CPM<?php endif; ?>
                    · <?php echo $h(AutoDialerCampaignPolicy::scheduleSummary($selectedExt, $isTr)); ?>
                </span>
            </div>
        </div>

        <div class="ad-panel">
            <div class="u-d-flex u-ai-center u-jc-space-between">
                <span class="u-fs-12 u-fw-700 text-muted">
                    <i class="fas fa-tower-broadcast <?php echo !empty($adActiveChannels) ? 'u-success' : ''; ?>"></i>
                    <?php echo $isTr ? 'Canlı Aktif Kanallar' : 'Live Active Channels'; ?>
                </span>
                <span class="badge <?php echo !empty($adActiveChannels) ? 'badge-info' : 'badge-secondary'; ?>">
                    <?php echo count($adActiveChannels); ?> / <?php echo (int)$selectedCampaign['max_concurrent']; ?>
                </span>
            </div>
            <div class="ad-live-list">
                <?php if (empty($adActiveChannels)): ?>
                    <span class="text-muted u-fs-12 u-mt-8">
                        <?php echo $selSt === 'running'
                            ? ($isTr ? 'Aktif çalan kanal yok — sıradaki arama döngüsü bekleniyor.' : 'No channels dialing right now — awaiting next dial cycle.')
                            : ($isTr ? 'Aktif çağrı yok.' : 'No active calls.'); ?>
                    </span>
                <?php else: ?>
                    <?php foreach (array_slice($adActiveChannels, 0, 8) as $ch): ?>
                        <div class="ad-live-row">
                            <span><code><?php echo $h($ch['phone_number']); ?></code> <?php if (!empty($ch['contact_name'])): ?><span class="text-muted"><?php echo $h($ch['contact_name']); ?></span><?php endif; ?></span>
                            <span class="badge badge-info"><?php echo $h(strtoupper((string)$ch['status'])); ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="ad-kpi-grid" role="group" aria-label="<?php echo $isTr ? 'Sonuç Filtreleri' : 'Outcome Filters'; ?>">
        <?php
        $adKpis = [
            ['key' => 'all',      'cls' => '',                 'icon' => 'fa-layer-group',       'label' => $isTr ? 'Tümü' : 'All',                          'count' => $adStats['total']],
            ['key' => 'answered', 'cls' => 'ad-kpi-answered',  'icon' => 'fa-user-check',        'label' => $isTr ? 'Açtı (İnsan)' : 'Answered (Human)',     'count' => $adStats['answered']],
            ['key' => 'machine',  'cls' => 'ad-kpi-machine',   'icon' => 'fa-robot',             'label' => $isTr ? 'Telesekreter (AMD)' : 'Machine (AMD)',  'count' => $adStats['machine']],
            ['key' => 'noanswer', 'cls' => 'ad-kpi-noanswer',  'icon' => 'fa-phone-slash',       'label' => $isTr ? 'Açmadı (480)' : 'No Answer (480)',      'count' => $adStats['noanswer']],
            ['key' => 'rejected', 'cls' => 'ad-kpi-rejected',  'icon' => 'fa-circle-xmark',      'label' => $isTr ? 'Meşgule Attı (603)' : 'Rejected (603)', 'count' => $adStats['rejected']],
            ['key' => 'busy',     'cls' => 'ad-kpi-busy',      'icon' => 'fa-phone-volume',      'label' => $isTr ? 'Hat Meşgul (486)' : 'Busy (486)',       'count' => $adStats['busy']],
            ['key' => 'invalid',  'cls' => 'ad-kpi-invalid',   'icon' => 'fa-triangle-exclamation', 'label' => $isTr ? 'Hatalı / Kapalı (404)' : 'Invalid (404)', 'count' => $adStats['invalid']],
        ];
        if ($adStats['dnc'] > 0) {
            $adKpis[] = ['key' => 'dnc', 'cls' => 'ad-kpi-dnc', 'icon' => 'fa-ban', 'label' => 'DNC', 'count' => $adStats['dnc']];
        }
        if ($adStats['pending'] > 0) {
            $adKpis[] = ['key' => 'pending', 'cls' => '', 'icon' => 'fa-clock', 'label' => $isTr ? 'Bekleyen' : 'Pending', 'count' => $adStats['pending']];
        }
        if ($adStats['review'] > 0) {
            $adKpis[] = ['key' => 'review', 'cls' => 'ad-kpi-noanswer', 'icon' => 'fa-magnifying-glass', 'label' => $isTr ? 'İnceleme' : 'Review', 'count' => $adStats['review']];
        }
        ?>
        <?php foreach ($adKpis as $kpi): ?>
            <button type="button"
                    class="ad-kpi-card <?php echo $kpi['cls']; ?><?php echo $kpi['key'] === 'all' ? ' is-selected' : ''; ?>"
                    data-ad-filter="<?php echo $kpi['key']; ?>"
                    onclick="adSetCategoryFilter('<?php echo $kpi['key']; ?>')">
                <span class="ad-kpi-label"><i class="fas <?php echo $kpi['icon']; ?>"></i> <?php echo $kpi['label']; ?></span>
                <span class="ad-kpi-count"><?php echo (int)$kpi['count']; ?></span>
            </button>
        <?php endforeach; ?>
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
                        <i class="fas fa-upload"></i> <?php echo $isTr ? 'Ekle' : 'Add'; ?>
                    </button>
                </div>
            </div>
        </div>
    </form>

    <div class="ad-filter-bar">
        <input type="search" id="ad-numbers-search" class="form-control u-maxw-300"
               placeholder="<?php echo $isTr ? 'Numara, kişi, SIP veya Q.850 ara...' : 'Search phone, contact, SIP or Q.850...'; ?>"
               oninput="adApplyTableFilters()">
        <span class="text-muted u-fs-12" id="ad-filter-summary">
            <?php echo (int)$adStats['total']; ?> / <?php echo (int)$adStats['total']; ?> <?php echo $isTr ? 'kayıt' : 'records'; ?>
        </span>
    </div>

    <div id="ad-numbers-table">
    <?php echo uiTableOpen([
        $isTr ? 'Telefon' : 'Phone',
        $isTr ? 'Kişi / Not' : 'Contact / Notes',
        $isTr ? 'Sonuç' : 'Result',
        'SIP / Q.850',
        'AMD',
        'DTMF',
        $isTr ? 'Temsilci' : 'Agent',
        $isTr ? 'Çalma / Konuşma' : 'Ring / Talk',
        $isTr ? 'Son Deneme' : 'Last Attempt',
        $isTr ? 'İşlemler' : 'Actions',
    ]); ?>
                <?php if (empty($campaignNumbers)): ?>
                    <?php echo uiTableEmptyRow(10, $isTr ? 'Bu kampanyada henüz numara yok.' : 'No numbers in this campaign yet.', 'fa-list'); ?>
                <?php else: ?>
                    <?php foreach ($campaignNumbers as $n): ?>
                        <?php
                        $nid = (int)$n['id'];
                        $nSt = (string)$n['status'];
                        $nCat = AutoDialerDisposition::outcomeCategory($n);
                        $nBadge = $nCat === 'answered' ? 'badge-success' : (in_array($nCat, ['rejected', 'invalid'], true) ? 'badge-danger' : ($nCat === 'dnc' ? 'badge-secondary' : (in_array($nCat, ['dialing'], true) ? 'badge-info' : 'badge-warning')));
                        $amdSt = (string)$n['amd_status'];
                        $amdBadge = $amdSt === 'HUMAN' ? 'badge-success' : ($amdSt === 'MACHINE' ? 'badge-warning' : 'badge-secondary');
                        $dtmfVal = (string)($n['dtmf_digit'] ?? '');
                        $sipCode = (string)($n['sip_code'] ?? '');
                        $hc = (int)($n['hangup_cause'] ?? 0);
                        $q850Lbl = $hc > 0 ? AutoDialerDisposition::q850Label($hc, $isTr) : '';
                        $ringSec = (int)($n['ring_sec'] ?? 0);
                        $hasRec = !empty($adNumberDetails[(string)$nid]['cdr_id']);
                        $searchHaystack = strtolower(trim(implode(' ', [
                            (string)$n['phone_number'],
                            (string)$n['contact_name'],
                            (string)$n['notes'],
                            (string)$n['external_id'],
                            (string)$n['call_result'],
                            $sipCode,
                            $q850Lbl,
                            $amdSt,
                            (string)$n['agent'],
                        ])));
                        ?>
                        <tr data-ad-num-id="<?php echo $nid; ?>" data-ad-cat="<?php echo $h($nCat); ?>" data-ad-search="<?php echo $h($searchHaystack); ?>" onclick="adHandleRowClick(event, <?php echo $nid; ?>)">
                            <td>
                                <strong><code><?php echo $h($n['phone_number']); ?></code></strong>
                                <?php if ($n['external_id'] !== ''): ?><div class="text-muted u-fs-11">EXT <?php echo $h($n['external_id']); ?></div><?php endif; ?>
                                <?php if ($n['report_error'] !== ''): ?><div class="u-fs-11 u-danger" data-tip="<?php echo $h($n['report_error']); ?>"><i class="fas fa-triangle-exclamation"></i> <?php echo $isTr ? 'Geri yazılamadı' : 'Write-back failed'; ?></div><?php endif; ?>
                            </td>
                            <td>
                                <?php echo $h($n['contact_name'] ?: '—'); ?>
                                <?php if (!empty($n['notes'])): ?>
                                    <div class="text-muted u-fs-11"><?php echo $h($n['notes']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?php echo $nBadge; ?>"><?php echo $h(strtoupper($n['call_result'] ?: $nSt)); ?></span>
                                <?php if ($nSt === 'review'): ?>
                                    <form method="POST" class="u-mt-8" onclick="event.stopPropagation();">
                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                        <input type="hidden" name="autodial_action" value="close_attempt_review">
                                        <input type="hidden" name="campaign_id" value="<?php echo $selectedCampId; ?>">
                                        <input type="hidden" name="number_id" value="<?php echo $nid; ?>">
                                        <input type="hidden" name="attempt" value="<?php echo (int) $n['attempts']; ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm"><?php echo $isTr ? 'Kapat' : 'Close'; ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($sipCode !== '' || $hc > 0): ?>
                                    <div class="u-fs-12"><code><?php echo $h($sipCode ?: '—'); ?></code></div>
                                    <?php if ($hc > 0): ?>
                                        <div class="text-muted u-fs-11" data-tip="<?php echo $h($q850Lbl); ?>">Q.850: <?php echo $hc; ?></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($amdSt !== ''): ?>
                                    <span class="badge <?php echo $amdBadge; ?>"><?php echo $h($amdSt); ?></span>
                                    <?php if (!empty($n['amd_cause'])): ?>
                                        <div class="text-muted u-fs-11"><code><?php echo $h($n['amd_cause']); ?></code></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($dtmfVal !== ''): ?>
                                    <span class="badge <?php echo $dtmfVal === 'TIMEOUT' ? 'badge-secondary' : 'badge-primary'; ?>"><?php echo $h($dtmfVal); ?></span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td><?php echo $h($n['agent'] ?: '—'); ?></td>
                            <td class="u-fs-12">
                                <span><?php echo $ringSec; ?>s</span> / <strong><?php echo (int)$n['duration']; ?>s</strong>
                            </td>
                            <td class="u-fs-12">
                                <div><?php echo $h($n['last_attempt_at'] ?: '—'); ?></div>
                                <?php if ((int)$n['attempts'] > 0): ?>
                                    <div class="text-muted u-fs-11"><?php echo (int)$n['attempts']; ?>x</div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="table-actions-cell">
                                    <?php if ($hasRec): ?>
                                        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary"
                                                onclick="event.stopPropagation(); adOpenDetailModal(<?php echo $nid; ?>);"
                                                data-tip="<?php echo $isTr ? 'Ses kaydını dinle ve detayları gör' : 'Listen to recording & view details'; ?>"
                                                aria-label="<?php echo $isTr ? 'Ses kaydını dinle' : 'Listen to recording'; ?>">
                                            <i class="fas fa-volume-high"></i>
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-icon btn-compact-icon btn-secondary"
                                            onclick="event.stopPropagation(); adOpenDetailModal(<?php echo $nid; ?>);"
                                            data-tip="<?php echo $isTr ? 'Çağrı detayı ve zaman çizelgesi' : 'Call details & attempt timeline'; ?>"
                                            aria-label="<?php echo $isTr ? 'Detay' : 'Details'; ?>">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
    <?php echo uiTableClose(); ?>
    </div>

    <div id="adCallDetailModal" class="ad-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ad-md-title" onclick="if (event.target === this) adCloseDetailModal();">
        <div class="ad-modal">
            <div class="ad-modal-head">
                <div>
                    <h3 id="ad-md-title" class="u-fs-16 u-m-0"></h3>
                    <div id="ad-md-sub" class="text-muted u-fs-12"></div>
                </div>
                <button type="button" class="btn btn-icon btn-compact-icon btn-secondary" onclick="adCloseDetailModal()" data-tip="<?php echo $isTr ? 'Kapat' : 'Close'; ?>" aria-label="<?php echo $isTr ? 'Kapat' : 'Close'; ?>">
                    <i class="fas fa-xmark"></i>
                </button>
            </div>
            <div class="ad-modal-body">
                <div class="u-d-flex u-ai-center u-jc-space-between u-wrap u-flex-gap">
                    <div id="ad-md-badges" class="u-flex-gap u-wrap"></div>
                    <div id="ad-md-metrics" class="u-fs-12 text-muted"></div>
                </div>
                <div id="ad-md-notes" class="text-muted u-fs-12" style="display:none;"></div>
                <div class="ad-tech-grid" id="ad-md-tech"></div>
                <div id="ad-md-rec" class="ad-rec-box" style="display:none;"></div>
                <div>
                    <strong class="u-fs-13"><i class="fas fa-clock-rotate-left"></i> <?php echo $isTr ? 'Arama Deneme Zaman Çizelgesi' : 'Call Attempt Timeline'; ?></strong>
                    <div id="ad-md-timeline" class="ad-timeline u-mt-8"></div>
                </div>
            </div>
            <div class="ad-modal-foot">
                <button type="button" class="btn btn-secondary btn-sm" onclick="adCloseDetailModal()"><?php echo $isTr ? 'Kapat' : 'Close'; ?></button>
            </div>
        </div>
    </div>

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
            'SIP / Q.850',
            'AMD',
            'DTMF',
            $isTr ? 'Temsilci' : 'Agent',
            $isTr ? 'Çalma / Konuşma' : 'Ring / Talk',
            $isTr ? 'Başlangıç' : 'Started',
        ]); ?>
            <?php foreach ($campaignAttempts as $att): ?>
                <?php
                $ahc = (int)($att['hangup_cause'] ?? 0);
                $asip = (string)($att['sip_code'] ?? '');
                ?>
                <tr>
                    <td><code><?php echo $h($att['phone_number'] ?? ('#' . (int)$att['number_id'])); ?></code></td>
                    <td>#<?php echo (int)$att['attempt_no']; ?></td>
                    <td><code><?php echo $h($att['caller_id_used'] ?: '—'); ?></code></td>
                    <td><span class="badge badge-secondary"><?php echo $h(strtoupper((string)$att['status'])); ?></span></td>
                    <td><code><?php echo $h($att['call_result'] ?: '—'); ?></code></td>
                    <td class="u-fs-11">
                        <code><?php echo $h($asip ?: '—'); ?></code>
                        <?php if ($ahc > 0): ?><div class="text-muted">Q.850: <?php echo $ahc; ?></div><?php endif; ?>
                    </td>
                    <td><?php echo $h($att['amd_status'] ?: '—'); ?></td>
                    <td><?php echo $h($att['dtmf_digit'] ?: '—'); ?></td>
                    <td><?php echo $h($att['agent'] ?: '—'); ?></td>
                    <td class="u-fs-12"><?php echo (int)($att['ring_sec'] ?? 0); ?>s / <strong><?php echo (int)$att['duration']; ?>s</strong></td>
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
const AUTO_DIAL_DETAILS = <?php echo json_encode($adNumberDetails, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;
const AUTO_DIAL_IS_TR = <?php echo $isTr ? 'true' : 'false'; ?>;
let adActiveCategory = 'all';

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

function adSetCategoryFilter(cat) {
    adActiveCategory = (adActiveCategory === cat && cat !== 'all') ? 'all' : cat;
    document.querySelectorAll('.ad-kpi-card[data-ad-filter]').forEach(btn => {
        btn.classList.toggle('is-selected', btn.getAttribute('data-ad-filter') === adActiveCategory);
    });
    const exportInput = document.getElementById('ad-export-filter-cat');
    if (exportInput) exportInput.value = adActiveCategory;
    adApplyTableFilters();
}

function adApplyTableFilters() {
    const searchEl = document.getElementById('ad-numbers-search');
    const q = searchEl ? searchEl.value.trim().toLowerCase() : '';
    const rows = document.querySelectorAll('#ad-numbers-table tbody tr[data-ad-num-id]');
    let visible = 0;
    rows.forEach(tr => {
        const cat = tr.getAttribute('data-ad-cat') || '';
        const hay = tr.getAttribute('data-ad-search') || '';
        const show = (adActiveCategory === 'all' || cat === adActiveCategory) && (!q || hay.includes(q));
        tr.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const summary = document.getElementById('ad-filter-summary');
    if (summary) {
        summary.textContent = visible + ' / ' + rows.length + (AUTO_DIAL_IS_TR ? ' kayıt' : ' records');
    }
}

function adHandleRowClick(ev, numId) {
    if (ev.target && ev.target.closest('button, a, form, input, select')) return;
    adOpenDetailModal(numId);
}

function adEl(tag, cls, text) {
    const el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text !== undefined && text !== null) el.textContent = String(text);
    return el;
}

function adOpenDetailModal(numId) {
    const item = AUTO_DIAL_DETAILS[String(numId)];
    const modal = document.getElementById('adCallDetailModal');
    if (!item || !modal) return;

    document.getElementById('ad-md-title').textContent = item.name || item.phone;
    const subParts = [item.phone];
    if (item.external_id) subParts.push('EXT: ' + item.external_id);
    if (item.last_attempt_at) subParts.push(item.last_attempt_at);
    document.getElementById('ad-md-sub').textContent = subParts.join(' · ');

    const badges = document.getElementById('ad-md-badges');
    badges.textContent = '';
    badges.appendChild(adEl('span', 'badge badge-primary', item.call_result || item.status));
    if (item.amd_status) badges.appendChild(adEl('span', 'badge badge-secondary', 'AMD: ' + item.amd_status));
    if (item.dtmf_digit) badges.appendChild(adEl('span', 'badge badge-info', 'DTMF: ' + item.dtmf_digit));
    if (item.agent) badges.appendChild(adEl('span', 'badge badge-success', (AUTO_DIAL_IS_TR ? 'Temsilci: ' : 'Agent: ') + item.agent));

    document.getElementById('ad-md-metrics').textContent =
        (AUTO_DIAL_IS_TR ? 'Çalma: ' : 'Ring: ') + item.ring_sec + 's · ' +
        (AUTO_DIAL_IS_TR ? 'Konuşma: ' : 'Talk: ') + item.duration + 's · ' +
        (AUTO_DIAL_IS_TR ? 'Deneme: ' : 'Attempts: ') + item.attempts + 'x';

    const notesEl = document.getElementById('ad-md-notes');
    if (item.notes || item.report_error) {
        notesEl.style.display = 'block';
        notesEl.textContent = [item.notes, item.report_error ? ('Write-back: ' + item.report_error) : ''].filter(Boolean).join(' · ');
    } else {
        notesEl.style.display = 'none';
    }

    const tech = document.getElementById('ad-md-tech');
    tech.textContent = '';
    const techItems = [
        [AUTO_DIAL_IS_TR ? 'Çağrı Sonucu' : 'Call Result', item.call_result || item.status || '—'],
        [AUTO_DIAL_IS_TR ? 'SIP Yanıt Kodu' : 'SIP Response', item.sip_code || '—'],
        ['Q.850 (HANGUPCAUSE)', item.q850_label || (item.hangup_cause > 0 ? String(item.hangup_cause) : '—')],
        [AUTO_DIAL_IS_TR ? 'AMD Analizi' : 'AMD Analysis', item.amd_status ? (item.amd_status + (item.amd_cause ? ' (' + item.amd_cause + ')' : '')) : '—'],
    ];
    techItems.forEach(([k, v]) => {
        const box = adEl('div', 'ad-tech-box');
        box.appendChild(adEl('span', 'ad-tech-k', k));
        box.appendChild(adEl('span', 'ad-tech-v', v));
        tech.appendChild(box);
    });

    const recBox = document.getElementById('ad-md-rec');
    recBox.textContent = '';
    if (item.cdr_id && Number(item.cdr_id) > 0) {
        recBox.style.display = 'flex';
        const top = adEl('div', 'u-d-flex u-ai-center u-jc-space-between u-flex-gap');
        top.appendChild(adEl('strong', 'u-fs-13', AUTO_DIAL_IS_TR ? 'Çağrı Ses Kaydı (MixMonitor)' : 'Call Recording (MixMonitor)'));
        const dl = adEl('a', 'btn btn-secondary btn-sm', AUTO_DIAL_IS_TR ? 'İndir' : 'Download');
        dl.href = '/api/cc_audio.php?id=' + encodeURIComponent(String(item.cdr_id)) + '&download=1';
        top.appendChild(dl);
        recBox.appendChild(top);
        const audio = document.createElement('audio');
        audio.controls = true;
        audio.preload = 'none';
        audio.style.width = '100%';
        audio.src = '/api/cc_audio.php?id=' + encodeURIComponent(String(item.cdr_id));
        recBox.appendChild(audio);
    } else {
        recBox.style.display = 'none';
    }

    const tl = document.getElementById('ad-md-timeline');
    tl.textContent = '';
    const list = Array.isArray(item.timeline) ? item.timeline : [];
    if (list.length === 0) {
        tl.appendChild(adEl('div', 'text-muted u-fs-12', AUTO_DIAL_IS_TR ? 'Henüz kaydedilmiş arama denemesi yok.' : 'No recorded dial attempts yet.'));
    } else {
        list.forEach(att => {
            const row = adEl('div', 'ad-tl-item');
            row.appendChild(adEl('span', 'ad-tl-dot'));
            const head = adEl('div', 'u-fw-700');
            const parts = ['#' + att.attempt_no, att.call_result || att.status];
            if (att.sip_code) parts.push(att.sip_code);
            if (att.q850_label) parts.push('Q.850 ' + att.q850_label);
            head.textContent = parts.join(' · ');
            row.appendChild(head);

            const metaParts = [];
            if (att.started_at) metaParts.push(att.started_at);
            if (att.caller_id) metaParts.push('CID: ' + att.caller_id);
            metaParts.push((AUTO_DIAL_IS_TR ? 'Çalma: ' : 'Ring: ') + att.ring_sec + 's');
            metaParts.push((AUTO_DIAL_IS_TR ? 'Konuşma: ' : 'Talk: ') + att.duration + 's');
            if (att.amd_status) metaParts.push('AMD: ' + att.amd_status);
            if (att.dtmf_digit) metaParts.push('DTMF: ' + att.dtmf_digit);
            if (att.agent) metaParts.push((AUTO_DIAL_IS_TR ? 'Temsilci: ' : 'Agent: ') + att.agent);
            row.appendChild(adEl('div', 'text-muted', metaParts.join(' · ')));

            if (att.cdr_id && Number(att.cdr_id) > 0 && Number(att.cdr_id) !== Number(item.cdr_id)) {
                const a = document.createElement('audio');
                a.controls = true;
                a.preload = 'none';
                a.style.width = '100%';
                a.style.marginTop = '4px';
                a.src = '/api/cc_audio.php?id=' + encodeURIComponent(String(att.cdr_id));
                row.appendChild(a);
            }
            tl.appendChild(row);
        });
    }

    modal.classList.add('is-open');
}

function adCloseDetailModal() {
    const modal = document.getElementById('adCallDetailModal');
    if (!modal) return;
    modal.querySelectorAll('audio').forEach(a => { try { a.pause(); } catch (_) {} });
    modal.classList.remove('is-open');
}

if (window._adKeydownHandler) {
    document.removeEventListener('keydown', window._adKeydownHandler);
}
window._adKeydownHandler = (e) => {
    if (e.key === 'Escape') adCloseDetailModal();
};
document.addEventListener('keydown', window._adKeydownHandler);

document.addEventListener('DOMContentLoaded', () => {
    updateAutoDialDestOptions();
    toggleMachineSoundField();
});
updateAutoDialDestOptions();
</script>
