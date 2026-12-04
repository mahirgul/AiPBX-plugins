<?php

declare(strict_types=1);

$last = PluginManager::kvGet('hubspot', 'state', 'last_delivery')['value'] ?? null;
$labels = [
    'sent' => 'Sent',
    'no_unique_match' => 'Skipped because the number did not match exactly one record.',
    'error' => 'Delivery failed.',
    'review' => 'Delivery needs review.',
    'rejected' => 'HubSpot rejected the request.',
    'lookup_failed' => 'Contact lookup failed after retries.',
    'lookup_retry' => 'Contact lookup will retry.',
    'rate_limited' => 'Delivery is waiting for the HubSpot rate limit.',
    'configuration_changed' => 'Delivery skipped because the saved credential changed.',
    'claimed' => 'Sending',
    'queued' => 'Queued',
    'review_no_match' => 'No matching activity yet',
    'review_multiple' => 'Multiple matching activities',
];
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$db = getDB();
$queued = (int) $db->query("SELECT COUNT(*) FROM plg_hubspot_deliveries WHERE status = 'queued'")->fetchColumn();
$reviews = $db->query(
    "SELECT d.call_key, d.status, d.created_at, q.call_timestamp
     FROM plg_hubspot_deliveries d LEFT JOIN plg_hubspot_queue q USING (call_key)
     WHERE d.status IN ('review', 'review_no_match', 'review_multiple')
         OR (d.status = 'claimed' AND q.call_key IS NULL)
     ORDER BY d.created_at DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);
$pluginTabs = [
    'hubspot-delivery' => ['label' => 'Delivery', 'icon' => 'fa-paper-plane'],
];
?>
<section id="hubspot-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">HubSpot delivery</h2>
    <p>Queued calls <strong><?= $queued ?></strong></p>
    <div>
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
    <?php if ($reviews !== []): ?>
        <h3 class="u-mt-12">Calls awaiting review</h3>
        <?= uiTableOpen(['Time', 'Call reference', 'Status', 'Action']) ?>
        <?php foreach ($reviews as $row): ?>
            <tr>
                <td><?= $escape($row['call_timestamp'] ?? $row['created_at']) ?></td>
                <td><code title="<?= $escape($row['call_key']) ?>"><?= $escape(substr($row['call_key'], 0, 12)) ?></code></td>
                <td><?= $escape($row['call_timestamp'] === null ? 'Check in the original HubSpot account' : $labels[$row['status']]) ?></td>
                <td>
                    <?php if ($row['call_timestamp'] !== null): ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= $escape((string) $csrf_token) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm" name="hubspot_review" value="<?= $escape($row['call_key']) ?>">Check in HubSpot</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
