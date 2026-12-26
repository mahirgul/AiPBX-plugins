<?php
require_once dirname(__DIR__) . '/lib/Notification.php';
$rows = [];
$error = '';
try {
    $rows = CallMailNotification::db()->query('SELECT recipient, subject, state, attempts, updated_at, last_error FROM plg_call_mail_queue ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error = 'Delivery log currently unavailable.'; }
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="card"><div class="card-header"><div class="card-title">Call Mail Notification: Delivery log</div></div>
<div style="padding:16px;overflow-x:auto">
<p>accepted = accepted by local Postfix; final delivery is not guaranteed.</p>
<?php if ($error !== ''): ?><p><?= $escape($error) ?></p><?php endif; ?>
<table class="table"><thead><tr><th>Time</th><th>Recipient</th><th>Subject</th><th>Status</th><th>Attempts</th><th>Error</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr>
<td><?= $escape($row['updated_at']) ?></td><td><?= $escape($row['recipient']) ?></td><td><?= $escape($row['subject']) ?></td><td><?= $escape($row['state']) ?></td><td><?= $escape($row['attempts']) ?></td><td><?= $escape($row['last_error']) ?></td>
</tr><?php endforeach; ?>
</tbody></table></div></div>
