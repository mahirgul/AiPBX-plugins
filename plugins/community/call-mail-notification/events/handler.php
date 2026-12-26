<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/Notification.php';

return static function (string $eventName, array $envelope, array $settings): void {
    if (!CallMailNotification::enabled($settings['enabled_notifications'] ?? false)) {
        return;
    }
    $data = $envelope['data'] ?? [];
    if (!is_array($data)) {
        return;
    }
    $id = trim((string) ($data['linkedid'] ?? ''));
    if ($id === '' || strlen($id) > 100) {
        return;
    }
    $data['linkedid'] = $id;

    $db = CallMailNotification::db();
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT data_json, extensions_json, completed FROM plg_call_mail_calls WHERE linkedid = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $db->prepare("INSERT IGNORE INTO plg_call_mail_calls (linkedid, data_json, extensions_json) VALUES (?, '{}', '{}')")->execute([$id]);
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        $oldData = json_decode((string) ($row['data_json'] ?? '{}'), true);
        $oldExtensions = json_decode((string) ($row['extensions_json'] ?? '{}'), true);
        $merged = CallMailNotification::mergeData(is_array($oldData) ? $oldData : [], $data);
        $known = CallMailNotification::extensions($data, is_array($oldExtensions) ? $oldExtensions : []);
        $completed = (int) ($row['completed'] ?? 0) === 1;

        if (!$completed) {
            if ($eventName === 'call.ringing') {
                CallMailNotification::enqueuePhase($db, $id, 'start', $merged, [], $settings);
            }
            if (in_array($eventName, ['call.ringing', 'call.offered', 'call.answered'], true)) {
                foreach (array_keys($known) as $ext) {
                    CallMailNotification::enqueuePhase($db, $id, 'start', $merged, [$ext => true], $settings, (string) $ext);
                }
            }
            if ($eventName === 'call.completed') {
                CallMailNotification::enqueuePhase($db, $id, 'start', $merged, [], $settings);
                CallMailNotification::enqueuePhase($db, $id, 'end', $merged, $known, $settings);
                $completed = true;
            }
        }

        $db->prepare('UPDATE plg_call_mail_calls SET data_json = ?, extensions_json = ?, completed = ? WHERE linkedid = ?')->execute([
            json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            json_encode($known),
            (int) $completed,
            $id,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
};
