<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Notification.php';

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$allowedStates = ['all', 'pending', 'accepted', 'failed'];
$filterState = isset($_GET['cmn_state']) && is_string($_GET['cmn_state']) && in_array($_GET['cmn_state'], $allowedStates, true)
    ? $_GET['cmn_state']
    : 'all';

$counts = ['pending' => 0, 'accepted' => 0, 'failed' => 0];
$rows = [];
$error = '';
try {
    $db = CallMailNotification::db();
    foreach ($db->query('SELECT state, COUNT(*) AS cnt FROM plg_call_mail_queue GROUP BY state')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $st = (string) ($c['state'] ?? '');
        if ($st === 'processing') {
            $counts['pending'] += (int) ($c['cnt'] ?? 0);
        } elseif (isset($counts[$st])) {
            $counts[$st] += (int) ($c['cnt'] ?? 0);
        }
    }
    if ($filterState === 'all') {
        $rows = $db->query('SELECT recipient, subject, state, attempts, updated_at, last_error FROM plg_call_mail_queue ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($filterState === 'pending') {
        $rows = $db->query("SELECT recipient, subject, state, attempts, updated_at, last_error FROM plg_call_mail_queue WHERE state IN ('pending', 'processing') ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $db->prepare('SELECT recipient, subject, state, attempts, updated_at, last_error FROM plg_call_mail_queue WHERE state = ? ORDER BY id DESC LIMIT 50');
        $stmt->execute([$filterState]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $error = 'Delivery log currently unavailable.';
}

$badgeClass = static fn(string $state): string => match ($state) {
    'accepted' => 'badge badge-success',
    'failed' => 'badge badge-danger',
    'processing' => 'badge badge-info',
    default => 'badge badge-warning',
};

$pluginTabs = [
    'call-mail-delivery' => ['label' => 'Delivery log', 'icon' => 'fa-paper-plane'],
];
?>
<section id="call-mail-delivery" class="u-pt-16 u-mb-20">
    <div class="u-flex-gap u-mb-12">
        <form method="post" class="u-inline">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
            <button type="submit" class="btn btn-secondary" name="call_mail_test" value="1">
                <i class="fas fa-paper-plane"></i> Send test email
            </button>
        </form>
        <?php if ($counts['failed'] > 0): ?>
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
                <button type="submit" class="btn btn-secondary" name="call_mail_retry" value="1">
                    <i class="fas fa-rotate-right"></i> Retry failed (<?= (int) $counts['failed'] ?>)
                </button>
            </form>
        <?php endif; ?>
    </div>

    <div class="u-flex-gap u-mb-12">
        <a href="?tab=call-mail-delivery&amp;cmn_state=all" class="badge <?= $filterState === 'all' ? 'badge-primary' : 'badge-secondary' ?>">All</a>
        <a href="?tab=call-mail-delivery&amp;cmn_state=accepted" class="badge <?= $filterState === 'accepted' ? 'badge-success' : 'badge-secondary' ?>">Accepted (<?= (int) $counts['accepted'] ?>)</a>
        <a href="?tab=call-mail-delivery&amp;cmn_state=pending" class="badge <?= $filterState === 'pending' ? 'badge-warning' : 'badge-secondary' ?>">Pending (<?= (int) $counts['pending'] ?>)</a>
        <a href="?tab=call-mail-delivery&amp;cmn_state=failed" class="badge <?= $filterState === 'failed' ? 'badge-danger' : 'badge-secondary' ?>">Failed (<?= (int) $counts['failed'] ?>)</a>
    </div>

    <p class="u-fs-12 u-muted u-mb-12">Status "accepted" means local Postfix accepted the SMTP transaction; final remote delivery depends on your relay.</p>

    <?php if ($error !== ''): ?>
        <p class="u-danger u-mb-12"><?= $escape($error) ?></p>
    <?php elseif ($rows === []): ?>
        <p class="u-muted">No delivery log entries match the current filter.</p>
    <?php else: ?>
        <?= uiTableOpen(['Time', 'Recipient', 'Subject', 'Status', 'Attempts', 'Error']) ?>
        <?php foreach ($rows as $row): $state = (string) ($row['state'] ?? 'pending'); ?>
            <tr>
                <td><?= $escape($row['updated_at'] ?? '') ?></td>
                <td><?= $escape($row['recipient'] ?? '') ?></td>
                <td><?= $escape($row['subject'] ?? '') ?></td>
                <td><span class="<?= $escape($badgeClass($state)) ?>"><?= $escape($state) ?></span></td>
                <td><?= (int) ($row['attempts'] ?? 0) ?></td>
                <td><?= $escape($row['last_error'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        <?= uiTableClose() ?>
    <?php endif; ?>
</section>
