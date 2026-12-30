<?php

declare(strict_types=1);

require_once __DIR__ . '/FlowLogic.php';

/**
 * Sentence-Chunked Cached TTS Synthesizer for Asterisk Visual IVR Playback.
 *
 * Layer 3: Uses AiPBX core `AiTtsService` (local Piper/Kokoro or any configured
 * cloud TTS provider) and converts audio atomically into 8 kHz mono WAV under
 * `/var/lib/asterisk/sounds/custom/vivr/` (or a configured cache dir) so Asterisk
 * `Playback()` / `Background()` can play chunks immediately with native barge-in.
 */
final class VisualIvrTtsCache
{
    public const SUBDIR = 'vivr';

    /**
     * Synthesize (or fetch cached) Asterisk sound path(s) for spoken text.
     * Returns Asterisk sound paths without extension (e.g. `custom/vivr/<hash>`).
     *
     * @return list<string>
     */
    public static function synthesizeChunks(string $text, string $lang = 'tr', string $voiceSpec = ''): array
    {
        $chunks = VisualIvrFlowLogic::splitSpeech($text);
        if ($chunks === []) {
            return [];
        }
        $paths = [];
        foreach ($chunks as $chunk) {
            $p = self::synthesizeOne($chunk, $lang, $voiceSpec);
            if ($p !== '') {
                $paths[] = $p;
            }
        }
        return $paths;
    }

    /** Synthesize a single short phrase and return its Asterisk sound path (`custom/vivr/<hash>`), or ''. */
    public static function synthesizeOne(string $text, string $lang = 'tr', string $voiceSpec = ''): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $lang = preg_replace('/[^a-zA-Z_-]/', '', $lang) ?: 'tr';
        $voiceSpec = trim($voiceSpec);

        $customDir = defined('SOUNDS_CUSTOM_DIR') ? rtrim((string) SOUNDS_CUSTOM_DIR, '/') : '/var/lib/asterisk/sounds/custom';
        $targetDir = $customDir . '/' . self::SUBDIR;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
            return '';
        }

        $hash = substr(hash('sha256', $lang . '|' . $voiceSpec . '|' . $text), 0, 24);
        $wavPath = $targetDir . '/' . $hash . '.wav';
        $astPath = 'custom/' . self::SUBDIR . '/' . $hash;
        if (is_file($wavPath) && filesize($wavPath) > 64) {
            return $astPath;
        }

        // Resolve provider + voice via AiPBX core AiTtsService.
        try {
            $ttsFile = defined('APP_ROOT') ? APP_ROOT . '/src/services/AiTtsService.php' : dirname(__DIR__, 4) . '/web/src/services/AiTtsService.php';
            if (!class_exists('AiTtsService', false) && is_file($ttsFile)) {
                require_once $ttsFile;
            }
            if (!class_exists('AiTtsService', false)) {
                return '';
            }

            [$providerId, $voiceId] = self::resolveVoice($voiceSpec, $lang);
            if ($providerId === '' || $voiceId === '') {
                return '';
            }

            $cls = AiTtsService::providerClass($providerId);
            $cfg = AiTtsService::providerConfig($providerId);
            $mp3Bytes = $cls::synthesize($text, $voiceId, $lang, 1.0, $cfg);
            if (!is_string($mp3Bytes) || strlen($mp3Bytes) < 32) {
                return '';
            }

            $tmpSrc = $targetDir . '/.tmp_' . $hash . '_' . bin2hex(random_bytes(4)) . '.audio';
            $tmpWav = $targetDir . '/.tmp_' . $hash . '_' . bin2hex(random_bytes(4)) . '.wav';
            if (@file_put_contents($tmpSrc, $mp3Bytes) === false) {
                return '';
            }

            $converted = self::convertToAsteriskWav($tmpSrc, $tmpWav);
            @unlink($tmpSrc);
            if (!$converted || !is_file($tmpWav) || filesize($tmpWav) < 64) {
                @unlink($tmpWav);
                return '';
            }
            @chmod($tmpWav, 0644);
            if (!@rename($tmpWav, $wavPath)) {
                @unlink($tmpWav);
                return is_file($wavPath) ? $astPath : '';
            }
            return $astPath;
        } catch (\Throwable $e) {
            error_log('[visual-ivr tts] ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Resolve `provider:voice` or fall back to configured AiBindingService / local TTS voice.
     *
     * @return array{0: string, 1: string}
     */
    private static function resolveVoice(string $voiceSpec, string $lang): array
    {
        if (str_contains($voiceSpec, ':')) {
            [$p, $v] = explode(':', $voiceSpec, 2);
            $p = trim($p);
            $v = trim($v);
            if ($p !== '' && $v !== '') {
                return [$p, $v];
            }
        }
        // Try core AiBindingService binding for ai_tts first.
        try {
            $bindFile = defined('APP_ROOT') ? APP_ROOT . '/src/services/ai/AiBindingService.php' : dirname(__DIR__, 4) . '/web/src/services/ai/AiBindingService.php';
            if (!class_exists('AiBindingService', false) && is_file($bindFile)) {
                require_once $bindFile;
            }
            if (class_exists('AiBindingService', false)) {
                $bound = AiBindingService::resolve('ai_tts', 'tts');
                if (is_string($bound) && $bound !== '') {
                    if (str_starts_with($bound, 'cloud:')) {
                        $parts = explode(':', $bound, 3);
                        if (count($parts) === 3 && $parts[1] !== '' && $parts[2] !== '') {
                            return [$parts[1], $parts[2]];
                        }
                    } elseif ($bound !== '') {
                        return ['local', $bound];
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // Fall back to first available voice from AiTtsService (local preferred, then configured cloud).
        foreach (['local', 'openai', 'elevenlabs', 'google', 'azure', 'polly'] as $pid) {
            try {
                if (!AiTtsService::isConfigured($pid)) {
                    continue;
                }
                $voices = AiTtsService::voices($pid);
                if (!is_array($voices) || $voices === []) {
                    continue;
                }
                // Prefer voice matching language prefix.
                $langLow = strtolower(substr($lang, 0, 2));
                foreach ($voices as $v) {
                    $vid = (string) ($v['id'] ?? '');
                    $vlang = strtolower((string) ($v['language'] ?? $v['lang'] ?? ''));
                    if ($vid !== '' && ($vlang === $langLow || str_starts_with($vlang, $langLow . '-') || str_starts_with($vlang, $langLow . '_'))) {
                        return [$pid, $vid];
                    }
                }
                $firstId = (string) ($voices[0]['id'] ?? '');
                if ($firstId !== '') {
                    return [$pid, $firstId];
                }
            } catch (\Throwable $e) {
            }
        }
        return ['', ''];
    }

    /** Convert MP3/WAV/OGG to 8kHz 16-bit signed mono PCM WAV for Asterisk. */
    private static function convertToAsteriskWav(string $src, string $dst): bool
    {
        $ffmpeg = is_executable('/usr/bin/ffmpeg') ? '/usr/bin/ffmpeg' : (trim((string) @shell_exec('command -v ffmpeg 2>/dev/null')) ?: '');
        if ($ffmpeg !== '') {
            $cmd = escapeshellarg($ffmpeg) . ' -y -v error -i ' . escapeshellarg($src) . ' -ar 8000 -ac 1 -c:a pcm_s16le ' . escapeshellarg($dst) . ' 2>&1';
            $out = [];
            $rc = 1;
            @exec($cmd, $out, $rc);
            if ($rc === 0 && is_file($dst) && filesize($dst) > 64) {
                return true;
            }
        }
        $sox = is_executable('/usr/bin/sox') ? '/usr/bin/sox' : (trim((string) @shell_exec('command -v sox 2>/dev/null')) ?: '');
        if ($sox !== '') {
            $cmd = escapeshellarg($sox) . ' ' . escapeshellarg($src) . ' -r 8000 -c 1 -b 16 -e signed-integer ' . escapeshellarg($dst) . ' 2>&1';
            $out = [];
            $rc = 1;
            @exec($cmd, $out, $rc);
            return $rc === 0 && is_file($dst) && filesize($dst) > 64;
        }
        return false;
    }
}
