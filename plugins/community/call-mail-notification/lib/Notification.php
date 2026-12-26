<?php

declare(strict_types=1);

/** AiPBX Call Mail Notification — shared helpers, formatting, filters, and settings validation. */
final class CallMailNotification
{
    public const MAX_ADMIN_RECIPIENTS = 10;
    public const DEFAULT_RETENTION_DAYS = 30;
    private const MAX_FIELD_CHARS = 180;
    private const LOST_OUTCOMES = ['missed', 'abandoned', 'no_answer', 'no-answer', 'busy', 'failed'];

    public static function db(): PDO
    {
        if (!function_exists('getDB')) {
            throw new RuntimeException('AiPBX getDB() is unavailable');
        }
        $db = getDB();
        if (!$db instanceof PDO) {
            throw new RuntimeException('AiPBX getDB() did not return PDO');
        }
        return $db;
    }

    public static function enabled(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    public static function validEmail(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > 254 || preg_match('/[\x00-\x1f\x7f<>]/', $value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    /**
     * Parse one or more comma/semicolon-separated email addresses (up to MAX_ADMIN_RECIPIENTS).
     *
     * @return list<string>
     */
    public static function parseEmailList(mixed $raw): array
    {
        $rawStr = trim((string) $raw);
        if ($rawStr === '') {
            return [];
        }
        $out = [];
        $parts = preg_split('/[,;]+/', $rawStr) ?: [];
        foreach ($parts as $part) {
            $email = self::validEmail($part);
            if ($email === null) {
                continue;
            }
            $key = strtolower($email);
            if (!isset($out[$key])) {
                $out[$key] = $email;
                if (count($out) >= self::MAX_ADMIN_RECIPIENTS) {
                    break;
                }
            }
        }
        return array_values($out);
    }

    /**
     * Resolve the sender address from plugin settings, falling back to AiPBX's configured portal sender.
     */
    public static function resolveSender(array $settings): ?string
    {
        $configured = self::validEmail($settings['sender_email'] ?? '');
        if ($configured !== null) {
            return $configured;
        }
        if (class_exists('MailTemplateService') && method_exists('MailTemplateService', 'sender')) {
            try {
                $sender = MailTemplateService::sender('portal');
                if (is_array($sender) && isset($sender[0])) {
                    return self::validEmail($sender[0]);
                }
            } catch (Throwable $ignored) {
            }
        }
        return null;
    }

    /**
     * Resolve the display timezone from settings, falling back to PHP/system timezone, then UTC.
     */
    public static function resolveTimezone(array $settings): DateTimeZone
    {
        $tz = trim((string) ($settings['timezone'] ?? ''));
        if ($tz !== '') {
            try {
                return new DateTimeZone($tz);
            } catch (Throwable $ignored) {
            }
        }
        $sys = @date_default_timezone_get();
        if (is_string($sys) && $sys !== '') {
            try {
                return new DateTimeZone($sys);
            } catch (Throwable $ignored) {
            }
        }
        return new DateTimeZone('UTC');
    }

    public static function retentionDays(array $settings): int
    {
        $raw = $settings['retention_days'] ?? self::DEFAULT_RETENTION_DAYS;
        if (!is_numeric($raw)) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        return max(1, min(365, (int) $raw));
    }

    public static function minTalkSeconds(array $settings): int
    {
        $raw = $settings['min_talk_seconds'] ?? 0;
        if (!is_numeric($raw)) {
            return 0;
        }
        return max(0, min(86400, (int) $raw));
    }

    /**
     * Validate plugin settings before saving (hooks.settings_validate).
     *
     * @throws InvalidArgumentException
     */
    public static function validateSettings(array $settings): void
    {
        $adminRaw = trim((string) ($settings['admin_email'] ?? ''));
        if ($adminRaw !== '') {
            $parts = array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $adminRaw) ?: []), static fn(string $s): bool => $s !== ''));
            if (count($parts) > self::MAX_ADMIN_RECIPIENTS) {
                throw new InvalidArgumentException('At most ' . self::MAX_ADMIN_RECIPIENTS . ' administrator email addresses are allowed.');
            }
            foreach ($parts as $part) {
                if (self::validEmail($part) === null) {
                    throw new InvalidArgumentException('Invalid administrator email address: ' . self::clean($part, 80));
                }
            }
        }

        $senderRaw = trim((string) ($settings['sender_email'] ?? ''));
        if ($senderRaw !== '' && self::validEmail($senderRaw) === null) {
            throw new InvalidArgumentException('Invalid sender email address.');
        }

        $tz = trim((string) ($settings['timezone'] ?? ''));
        if ($tz !== '') {
            try {
                new DateTimeZone($tz);
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Invalid timezone (use an IANA identifier such as Europe/Berlin or UTC).');
            }
        }

        $minTalk = $settings['min_talk_seconds'] ?? '0';
        if ($minTalk !== '' && (!is_numeric($minTalk) || (int) $minTalk < 0 || (int) $minTalk > 86400)) {
            throw new InvalidArgumentException('Minimum talk duration must be between 0 and 86400 seconds.');
        }

        $retention = $settings['retention_days'] ?? (string) self::DEFAULT_RETENTION_DAYS;
        if ($retention !== '' && (!is_numeric($retention) || (int) $retention < 1 || (int) $retention > 365)) {
            throw new InvalidArgumentException('Log retention must be between 1 and 365 days.');
        }
    }

    private static function extension(string $number): string
    {
        return preg_match('/^[0-9A-Za-z*#_-]{1,32}$/D', $number) ? $number : '';
    }

    public static function userForExtension(PDO $db, string $extension): ?array
    {
        $extension = self::extension($extension);
        if ($extension === '') {
            return null;
        }
        $q = $db->prepare("SELECT full_name,email,extension FROM sys_users WHERE extension = ? AND is_active = 1 AND COALESCE(is_device,0) = 0 AND COALESCE(extension_type,'sip') <> 'fax' LIMIT 1");
        $q->execute([$extension]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function mergeData(array $old, array $new): array
    {
        foreach ($new as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (is_array($value) && isset($old[$key]) && is_array($old[$key])) {
                $old[$key] = self::mergeData($old[$key], $value);
            } else {
                $old[$key] = $value;
            }
        }
        return $old;
    }

    public static function extensions(array $data, array $known): array
    {
        foreach (['from_extension', 'agent_extension'] as $field) {
            $ext = self::extension((string) ($data[$field] ?? ''));
            if ($ext !== '') {
                $known[$ext] = true;
            }
        }
        if (($data['direction'] ?? '') === 'internal') {
            foreach (['caller', 'callee'] as $field) {
                $person = $data[$field] ?? null;
                $ext = is_array($person) ? self::extension((string) ($person['number'] ?? '')) : '';
                if ($ext !== '') {
                    $known[$ext] = true;
                }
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

    private static function date(string $value, DateTimeZone $tz): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone($tz);
        } catch (Throwable $e) {
            return null;
        }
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

    private static function clean(mixed $value, int $maxChars = self::MAX_FIELD_CHARS): string
    {
        $value = trim((string) $value);
        $value = str_replace('\\', ' ', $value);
        $value = preg_replace('/[\x00-\x1f\x7f"]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($maxChars > 0 && mb_strlen($value, 'UTF-8') > $maxChars) {
            $value = rtrim(mb_substr($value, 0, $maxChars, 'UTF-8'));
        }
        return $value;
    }

    private static function person(array $person): string
    {
        $contact = is_array($person['contact'] ?? null) ? $person['contact'] : [];
        return self::clean($contact['display_name'] ?? $person['name'] ?? '');
    }

    private static function queueName(array $data): string
    {
        $raw = $data['queue_name'] ?? $data['queue'] ?? '';
        if (is_array($raw)) {
            $raw = $raw['title'] ?? $raw['name'] ?? '';
        }
        return self::clean($raw, 80);
    }

    public static function direction(array $data): string
    {
        $direction = strtolower((string) ($data['direction'] ?? 'inbound'));
        return in_array($direction, ['inbound', 'outbound', 'internal'], true) ? $direction : 'inbound';
    }

    public static function isLostOutcome(array $data): bool
    {
        $outcome = strtolower((string) ($data['outcome'] ?? 'unknown'));
        return in_array($outcome, self::LOST_OUTCOMES, true);
    }

    public static function shouldNotify(array $data, string $phase, array $settings): bool
    {
        if (!self::enabled($settings['enabled_notifications'] ?? false)) {
            return false;
        }

        $direction = self::direction($data);
        $dirKey = 'notify_' . $direction;
        if (!self::enabled($settings[$dirKey] ?? true)) {
            return false;
        }

        $onlyMissed = self::enabled($settings['only_missed'] ?? false);
        if ($onlyMissed) {
            if ($phase !== 'end') {
                return false;
            }
            return self::isLostOutcome($data);
        }

        if (!self::enabled($settings[$phase === 'start' ? 'notify_start' : 'notify_end'] ?? true)) {
            return false;
        }

        if ($phase === 'end' && !self::isLostOutcome($data)) {
            $minTalk = self::minTalkSeconds($settings);
            $talk = max(0, (int) ($data['talk_seconds'] ?? 0));
            if ($minTalk > 0 && $talk < $minTalk) {
                return false;
            }
        }

        return true;
    }

    /**
     * Format the email subject and plain-text body for a call start or end event.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $names extension => full_name
     * @return array{0: string, 1: string}
     */
    public static function message(array $data, string $phase, array $names, ?DateTimeZone $tz = null): array
    {
        $tz ??= self::resolveTimezone([]);
        $caller = is_array($data['caller'] ?? null) ? $data['caller'] : [];
        $callee = is_array($data['callee'] ?? null) ? $data['callee'] : [];
        $direction = self::direction($data);
        $outcome = self::clean(strtolower((string) ($data['outcome'] ?? 'unknown')), 40) ?: 'unknown';
        $lost = $phase === 'end' && self::isLostOutcome($data);
        $start = self::date((string) ($data['started_at'] ?? ''), $tz);
        $answered = self::date((string) ($data['answered_at'] ?? ''), $tz);
        $end = self::date((string) ($data['ended_at'] ?? ''), $tz);
        $talk = max(0, (int) ($data['talk_seconds'] ?? 0));
        $waitAvailable = array_key_exists('wait_seconds', $data) && is_numeric($data['wait_seconds']);
        $wait = $waitAvailable ? max(0, (int) $data['wait_seconds']) : null;
        $total = ($start && $end) ? max(0, $end->getTimestamp() - $start->getTimestamp()) : null;
        $id = self::clean($data['linkedid'] ?? 'unknown', 100) ?: 'unknown';
        $queue = self::queueName($data);

        $ext = self::clean($direction === 'outbound' ? ($data['from_extension'] ?? '') : ($data['agent_extension'] ?? ''), 32);
        if ($direction === 'internal') {
            $ext = self::clean($callee['number'] ?? $data['agent_extension'] ?? '', 32);
        }
        $ext = $ext !== '' ? $ext : 'unknown';
        $extName = self::clean($names[$ext] ?? '');
        $sourceName = self::person($caller);
        $targetName = self::person($callee);
        $from = self::clean($caller['number'] ?? $data['from_extension'] ?? 'unknown', 64);
        $to = self::clean($callee['number'] ?? $data['did'] ?? 'unknown', 64);
        $did = self::clean($data['did'] ?? '', 64);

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
            if ($direction === 'inbound' && $wait !== null) {
                $subject .= ' wait ' . self::duration($wait);
            }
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
        ];
        if ($queue !== '') {
            $lines[] = 'Queue: ' . $queue;
        }
        $lines[] = 'Extension: ' . $ext;
        $lines[] = 'Extension name: ' . ($extName ?: 'unknown');
        $lines[] = 'Call start: ' . self::timestamp($start);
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

    public static function enqueuePhase(
        PDO $db,
        string $id,
        string $phase,
        array $data,
        array $extensions,
        array $settings,
        ?string $onlyExtension = null
    ): void {
        if (!self::shouldNotify($data, $phase, $settings)) {
            return;
        }
        $sender = self::resolveSender($settings);
        if ($sender === null) {
            return;
        }

        // Resolve display names for every involved extension even in admin-only mode.
        $allExtensions = self::extensions($data, $extensions);
        $usersByExt = [];
        $names = [];
        foreach (array_keys($allExtensions) as $ext) {
            $user = self::userForExtension($db, (string) $ext);
            if ($user !== null) {
                $usersByExt[$ext] = $user;
                $names[$ext] = (string) ($user['full_name'] ?? '');
            }
        }

        $recipients = [];
        if ($onlyExtension === null) {
            foreach (self::parseEmailList($settings['admin_email'] ?? '') as $admin) {
                $recipients[strtolower($admin)] = $admin;
            }
        }
        if (self::enabled($settings['notify_extensions'] ?? true)) {
            foreach (array_keys($extensions) as $extension) {
                if ($onlyExtension !== null && $extension !== $onlyExtension) {
                    continue;
                }
                $user = $usersByExt[$extension] ?? self::userForExtension($db, (string) $extension);
                if ($user === null) {
                    continue;
                }
                $names[$extension] = (string) ($user['full_name'] ?? '');
                $email = self::validEmail($user['email'] ?? '');
                if ($email !== null) {
                    $recipients[strtolower($email)] = $email;
                }
            }
        }

        if ($recipients === []) {
            return;
        }

        $tz = self::resolveTimezone($settings);
        [$subject, $body] = self::message($data, $phase, $names, $tz);
        foreach ($recipients as $recipient) {
            self::queue($db, $id, $phase, $recipient, $sender, $subject, $body);
        }
    }

    /**
     * Prune completed call snapshots and finished queue rows older than retention_days.
     */
    public static function pruneOldRecords(PDO $db, int $retentionDays): void
    {
        $days = max(1, min(365, $retentionDays));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $delCalls = $db->prepare('DELETE FROM plg_call_mail_calls WHERE completed = 1 AND updated_at < ? LIMIT 500');
        $delCalls->execute([$cutoff]);
        $delQueue = $db->prepare("DELETE FROM plg_call_mail_queue WHERE state IN ('accepted', 'failed') AND updated_at < ? LIMIT 500");
        $delQueue->execute([$cutoff]);
    }

    /**
     * Send one test email immediately to the first configured administrator email address.
     */
    public static function sendTestEmail(array $settings): string
    {
        $admins = self::parseEmailList($settings['admin_email'] ?? '');
        if ($admins === []) {
            throw new InvalidArgumentException('Configure at least one valid administrator email address first.');
        }
        $sender = self::resolveSender($settings);
        if ($sender === null) {
            throw new InvalidArgumentException('Configure a sender email address (or set a portal mail sender in AiPBX Mail Settings).');
        }
        $tz = self::resolveTimezone($settings);
        $now = (new DateTimeImmutable('now', $tz))->format('Y.m.d H:i');
        $subject = 'AiPBX Call Mail Notification test ' . $now;
        $body = implode("\n", [
            'This is a test message from the AiPBX Call Mail Notification plugin.',
            'Timezone: ' . $tz->getName(),
            'Time: ' . $now,
            'Transport: local Postfix SMTP (127.0.0.1:25)',
        ]) . "\n";
        CallMailSmtpClient::send($admins[0], $sender, $subject, $body);
        return 'Test email accepted by local Postfix for ' . $admins[0] . '.';
    }
}
