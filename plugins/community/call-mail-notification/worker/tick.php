<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Notification.php';
require_once dirname(__DIR__) . '/lib/SmtpClient.php';

/**
 * Background mail queue processor (hooks.worker).
 * Bounded to at most 5 messages and 3.5 seconds per tick so the shared webhook worker is never stalled.
 * Never throws (Safe Mode).
 */
return static function (string $slug, array $settings): void {
    static $lastPruneAt = 0;

    try {
        $db = CallMailNotification::db();
        $startedAt = microtime(true);

        // Recover rows stuck in 'processing' if the worker restarted mid-delivery.
        $db->exec("UPDATE plg_call_mail_queue SET state = 'pending' WHERE state = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)");

        // Periodic retention cleanup (at most once per hour, batched to avoid long locks).
        $now = time();
        if (($now - $lastPruneAt) >= 3600) {
            $lastPruneAt = $now;
            try {
                CallMailNotification::pruneOldRecords($db, CallMailNotification::retentionDays($settings));
            } catch (Throwable $pruneErr) {
                error_log('[call-mail-notification] retention prune failed: ' . $pruneErr->getMessage());
            }
        }

        $ids = $db->query("SELECT id FROM plg_call_mail_queue WHERE state = 'pending' AND next_attempt <= NOW() ORDER BY id ASC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            if ((microtime(true) - $startedAt) >= 3.5) {
                break;
            }
            $claim = $db->prepare("UPDATE plg_call_mail_queue SET state = 'processing', attempts = attempts + 1 WHERE id = ? AND state = 'pending'");
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $q = $db->prepare('SELECT * FROM plg_call_mail_queue WHERE id = ?');
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }

            $ok = false;
            $error = '';
            $unreachable = false;
            try {
                $to = CallMailNotification::validEmail($row['recipient'] ?? '');
                $from = CallMailNotification::validEmail($row['sender'] ?? '');
                if ($to === null || $from === null) {
                    throw new RuntimeException('Invalid email address');
                }
                CallMailSmtpClient::send($to, $from, (string) ($row['subject'] ?? ''), (string) ($row['body'] ?? ''));
                $ok = true;
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 500, 'UTF-8');
                $unreachable = str_starts_with($error, 'Postfix unreachable');
            }

            if ($ok) {
                $db->prepare("UPDATE plg_call_mail_queue SET state = 'accepted', last_error = NULL WHERE id = ?")->execute([$id]);
            } else {
                $attempts = (int) ($row['attempts'] ?? 1);
                $delay = min(3600, 60 * (2 ** min(6, $attempts)));
                $state = $attempts >= 5 ? 'failed' : 'pending';
                $db->prepare('UPDATE plg_call_mail_queue SET state = ?, last_error = ?, next_attempt = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?')
                    ->execute([$state, $error, $delay, $id]);
                if ($unreachable) {
                    // Stop trying additional queued rows during this tick when Postfix is down.
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[call-mail-notification] worker tick error: ' . $e->getMessage());
    }
};
