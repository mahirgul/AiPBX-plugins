<?php
require_once dirname(__DIR__) . '/lib/Notification.php';
require_once dirname(__DIR__) . '/lib/SmtpClient.php';
return static function (string $slug, array $settings): void {
    $db = CallMailNotification::db();
    $db->exec("UPDATE plg_call_mail_queue SET state = 'pending' WHERE state = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
    $ids = $db->query("SELECT id FROM plg_call_mail_queue WHERE state = 'pending' AND next_attempt <= NOW() ORDER BY id ASC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $claim = $db->prepare("UPDATE plg_call_mail_queue SET state = 'processing', attempts = attempts + 1 WHERE id = ? AND state = 'pending'");
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) continue;
        $q = $db->prepare('SELECT * FROM plg_call_mail_queue WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) continue;
        $ok = false; $error = '';
        try {
            $to = CallMailNotification::validEmail($row['recipient']);
            $from = CallMailNotification::validEmail($row['sender']);
            if ($to === null || $from === null) throw new RuntimeException('Invalid email address');
            CallMailSmtpClient::send($to, $from, (string)$row['subject'], (string)$row['body']);
            $ok = true;
        } catch (Throwable $e) {
            $error = substr($e->getMessage(), 0, 500);
        }
        if ($ok) {
            $db->prepare("UPDATE plg_call_mail_queue SET state = 'accepted', last_error = NULL WHERE id = ?")->execute([$id]);
        } else {
            $attempts = (int)$row['attempts'];
            $delay = min(3600, 60 * (2 ** min(6, $attempts)));
            $state = $attempts >= 5 ? 'failed' : 'pending';
            $db->prepare('UPDATE plg_call_mail_queue SET state = ?, last_error = ?, next_attempt = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?')->execute([$state, $error, $delay, $id]);
        }
    }
};
