<?php
/**
 * Pre-render Action Handler for `/plugins/auto-dialer`.
 * Handles CSV export downloads and campaign management POST actions.
 */
require_once dirname(__DIR__) . '/AutoDialerService.php';
require_once dirname(__DIR__) . '/lib/NumberParser.php';

return static function (string $slug, array $settings, bool $fromUserApp = false): array {
    $isTr = (function_exists('getUserLanguage') && getUserLanguage() === 'tr');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return [];
    }

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf')];
    }

    $action = (string)($_POST['autodial_action'] ?? '');
    if ($action === '') {
        return [];
    }

    if (!$fromUserApp && function_exists('hasModulePermission')) {
        if ($action === 'delete_campaign' || $action === 'reset_numbers' || $action === 'delete_dnc') {
            if (!hasModulePermission('plugins', 'delete')) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
        } elseif ($action !== 'export_csv' && !hasModulePermission('plugins', 'edit')) {
            return ['error' => t('auth.forbidden', 'Permission denied')];
        }
    }

    try {
        if ($action === 'export_csv') {
            $campId = (int) ($_POST['campaign_id'] ?? 0);
            $camp = $campId > 0 ? AutoDialerService::getCampaign($campId) : null;
            if ($camp) {
                if (function_exists('session_write_close')) {
                    @session_write_close();
                }
                $filterCat = strtolower(trim((string) ($_POST['filter_category'] ?? 'all')));
                $allowedCats = ['all', 'answered', 'machine', 'noanswer', 'rejected', 'busy', 'invalid', 'dnc', 'dialing', 'review', 'pending'];
                if (!in_array($filterCat, $allowedCats, true)) {
                    $filterCat = 'all';
                }
                $rows = AutoDialerService::listNumbers($campId, 100000);
                if ($filterCat !== 'all') {
                    $rows = array_values(array_filter(
                        $rows,
                        static fn(array $r): bool => AutoDialerDisposition::outcomeCategory($r) === $filterCat
                    ));
                }
                $csvCell = static function (mixed $v): string {
                    $s = (string) ($v ?? '');
                    return preg_match('/^[\t\r\n ]*[=+\-@]|^[\t\r]/', $s) === 1 ? "'" . $s : $s;
                };
                $suffix = $filterCat !== 'all' ? ('_' . $filterCat) : '';
                header('Content-Type: text/csv; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                header('Content-Disposition: attachment; filename="autodial_campaign_' . $campId . $suffix . '_results.csv"');
                $out = fopen('php://output', 'w');
                if ($out !== false) {
                    fwrite($out, "\xEF\xBB\xBF");
                    fputcsv($out, ['ID', 'External ID', 'Phone Number', 'Contact Name', 'Notes', 'Status', 'Attempts', 'Call Result', 'SIP Code', 'Q.850 Cause', 'AMD Status', 'AMD Cause', 'DTMF', 'Agent', 'Ring (s)', 'Duration (s)', 'Last Attempt', 'Write-back error'], ',', '"', '');
                    foreach ($rows as $r) {
                        $hc = (int) ($r['hangup_cause'] ?? 0);
                        fputcsv($out, array_map($csvCell, [
                            $r['id'],
                            $r['external_id'],
                            $r['phone_number'],
                            $r['contact_name'],
                            $r['notes'],
                            $r['status'],
                            $r['attempts'],
                            $r['call_result'],
                            (string) ($r['sip_code'] ?? ''),
                            $hc > 0 ? AutoDialerDisposition::q850Label($hc, $isTr) : '',
                            $r['amd_status'],
                            $r['amd_cause'],
                            $r['dtmf_digit'] ?? '',
                            $r['agent'],
                            (int) ($r['ring_sec'] ?? 0),
                            $r['duration'],
                            $r['last_attempt_at'] ?? '',
                            $r['report_error'],
                        ]), ',', '"', '');
                    }
                    fclose($out);
                }
                exit;
            }
            return [];
        }
        if ($action === 'create_campaign') {
            $id = AutoDialerService::createCampaign(['_owner' => (int)($_SESSION['user_id'] ?? 0)] + $_POST);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $id, 'Auto-dialer campaign created: ' . trim((string)($_POST['name'] ?? "#{$id}")), 'create', $_SESSION['user_id'] ?? null);
            }
            return [
                'message' => $isTr
                    ? "Kampanya (#{$id}) oluşturuldu ve Asterisk dialplan güncellendi."
                    : "Campaign (#{$id}) created and Asterisk dialplan synced.",
            ];
        }

        if ($action === 'set_status') {
            $campId = (int)($_POST['campaign_id'] ?? 0);
            $newStatus = (string)($_POST['new_status'] ?? 'paused');
            AutoDialerService::setCampaignStatus($campId, $newStatus);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer campaign #{$campId} status: {$newStatus}", 'update', $_SESSION['user_id'] ?? null);
            }
            if ($newStatus === 'running') {
                AutoDialerService::tickCampaigns($settings);
            }
            return [
                'message' => $isTr
                    ? "Kampanya durumu güncellendi: {$newStatus}"
                    : "Campaign status updated to: {$newStatus}",
            ];
        }

        if ($action === 'add_numbers') {
            $campId = (int)($_POST['campaign_id'] ?? 0);
            $text = (string)($_POST['numbers_bulk'] ?? '');
            if (strlen($text) > AutoDialerNumberParser::MAX_INPUT_BYTES) {
                throw new \InvalidArgumentException('Number list exceeds maximum allowed size (4 MB).');
            }
            if (!empty($_FILES['numbers_csv']['tmp_name']) && is_uploaded_file($_FILES['numbers_csv']['tmp_name'])) {
                $uploadSize = (int) ($_FILES['numbers_csv']['size'] ?? 0);
                $actualSize = @filesize($_FILES['numbers_csv']['tmp_name']);
                if ($uploadSize > AutoDialerNumberParser::MAX_INPUT_BYTES
                    || ($actualSize !== false && $actualSize > AutoDialerNumberParser::MAX_INPUT_BYTES)
                    || ($actualSize !== false && (strlen($text) + $actualSize + 1) > AutoDialerNumberParser::MAX_INPUT_BYTES)) {
                    throw new \InvalidArgumentException('Number list exceeds maximum allowed size (4 MB).');
                }
                $text .= "\n" . (string)file_get_contents($_FILES['numbers_csv']['tmp_name']);
            }
            $added = AutoDialerService::importNumbersFromText($campId, $text);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer campaign #{$campId}: {$added} numbers imported", 'update', $_SESSION['user_id'] ?? null);
            }
            return [
                'message' => $isTr
                    ? "{$added} numara kampanyaya eklendi."
                    : "{$added} phone numbers added to the campaign.",
            ];
        }

        if ($action === 'save_campaign_ext') {
            $campId = (int)($_POST['campaign_id'] ?? 0);
            AutoDialerService::saveCampaignExt($campId, $_POST);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer campaign #{$campId}: managers / source / results changed", 'update', $_SESSION['user_id'] ?? null);
            }
            return ['message' => $isTr ? 'Kampanya ayarları kaydedildi.' : 'Campaign settings saved.'];
        }

        if ($action === 'import_db') {
            $campId = (int)($_POST['campaign_id'] ?? 0);
            $added = AutoDialerService::importFromDb($campId);
            $err = (string)AutoDialerService::campaignExt($campId)['last_error'];
            return $err !== '' ? ['error' => $err] : ['message' => $isTr ? "{$added} yeni numara eklendi." : "{$added} new numbers added."];
        }

        if ($action === 'tick_now') {
            $originated = AutoDialerService::tickCampaigns($settings);
            return [
                'message' => $isTr
                    ? "Arama döngüsü çalıştırıldı ({$originated} yeni çağrı başlatıldı)."
                    : "Dialer cycle executed ({$originated} new calls originated).",
            ];
        }

        if ($action === 'close_attempt_review') {
            $campId = (int) ($_POST['campaign_id'] ?? 0);
            $numberId = (int) ($_POST['number_id'] ?? 0);
            $attempt = (int) ($_POST['attempt'] ?? 0);
            if (!AutoDialerService::closeAttemptReview($campId, $numberId, $attempt)) {
                return ['error' => $isTr ? 'Bu deneme artık inceleme beklemiyor.' : 'This attempt no longer awaits review.'];
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer attempt {$numberId}/{$attempt} closed without redial", 'update', $_SESSION['user_id'] ?? null);
            }
            return ['message' => $isTr ? 'Deneme kapatıldı. Numara yeniden arama sırasına alınmadı.' : 'Attempt closed without scheduling another call.'];
        }

        if ($action === 'reset_numbers') {
            $campId = (int)($_POST['campaign_id'] ?? 0);
            $onlyFailed = !empty($_POST['only_failed']);
            $cnt = AutoDialerService::resetCampaignNumbers($campId, $onlyFailed);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer campaign #{$campId}: {$cnt} numbers reset", 'update', $_SESSION['user_id'] ?? null);
            }
            return [
                'message' => $isTr
                    ? "{$cnt} numara tekrar aranmak üzere sıfırlandı."
                    : "{$cnt} numbers reset to pending.",
            ];
        }

        if ($action === 'add_dnc') {
            if ($fromUserApp) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
            $phone = (string)($_POST['dnc_phone'] ?? '');
            $reason = (string)($_POST['dnc_reason'] ?? '');
            $added = AutoDialerService::addDnc($phone, $reason, 'manual');
            if (!$added) {
                return ['error' => $isTr ? 'Geçersiz telefon numarası veya numara zaten DNC listesinde.' : 'Invalid phone number or number is already in the DNC list.'];
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_dnc', 0, 'Auto-dialer DNC added: ' . AutoDialerNumberParser::normalizeDialablePhone($phone), 'create', $_SESSION['user_id'] ?? null);
            }
            return ['message' => $isTr ? 'Numara DNC kara listesine eklendi.' : 'Number added to the DNC suppression list.'];
        }

        if ($action === 'import_dnc') {
            if ($fromUserApp) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
            $text = (string)($_POST['dnc_bulk'] ?? '');
            $reason = (string)($_POST['dnc_default_reason'] ?? '');
            if (strlen($text) > AutoDialerNumberParser::MAX_INPUT_BYTES) {
                throw new \InvalidArgumentException('DNC list exceeds maximum allowed size (4 MB).');
            }
            if (!empty($_FILES['dnc_csv']['tmp_name']) && is_uploaded_file($_FILES['dnc_csv']['tmp_name'])) {
                $uploadSize = (int) ($_FILES['dnc_csv']['size'] ?? 0);
                $actualSize = @filesize($_FILES['dnc_csv']['tmp_name']);
                if ($uploadSize > AutoDialerNumberParser::MAX_INPUT_BYTES
                    || ($actualSize !== false && $actualSize > AutoDialerNumberParser::MAX_INPUT_BYTES)
                    || ($actualSize !== false && (strlen($text) + $actualSize + 1) > AutoDialerNumberParser::MAX_INPUT_BYTES)) {
                    throw new \InvalidArgumentException('DNC list exceeds maximum allowed size (4 MB).');
                }
                $text .= "\n" . (string)file_get_contents($_FILES['dnc_csv']['tmp_name']);
            }
            $added = AutoDialerService::importDncFromText($text, $reason);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_dnc', 0, "Auto-dialer DNC bulk import: {$added} numbers", 'create', $_SESSION['user_id'] ?? null);
            }
            return [
                'message' => $isTr
                    ? "{$added} numara DNC kara listesine eklendi."
                    : "{$added} numbers added to the DNC suppression list.",
            ];
        }

        if ($action === 'delete_dnc') {
            if ($fromUserApp) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
            $dncId = (int)($_POST['dnc_id'] ?? 0);
            if (!AutoDialerService::removeDnc($dncId)) {
                return ['error' => $isTr ? 'DNC kaydı bulunamadı.' : 'DNC entry not found.'];
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_dnc', $dncId, "Auto-dialer DNC #{$dncId} removed", 'delete', $_SESSION['user_id'] ?? null);
            }
            return ['message' => $isTr ? 'Numara DNC listesinden kaldırıldı.' : 'Number removed from the DNC list.'];
        }

        if ($action === 'delete_campaign') {
            if ($fromUserApp) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
            $campId = (int)($_POST['campaign_id'] ?? 0);
            AutoDialerService::deleteCampaign($campId);
            if (function_exists('writeAuditLog')) {
                writeAuditLog('plugins', 'autodial_campaign', $campId, "Auto-dialer campaign #{$campId} deleted", 'delete', $_SESSION['user_id'] ?? null);
            }
            return [
                'message' => $isTr
                    ? "Kampanya (#{$campId}) ve bağlı numaraları silindi."
                    : "Campaign (#{$campId}) and its numbers deleted.",
            ];
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }

    return [];
};
