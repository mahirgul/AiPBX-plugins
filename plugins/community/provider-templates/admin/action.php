<?php

require_once dirname(__DIR__) . '/lib/Templates.php';

/** Previews and creates a new trunk. Administrators only reach this page. */
return static function (string $slug, array $settings): array {
    $id = $_POST['provider_template'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $id === null) {
        return [];
    }
    $csrf = $_POST['csrf_token'] ?? null;
    if (!is_string($csrf) || !verifyCSRFToken($csrf)) {
        return ['error' => t('common.invalid_csrf')];
    }
    if (!class_exists('TrunkService') || !class_exists('DialplanRuleService') || !function_exists('trunkE164Plan')) {
        return ['error' => 'This plugin needs a compatible AiPBX installation.'];
    }

    $templates = ProviderTemplates::scan(dirname(__DIR__) . '/templates')['templates'];
    $template = is_string($id) ? ($templates[$id] ?? null) : null;
    if ($template === null) {
        return ['error' => 'This template is unavailable. Check the template list for details.'];
    }
    $input = array_filter($_POST, 'is_string');
    $data = ProviderTemplates::trunkData($template, $input);
    $needsLogin = !empty($template['needs_login']) || (int) ($data['registration_enabled'] ?? 0) === 1;
    if (!preg_match('/^(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]{1,40}$/D', $data['trunk_name'])) {
        return ['error' => 'Enter a trunk name with at least one letter. Use only letters, digits, hyphens or underscores.'];
    }
    if (!ProviderTemplates::isHost($data['ip_address'])) {
        return ['error' => 'Enter a valid SIP server host name or IP address.'];
    }
    if (!empty($template['send_e164']) && trunkE164Plan($data['carrier_e164_country']) === null) {
        return ['error' => 'Choose your country for E.164 number conversion.'];
    }
    if ($needsLogin && $data['auth_username'] === '') {
        return ['error' => 'This provider needs a user name.'];
    }
    if (preg_match('/[\r\n\0]/', $data['auth_username']) || preg_match('/[\r\n\0]/', $data['auth_password'])) {
        return ['error' => 'SIP credentials must not contain line breaks or control characters.'];
    }
    if (!empty($template['login_is_number']) && !preg_match('/^\+?[0-9]{1,63}$/D', $data['from_user'])) {
        return ['error' => 'Enter your SIP account telephone number as the user name.'];
    }
    $domain = trim($input['from_domain'] ?? '');
    if ($domain !== '' && !ProviderTemplates::isHost($domain)) {
        return ['error' => 'The SIP domain must be a host name or IP address.'];
    }

    $action = $input['provider_action'] ?? '';
    if ($action === 'preview') {
        $_SESSION['provider_template_preview'] = [
            'hash' => ProviderTemplates::fingerprint($template, $data),
            'expires' => time() + 900,
        ];
        return [];
    }
    if ($action !== 'create' || !ProviderTemplates::reviewed($template, $data, $_SESSION['provider_template_preview'] ?? null)) {
        return ['error' => 'Preview the current settings before creating the trunk.'];
    }
    if ($needsLogin && trim($data['auth_password']) === '') {
        return ['error' => 'Enter the SIP password to create the trunk.'];
    }

    if (!empty($template['login_is_number']) && !class_exists('AdvancedPjsipService')) {
        return ['error' => 'This template requires advanced PJSIP settings.'];
    }

    $db = getDB();
    $previousPending = $_SESSION['pending_sync_marked'] ?? null;
    $db->beginTransaction();
    try {
        $result = TrunkService::saveTrunk(['csrf_token' => $csrf] + $data);
        if (empty($result['success'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'The trunk could not be saved.'));
        }
        // These providers expect the account number in the SIP Contact header.
        if (!empty($template['login_is_number'])) {
            $name = $data['trunk_name'];
            foreach (['registration' => $name . '-reg', 'endpoint' => $name] as $type => $object) {
                $saved = AdvancedPjsipService::save([
                    'csrf_token' => $csrf,
                    'object_type' => $type,
                    'object_name' => $object,
                    'options' => 'contact_user=' . $data['from_user'],
                    'note' => 'From the ' . $template['name'] . ' template',
                    'is_active' => 1,
                ]);
                if (empty($saved['success'])) {
                    throw new RuntimeException((string) ($saved['error'] ?? 'The SIP Contact setting could not be saved.'));
                }
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($previousPending === null) {
            unset($_SESSION['pending_sync_marked']);
        } else {
            $_SESSION['pending_sync_marked'] = $previousPending;
        }
        return ['error' => $error->getMessage()];
    }
    unset($_SESSION['provider_template_preview']);
    return ['message' => 'The trunk was created. Check it under Trunks, add an outbound route, and press Apply.'];
};
