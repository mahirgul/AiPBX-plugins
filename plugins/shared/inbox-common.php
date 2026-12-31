<?php

declare(strict_types=1);

/**
 * Shared L0 database, revision clock, chat-notice, and mobile projection helpers
 * for AiPBX messaging inbox plugins (`messenger`, `whatsapp`, `telegram`).
 *
 * Symlinked into `plugins/community/<slug>/lib/inbox-common.php` and embedded as
 * a regular file into each plugin archive by `build-catalog.php`. Guarded against
 * redeclaration when multiple messaging plugins load in the same PHP request.
 */
if (!trait_exists('PluginInboxDbTrait', false)) {
    trait PluginInboxDbTrait
    {
        private ?bool $deviceColumn = null;
        private ?bool $extensionColumn = null;

        private function query(string $sql, array $parameters = []): PDOStatement
        {
            $statement = $this->db->prepare($sql);
            $statement->execute($parameters);
            return $statement;
        }

        private function row(string $sql, array $parameters = []): ?array
        {
            return $this->query($sql, $parameters)->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        private function rows(string $sql, array $parameters = []): array
        {
            return $this->query($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
        }

        private function transaction(Closure $operation): mixed
        {
            for ($attempt = 0; ; $attempt++) {
                $this->db->beginTransaction();
                try {
                    $result = $operation();
                    $this->db->commit();
                    return $result;
                } catch (Throwable $failure) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    if ($attempt >= 2 || !$failure instanceof PDOException
                        || !in_array((int) ($failure->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                        throw $failure;
                    }
                    usleep(random_int(1000, 10000));
                }
            }
        }

        private function bumpRevisionClock(string $clockTable): int
        {
            $this->query("INSERT INTO {$clockTable} VALUES (1, 1) ON DUPLICATE KEY UPDATE revision = revision + 1");
            return (int) $this->query("SELECT revision FROM {$clockTable} WHERE id=1")->fetchColumn();
        }

        private function deviceFilter(string $alias = ''): string
        {
            $this->deviceColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'is_device'")->fetchColumn();
            return $this->deviceColumn ? ' AND ' . $alias . 'is_device=0' : '';
        }

        private function activeUser(string $alias = 'u.'): string
        {
            return $alias . 'is_active=1' . $this->deviceFilter($alias);
        }

        private function hasExtensionColumn(): bool
        {
            $this->extensionColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'extension'")->fetchColumn();
            return $this->extensionColumn;
        }

        /**
         * @param list<int> $userIds
         * @return list<string>
         */
        private function extensionsForUsers(array $userIds): array
        {
            $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $v): bool => $v > 0)));
            if ($ids === [] || !$this->hasExtensionColumn()) {
                return [];
            }
            $ids = array_slice($ids, 0, 25);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->rows(
                "SELECT DISTINCT extension FROM sys_users WHERE id IN ({$placeholders}) AND is_active=1" . $this->deviceFilter(),
                $ids
            );
            $exts = [];
            foreach ($rows as $row) {
                $ext = trim((string) ($row['extension'] ?? ''));
                if (preg_match('/^[0-9]{2,16}$/D', $ext) === 1) {
                    $exts[] = $ext;
                }
            }
            return $exts;
        }

        /**
         * Best-effort chat & mobile push delivery via core PluginChat::notice() (AiPBX 1.87+).
         * Always called AFTER transaction commit; never throws into webhook/action handlers.
         *
         * @param list<int> $userIds
         */
        private function sendChatNotices(array $userIds, string $text, int $conversationId): void
        {
            if (!class_exists('PluginChat') && class_exists('PluginManager', false)) {
                $coreChat = dirname((string) (new ReflectionClass('PluginManager'))->getFileName()) . '/PluginChat.php';
                if (is_file($coreChat)) {
                    require_once $coreChat;
                }
            }
            if (!class_exists('PluginChat')) {
                return;
            }
            $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace("\0", '', $text)));
            if ($clean === '') {
                return;
            }
            $clean = mb_substr($clean, 0, 250);
            $focus = $conversationId > 0 ? (string) $conversationId : '';
            foreach ($this->extensionsForUsers($userIds) as $ext) {
                try {
                    PluginChat::notice(self::SLUG, $ext, $clean, $focus);
                } catch (Throwable) {
                    // Missing chat.notice scope, stopped chat daemon, or muted user must never affect inbox writes.
                }
            }
        }

        public static function filename(string $hint, string $extension): string
        {
            $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(str_replace('\\', '/', $hint), PATHINFO_FILENAME)) ?: 'attachment';
            return substr($base, 0, 120) . '.' . $extension;
        }
    }
}

if (!class_exists('PluginMobileInboxHelper', false)) {
    final class PluginMobileInboxHelper
    {
        /**
         * Converts a naive UTC DB timestamp (`YYYY-MM-DD HH:MM:SS`) into the server's
         * configured display timezone (`date_default_timezone_get()`, matching `aipbx-chat`
         * and SMS) so iOS and Android apps render and sort external threads consistently
         * alongside internal chats.
         */
        public static function utcToLocal(string $stamp, ?string $targetTz = null): string
        {
            $stamp = trim($stamp);
            if ($stamp === '' || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $stamp) !== 1) {
                return $stamp;
            }
            try {
                $tzName = ($targetTz !== null && $targetTz !== '') ? $targetTz : date_default_timezone_get();
                $dt = new DateTimeImmutable(str_replace('T', ' ', substr($stamp, 0, 19)), new DateTimeZone('UTC'));
                return $dt->setTimezone(new DateTimeZone($tzName))->format('Y-m-d H:i:s');
            } catch (Throwable) {
                return $stamp;
            }
        }

        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array<string, mixed>>
         */
        public static function projectMessages(array $rows, string $statusField): array
        {
            $messages = [];
            foreach ($rows as $m) {
                $hasMedia = !empty($m['has_media']);
                $messages[] = [
                    'id'           => (string) $m['id'],
                    'direction'    => (string) ($m['direction'] ?? 'in'),
                    'sender'       => (string) ($m['sender'] ?? ''),
                    'msg_type'     => (string) ($m['msg_type'] ?? 'text'),
                    'body'         => (string) ($m['body'] ?? ''),
                    'filename'     => (string) ($m['filename'] ?? ''),
                    'has_media'    => $hasMedia,
                    'media_id'     => $hasMedia ? (string) $m['id'] : '',
                    'status'       => (string) ($m[$statusField] ?? 'sent'),
                    'error_detail' => (string) ($m['error_detail'] ?? ''),
                    'created_at'   => self::utcToLocal((string) ($m['created_at'] ?? '')),
                ];
            }
            return $messages;
        }

        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array<string, string>>
         */
        public static function projectEvents(array $rows): array
        {
            $events = [];
            foreach ($rows as $e) {
                $events[] = [
                    'id'         => (string) $e['id'],
                    'event_type' => (string) ($e['event_type'] ?? ''),
                    'actor'      => (string) ($e['actor'] ?? ''),
                    'target'     => (string) ($e['target'] ?? ''),
                    'note'       => (string) ($e['note'] ?? ''),
                    'created_at' => self::utcToLocal((string) ($e['created_at'] ?? '')),
                ];
            }
            return $events;
        }

        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array{id: int, name: string}>
         */
        public static function projectAgents(array $rows): array
        {
            $agents = [];
            foreach ($rows as $ag) {
                $agents[] = [
                    'id'   => (int) ($ag['id'] ?? 0),
                    'name' => (string) ($ag['name'] ?? ''),
                ];
            }
            return $agents;
        }

        public static function ensureRequestId(mixed $raw): string
        {
            $reqId = is_string($raw) ? $raw : '';
            return preg_match('/^[0-9a-f]{32}$/D', $reqId) === 1 ? $reqId : bin2hex(random_bytes(16));
        }
    }
}

if (!class_exists('PluginInboxAudioHelper', false)) {
    final class PluginInboxAudioHelper
    {
        private const FFMPEG_PATHS = ['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/bin/ffmpeg'];
        private const TRANSCODE_TIMEOUT_SEC = 15;
        private const FFMPEG_FORMAT_WHITELIST = 'ogg,mp3,mov,mp4,m4a,3gp,3g2,mj2,matroska,webm,wav,aac';

        /**
         * Canonicalizes libmagic MIME aliases for audio containers and browser/mobile recordings:
         * - iOS AVAudioRecorder `.m4a` (`audio/x-m4a`), Android/Chrome audio-only MP4 (`video/mp4` with `hdlr`/`soun`, no `vide`) -> `audio/mp4`
         * - OGG Opus/Vorbis (`application/ogg`, `audio/opus`) without video stream -> `audio/ogg`
         * - Chrome/Edge audio-only WebM (`video/webm` with `A_OPUS`/`A_VORBIS`, no `V_*` track) -> `audio/webm`
         * - WAV (`audio/x-wav`, `audio/vnd.wave`) -> `audio/wav`
         * - AAC ADTS (`audio/x-hx-aac-adts`, `audio/x-aac`) -> `audio/aac`
         * - MP3 aliases (`audio/mp3`, `audio/x-mpeg`) -> `audio/mpeg`
         */
        public static function normalizeMediaMime(string $rawMime, string $bytes): string
        {
            $mime = strtolower(trim(explode(';', $rawMime)[0]));
            $hasAudioHdlr = preg_match('/hdlr\x00.{7}soun/s', $bytes) === 1;
            $hasVideoHdlr = preg_match('/hdlr\x00.{7}vide/s', $bytes) === 1;
            if (in_array($mime, ['audio/x-m4a', 'audio/m4a', 'audio/mp4a-latm'], true) && !$hasVideoHdlr) {
                return 'audio/mp4';
            }
            if (in_array($mime, ['video/mp4', 'video/quicktime', 'video/3gpp', 'audio/3gpp'], true)
                && $hasAudioHdlr && !$hasVideoHdlr) {
                return 'audio/mp4';
            }
            if (in_array($mime, ['application/ogg', 'audio/opus', 'audio/x-opus+ogg'], true)
                && str_starts_with($bytes, 'OggS')
                && (str_contains($bytes, 'OpusHead') || str_contains($bytes, "\x01vorbis"))
                && !str_contains($bytes, "\x80theora")
                && !str_contains($bytes, 'VP80')
                && !str_contains($bytes, 'VP90')) {
                return 'audio/ogg';
            }
            if ($mime === 'video/webm'
                && str_starts_with($bytes, "\x1A\x45\xDF\xA3")
                && (str_contains($bytes, 'A_OPUS') || str_contains($bytes, 'A_VORBIS'))
                && !str_contains($bytes, 'V_VP')
                && !str_contains($bytes, 'V_AV1')
                && !str_contains($bytes, 'V_MPEG')) {
                return 'audio/webm';
            }
            if (in_array($mime, ['audio/x-wav', 'audio/vnd.wave', 'audio/wave'], true)) {
                return 'audio/wav';
            }
            if (in_array($mime, ['audio/x-aac', 'audio/aacp', 'audio/x-hx-aac-adts', 'audio/vnd.dlna.adts'], true)) {
                return 'audio/aac';
            }
            if (in_array($mime, ['audio/mp3', 'audio/x-mpeg'], true)) {
                return 'audio/mpeg';
            }
            return $mime;
        }

        public static function isOggOpus(string $bytes): bool
        {
            return str_starts_with($bytes, 'OggS')
                && str_contains($bytes, 'OpusHead')
                && !str_contains($bytes, "\x80theora")
                && !str_contains($bytes, 'VP80')
                && !str_contains($bytes, 'VP90');
        }

        public static function isCleanMp4Aac(string $bytes): bool
        {
            if (!str_contains($bytes, 'mp4a')
                || str_contains($bytes, 'moof')
                || str_contains($bytes, 'Opus')
                || str_contains($bytes, 'dOps')
                || preg_match('/hdlr\x00.{7}vide/s', $bytes) === 1) {
                return false;
            }
            $moov = strpos($bytes, 'moov');
            $mdat = strpos($bytes, 'mdat');
            return $moov !== false && ($mdat === false || $moov < $mdat);
        }

        public static function findFfmpeg(): ?string
        {
            if (!function_exists('proc_open')) {
                return null;
            }
            foreach (self::FFMPEG_PATHS as $bin) {
                if (@is_file($bin) && @is_executable($bin)) {
                    return $bin;
                }
            }
            return null;
        }

        /**
         * @param list<string> $cmd
         */
        private static function runFfmpeg(array $cmd, string $outPath, int $maxBytes): ?string
        {
            $pipes = [];
            $proc = @proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            if (!is_resource($proc)) {
                return null;
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            foreach ([1, 2] as $idx) {
                if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                    stream_set_blocking($pipes[$idx], false);
                }
            }
            $deadline = microtime(true) + self::TRANSCODE_TIMEOUT_SEC;
            $aborted = false;
            $exitCode = -1;
            while (true) {
                foreach ([1, 2] as $idx) {
                    if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                        @fread($pipes[$idx], 8192);
                    }
                }
                clearstatcache(true, $outPath);
                $curSize = @filesize($outPath);
                if (is_int($curSize) && $curSize > $maxBytes) {
                    $aborted = true;
                    @proc_terminate($proc, 9);
                    break;
                }
                $status = proc_get_status($proc);
                if (empty($status['running'])) {
                    $exitCode = (int) ($status['exitcode'] ?? -1);
                    break;
                }
                if (microtime(true) >= $deadline) {
                    $aborted = true;
                    @proc_terminate($proc, 9);
                    break;
                }
                usleep(20000);
            }
            foreach ([1, 2] as $idx) {
                if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                    fclose($pipes[$idx]);
                }
            }
            $closed = proc_close($proc);
            if ($aborted) {
                return null;
            }
            $rc = $exitCode >= 0 ? $exitCode : $closed;
            if ($rc !== 0 || !is_file($outPath)) {
                return null;
            }
            clearstatcache(true, $outPath);
            $size = @filesize($outPath);
            if ($size === false || $size <= 0 || $size > $maxBytes) {
                return null;
            }
            $bytes = @file_get_contents($outPath, false, null, 0, $maxBytes + 1);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $maxBytes) {
                return null;
            }
            return $bytes;
        }

        private static function resolveSafeSourcePath(string $srcPath): ?string
        {
            $real = realpath($srcPath);
            return is_string($real) && str_starts_with($real, '/') && is_file($real) ? $real : null;
        }

        /**
         * Transcodes any ffmpeg-readable audio file into WhatsApp/Telegram-native OGG Opus (mono, 48kHz, 32kbps).
         * Caller owns unlinking the returned `path`.
         *
         * @return array{path: string, bytes: string, mime: string, extension: string}|null
         */
        public static function transcodeToOggOpus(string $srcPath, int $maxBytes): ?array
        {
            $ffmpeg = self::findFfmpeg();
            $realSrc = self::resolveSafeSourcePath($srcPath);
            if ($ffmpeg === null || $realSrc === null) {
                return null;
            }
            $outPath = tempnam(sys_get_temp_dir(), 'aipbx-aud-');
            if ($outPath === false) {
                return null;
            }
            $ok = false;
            try {
                $bytes = self::runFfmpeg([
                    $ffmpeg, '-y', '-nostdin', '-v', 'error', '-threads', '1',
                    '-protocol_whitelist', 'file',
                    '-format_whitelist', self::FFMPEG_FORMAT_WHITELIST,
                    '-i', 'file:' . $realSrc,
                    '-vn', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1',
                    '-t', '1800', '-fs', (string) ($maxBytes + 4096),
                    '-c:a', 'libopus', '-b:a', '32k', '-ar', '48000', '-ac', '1',
                    '-f', 'ogg', $outPath,
                ], $outPath, $maxBytes);
                if ($bytes === null || !self::isOggOpus($bytes)) {
                    return null;
                }
                $ok = true;
                return ['path' => $outPath, 'bytes' => $bytes, 'mime' => 'audio/ogg', 'extension' => 'ogg'];
            } finally {
                if (!$ok) {
                    @unlink($outPath);
                }
            }
        }

        /**
         * Transcodes any ffmpeg-readable audio file into Messenger-native faststart M4A (AAC-LC).
         * Caller owns unlinking the returned `path`.
         *
         * @return array{path: string, bytes: string, mime: string, extension: string}|null
         */
        public static function transcodeToMp4Aac(string $srcPath, int $maxBytes): ?array
        {
            $ffmpeg = self::findFfmpeg();
            $realSrc = self::resolveSafeSourcePath($srcPath);
            if ($ffmpeg === null || $realSrc === null) {
                return null;
            }
            $outPath = tempnam(sys_get_temp_dir(), 'aipbx-aud-');
            if ($outPath === false) {
                return null;
            }
            $ok = false;
            try {
                $bytes = self::runFfmpeg([
                    $ffmpeg, '-y', '-nostdin', '-v', 'error', '-threads', '1',
                    '-protocol_whitelist', 'file',
                    '-format_whitelist', self::FFMPEG_FORMAT_WHITELIST,
                    '-i', 'file:' . $realSrc,
                    '-vn', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1',
                    '-t', '1800', '-fs', (string) ($maxBytes + 4096),
                    '-c:a', 'aac', '-b:a', '64k', '-ar', '44100', '-ac', '1',
                    '-movflags', '+faststart',
                    '-f', 'ipod', $outPath,
                ], $outPath, $maxBytes);
                if ($bytes === null || !self::isCleanMp4Aac($bytes)) {
                    return null;
                }
                $ok = true;
                return ['path' => $outPath, 'bytes' => $bytes, 'mime' => 'audio/mp4', 'extension' => 'm4a'];
            } finally {
                if (!$ok) {
                    @unlink($outPath);
                }
            }
        }

        /**
         * Normalizes an outbound audio attachment to the provider's rock-solid native format so
         * browser MediaRecorder outputs (fragmented MP4, Opus-in-MP4, WebM) and desktop uploads
         * (WAV, AAC, OGG Vorbis) never fail with Meta 131053.
         *
         * When `temp` is true, caller MUST unlink `path` in a `finally` block.
         *
         * @return array{path?: string, bytes?: string, mime?: string, extension?: string, temp?: bool, error?: string}
         */
        public static function prepareOutboundAudio(
            string $srcPath,
            string $bytes,
            string $mime,
            string $targetFormat,
            int $maxBytes
        ): array {
            $hasFfmpeg = self::findFfmpeg() !== null;
            if ($targetFormat === 'ogg_opus') {
                if ($mime === 'audio/ogg' && self::isOggOpus($bytes)) {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/ogg', 'extension' => 'ogg', 'temp' => false];
                }
                if ($mime === 'audio/mpeg') {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/mpeg', 'extension' => 'mp3', 'temp' => false];
                }
                if ($hasFfmpeg) {
                    $converted = self::transcodeToOggOpus($srcPath, $maxBytes);
                    if ($converted !== null) {
                        return $converted + ['temp' => true];
                    }
                    return ['error' => 'The audio file could not be converted or exceeds the 10 MB limit.'];
                }
                if ($mime === 'audio/mp4' && self::isCleanMp4Aac($bytes)) {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/mp4', 'extension' => 'm4a', 'temp' => false];
                }
                if ($mime === 'audio/aac') {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/aac', 'extension' => 'aac', 'temp' => false];
                }
                return ['error' => 'Audio conversion is unavailable on this server. Upload an OGG (Opus), MP3, or M4A (AAC) audio file.'];
            }

            if ($targetFormat === 'mp4_aac') {
                if ($mime === 'audio/mp4' && self::isCleanMp4Aac($bytes)) {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/mp4', 'extension' => 'm4a', 'temp' => false];
                }
                if ($mime === 'audio/mpeg') {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/mpeg', 'extension' => 'mp3', 'temp' => false];
                }
                if ($hasFfmpeg) {
                    $converted = self::transcodeToMp4Aac($srcPath, $maxBytes);
                    if ($converted !== null) {
                        return $converted + ['temp' => true];
                    }
                    return ['error' => 'The audio file could not be converted or exceeds the 10 MB limit.'];
                }
                if ($mime === 'audio/ogg' && self::isOggOpus($bytes)) {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/ogg', 'extension' => 'ogg', 'temp' => false];
                }
                if ($mime === 'audio/wav') {
                    return ['path' => $srcPath, 'bytes' => $bytes, 'mime' => 'audio/wav', 'extension' => 'wav', 'temp' => false];
                }
                return ['error' => 'Audio conversion is unavailable on this server. Upload an M4A (AAC), MP3, or OGG (Opus) audio file.'];
            }

            return ['error' => 'Unsupported audio target format.'];
        }
    }
}
