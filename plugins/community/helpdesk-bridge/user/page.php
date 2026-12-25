<?php

declare(strict_types=1);

/**
 * /apps/helpdesk-bridge: open a ticket and follow the ones opened from the PBX.
 * The form can be pre-filled from the address (?title=&description=&source=chat&reference=…),
 * so a chat or call action only has to open this page.
 * Available: $slug, $settings, $user, $csrf_token.
 */
require_once dirname(__DIR__) . '/lib/HelpdeskBridge.php';

$lang = function_exists('getUserLanguage') ? (string) getUserLanguage() : 'en';
$w = (require dirname(__DIR__) . '/lib/i18n.php')($lang);
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$get = static fn(string $k, int $max): string => mb_substr(is_string($_GET[$k] ?? null) ? $_GET[$k] : '', 0, $max);
$enabled = ($settings['enabled'] ?? '') === '1' && isset(HelpdeskBridge::CONNECTORS[(string) ($settings['connector'] ?? '')]);
$tickets = HelpdeskBridge::ticketsOf((int) ($user['id'] ?? 0));
$source = in_array($get('source', 10), ['chat', 'call'], true) ? $get('source', 10) : 'manual';
$reference = preg_match('/^[A-Za-z0-9:._-]{1,100}$/', $get('reference', 100)) ? $get('reference', 100) : '';

echo uiPageHeader('fas fa-ticket u-info', $w['page_title']);
?>
<div class="card u-mb-20">
    <div class="card-body">
        <h2 class="u-fs-16 u-m-0-0-12"><?= $escape($w['new_ticket']) ?></h2>
        <?php if (!$enabled): ?>
            <p><?= $escape($w['off']) ?></p>
        <?php else: ?>
            <?php if (!filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL)): ?>
                <div class="alert alert-warning u-mb-12"><i class="fas fa-triangle-exclamation"></i> <?= $escape($w['no_email']) ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
                <input type="hidden" name="hb_action" value="open">
                <input type="hidden" name="source" value="<?= $escape($source) ?>">
                <input type="hidden" name="reference" value="<?= $escape($reference) ?>">
                <div class="form-group u-mb-12">
                    <label for="hb-title"><?= $escape($w['f_title']) ?></label>
                    <input type="text" id="hb-title" name="title" class="form-control" maxlength="200" value="<?= $escape($get('title', 200)) ?>">
                </div>
                <div class="form-group u-mb-12">
                    <label for="hb-description"><?= $escape($w['f_description']) ?></label>
                    <textarea id="hb-description" name="description" class="form-control" rows="8" maxlength="20000"><?= $escape($get('description', 20000)) ?></textarea>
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
        <?php if ($tickets === []): ?>
            <p><?= $escape($w['no_tickets']) ?></p>
        <?php else: ?>
            <?= uiTableOpen([$w['number'], $w['title'], $w['source'], $w['state'], $w['opened'], '']) ?>
            <?php foreach ($tickets as $t): ?>
                <tr>
                    <td><?php if (($t['url'] ?? '') !== '' && preg_match('#^https?://#i', (string) $t['url'])): ?>
                        <a href="<?= $escape($t['url']) ?>" target="_blank" rel="noopener noreferrer">#<?= $escape($t['number']) ?></a>
                    <?php else: ?>#<?= $escape($t['number']) ?><?php endif; ?></td>
                    <td><?= $escape($t['title']) ?></td>
                    <td><?= $escape($w['src_' . ($t['source'] ?? 'manual')] ?? '') ?></td>
                    <td><?php $state = (string) ($t['state'] ?? ''); $shown = $w['st_' . strtolower($state)] ?? $state; ?><?= $escape($shown) ?><?= !empty($t['closed']) && $shown !== $w['closed'] ? ' (' . $escape($w['closed']) . ')' : '' ?></td>
                    <td><?= $escape(date('Y-m-d H:i', (int) ($t['created_at'] ?? 0))) ?></td>
                    <td>
                        <form method="post" class="u-m-0">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token ?? '') ?>">
                            <input type="hidden" name="hb_action" value="refresh">
                            <input type="hidden" name="key" value="<?= $escape($t['key']) ?>">
                            <button type="submit" class="btn btn-xs btn-ghost" title="<?= $escape($w['refresh']) ?>"><i class="fas fa-rotate"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?= uiTableClose() ?>
        <?php endif; ?>
    </div>
</div>
