<?php
/** AiPBX Call Mail Notification - shared plugin helpers. */
final class CallMailNotification
{
    public static function db(): PDO
    {
        if (!function_exists('getDB')) throw new RuntimeException('AiPBX getDB() is unavailable');
        $db = getDB();
        if (!$db instanceof PDO) throw new RuntimeException('AiPBX getDB() did not return PDO');
        return $db;
    }

    public static function enabled($value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    public static function validEmail($value): ?string
    {
        $value = trim((string)$value);
        return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    private static function extension(string $number): string
    {
        return preg_match('/^[0-9A-Za-z*#_-]{1,32}$/D', $number) ? $number : '';
    }

    public static function userForExtension(PDO $db, string $extension): ?array
    {
        $extension = self::extension($extension);
        if ($extension === '') return null;
        $q = $db->prepare("SELECT full_name,email,extension FROM sys_users WHERE extension = ? AND is_active = 1 AND COALESCE(is_device,0) = 0 AND COALESCE(extension_type,'sip') <> 'fax' LIMIT 1");
        $q->execute([$extension]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function mergeData(array $old, array $new): array
    {
        foreach ($new as $key => $value) {
            if ($value === null || $value === '') continue;
            if (is_array($value) && isset($old[$key]) && is_array($old[$key])) {
                $old[$key] = self::mergeData($old[$key], $value);
            } else $old[$key] = $value;
        }
        return $old;
    }

    public static function extensions(array $data, array $known): array
    {
        foreach (['from_extension', 'agent_extension'] as $field) {
            $ext = self::extension((string)($data[$field] ?? ''));
            if ($ext !== '') $known[$ext] = true;
        }
        if (($data['direction'] ?? '') === 'internal') {
            foreach (['caller', 'callee'] as $field) {
                $person = $data[$field] ?? null;
                $ext = is_array($person) ? self::extension((string)($person['number'] ?? '')) : '';
                if ($ext !== '') $known[$ext] = true;
            }
        }
        return $known;
    }

    public static function queue(PDO $db, string $id, string $phase, string $to, string $from, string $subject, string $body): void
    {
        $dedup = hash('sha256', $id . "\0" . $phase . "\0" . strtolower($to));
        $q = $db->prepare('INSERT IGNORE INTO plg_call_mail_queue (dedup_key,recipient,sender,subject,body) VALUES (?,?,?,?,?)');
        $q->execute([$dedup, $to, $from, $subject, $body]);
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        if ($value === '') return null;
        try { return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Europe/Berlin')); }
        catch (Throwable $e) { return null; }
    }

    private static function timestamp(?DateTimeImmutable $date): string
    {
        return $date ? $date->format('Y.m.d H:i') : 'unknown';
    }

    private static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private static function clean($value): string
    {
        $value = trim((string)$value);
        $value = str_replace('\\', ' ', $value);
        $value = preg_replace('/[\x00-\x1f\x7f"]+/u', ' ', $value) ?? ''; 
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    private static function person(array $person): string
    {
        $contact = is_array($person['contact'] ?? null) ? $person['contact'] : [];
        return self::clean($contact['display_name'] ?? $person['name'] ?? '');
    }

    public static function message(array $data, string $phase, array $names): array
    {
        $caller = is_array($data['caller'] ?? null) ? $data['caller'] : [];
        $callee = is_array($data['callee'] ?? null) ? $data['callee'] : [];
        $direction = strtolower((string)($data['direction'] ?? 'inbound'));
        if (!in_array($direction, ['inbound', 'outbound', 'internal'], true)) $direction = 'inbound';
        $outcome = strtolower((string)($data['outcome'] ?? 'unknown'));
        $lost = $phase === 'end' && in_array($outcome, ['missed', 'abandoned', 'no_answer', 'no-answer', 'busy', 'failed'], true);
        $start = self::date((string)($data['started_at'] ?? ''));
        $answered = self::date((string)($data['answered_at'] ?? ''));
        $end = self::date((string)($data['ended_at'] ?? ''));
        $talk = max(0, (int)($data['talk_seconds'] ?? 0));
        $waitAvailable = array_key_exists('wait_seconds', $data) && is_numeric($data['wait_seconds']);
        $wait = $waitAvailable ? max(0, (int)$data['wait_seconds']) : null;
        $total = ($start && $end) ? max(0, $end->getTimestamp() - $start->getTimestamp()) : null;
        $id = self::clean($data['linkedid'] ?? 'unknown');
        $ext = self::clean($direction === 'outbound' ? ($data['from_extension'] ?? '') : ($data['agent_extension'] ?? ''));
        if ($direction === 'internal') {
            $ext = self::clean($callee['number'] ?? $data['agent_extension'] ?? '');
        }
        $ext = $ext !== '' ? $ext : 'unknown';
        $extName = self::clean($names[$ext] ?? '');
        $sourceName = self::person($caller);
        $targetName = self::person($callee);
        $from = self::clean($caller['number'] ?? $data['from_extension'] ?? 'unknown');
        $to = self::clean($callee['number'] ?? $data['did'] ?? 'unknown');
        $did = self::clean($data['did'] ?? '');
        if ($direction === 'outbound') {
            $calledNumber = $to;
            $originNumber = $did !== '' ? $did : $from;
            $calledName = $targetName;
            $ownerName = $extName !== '' ? $extName : $sourceName;
            $prefix = $phase === 'start' ? 'outgoingcall' : ($lost ? 'endoutgoingcalllost' : 'endoutgoingcall');
            $tail = 'from ' . $originNumber . ' extension ' . $ext . ' "' . ($ownerName ?: 'unknown') . '"';
            $number = $calledNumber;
            $displayName = $calledName;
        } elseif ($direction === 'internal') {
            $prefix = $phase === 'start' ? 'internalcall' : ($lost ? 'endinternalcalllost' : 'endinternalcall');
            $tail = 'to extension ' . $ext . ' "' . ($extName ?: $targetName ?: 'unknown') . '"';
            $number = $from;
            $displayName = $sourceName;
        } else {
            $prefix = $phase === 'start' ? 'incomingcall' : ($lost ? 'endcalllost' : 'endcall');
            $tail = 'to ' . ($did !== '' ? $did : $to) . ' destination ' . $ext . ' "' . ($extName ?: $targetName ?: 'unknown') . '"';
            $number = $from;
            $displayName = $sourceName;
        }
        $subject = $prefix . ' ' . ($number ?: 'unknown') . ' "' . ($displayName ?: 'unknown') . '"';
        if ($phase === 'end') {
            $subject .= ' duration ' . self::duration($talk);
            if ($direction === 'inbound' && $wait !== null) $subject .= ' wait ' . self::duration($wait);
        }
        $subject .= ' ' . self::timestamp($start) . ' ' . $tail . ' id ' . $id;
        // The database subject column is VARCHAR(255). Keep UTF-8 boundaries intact.
        if (strlen($subject) > 255) {
            $subject = function_exists('mb_strcut') ? mb_strcut($subject, 0, 255, 'UTF-8') : substr($subject, 0, 255);
        }
        $lines = [
            'Call event: ' . $prefix,
            'Call direction: ' . ucfirst($direction),
            'Caller number: ' . ($from ?: 'unknown'),
            'Caller name: ' . ($sourceName ?: 'unknown'),
            'Called number: ' . ($to ?: 'unknown'),
            'Called name: ' . ($targetName ?: 'unknown'),
            'DID: ' . ($did ?: 'unknown'),
            'Extension: ' . $ext,
            'Extension name: ' . ($extName ?: 'unknown'),
            'Call start: ' . self::timestamp($start),
        ];
        if ($phase === 'end') {
            $lines[] = 'Call answered: ' . self::timestamp($answered);
            $lines[] = 'Call end: ' . self::timestamp($end);
            $lines[] = 'Talk duration: ' . self::duration($talk);
            $lines[] = 'Waiting time before answer: ' . ($wait === null ? 'not available' : self::duration($wait));
            $lines[] = 'Total call duration: ' . ($total === null ? 'not available' : self::duration($total));
            $lines[] = 'Call status: ' . $outcome;
            $lines[] = 'Note: waiting time before answer may include IVR and ringing, not just queue time.';
        }
        $lines[] = 'Call ID: ' . $id;
        return [$subject, implode("\n", $lines) . "\n"];
    }

    public static function enqueuePhase(PDO $db, string $id, string $phase, array $data, array $extensions, array $settings, ?string $onlyExtension = null): void
    {
        if (!self::enabled($settings['enabled_notifications'] ?? false)) return;
        if (!self::enabled($settings[$phase === 'start' ? 'notify_start' : 'notify_end'] ?? true)) return;
        $sender = self::validEmail($settings['sender_email'] ?? '');
        if ($sender === null) return;
        $recipients = [];
        $admin = self::validEmail($settings['admin_email'] ?? '');
        if ($onlyExtension === null && $admin !== null) $recipients[strtolower($admin)] = $admin;
        $names = [];
        if (self::enabled($settings['notify_extensions'] ?? true)) {
            foreach (array_keys($extensions) as $extension) {
                if ($onlyExtension !== null && $extension !== $onlyExtension) continue;
                $user = self::userForExtension($db, $extension);
                if ($user === null) continue;
                $names[$extension] = (string)$user['full_name'];
                $email = self::validEmail($user['email'] ?? '');
                if ($email !== null) $recipients[strtolower($email)] = $email;
            }
        }
        [$subject, $body] = self::message($data, $phase, $names);
        foreach ($recipients as $recipient) self::queue($db, $id, $phase, $recipient, $sender, $subject, $body);
    }
}
