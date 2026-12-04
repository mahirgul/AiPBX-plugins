<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/HubSpotDeliveryQueue.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || (!isset($_POST['hubspot_check']) && !isset($_POST['hubspot_review']))) {
        return [];
    }
    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
        return ['error' => t('common.invalid_csrf')];
    }

    $token = trim((string) ($settings['access_token'] ?? ''));
    try {
        $request = static fn(string $path, ?array $body = null): array => HubSpotCalls::request($token, $path, $body);
        $key = $_POST['hubspot_review'] ?? null;
        if ($key !== null) {
            if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/D', $key)) {
                return ['error' => 'Invalid call reference.'];
            }
            $result = (new HubSpotDeliveryQueue(getDB(), $request, hash('sha256', $token)))->review($key);
            return match ($result['status']) {
                'sent' => ['message' => 'The existing HubSpot activity was linked to this delivery.'],
                'review_no_match' => ['message' => 'No matching activity currently appears in HubSpot. This call remains in review.'],
                'review_multiple' => ['error' => 'More than one HubSpot activity has this reference. Review the activities in HubSpot.'],
                'configuration_changed' => ['error' => 'The saved credential changed. Review the call in the original HubSpot account.'],
                default => ['message' => 'This delivery cannot be reconciled automatically.'],
            };
        }
        HubSpotCalls::testConnection($request);
        return ['message' => 'HubSpot accepted the credentials for read access.'];
    } catch (InvalidArgumentException | RuntimeException $error) {
        return ['error' => $error->getMessage()];
    }
};
