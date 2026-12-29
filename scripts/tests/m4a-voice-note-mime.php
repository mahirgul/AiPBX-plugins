<?php

declare(strict_types=1);

/**
 * Verifies that iOS AVAudioRecorder `.m4a` (`ftypM4A ` -> libmagic `audio/x-m4a`) and
 * Android MediaRecorder audio-only MP4 (`ftypmp42` + `hdlr`/`soun` without `vide` -> libmagic `video/mp4`)
 * normalize to `audio/mp4` (`m4a`) across WhatsApp, Messenger, Telegram, and SMS/MMS,
 * while genuine MP4 video (`hdlr`/`vide`) remains `video/mp4`.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/plugins/community/whatsapp/lib/WhatsAppClient.php';
require_once $root . '/plugins/community/messenger/lib/MessengerClient.php';
require_once $root . '/plugins/community/telegram/lib/TelegramClient.php';
require_once $root . '/plugins/community/sms/lib/Sms.php';

$iosM4a = "\x00\x00\x00\x1cftypM4A \x00\x00\x00\x00M4A mp42isom\x00\x00\x00\x08free";
$androidAudioMp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x20hdlr\x00\x00\x00\x00\x00\x00\x00\x00sounSoundHandler";
$genuineVideoMp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x20hdlr\x00\x00\x00\x00\x00\x00\x00\x00videVideoHandler";

foreach (['iosM4a' => $iosM4a, 'androidAudioMp4' => $androidAudioMp4] as $label => $buf) {
    $wa = WhatsAppClient::inspect($buf);
    assert($wa === ['mime' => 'audio/mp4', 'type' => 'audio', 'extension' => 'm4a'], "WhatsApp failed for {$label}");

    $msg = MessengerClient::inspect($buf);
    assert($msg === ['mime' => 'audio/mp4', 'type' => 'audio', 'extension' => 'm4a'], "Messenger failed for {$label}");

    $tg = TelegramClient::inspect($buf, 'voice_123.m4a');
    assert($tg === ['mime' => 'audio/mp4', 'name' => 'voice_123.m4a'], "Telegram failed for {$label}");

    $sms = Sms::inspectMediaBytes($buf);
    assert($sms === 'audio/mp4', "SMS failed for {$label}");
}

assert(WhatsAppClient::inspect($genuineVideoMp4) === ['mime' => 'video/mp4', 'type' => 'video', 'extension' => 'mp4']);
assert(MessengerClient::inspect($genuineVideoMp4) === ['mime' => 'video/mp4', 'type' => 'video', 'extension' => 'mp4']);
assert(TelegramClient::inspect($genuineVideoMp4, 'clip.mp4') === ['mime' => 'video/mp4', 'name' => 'clip.mp4']);
assert(Sms::inspectMediaBytes($genuineVideoMp4) === 'video/mp4');

echo "OK: M4A voice note MIME canonicalization verified across WhatsApp, Messenger, Telegram, and SMS.\n";
