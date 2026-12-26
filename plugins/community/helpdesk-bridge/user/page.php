<?php

declare(strict_types=1);

/**
 * /apps/helpdesk-bridge: open a ticket and follow the ones opened from the PBX.
 * The form can be pre-filled from the address (?title=&description=&source=chat&reference=…&author=…),
 * so a chat or call action only has to open this page. A call (core call action, AiPBX 1.87+) also
 * sends number, name, direction, queue, started_at, duration and call_id: they become the title and
 * the first lines of the description. ?focus=<ticket key> shows that ticket first,
 * highlighted, with its state asked again (the operator panel's card links here).
 * A ticket from a colleague's chat message or call is offered for that colleague (HelpdeskRequester),
 * and a chat ticket starts with the last messages of the conversation, which the user can edit.
 * Available: $slug, $settings, $user, $csrf_token.
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';
require_once dirname(__DIR__) . '/lib/HelpdeskRequester.php';

$lang = function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en';
$w = (require dirname(__DIR__) . '/lib/i18n.php')($lang);
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$get = static fn(string $k, int $max): string => mb_substr(is_string($_GET[$k] ?? null) ? $_GET[$k] : '', 0, $max);
$enabled = ($settings['enabled'] ?? '') === '1' && isset(HelpdeskBridge::CONNECTORS[(string) ($settings['connector'] ?? '')]);
$tickets = HelpdeskBridge::ticketsOf((int) ($user['id'] ?? 0));
HelpdeskBridge::watchUnlisted($tickets);
$source = in_array($get('source', 10), ['chat', 'call'], true) ? $get('source', 10) : 'manual';
$reference = preg_match('/^[A-Za-z0-9:._-]{1,100}$/', $get('reference', 100)) ? $get('reference', 100) : '';
// A chat message written by someone else (core chat action, AiPBX 1.87+): say who wrote it.
$author = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $get('author', 120)));
$description = $get('description', 20000);
if ($author !== '' && $description !== '') {
    $description = sprintf($w['chat_from'], $author) . "\n" . $description;
}
$title = $get('title', 200);
$number = '';
// A call (core call action, AiPBX 1.87+): who, when, which queue. Every value is checked and plain text.
if ($source === 'call') {
    $line = static fn(string $v, int $max): string => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v)), 0, $max);
    $number = preg_match('/^[0-9A-Za-z+*#._@:-]{1,64}$/D', $get('number', 64)) ? $get('number', 64) : '';
    $name = $line($get('name', 120), 120);
    $who = $name !== '' && $number !== '' && $name !== $number ? $name . ' (' . $number . ')' : ($number !== '' ? $number : $name);
    $lines = [];
    if ($who !== '') {
        $lines[] = sprintf($get('direction', 3) === 'out' ? $w['call_to'] : $w['call_from'], $who);
        if ($title === '') {
            $title = $lines[0];
        }
    }
    if (($queue = $line($get('queue', 80), 80)) !== '') {
        $lines[] = sprintf($w['call_queue'], $queue);
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/D', $get('started_at', 19))) {
        $lines[] = sprintf($w['call_time'], str_replace('T', ' ', $get('started_at', 19)));
    }
    if (preg_match('/^\d{1,5}$/D', $get('duration', 5)) && (int) $get('duration', 5) <= 86400) {
        $secs = (int) $get('duration', 5);
        $lines[] = sprintf($w['call_duration'], sprintf('%d:%02d', intdiv($secs, 60), $secs % 60));
    }
    if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $get('call_id', 64))) {
        $lines[] = sprintf($w['call_id'], $get('call_id', 64));
    }
    if ($lines !== []) {
        $description = implode("\n", $lines) . "\n\n" . $description;
    }
}
// Who the ticket is for, and what was said before the message: checked on the server, from the reference.
$colleague = null;
$db = $enabled && function_exists('getDB') ? getDB() : null;
if ($db instanceof PDO && $reference !== '') {
    try {
        $colleague = HelpdeskRequester::colleague($db, $user, $source, $reference, $number);
        $context = $source === 'chat' ? HelpdeskRequester::chatContext($db, $user, $reference) : [];
        if (count($context) >= 2) {
            $description = $w['chat_context'] . "\n" . HelpdeskRequester::contextText($context);
        }
    } catch (Throwable $e) {
        $colleague = null;   // the form still works, for the user themselves
    }
}

// ?focus=<ticket key> (the operator panel's card): that ticket is shown first and its state asked again.
$focus = preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $get('focus', 64)) ? $get('focus', 64) : '';
$focusFound = false;
if ($focus !== '') {
    foreach ($tickets as $i => $t) {
        if ((string) ($t['key'] ?? '') !== $focus) {
            continue;
        }
        $focusFound = true;
        if ($enabled && empty($t['closed']) && time() - (int) ($t['checked_at'] ?? 0) >= 60) {
            try {
                $tickets[$i] = HelpdeskBridge::refresh((int) ($user['id'] ?? 0), $focus, $settings);
            } catch (Throwable $e) {
                // The stored state is shown; the refresh button gives the error.
            }
        }
        array_unshift($tickets, $tickets[$i]);
        unset($tickets[$i + 1]);
        $tickets = array_values($tickets);
        break;
    }
}

echo uiPageHeader('fas fa-ticket u-info', $w['page_title']);
?>
<div class="card u-mb-20">
    <div class="card-body">
        <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['new_ticket']) ?></h2>
        <?php if (!$enabled): ?>
            <p><?= $escape($w['off']) ?></p>
        <?php else: ?>
            <?php if ($colleague === null && !filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL)): ?>
                <div class="alert alert-warning u-mb-12"><i class="fas fa-triangle-exclamation"></i> <?= $escape($w['no_email']) ?></div>
            <?php endif; ?>
            <?php /* The address of this page without the pre-filled fields: once sent, the form is empty again. */ ?>
            <form method="post" action="/apps/<?= $escape(rawurlencode((string) $slug)) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
                <input type="hidden" name="hb_action" value="open">
                <input type="hidden" name="source" value="<?= $escape($source) ?>">
                <input type="hidden" name="reference" value="<?= $escape($reference) ?>">
                <input type="hidden" name="number" value="<?= $escape($number) ?>">
                <?php if ($colleague !== null): ?>
                    <fieldset class="form-group u-mb-12">
                        <legend class="u-fs-14 u-fw-600"><?= $escape($w['requester']) ?></legend>
                        <label class="u-d-block u-mb-4">
                            <input type="radio" name="for" value="colleague" checked>
                            <?= $escape(sprintf($w['for_colleague'], HelpdeskBridge::label($colleague))) ?>
                            <?php if ($colleague['email'] !== ''): ?><span class="u-muted"> · <?= $escape($colleague['email']) ?></span><?php endif; ?>
                        </label>
                        <label class="u-d-block">
                            <input type="radio" name="for" value="me">
                            <?= $escape(sprintf($w['for_me'], HelpdeskBridge::label($user))) ?>
                        </label>
                        <?php if ($colleague['email'] === ''): ?>
                            <div class="alert alert-warning u-mt-8 u-mb-0"><i class="fas fa-triangle-exclamation"></i> <?= $escape(sprintf($w['colleague_no_email'], HelpdeskBridge::label($colleague))) ?></div>
                        <?php endif; ?>
                    </fieldset>
                <?php endif; ?>
                <div class="form-group u-mb-12">
                    <label for="hb-title"><?= $escape($w['f_title']) ?></label>
                    <input type="text" id="hb-title" name="title" class="form-control" maxlength="200" value="<?= $escape($title) ?>">
                </div>
                <div class="form-group u-mb-12">
                    <label for="hb-description"><?= $escape($w['f_description']) ?></label>
                    <textarea id="hb-description" name="description" class="form-control" rows="8" maxlength="20000"><?= $escape($description) ?></textarea>
                </div>
                <div class="form-group u-mb-12">
                    <label for="hb-priority"><?= $escape($w['f_priority']) ?></label>
                    <select id="hb-priority" name="priority" class="form-control">
                        <?php foreach (HelpdeskBridge::PRIORITIES as $p): ?>
                            <option value="<?= $escape($p) ?>"<?= $p === 'normal' ? ' selected' : '' ?>><?= $escape($w['p_' . $p]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary keep-label"><i class="fas fa-paper-plane"></i> <?= $escape($w['send']) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['my_tickets']) ?></h2>
        <?php if ($focus !== '' && !$focusFound): ?>
            <div class="alert alert-warning u-mb-12"><i class="fas fa-triangle-exclamation"></i> <?= $escape($w['focus_missing']) ?></div>
        <?php endif; ?>
        <?php if ($tickets === []): ?>
            <p><?= $escape($w['no_tickets']) ?></p>
        <?php else: ?>
            <?= uiTableOpen([$w['number'], $w['title'], $w['source'], $w['state'], $w['opened'], '']) ?>
            <?php foreach ($tickets as $t): $isFocus = $focusFound && (string) ($t['key'] ?? '') === $focus; ?>
                <tr<?= $isFocus ? ' class="u-bg-rgba-59-130-246-0-1 u-fw-600" aria-current="true"' : '' ?>>
                    <td><?php if (($t['url'] ?? '') !== '' && preg_match('#^https?://#i', (string) $t['url'])): ?>
                        <a href="<?= $escape($t['url']) ?>" target="_blank" rel="noopener noreferrer">#<?= $escape($t['number']) ?></a>
                    <?php else: ?>#<?= $escape($t['number']) ?><?php endif; ?></td>
                    <td><?= $escape($t['title']) ?><?php if (!empty($t['opened_by'])): ?><div class="u-muted u-fs-12"><?= $escape(sprintf($w['opened_by'], (string) $t['opened_by'])) ?></div><?php elseif (!empty($t['for_name'])): ?><div class="u-muted u-fs-12"><?= $escape(sprintf($w['opened_for'], (string) $t['for_name'])) ?></div><?php endif; ?></td>
                    <td><?= $escape($w['src_' . ($t['source'] ?? 'manual')] ?? '') ?></td>
                    <td><?php $state = (string) ($t['state'] ?? ''); $shown = $w['st_' . strtolower($state)] ?? $state; ?><?= $escape($shown) ?><?= !empty($t['closed']) && $shown !== $w['closed'] ? ' (' . $escape($w['closed']) . ')' : '' ?></td>
                    <td><?= $escape(date('Y-m-d H:i', (int) ($t['created_at'] ?? 0))) ?></td>
                    <td>
                        <form method="post" class="u-m-0">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
                            <input type="hidden" name="hb_action" value="refresh">
                            <input type="hidden" name="key" value="<?= $escape($t['key']) ?>">
                            <button type="submit" class="btn btn-xs btn-ghost" title="<?= $escape($w['refresh']) ?>"<?= $isFocus ? ' autofocus' : '' ?>><i class="fas fa-rotate"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?= uiTableClose() ?>
        <?php endif; ?>
    </div>
</div>
