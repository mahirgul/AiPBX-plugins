<?php

require_once dirname(__DIR__) . '/lib/Inbox.php';

return static fn(array $user, array $settings): bool =>
    !empty($user['id']) && (new WhatsAppInbox(getDB()))->numbers((int) $user['id']) !== [];
