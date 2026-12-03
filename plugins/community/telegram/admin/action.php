<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static function (string $slug, array $settings): array {
    $action = $_POST['tg_admin'] ?? '';
    if ($action === '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }
    if (!PluginManager::isEnabled($slug)) {
        return ['error' => 'Enable the Telegram plugin first.'];
    }
    try {
        $inbox = new TelegramInbox(getDB());
        if ($action === 'save_agents') {
            $agents = $_POST['agents'] ?? [];
            if (!is_array($agents)) {
                throw new TelegramError('Choose valid agents.');
            }
            $inbox->saveAgents($agents);
            return ['message' => 'Telegram agents saved.'];
        }
        if ($action === 'test_bot' || $action === 'register') {
            $token = (string) ($settings['bot_token'] ?? '');
            $client = new TelegramClient($token);
            $bot = $client->bot();
            if ($action === 'register') {
                $secret = (string) ($settings['webhook_secret'] ?? '');
                $client->register($secret);
                $inbox->bind($bot, $token, $secret);
                return ['message' => 'Webhook registered for @' . $bot['username'] . '.'];
            }
            return ['message' => 'Telegram accepted the credentials for @' . $bot['username'] . '.'];
        }
    } catch (TelegramError $error) {
        return ['error' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log('telegram admin action failed (' . get_class($error) . ')');
        return ['error' => 'Could not complete the Telegram setup.'];
    }
    return [];
};
