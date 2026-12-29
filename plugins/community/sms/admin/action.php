<?php
/**
 * Administrator forms on /plugins/sms: saving/deleting provider credentials, email notifications,
 * managing numbers with user access, and rotating the secret webhook key.
 */
require_once dirname(__DIR__) . '/lib/Sms.php';

return static function (string $slug, array $settings): array {
    $action = (string) ($_POST['sms_action'] ?? '');
    if ($action === '' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return [];
    }
    if (!verifyCSRFToken((string) ($_POST['csrf_token'] ?? ''))) {
        return ['error' => t('common.invalid_csrf')];
    }

    $loadProviderFields = static function (string $providerId): array {
        $raw = @file_get_contents(dirname(__DIR__) . '/plugin.json');
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        $schema = is_array($manifest['settings_schema'] ?? null) ? $manifest['settings_schema'] : [];
        $prefix = $providerId . '_';
        $fields = [];
        foreach ($schema as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['key'] ?? '');
            if ($key !== '' && str_starts_with($key, $prefix)) {
                $fields[] = $item;
            }
        }
        return $fields;
    };

    try {
        switch ($action) {
            case 'save_provider':
                $providerId = trim((string) ($_POST['provider'] ?? ''));
                $providers = Sms::providers();
                if (!isset($providers[$providerId])) {
                    return ['error' => 'Unknown SMS provider.'];
                }
                $fields = $loadProviderFields($providerId);
                if ($fields === []) {
                    return ['error' => 'No settings schema found for this provider.'];
                }
                $merged = $settings;
                $toSave = [];
                foreach ($fields as $field) {
                    $key = (string) $field['key'];
                    $type = (string) ($field['type'] ?? 'text');
                    $isSecret = !empty($field['secret']);
                    $raw = trim((string) ($_POST[$key] ?? ''));
                    if ($type === 'select') {
                        $options = is_array($field['options'] ?? null)
                            ? array_map('strval', array_keys($field['options']))
                            : [];
                        $default = (string) ($field['default'] ?? ($options[0] ?? ''));
                        $val = ($raw !== '' && ($options === [] || in_array($raw, $options, true))) ? $raw : $default;
                        $merged[$key] = $val;
                        $toSave[] = [$key, $val, false];
                    } elseif ($isSecret) {
                        if ($raw !== '') {
                            $merged[$key] = $raw;
                            $toSave[] = [$key, $raw, true];
                        }
                        // Blank secret on edit keeps the existing encrypted secret intact.
                    } else {
                        $merged[$key] = $raw;
                        $toSave[] = [$key, $raw, false];
                    }
                }
                $instance = Sms::provider($providerId, $merged);
                if ($instance === null || !$instance->configured()) {
                    return ['error' => 'Please fill in all required credentials for ' . $providers[$providerId]::label() . '.'];
                }
                foreach ($toSave as [$key, $val, $isSecret]) {
                    PluginManager::setSetting(Sms::SLUG, $key, $val, $isSecret);
                }
                return ['message' => $providers[$providerId]::label() . ' provider saved.'];

            case 'delete_provider':
                $providerId = trim((string) ($_POST['provider'] ?? ''));
                $providers = Sms::providers();
                if (!isset($providers[$providerId])) {
                    return ['error' => 'Unknown SMS provider.'];
                }
                foreach ($loadProviderFields($providerId) as $field) {
                    $key = (string) $field['key'];
                    $isSecret = !empty($field['secret']);
                    $defaultVal = (($field['type'] ?? '') === 'select') ? (string) ($field['default'] ?? '') : '';
                    PluginManager::setSetting(Sms::SLUG, $key, $defaultVal, $isSecret);
                }
                return ['message' => $providers[$providerId]::label() . ' provider removed.'];

            case 'save_email_notify':
                $enabled = !empty($_POST['email_notify']) ? '1' : '0';
                PluginManager::setSetting(Sms::SLUG, 'email_notify', $enabled, false);
                return ['message' => $enabled === '1' ? 'Email notifications enabled.' : 'Email notifications disabled.'];

            case 'save_chat_notices':
                $enabled = !empty($_POST['chat_notices']) ? '1' : '0';
                PluginManager::setSetting(Sms::SLUG, 'chat_notices', $enabled, false);
                return ['message' => $enabled === '1' ? 'Chat & mobile push notifications enabled.' : 'Chat & mobile push notifications disabled.'];

            case 'save_number':
                Sms::saveNumber((int) ($_POST['number_id'] ?? 0), (string) ($_POST['number'] ?? ''), (string) ($_POST['provider'] ?? ''),
                    trim((string) ($_POST['label'] ?? '')), (array) ($_POST['user_ids'] ?? []));
                return ['message' => 'Number saved.'];

            case 'delete_number':
                Sms::deleteNumber((int) ($_POST['number_id'] ?? 0));
                return ['message' => 'Number and its messages deleted.'];

            case 'new_key':
                PluginManager::setSetting(Sms::SLUG, '_webhook_key', bin2hex(random_bytes(32)), true);
                PluginManager::kvDelete(Sms::SLUG, 'state', 'webhook_key');
                return ['message' => 'New webhook key made. Give the new addresses to your providers; the old ones no longer work.'];
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    return [];
};
