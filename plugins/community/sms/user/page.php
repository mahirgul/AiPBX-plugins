<?php
/**
 * /apps/sms: the conversations of the user's numbers, one opened, and a reply. ?n=<number id>&peer=<+number>
 * Available: $slug, $settings, $user, $csrf_token.
 */
require_once dirname(__DIR__) . '/lib/Sms.php';

$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$numbers = [];
foreach (Sms::numbersFor($user) as $n) {
    $numbers[(int) $n['id']] = $n;
}
$nid = (int) ($_GET['n'] ?? 0);
$peer = SmsProvider::e164((string) ($_GET['peer'] ?? ''));
if ($nid === 0 && $peer === '' && preg_match('/^([0-9]+):([0-9]{4,16})$/D', (string) ($_GET['focus'] ?? ''), $fm)) {
    $focusNid = (int) $fm[1];
    if (isset($numbers[$focusNid])) {
        $nid = $focusNid;
        $peer = '+' . $fm[2];
    }
}
if ($nid === 0) {
    $nid = (int) array_key_first($numbers);
}
$number = $numbers[$nid] ?? reset($numbers);
$nid = (int) $number['id'];
$threads = Sms::threads([$nid]);
$messages = $peer !== '' ? Sms::thread($nid, $peer, false) : [];
$link = static fn(int $n, string $p = ''): string => '/apps/sms?' . http_build_query(array_filter(['n' => $n, 'peer' => $p]));
$numberName = static fn(array $n): string => $n['number'] . ($n['label'] !== '' ? ' · ' . $n['label'] : '');
$contacts = Sms::contacts($nid);

echo uiPageHeader('fas fa-comment-sms', 'Messages');
?>
<link rel="stylesheet" href="/api/plugins/sms/inbox.css?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.css') ?>">
<?php if (count($numbers) > 1): ?>
<div class="u-flex-gap u-mb-20">
    <?php foreach ($numbers as $n): ?>
        <a class="btn <?php echo (int) $n['id'] === $nid ? 'btn-primary' : 'btn-secondary'; ?>" href="<?php echo $h($link((int) $n['id'])); ?>"><?php echo $h($numberName($n)); ?></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="u-grid-2" id="smsInbox" data-csrf="<?= $h($csrf_token) ?>" data-last="<?= Sms::lastId(array_keys($numbers)) ?>">
    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-comments"></i> <?php echo $h($numberName($number)); ?></div></div>
        <div class="u-p-16">
            <form method="get" action="/apps/sms" class="u-flex-gap u-mb-20">
                <input type="hidden" name="n" value="<?php echo $nid; ?>">
                <input type="text" name="peer" class="form-control" placeholder="New: +15551234567" list="smsContacts" required>
                <datalist id="smsContacts"><?php foreach ($contacts as $phone => $name): ?><option value="<?php echo $h($phone); ?>"><?php echo $h($name); ?></option><?php endforeach; ?></datalist>
                <button type="submit" class="btn btn-primary"><i class="fas fa-pen"></i> Write</button>
            </form>
            <div id="smsThreads">
            <?php echo uiTableOpen([], ['search' => false]); ?>
            <?php if ($threads === []): echo uiTableEmptyRow(1, 'No messages yet.'); endif; ?>
            <?php foreach ($threads as $t): ?>
                <tr<?php echo $t['peer'] === $peer ? ' class="active"' : ''; ?>>
                    <td>
                        <a href="<?php echo $h($link($nid, (string) $t['peer'])); ?>"><strong><?php echo $h($contacts[$t['peer']] ?? $t['peer']); ?></strong></a>
                        <?php if (isset($contacts[$t['peer']])): ?><span class="u-muted"><?php echo $h($t['peer']); ?></span><?php endif; ?>
                        <?php if ((int) $t['unread'] > 0): ?><span class="badge badge-success"><?php echo (int) $t['unread']; ?></span><?php endif; ?>
                        <div class="u-muted"><?php echo $h(($t['direction'] === 'out' ? '→ ' : '') . mb_strimwidth((string) $t['body'], 0, 70, '…')); ?></div>
                    </td>
                    <td class="u-nowrap u-muted"><?php echo $h($t['created_at']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php echo uiTableClose(); ?>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-user"></i> <?php echo $h($peer === '' ? 'Choose a conversation' : (isset($contacts[$peer]) ? $contacts[$peer] . ' · ' . $peer : $peer)); ?></div></div>
        <div class="u-p-16">
            <?php if ($peer !== ''): ?>
                <form method="post" class="u-flex-gap u-mb-20">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                    <input type="hidden" name="sms_action" value="contact">
                    <input type="hidden" name="number_id" value="<?php echo $nid; ?>">
                    <input type="hidden" name="peer" value="<?php echo $h($peer); ?>">
                    <input type="text" name="name" class="form-control" maxlength="80" value="<?php echo $h($contacts[$peer] ?? ''); ?>" placeholder="Name for this number">
                    <button type="submit" class="btn btn-secondary"><i class="fas fa-address-book"></i> Save name</button>
                </form>
                <div class="sms-msgs" id="smsMsgs">
                <?php foreach ($messages as $m): ?>
                    <div class="sms-msg<?php echo $m['direction'] === 'out' ? ' sms-out' : ''; ?>">
                        <?php if ($m['body'] !== ''): ?><div><?php echo nl2br($h($m['body'])); ?></div><?php endif; ?>
                        <?php foreach ($m['media'] as $media): ?>
                            <form method="post" class="u-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                                <input type="hidden" name="sms_action" value="media">
                                <input type="hidden" name="media_id" value="<?php echo (int) $media['id']; ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-paperclip"></i> <?php echo $h($media['name'] ?: $media['content_type']); ?></button>
                            </form>
                        <?php endforeach; ?>
                        <div class="sms-meta">
                            <?php echo $h($m['created_at']); ?>
                            <?php if ($m['direction'] === 'out'): ?> · <?php echo $h($m['status'] === 'unconfirmed' ? 'Delivery unconfirmed' : $m['status']); ?><?php endif; ?>
                            <?php if ($m['error'] !== ''): ?><div class="text-danger"><?php echo $h($m['error']); ?></div><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
                <form method="post" enctype="multipart/form-data" class="u-mt-10" id="smsSendForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                    <input type="hidden" name="sms_action" value="send">
                    <input type="hidden" name="number_id" value="<?php echo $nid; ?>">
                    <input type="hidden" name="peer" value="<?php echo $h($peer); ?>">
                    <div class="form-group">
                        <textarea name="text" id="smsText" class="form-control" rows="3" maxlength="1600" placeholder="Message"></textarea>
                        <small class="u-hint" id="sms-segments" aria-live="polite"></small>
                    </div>
                    <div class="form-group">
                        <input type="file" name="media[]" multiple accept="image/*,video/*,audio/*">
                        <small class="u-hint">Up to <?php echo Sms::MAX_MEDIA; ?> pictures, 5 MB each; with pictures the message goes as MMS.</small>
                    </div>
                    <div class="form-actions"><button type="submit" class="btn btn-primary" id="smsSendButton"><i class="fas fa-paper-plane"></i> Send</button></div>
                </form>
            <?php else: ?>
                <p class="u-muted">Pick a conversation on the left, or write a new one.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="/api/plugins/sms/inbox.js?v=<?= filemtime(dirname(__DIR__) . '/public/inbox.js') ?>" defer></script>
