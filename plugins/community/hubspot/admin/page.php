<?php

declare(strict_types=1);

$last = PluginManager::kvGet('hubspot', 'state', 'last_delivery')['value'] ?? null;
$labels = [
    'sent' => 'Sent',
    'no_unique_match' => 'Skipped because the number did not match exactly one record.',
    'error' => 'Delivery failed.',
];
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<div class="card">
    <div class="card-header">
        <div class="card-title">HubSpot delivery</div>
    </div>
    <div class="card-body">
        <p>
            <?php if (is_array($last)): ?>
                <?= $escape(date('Y-m-d H:i:s', (int) $last['at'])) ?> ·
                <?= $escape($labels[$last['status']] ?? 'Unknown result') ?>
                <?= isset($last['remote_id']) ? ' #' . $escape((string) $last['remote_id']) : '' ?>
                <?= isset($last['message']) ? $escape((string) $last['message']) : '' ?>
            <?php else: ?>
                No eligible calls processed yet.
            <?php endif; ?>
        </p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape((string) $csrf_token) ?>">
            <button type="submit" class="btn btn-secondary" name="hubspot_check" value="1">Test saved connection</button>
        </form>
    </div>
</div>
