<?php

declare(strict_types=1);

$last = PluginManager::kvGet('zendesk', 'state', 'last_delivery')['value'] ?? null;
$labels = [
    'sent' => 'Sent',
    'no_unique_match' => 'Skipped because the number did not match exactly one record.',
    'error' => 'Delivery failed.',
];
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$pluginTabs = [
    'zendesk-delivery' => ['label' => 'Delivery', 'icon' => 'fa-paper-plane'],
];
?>
<section id="zendesk-delivery" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Zendesk delivery</h2>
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
            <button type="submit" class="btn btn-secondary" name="zendesk_check" value="1">Test saved connection</button>
        </form>
    </div>
    <?php
    $reviews = getDB()->query("SELECT call_key, created_at FROM plg_zendesk_deliveries WHERE status IN ('review', 'claimed')
        ORDER BY created_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <?php if ($reviews !== []): ?>
        <h3 class="u-mt-12">Unconfirmed tickets</h3>
        <p>Find the existing ticket in Zendesk and enter its ticket ID to verify the AiPBX call reference.</p>
        <?= uiTableOpen(['Time', 'Call reference', 'Zendesk ticket ID']) ?>
        <?php foreach ($reviews as $row): ?>
            <tr>
                <td><?= $escape($row['created_at']) ?></td>
                <td><code title="<?= $escape($row['call_key']) ?>"><?= $escape(substr($row['call_key'], 0, 12)) ?></code></td>
                <td>
                    <form method="post" class="u-flex-gap">
                        <input type="hidden" name="csrf_token" value="<?= $escape((string) $csrf_token) ?>">
                        <input type="hidden" name="call_key" value="<?= $escape($row['call_key']) ?>">
                        <input class="form-control" name="ticket_id" inputmode="numeric" pattern="[0-9]+" aria-label="Zendesk ticket ID" required>
                        <button class="btn btn-secondary btn-sm" type="submit" name="zendesk_reconcile" value="1">Verify ticket</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
