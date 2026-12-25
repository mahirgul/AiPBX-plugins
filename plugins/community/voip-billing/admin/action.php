<?php

declare(strict_types=1);

/**
 * Handles administrator POST actions on /plugins/voip-billing.
 */
require_once dirname(__DIR__) . '/lib/VoipBilling.php';

return static function (string $slug, array $settings): array {
    $action = (string) ($_POST['billing_action'] ?? '');
    if ($action === '' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return [];
    }
    if (!verifyCSRFToken((string) ($_POST['csrf_token'] ?? ''))) {
        return ['error' => t('common.invalid_csrf', 'Invalid CSRF token')];
    }

    $deleteActions = ['delete_provider', 'delete_customer', 'delete_rate', 'release_draft'];
    if (function_exists('hasModulePermission')) {
        if (in_array($action, $deleteActions, true)) {
            if (!hasModulePermission('plugins', 'delete')) {
                return ['error' => t('auth.forbidden', 'Permission denied')];
            }
        } elseif (!hasModulePermission('plugins', 'edit')) {
            return ['error' => t('auth.forbidden', 'Permission denied')];
        }
    }

    $audit = static function (string $entity, int $id, string $label, string $op): void {
        if (function_exists('writeAuditLog')) {
            writeAuditLog('plugins', $entity, $id, $label, $op, $_SESSION['user_id'] ?? null);
        }
    };

    try {
        switch ($action) {
            case 'save_provider':
                $isNew = ((int) ($_POST['provider_id'] ?? 0)) <= 0;
                $pid = VoipBilling::saveProvider((int) ($_POST['provider_id'] ?? 0), [
                    'name' => $_POST['name'] ?? '',
                    'provider' => $_POST['provider'] ?? 'clientfence',
                    'base_url' => $_POST['base_url'] ?? '',
                    'api_user' => $_POST['api_user'] ?? 'admin',
                    'api_key' => $_POST['api_key'] ?? '',
                    'is_active' => !empty($_POST['is_active']),
                ]);
                $audit('billing_provider', $pid, 'VoIP billing provider saved: ' . trim((string) ($_POST['name'] ?? "#{$pid}")), $isNew ? 'create' : 'update');
                return ['message' => 'Provider account saved.'];

            case 'test_provider':
                $pid = (int) ($_POST['provider_id'] ?? 0);
                $status = VoipBilling::testProvider($pid, $settings);
                $audit('billing_provider', $pid, "VoIP billing provider #{$pid} connection test succeeded", 'update');
                return ['message' => 'Connection test succeeded: ' . $status];

            case 'toggle_provider':
                $pid = (int) ($_POST['provider_id'] ?? 0);
                $active = VoipBilling::toggleProvider($pid);
                $audit('billing_provider', $pid, "VoIP billing provider #{$pid} " . ($active === 1 ? 'enabled' : 'disabled'), 'update');
                return ['message' => $active === 1 ? 'Provider account enabled.' : 'Provider account disabled.'];

            case 'delete_provider':
                $pid = (int) ($_POST['provider_id'] ?? 0);
                VoipBilling::deleteProvider($pid);
                $audit('billing_provider', $pid, "VoIP billing provider #{$pid} deleted", 'delete');
                return ['message' => 'Provider account and its billing records deleted.'];

            case 'save_customer':
                $isNew = ((int) ($_POST['customer_id'] ?? 0)) <= 0;
                $cid = VoipBilling::saveCustomer((int) ($_POST['customer_id'] ?? 0), [
                    'provider_id' => $_POST['provider_id'] ?? 0,
                    'external_client_id' => $_POST['external_client_id'] ?? '',
                    'customer_name' => $_POST['customer_name'] ?? '',
                    'extensions_csv' => $_POST['extensions_csv'] ?? '',
                    'rate_per_minute' => $_POST['rate_per_minute'] ?? '',
                    'taxed' => $_POST['taxed'] ?? '',
                    'is_active' => !empty($_POST['is_active']),
                ]);
                $audit('billing_customer', $cid, 'VoIP billing customer saved: ' . trim((string) ($_POST['customer_name'] ?? "#{$cid}")), $isNew ? 'create' : 'update');
                return ['message' => 'Customer mapping saved.'];

            case 'delete_customer':
                $cid = (int) ($_POST['customer_id'] ?? 0);
                VoipBilling::deleteCustomer($cid);
                $audit('billing_customer', $cid, "VoIP billing customer #{$cid} deleted", 'delete');
                return ['message' => 'Customer mapping deleted.'];

            case 'save_rate':
                $isNew = ((int) ($_POST['rate_id'] ?? 0)) <= 0;
                $rid = VoipBilling::saveRate((int) ($_POST['rate_id'] ?? 0), [
                    'provider_id' => $_POST['provider_id'] ?? 0,
                    'prefix' => $_POST['prefix'] ?? '',
                    'label' => $_POST['label'] ?? '',
                    'rate_per_minute' => $_POST['rate_per_minute'] ?? '',
                ]);
                $audit('billing_rate', $rid, 'VoIP billing prefix rate saved: ' . trim((string) ($_POST['prefix'] ?? "#{$rid}")), $isNew ? 'create' : 'update');
                return ['message' => 'Prefix rate saved.'];

            case 'delete_rate':
                $rid = (int) ($_POST['rate_id'] ?? 0);
                VoipBilling::deleteRate($rid);
                $audit('billing_rate', $rid, "VoIP billing prefix rate #{$rid} deleted", 'delete');
                return ['message' => 'Prefix rate deleted.'];

            case 'reconcile_draft':
                $iid = (int) ($_POST['invoice_id'] ?? 0);
                VoipBilling::reconcileDraft($iid, (string) ($_POST['external_invoice_id'] ?? ''), $settings);
                $audit('billing_invoice', $iid, "VoIP billing draft #{$iid} reconciled", 'update');
                return ['message' => 'Draft matched to the ClientFence invoice.'];

            case 'release_draft':
                $iid = (int) ($_POST['invoice_id'] ?? 0);
                VoipBilling::releasePendingDraft($iid);
                $audit('billing_invoice', $iid, "VoIP billing pending draft #{$iid} released", 'delete');
                return ['message' => 'Pending draft released; calls are available for billing again.'];

            case 'create_drafts':
                $providerId = (int) ($_POST['provider_id'] ?? 0);
                $periodStart = (string) ($_POST['period_start'] ?? '');
                $periodEnd = (string) ($_POST['period_end'] ?? '');
                $res = VoipBilling::createDraftInvoices($providerId, $periodStart, $periodEnd, $settings);
                $audit('billing_invoice', $providerId, sprintf('VoIP billing drafts run (%s..%s): created=%d failed=%d', $periodStart, $periodEnd, $res['created'], $res['failed']), 'create');

                $currency = strtoupper(trim((string) ($settings['default_currency'] ?? 'USD'))) ?: 'USD';
                if ($res['created'] === 0 && $res['failed'] === 0) {
                    return ['message' => 'No unbilled outbound calls found for the selected period.'];
                }
                $out = [];
                if ($res['created'] > 0) {
                    $out['message'] = sprintf(
                        'Created %d draft invoice(s) (%d call(s), %s %s).',
                        $res['created'],
                        $res['total_calls'],
                        number_format((float) $res['total_amount'], 2, '.', ''),
                        $currency
                    );
                }
                if ($res['failed'] > 0) {
                    $out['error'] = sprintf(
                        '%d invoice(s) failed: %s',
                        $res['failed'],
                        implode(' | ', $res['errors'])
                    );
                }
                return $out;
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }

    return [];
};
