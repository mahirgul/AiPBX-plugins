<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/ZammadCti.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['zammad_check'])) {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }
    try {
        $allowHttp = ($settings['allow_http'] ?? '') === '1';
        $url = ZammadCti::endpoint((string) ($settings['endpoint'] ?? ''), $allowHttp);
        return ['message' => ZammadCti::testConnection(static fn(array $p): array => ZammadCti::send($url, $allowHttp, $p))];
    } catch (InvalidArgumentException | RuntimeException $error) {
        return ['error' => $error->getMessage()];
    }
};
