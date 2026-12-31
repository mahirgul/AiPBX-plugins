<?php

declare(strict_types=1);

/**
 * Verifies audio MIME canonicalization and outbound ffmpeg audio normalization across
 * WhatsApp, Messenger, Telegram, and SMS/MMS:
 * - iOS `.m4a` (`audio/x-m4a`), Android/Chrome audio-only MP4 (`video/mp4` without `vide`),
 *   WebM Opus (`video/webm` without `V_*`), WAV (`audio/x-wav`), AAC ADTS (`audio/x-hx-aac-adts`),
 *   and `application/ogg` normalize to canonical `audio/*` types.
 * - Genuine MP4 video (`hdlr`/`vide`) and WebM video (`V_VP9`) remain video (never misclassified).
 * - Outbound audio transcoding produces Meta-safe WhatsApp OGG Opus (`OggS` + `OpusHead`) and
 *   Messenger faststart M4A AAC-LC (`mp4a`, no `moof`), eliminating Meta 131053 errors.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/plugins/community/whatsapp/lib/WhatsAppClient.php';
require_once $root . '/plugins/community/messenger/lib/MessengerClient.php';
require_once $root . '/plugins/community/telegram/lib/TelegramClient.php';
require_once $root . '/plugins/community/telegram/lib/Inbox.php';
require_once $root . '/plugins/community/sms/lib/Sms.php';

function audioAssert(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

audioAssert(TelegramInbox::validNote('Hand off to Tier 2') === 'Hand off to Tier 2', 'TelegramInbox::validNote accepts string');
try {
    TelegramInbox::validNote(['bad']);
    throw new RuntimeException('TelegramInbox::validNote accepted array');
} catch (TelegramError) {
}

$iosM4a = "\x00\x00\x00\x1cftypM4A \x00\x00\x00\x00M4A mp42isom\x00\x00\x00\x08free";
$androidAudioMp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x20hdlr\x00\x00\x00\x00\x00\x00\x00\x00sounSoundHandler";
$androidAudioWithVideoWordInMeta = $androidAudioMp4 . "\x00\x00\x00\x14udtaRecorded video note";
$genuineVideoMp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x20hdlr\x00\x00\x00\x00\x00\x00\x00\x00videVideoHandler";
$appOggOpus = "OggS\x00\x02" . str_repeat("\x00", 22) . "OpusHead\x01\x01\x00\x00\x80\xbb\x00\x00";
$webmVideoStub = "\x1A\x45\xDF\xA3webmA_OPUSV_VP9";

foreach (['iosM4a' => $iosM4a, 'androidAudioMp4' => $androidAudioMp4, 'androidAudioWithVideoWordInMeta' => $androidAudioWithVideoWordInMeta] as $label => $buf) {
    $wa = WhatsAppClient::inspect($buf);
    audioAssert($wa === ['mime' => 'audio/mp4', 'type' => 'audio', 'extension' => 'm4a'], "WhatsApp failed for {$label}");

    $msg = MessengerClient::inspect($buf);
    audioAssert($msg === ['mime' => 'audio/mp4', 'type' => 'audio', 'extension' => 'm4a'], "Messenger failed for {$label}");

    $tg = TelegramClient::inspect($buf, 'voice_123.m4a');
    audioAssert($tg === ['mime' => 'audio/mp4', 'name' => 'voice_123.m4a'], "Telegram failed for {$label}");

    $sms = Sms::inspectMediaBytes($buf);
    audioAssert($sms === 'audio/mp4', "SMS failed for {$label}");
}

audioAssert(WhatsAppClient::inspect($genuineVideoMp4) === ['mime' => 'video/mp4', 'type' => 'video', 'extension' => 'mp4'], 'WhatsApp genuine video MP4');
audioAssert(MessengerClient::inspect($genuineVideoMp4) === ['mime' => 'video/mp4', 'type' => 'video', 'extension' => 'mp4'], 'Messenger genuine video MP4');
audioAssert(TelegramClient::inspect($genuineVideoMp4, 'clip.mp4') === ['mime' => 'video/mp4', 'name' => 'clip.mp4'], 'Telegram genuine video MP4');
audioAssert(Sms::inspectMediaBytes($genuineVideoMp4) === 'video/mp4', 'SMS genuine video MP4');

audioAssert(PluginInboxAudioHelper::normalizeMediaMime('application/ogg', $appOggOpus) === 'audio/ogg', 'application/ogg opus -> audio/ogg');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('video/webm', $webmVideoStub) === 'video/webm', 'WebM with video track must remain video/webm');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('audio/x-wav', 'RIFF') === 'audio/wav', 'audio/x-wav -> audio/wav');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('audio/x-hx-aac-adts', "\xff\xf1") === 'audio/aac', 'audio/x-hx-aac-adts -> audio/aac');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('video/quicktime', $androidAudioMp4) === 'audio/mp4', 'audio-only video/quicktime -> audio/mp4');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('video/3gpp', $androidAudioMp4) === 'audio/mp4', 'audio-only video/3gpp -> audio/mp4');
audioAssert(PluginInboxAudioHelper::normalizeMediaMime('video/quicktime', $genuineVideoMp4) === 'video/quicktime', 'genuine video/quicktime remains video/quicktime');

// Verify mobile external-inbox UTC -> server-local timestamp conversion (CET/CEST/UTC/Istanbul + projections).
audioAssert(PluginMobileInboxHelper::utcToLocal('2026-12-31 17:26:00', 'Europe/Rome') === '2026-12-31 18:26:00', 'UTC -> CET (+01:00)');
audioAssert(PluginMobileInboxHelper::utcToLocal('2026-07-15 17:26:00', 'Europe/Rome') === '2026-07-15 19:26:00', 'UTC -> CEST (+02:00)');
audioAssert(PluginMobileInboxHelper::utcToLocal('2026-12-31T22:30:00.123456', 'Europe/Istanbul') === '2027-01-01 01:30:00', 'UTC -> TRT (+03:00) day rollover');
audioAssert(PluginMobileInboxHelper::utcToLocal('2026-12-31 17:26:00', 'UTC') === '2026-12-31 17:26:00', 'UTC -> UTC');
audioAssert(PluginMobileInboxHelper::utcToLocal('', 'Europe/Rome') === '', 'empty stamp passthrough');
audioAssert(PluginMobileInboxHelper::utcToLocal('not-a-timestamp', 'Europe/Rome') === 'not-a-timestamp', 'malformed stamp passthrough');

$prevTz = date_default_timezone_get();
date_default_timezone_set('Europe/Rome');
try {
    $projectedMsgs = PluginMobileInboxHelper::projectMessages([
        ['id' => 1, 'direction' => 'out', 'sender' => 'Admin', 'msg_type' => 'text', 'body' => 'Ok', 'wa_status' => 'read', 'created_at' => '2026-12-31 17:26:00'],
    ], 'wa_status');
    audioAssert($projectedMsgs[0]['created_at'] === '2026-12-31 18:26:00', 'projectMessages converts UTC to server local');

    $projectedEvts = PluginMobileInboxHelper::projectEvents([
        ['id' => 2, 'event_type' => 'closed', 'actor' => 'Test 2', 'target' => '', 'note' => '', 'created_at' => '2026-12-31 17:33:00'],
    ]);
    audioAssert($projectedEvts[0]['created_at'] === '2026-12-31 18:33:00', 'projectEvents converts UTC to server local');
} finally {
    date_default_timezone_set($prevTz);
}

$ffmpeg = PluginInboxAudioHelper::findFfmpeg();
if ($ffmpeg !== null) {
    $tmpDir = sys_get_temp_dir() . '/aipbx-audio-test-' . getmypid();
    mkdir($tmpDir, 0700, true);
    $samples = [
        'ogg_opus.ogg'      => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'libopus', '-b:a', '32k', '-ar', '48000', '-ac', '1', '-f', 'ogg'],
        'mp3.mp3'           => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'libmp3lame', '-b:a', '64k', '-f', 'mp3'],
        'webm_opus.webm'    => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'libopus', '-b:a', '32k', '-ar', '48000', '-ac', '1', '-f', 'webm'],
        'mp4_frag_opus.mp4' => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'libopus', '-movflags', 'frag_keyframe+empty_moov', '-f', 'mp4'],
        'mp4_frag_aac.mp4'  => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'aac', '-movflags', 'frag_keyframe+empty_moov', '-f', 'mp4'],
        'mp4_clean_aac.m4a' => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', '-f', 'ipod'],
        'wav_pcm.wav'       => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'pcm_s16le', '-ar', '16000', '-ac', '1', '-f', 'wav'],
        'aac_adts.aac'      => ['-f', 'lavfi', '-i', 'sine=f=440:d=0.4', '-c:a', 'aac', '-b:a', '64k', '-f', 'adts'],
    ];
    try {
        foreach ($samples as $name => $args) {
            $src = $tmpDir . '/' . $name;
            $cmd = array_merge([$ffmpeg, '-y', '-nostdin', '-v', 'error'], $args, [$src]);
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            audioAssert(is_resource($proc), "Failed to spawn ffmpeg for {$name}");
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $rc = proc_close($proc);
            audioAssert($rc === 0 && is_file($src), "ffmpeg fixture generation failed for {$name} (rc={$rc}, err={$stderr})");
            $bytes = (string) file_get_contents($src);

            $waInspected = WhatsAppClient::inspect($bytes);
            audioAssert($waInspected !== null && $waInspected['type'] === 'audio', "WhatsApp inspect failed for {$name}");
            $msgInspected = MessengerClient::inspect($bytes);
            audioAssert($msgInspected !== null && $msgInspected['type'] === 'audio', "Messenger inspect failed for {$name}");
            $tgInspected = TelegramClient::inspect($bytes, $name);
            audioAssert(str_starts_with($tgInspected['mime'], 'audio/'), "Telegram inspect failed for {$name}");

            // WhatsApp/Telegram normalization -> OGG Opus (or native MP3 passthrough)
            $waPrep = PluginInboxAudioHelper::prepareOutboundAudio($src, $bytes, $waInspected['mime'], 'ogg_opus', WhatsAppClient::MAX_MEDIA);
            audioAssert(!isset($waPrep['error']), "WhatsApp audio prep failed for {$name}: " . ($waPrep['error'] ?? ''));
            if ($name === 'ogg_opus.ogg' || $name === 'mp3.mp3') {
                audioAssert($waPrep['temp'] === false, "{$name} should pass through without transcode");
            } else {
                audioAssert($waPrep['temp'] === true && $waPrep['mime'] === 'audio/ogg' && $waPrep['extension'] === 'ogg', "Expected OGG Opus transcode for {$name}");
                audioAssert(PluginInboxAudioHelper::isOggOpus((string) $waPrep['bytes']), "Transcoded output is not OGG Opus for {$name}");
                $finfoMime = (new finfo(FILEINFO_MIME_TYPE))->buffer((string) $waPrep['bytes']);
                audioAssert(in_array($finfoMime, ['audio/ogg', 'application/ogg'], true), "Unexpected finfo MIME {$finfoMime} for {$name}");
                @unlink((string) $waPrep['path']);
            }

            // Messenger normalization -> clean faststart M4A AAC-LC (or native MP3/M4A passthrough)
            $msgPrep = PluginInboxAudioHelper::prepareOutboundAudio($src, $bytes, $msgInspected['mime'], 'mp4_aac', MessengerClient::MAX_MEDIA);
            audioAssert(!isset($msgPrep['error']), "Messenger audio prep failed for {$name}: " . ($msgPrep['error'] ?? ''));
            if ($name === 'mp4_clean_aac.m4a' || $name === 'mp3.mp3') {
                audioAssert($msgPrep['temp'] === false, "{$name} should pass through for Messenger");
            } else {
                audioAssert($msgPrep['temp'] === true && $msgPrep['mime'] === 'audio/mp4' && $msgPrep['extension'] === 'm4a', "Expected M4A AAC transcode for {$name}");
                audioAssert(PluginInboxAudioHelper::isCleanMp4Aac((string) $msgPrep['bytes']), "Transcoded output is not clean M4A AAC for {$name}");
                @unlink((string) $msgPrep['path']);
            }
        }
    } finally {
        foreach (glob($tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
    echo "OK: Audio MIME canonicalization & real ffmpeg OGG Opus / M4A AAC transcoding verified across WhatsApp, Messenger, Telegram, and SMS.\n";
} else {
    echo "OK: Audio MIME canonicalization verified (ffmpeg not installed; skipped transcode roundtrip).\n";
}
