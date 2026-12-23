<?php
declare(strict_types=1);

/**
 * Admin page content for /plugins/ai-engineer.
 * The settings form is rendered by the core above this view.
 *
 * @var array<string, mixed> $plugin
 * @var array<string, mixed> $settings
 * @var string $csrf_token
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

$pluginTabs = [
    'ai-engineer-console' => ['label' => 'Engineer', 'icon' => 'fa-user-gear'],
    'ai-engineer-handover' => ['label' => 'Handover', 'icon' => 'fa-file-lines'],
    'ai-engineer-reference' => ['label' => 'Reference', 'icon' => 'fa-book-open'],
    'ai-engineer-notices' => ['label' => 'Notices', 'icon' => 'fa-bell'],
];

$s = \AiEngineer::settings();
$duty = \AiEngineer::onDuty();
$other = \AiEngineer::counterpart($duty);
$nextEdge = \AiEngineerHandoff::nextEdge();
$handoffs = AiEngineerHandoff::history();
$notices = \AiEngineer::recentNotices(20);
$unread = \AiEngineer::unreadCount();
$csrf = htmlspecialchars((string) $csrf_token, ENT_QUOTES);
$dutyLabel = $duty['relief'] ? 'relief' : 'on duty';
$h = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$readiness = AiEngineerReadiness::report();
$observability = AiEngineerObservability::report();
$onboarding = AiEngineerOnboarding::status();
$brief = AiEngineerKnowledge::status('brief');
$briefText = AiEngineerKnowledge::text('brief');
$systems = AiEngineerKnowledge::status('systems');
$systemsText = AiEngineerKnowledge::text('systems');
$agents = AiEngineerKnowledge::status('agents');
$agentsText = AiEngineerKnowledge::text('agents');
$recentLog = AiEngineerKnowledge::recentLog();
$docs = AiEngineerAsteriskDocs::status();
$opencodeMode = AiEngineerOpencode::mode($s);
$opencodeAvailable = AiEngineerOpencode::available();
$opencodeFree = AiEngineerOpencode::isFreeModel(AiEngineerOpencode::modelFor($duty, $s))
    || (($s['relief_enabled'] ?? false) && AiEngineerOpencode::isFreeModel(AiEngineerOpencode::modelFor($other, $s)));
$pendingChanges = AiEngineerChanges::pending();
$recentChanges = AiEngineerChanges::recent(8);
$recentJobs = AiEngineerOpencode::recentJobs(8);

$tempColors = ['cold' => '#64748b', 'cool' => '#0ea5e9', 'warm' => '#f59e0b', 'hot' => '#10b981'];
$readyColor = $tempColors[$readiness['temperature']] ?? $tempColors['cold'];
$obsColor = $tempColors[$observability['temperature']] ?? $tempColors['cold'];
$stateBadge = [
    'on' => ['badge-success', 'fa-circle-check'],
    'limited' => ['badge-warning', 'fa-circle-half-stroke'],
    'down' => ['badge-danger', 'fa-triangle-exclamation'],
    'off' => ['badge-secondary', 'fa-circle-xmark'],
];
?>
<section id="ai-engineer-console" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><i class="fas fa-user-gear"></i> <?php echo $h($s['name']); ?> and <?php echo $h($s['relief_name']); ?></h2>

    <div class="u-d-flex u-gap-16 u-wrap u-mb-16">
        <div class="card u-p-16 u-flex-1">
            <div class="u-muted u-fs-12">On duty now</div>
            <div class="u-fs-16 u-fw-600"><?php echo $h($duty['name']); ?> (<?php echo $dutyLabel; ?>)</div>
            <div class="u-muted u-fs-12 u-mt-4">Model source: <code><?php echo $h($duty['source']); ?></code></div>
            <div class="u-muted u-fs-12 u-mt-4">Reviewer: <?php echo $h($other['name']); ?> (<code><?php echo $h($other['source']); ?></code>)</div>
        </div>
        <div class="card u-p-16 u-flex-1">
            <div class="u-muted u-fs-12">Status</div>
            <div class="u-fs-16 u-fw-600">
                <?php if ($s['enabled']): ?>
                    <span class="badge badge-success">Enabled</span>
                <?php else: ?>
                    <span class="badge badge-secondary">Disabled</span>
                <?php endif; ?>
                <?php if ($s['relief_enabled']): ?>
                    <span class="badge badge-info">Relief on</span>
                <?php else: ?>
                    <span class="badge badge-secondary">Relief off</span>
                <?php endif; ?>
            </div>
            <div class="u-muted u-fs-12 u-mt-4">Relief hours: <?php echo $h($s['relief_hours']); ?></div>
            <div class="u-muted u-fs-12 u-mt-4">Next schedule edge: <?php echo $h(date('Y-m-d H:i', $nextEdge)); ?></div>
            <div class="u-muted u-fs-12 u-mt-4">Notices: <?php echo $unread; ?> unread of <?php echo count($notices); ?> recent</div>
        </div>
    </div>

    <div class="u-d-flex u-gap-8 u-wrap u-ai-center u-mb-16">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="handoff" class="btn btn-primary btn-sm"<?php echo (!$s['enabled'] || !$s['relief_enabled'] || $duty['relief']) ? ' disabled' : ''; ?>>
                <i class="fas fa-moon"></i> Hand over to <?php echo $h($s['relief_name']); ?>
            </button>
        </form>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="take_back" class="btn btn-secondary btn-sm"<?php echo (!$s['enabled'] || !$s['relief_enabled'] || !$duty['relief']) ? ' disabled' : ''; ?>>
                <i class="fas fa-sun"></i> Take back for <?php echo $h($s['name']); ?>
            </button>
        </form>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <button type="submit" name="ai_action" value="test_notice" class="btn btn-secondary btn-sm">
                <i class="fas fa-vial"></i> Add test notice
            </button>
        </form>
        <a class="btn btn-secondary btn-sm" href="/apps/ai-engineer">
            <i class="fas fa-comments"></i> Open the chat page
        </a>
    </div>

    <p class="u-muted u-fs-13">
        The chat page is at <code>/apps/ai-engineer</code> (administrators only while the engineers are enabled).
        An administrator does not need telecom words: ask in plain language. The engineer reads the handover below,
        the latest health results and call quality data, and the official Asterisk reference before it answers.
        It can also make supported changes: add or remove an extension, create an IVR menu, or create an on-call
        schedule. Changes wait for Apply. The worker reads the health check results every 5 minutes and records a
        notice for every warn or fail result.
    </p>

    <div class="u-d-flex u-gap-16 u-wrap u-mb-16">
        <div class="card u-p-16 u-flex-1" style="border-left: 3px solid <?php echo $readyColor; ?>;">
            <div class="u-d-flex u-jc-between u-ai-center u-wrap u-gap-8">
                <div class="u-fw-600"><i class="fas fa-temperature-half"></i> Engineer readiness</div>
                <span class="badge" style="background: <?php echo $readyColor; ?>; color: #fff;"><?php echo (int) $readiness['score']; ?>% · <?php echo $h($readiness['temperature']); ?></span>
            </div>
            <div class="u-muted u-fs-12 u-mt-4">
                <?php if ($readiness['missing'] !== []): ?>
                    Missing: <?php echo $h(implode(', ', $readiness['missing'])); ?>.
                <?php else: ?>
                    Both maps and the notes are in place.
                <?php endif; ?>
                A good model with no handover gives advice; with the handover it gives answers about this PBX.
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-mt-8">
                <?php foreach ($readiness['parts'] as $part): ?>
                    <div class="u-fs-12" style="min-width: 160px; flex: 1;">
                        <i class="fas <?php echo $part['done'] ? 'fa-circle-check' : 'fa-circle-half-stroke'; ?>" style="color: <?php echo $part['done'] ? 'var(--success)' : 'var(--warning)'; ?>"></i>
                        <strong><?php echo $h($part['label']); ?></strong>
                        <span class="u-muted"><?php echo (int) $part['points']; ?>/<?php echo (int) $part['max']; ?> · <?php echo $h($part['detail']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card u-p-16 u-flex-1" style="border-left: 3px solid <?php echo $obsColor; ?>;">
            <div class="u-d-flex u-jc-between u-ai-center u-wrap u-gap-8">
                <div class="u-fw-600"><i class="fas fa-satellite-dish"></i> What the engineer can see</div>
                <span class="badge" style="background: <?php echo $obsColor; ?>; color: #fff;"><?php echo (int) $observability['score']; ?>% · <?php echo $h($observability['temperature']); ?></span>
            </div>
            <div class="u-muted u-fs-12 u-mt-4">
                The score says how much of an answer can be evidence instead of theory. Detection is passive:
                stored health results, call quality data and the plugin's own documents.
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-mt-8">
                <?php foreach ($observability['parts'] as $part):
                    [$badge, $icon] = $stateBadge[$part['state']] ?? $stateBadge['off'];
                ?>
                    <div class="u-fs-12" style="min-width: 170px; flex: 1;">
                        <span class="badge <?php echo $badge; ?>"><i class="fas <?php echo $icon; ?>"></i> <?php echo (int) $part['points']; ?>/<?php echo (int) $part['max']; ?></span>
                        <strong><?php echo $h($part['label']); ?></strong>
                        <span class="u-muted"><?php echo $h($part['detail']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($observability['next'] !== []): ?>
                <div class="u-muted u-fs-12 u-mt-8">
                    <i class="fas fa-list-check"></i> Next:
                    <?php
                    $steps = [];
                    foreach (array_slice($observability['next'], 0, 3) as $step) {
                        $steps[] = $step['label'] . ' (' . $step['action'] . ')';
                    }
                    echo $h(implode(' · ', $steps));
                    ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong><i class="fas fa-robot"></i> Opencode work (optional)</strong>
            <span class="badge <?php echo $opencodeMode === 'disabled' ? 'badge-secondary' : ($opencodeMode === 'automatic' ? 'badge-warning' : 'badge-info'); ?>">
                <?php echo $h($opencodeMode); ?>
            </span>
            <span class="badge <?php echo $opencodeAvailable ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $opencodeAvailable ? 'opencode installed' : 'opencode not found'; ?>
            </span>
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            When this is on, each administrator chat turn runs one headless <code>opencode run</code> job on the
            server with the model set below, then the answer or proposed change comes back to chat. Opencode gets a
            generated workspace with the handover, live health and reference context. It cannot run shell commands
            or edit files, and it never changes the PBX by itself: a change is validated, recorded with its old value,
            checked against active calls, and applied through the core services. Undo is on this page.
            Provider sign-in is the server's own opencode sign-in or <code>OPENAI_API_KEY</code> /
            <code>XAI_API_KEY</code> / <code>OPENROUTER_API_KEY</code> in the web service environment. Off by default.
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            On duty: <code><?php echo $h(AiEngineerOpencode::modelFor($duty, $s)); ?></code>
            &middot; Reviewer model is set in the settings above as <em>Relief opencode model</em>.
        </div>
        <?php if ($opencodeFree): ?>
            <div class="alert alert-warning u-mb-8">
                <i class="fas fa-triangle-exclamation"></i>
                <strong>Free opencode is limited.</strong>
                The free model (<code><?php echo $h(AiEngineerOpencode::FREE_MODEL); ?></code>) needs no API key, so you can try opencode now.
                It is limited: answers can be slower, shorter or less accurate, and free capacity can be busy.
                To get full opencode results, add a real paid API key on the server (for example <code>OPENAI_API_KEY</code> or <code>XAI_API_KEY</code>)
                and set a paid model above (for example <code>openai/gpt-5.4-mini</code> or <code>xai/grok-4.5</code>).
                Until then, opencode uses the free model and says so in chat.
            </div>
        <?php endif; ?>
        <?php if (!$opencodeAvailable && $opencodeMode !== 'disabled'): ?>
            <div class="alert alert-warning u-mb-8">Opencode is switched on, but the <code>opencode</code> program was not found on this server. Chat falls back to the normal model until it is installed.</div>
        <?php endif; ?>

        <div class="u-fw-600 u-fs-13 u-mb-8"><i class="fas fa-clock"></i> Waiting for Apply (<?php echo count($pendingChanges); ?>)</div>
        <?php if ($pendingChanges === []): ?>
            <div class="u-muted u-fs-12 u-mb-8">No pending changes.</div>
        <?php else: ?>
            <?php foreach ($pendingChanges as $ch): ?>
                <div class="card u-p-12 u-mb-8">
                    <div class="u-d-flex u-gap-8 u-ai-center u-wrap">
                        <span class="badge badge-warning">Pending</span>
                        <span class="u-fw-600 u-fs-13"><?php echo $h(AiEngineerChanges::describe($ch)); ?></span>
                        <span class="u-muted u-fs-12">#<?php echo $h((string) $ch['id']); ?> &middot; <?php echo $h((string) ($ch['engineer'] ?? '')); ?> &middot; <code><?php echo $h((string) ($ch['model'] ?? '')); ?></code> &middot; <?php echo $h(date('Y-m-d H:i', (int) ($ch['created_at'] ?? 0))); ?></span>
                    </div>
                    <div class="u-fs-12 u-mt-4">Asked: <?php echo $h(mb_substr((string) ($ch['question'] ?? ''), 0, 300)); ?></div>
                    <?php if (($ch['note'] ?? '') !== ''): ?>
                        <div class="u-muted u-fs-12 u-mt-4"><i class="fas fa-circle-info"></i> <?php echo $h((string) $ch['note']); ?></div>
                    <?php endif; ?>
                    <div class="u-d-flex u-gap-8 u-wrap u-mt-8">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                            <input type="hidden" name="change_id" value="<?php echo $h((string) $ch['id']); ?>">
                            <button type="submit" name="ai_action" value="apply_change" onclick="return confirm('Apply this change? It waits while any call is active.');" class="btn btn-primary btn-sm"><i class="fas fa-check"></i> Apply</button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                            <input type="hidden" name="change_id" value="<?php echo $h((string) $ch['id']); ?>">
                            <button type="submit" name="ai_action" value="discard_change" onclick="return confirm('Discard this change? Nothing is applied.');" class="btn btn-secondary btn-sm"><i class="fas fa-xmark"></i> Discard</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($recentChanges !== []): ?>
            <div class="u-fw-600 u-fs-13 u-mt-12 u-mb-8"><i class="fas fa-clock-rotate-left"></i> Recent changes</div>
            <?php foreach ($recentChanges as $ch): ?>
                <?php $st = (string) ($ch['status'] ?? 'pending'); ?>
                <div class="u-fs-12 u-mb-6">
                    <span class="badge <?php echo $st === 'applied' ? 'badge-success' : ($st === 'failed' ? 'badge-danger' : ($st === 'pending' ? 'badge-warning' : 'badge-secondary')); ?>"><?php echo $h($st); ?></span>
                    <strong><?php echo $h(AiEngineerChanges::describe($ch)); ?></strong>
                    <span class="u-muted">#<?php echo $h((string) $ch['id']); ?> &middot; <?php echo $h(date('Y-m-d H:i', (int) ($ch['created_at'] ?? 0))); ?>
                    &middot; active calls: <?php echo $ch['active_calls'] === null ? 'not read' : (int) $ch['active_calls']; ?><?php echo !empty($ch['explicit_calls_ok']) ? ' (drop allowed by admin)' : ''; ?></span>
                    <?php if (($ch['safe_result'] ?? '') !== ''): ?>
                        <div class="u-muted u-mt-4"><?php echo $h(mb_substr((string) $ch['safe_result'], 0, 300)); ?></div>
                    <?php endif; ?>
                    <?php if (($ch['error'] ?? '') !== ''): ?>
                        <div class="u-fs-12 u-mt-4" style="color: var(--danger);"><?php echo $h((string) $ch['error']); ?></div>
                    <?php endif; ?>
                    <?php if ($st === 'applied'): ?>
                        <form method="post" class="u-mt-4">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                            <input type="hidden" name="change_id" value="<?php echo $h((string) $ch['id']); ?>">
                            <button type="submit" name="ai_action" value="undo_change" onclick="return confirm('Undo this change through the core services? It waits while any call is active.');" class="btn btn-secondary btn-sm"><i class="fas fa-rotate-left"></i> Undo</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($recentJobs !== []): ?>
            <div class="u-fw-600 u-fs-13 u-mt-12 u-mb-8"><i class="fas fa-list"></i> Recent opencode jobs</div>
            <?php foreach ($recentJobs as $job): ?>
                <div class="u-muted u-fs-12 u-mb-4">
                    <?php echo $h(date('Y-m-d H:i', (int) ($job['at'] ?? 0))); ?> &middot;
                    <?php echo $h((string) ($job['engineer'] ?? '')); ?> &middot;
                    <code><?php echo $h((string) ($job['model'] ?? '')); ?></code> &middot;
                    <?php echo $h((string) ($job['status'] ?? '')); ?>
                    <?php if (!empty($job['tools'])): ?>
                        &middot; tools: <?php echo $h(implode(', ', (array) $job['tools'])); ?>
                    <?php endif; ?>
                    <?php if (($job['error'] ?? '') !== ''): ?>
                        &middot; <span style="color: var(--danger);"><?php echo $h((string) $job['error']); ?></span>
                    <?php endif; ?>
                    <div><?php echo $h(mb_substr((string) ($job['question'] ?? ''), 0, 160)); ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if ($handoffs !== []): ?>
        <h3 class="u-fs-14 u-m-0-0-8">Recent handoffs</h3>
        <?php foreach (array_reverse($handoffs) as $hf): ?>
            <div class="u-muted u-fs-12 u-mb-4">
                <?php echo $h(date('Y-m-d H:i', (int) ($hf['at'] ?? 0))); ?> -
                <?php echo $h((string) ($hf['from'] ?? '')); ?> to <?php echo $h((string) ($hf['to'] ?? '')); ?>
                (<?php echo $h((string) ($hf['reason'] ?? '')); ?>)
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<section id="ai-engineer-handover" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><i class="fas fa-file-lines"></i> Handover</h2>
    <p class="u-muted u-fs-13">
        Give the engineers the same handover a new human engineer gets on day one. A non-engineer can answer
        six plain questions instead of writing a document: type <code>onboard me</code> in the chat, or start
        below. The engineers read the brief and the systems map before every answer. Never put passwords,
        SIP secrets or API keys in these files.
    </p>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong><i class="fas fa-user-plus"></i> Onboarding conversation</strong>
            <span class="badge <?php echo $brief['exists'] ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $brief['exists'] ? $h(number_format($brief['chars'])) . ' characters saved' : 'No brief yet'; ?>
            </span>
            <?php if ($onboarding['active']): ?>
                <span class="badge badge-info">In progress · question <?php echo (int) $onboarding['step']; ?> of <?php echo (int) $onboarding['total']; ?></span>
            <?php elseif ($onboarding['answered'] > 0): ?>
                <span class="badge badge-info"><?php echo (int) $onboarding['answered']; ?> of <?php echo (int) $onboarding['total']; ?> answers in chat</span>
            <?php endif; ?>
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            Six questions about the business and the phones, one at a time, answered in the chat. Each answer is
            written into the brief as it arrives. Say "later" to pause; say "onboard me" again to continue.
        </div>
        <div class="u-d-flex u-gap-8 u-wrap">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="ai_action" value="start_onboarding" class="btn btn-secondary btn-sm">
                    <i class="fas fa-comments"></i> <?php echo $onboarding['active'] ? 'Continue onboarding' : 'Start onboarding'; ?>
                </button>
            </form>
            <?php if ($brief['exists']): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <button type="submit" name="ai_action" value="delete_doc" onclick="return confirm('Remove the onboarding brief?');" class="btn btn-secondary btn-sm">
                        <i class="fas fa-trash"></i> Remove brief
                    </button>
                    <input type="hidden" name="doc" value="brief">
                </form>
            <?php endif; ?>
        </div>
        <div class="u-muted u-fs-11 u-mt-8">
            Starting onboarding sets the question in this browser. The first question appears when you open
            <a href="/apps/ai-engineer">the chat page</a> (or type <code>onboard me</code> there).
        </div>
    </div>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong><i class="fas fa-file-lines"></i> Onboarding brief — the business</strong>
            <span class="badge <?php echo $brief['exists'] ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $brief['exists'] ? 'Saved · ' . $h(number_format($brief['chars'])) . ' characters' : 'Missing'; ?>
            </span>
            <?php if ($brief['updated'] > 0): ?>
                <span class="u-muted u-fs-12">Updated <?php echo $h(date('Y-m-d H:i', $brief['updated'])); ?></span>
            <?php endif; ?>
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            What the business does, who calls, opening hours, the lines that matter, carriers, who to call.
        </div>
        <details class="u-mb-8">
            <summary class="u-fs-12"><i class="fas fa-file-arrow-down"></i> Show the template (copy and edit, or fill it in below)</summary>
            <pre style="background: var(--bg-main); padding: 12px; border-radius: 6px; white-space: pre-wrap; font-size: 12px; margin: 8px 0 0; max-height: 320px; overflow: auto;"><?php echo $h(AiEngineerKnowledge::template('brief')); ?></pre>
        </details>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="doc" value="brief">
            <div class="form-group">
                <label class="form-label" for="ai-brief-text">Brief text (markdown)</label>
                <textarea id="ai-brief-text" name="doc_text" class="form-control" rows="8" maxlength="<?php echo (int) AiEngineerKnowledge::MAX_CHARS; ?>" spellcheck="true" style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;"><?php echo $h($briefText); ?></textarea>
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-ai-center">
                <button type="submit" name="ai_action" value="save_doc" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save brief</button>
                <label class="u-fs-12 u-muted" for="ai-brief-file">or upload .md / .txt:</label>
                <input type="file" id="ai-brief-file" name="doc_file" accept=".md,.markdown,.txt,text/markdown,text/plain">
                <button type="submit" name="ai_action" value="upload_doc" class="btn btn-secondary btn-sm"><i class="fas fa-upload"></i> Upload brief</button>
            </div>
        </form>
    </div>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong><i class="fas fa-diagram-project"></i> Systems map — what the PBX is connected to</strong>
            <span class="badge <?php echo $systems['exists'] ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $systems['exists'] ? 'Saved · ' . $h(number_format($systems['chars'])) . ' characters · ' . (int) $systems['sections'] . ' section(s)' : 'Missing'; ?>
            </span>
            <?php if ($systems['updated'] > 0): ?>
                <span class="u-muted u-fs-12">Updated <?php echo $h(date('Y-m-d H:i', $systems['updated'])); ?></span>
            <?php endif; ?>
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            Carriers and trunks, connected systems, access and ownership, constraints and history, and what the
            engineer should watch. Where the engineer looks first when something sounds wrong.
        </div>
        <details class="u-mb-8">
            <summary class="u-fs-12"><i class="fas fa-file-arrow-down"></i> Show the template</summary>
            <pre style="background: var(--bg-main); padding: 12px; border-radius: 6px; white-space: pre-wrap; font-size: 12px; margin: 8px 0 0; max-height: 320px; overflow: auto;"><?php echo $h(AiEngineerKnowledge::template('systems')); ?></pre>
        </details>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="doc" value="systems">
            <div class="form-group">
                <label class="form-label" for="ai-systems-text">Systems map text (markdown)</label>
                <textarea id="ai-systems-text" name="doc_text" class="form-control" rows="8" maxlength="<?php echo (int) AiEngineerKnowledge::MAX_CHARS; ?>" spellcheck="true" style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;"><?php echo $h($systemsText); ?></textarea>
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-ai-center">
                <button type="submit" name="ai_action" value="save_doc" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save systems map</button>
                <label class="u-fs-12 u-muted" for="ai-systems-file">or upload .md / .txt:</label>
                <input type="file" id="ai-systems-file" name="doc_file" accept=".md,.markdown,.txt,text/markdown,text/plain">
                <button type="submit" name="ai_action" value="upload_doc" class="btn btn-secondary btn-sm"><i class="fas fa-upload"></i> Upload systems map</button>
                <?php if ($systems['exists']): ?>
                    <button type="submit" name="ai_action" value="delete_doc" onclick="return confirm('Remove the systems map?');" class="btn btn-secondary btn-sm"><i class="fas fa-trash"></i> Remove</button>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong><i class="fas fa-book"></i> Engineer notes (AGENTS.md)</strong>
            <span class="badge <?php echo $agents['exists'] ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $agents['exists'] ? 'Saved · ' . $h(number_format($agents['chars'])) . ' characters' : 'Missing'; ?>
            </span>
        </div>
        <div class="u-muted u-fs-12 u-mb-8">
            Working notes both engineers read before every answer, plus a dated log of what was saved, proposed and
            changed. The log is written by the plugin; the notes are yours to edit.
        </div>
        <details class="u-mb-8">
            <summary class="u-fs-12"><i class="fas fa-file-arrow-down"></i> Show the template</summary>
            <pre style="background: var(--bg-main); padding: 12px; border-radius: 6px; white-space: pre-wrap; font-size: 12px; margin: 8px 0 0; max-height: 240px; overflow: auto;"><?php echo $h(AiEngineerKnowledge::template('agents')); ?></pre>
        </details>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="doc" value="agents">
            <div class="form-group">
                <label class="form-label" for="ai-agents-text">Notes text (markdown)</label>
                <textarea id="ai-agents-text" name="doc_text" class="form-control" rows="8" maxlength="<?php echo (int) AiEngineerKnowledge::MAX_AGENTS; ?>" spellcheck="false" style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;"><?php echo $h($agentsText); ?></textarea>
            </div>
            <button type="submit" name="ai_action" value="save_doc" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save notes</button>
        </form>
        <div class="u-mt-12" style="border-top: 1px solid var(--border-color); padding-top: 12px;">
            <div class="u-fw-600 u-fs-13 u-mb-8"><i class="fas fa-pen"></i> Add a log entry</div>
            <form method="post" class="u-d-flex u-gap-8 u-wrap u-ai-end">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <div class="form-group u-mb-0" style="flex: 1; min-width: 180px;">
                    <label class="form-label" for="ai-note-title">Title</label>
                    <input type="text" id="ai-note-title" name="note_title" class="form-control" maxlength="120" placeholder="For example: carrier confirmed new failover number">
                </div>
                <div class="form-group u-mb-0" style="flex: 2; min-width: 220px;">
                    <label class="form-label" for="ai-note-body">Detail</label>
                    <input type="text" id="ai-note-body" name="note_body" class="form-control" maxlength="300" placeholder="One line both engineers should remember">
                </div>
                <button type="submit" name="ai_action" value="add_note" class="btn btn-secondary btn-sm"><i class="fas fa-pen"></i> Add entry</button>
            </form>
            <?php if ($recentLog !== ''): ?>
                <div class="u-fw-600 u-fs-12 u-mt-12 u-mb-4">Recent captain's log</div>
                <pre style="background: var(--bg-main); padding: 12px; border-radius: 6px; white-space: pre-wrap; font-size: 12px; margin: 0; max-height: 260px; overflow: auto;"><?php echo $h($recentLog); ?></pre>
            <?php else: ?>
                <div class="u-muted u-fs-12 u-mt-8">No log entries yet.</div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section id="ai-engineer-reference" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><i class="fas fa-book-open"></i> Reference docs</h2>
    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-ai-center u-wrap u-mb-8">
            <strong>Official Asterisk documentation, cached locally</strong>
            <span class="badge <?php echo $docs['ready'] ? 'badge-success' : 'badge-secondary'; ?>">
                <?php echo $docs['ready']
                    ? $h(sprintf('%d of %d pages · %d KB', $docs['pages'], $docs['catalog'], max(1, (int) round($docs['bytes'] / 1024))))
                    : 'Not fetched'; ?>
            </span>
        </div>
        <div class="u-muted u-fs-12">
            A curated slice of <a href="<?php echo $h(AiEngineerAsteriskDocs::HOME); ?>" target="_blank" rel="noopener noreferrer">docs.asterisk.org</a>
            (<?php echo $h(AiEngineerAsteriskDocs::LICENSE); ?>) about PJSIP, NAT, dialplan, CDRs, queues, hangup causes
            and logging. It is fetched once when you ask, kept in the plugin store, and quoted with its URL when
            relevant. Nothing is downloaded on a page view or a chat message, so the engineer still knows Asterisk on
            a server without internet.
        </div>
        <?php if ($docs['updated'] > 0): ?>
            <div class="u-muted u-fs-12 u-mt-4">Last fetched: <?php echo $h(gmdate('Y-m-d H:i', $docs['updated']) . ' UTC'); ?></div>
        <?php endif; ?>
        <?php if ($docs['ready'] && $docs['missing'] !== []): ?>
            <div class="u-muted u-fs-12 u-mt-4"><i class="fas fa-triangle-exclamation"></i> Missing pages: <?php echo $h(implode(', ', $docs['missing'])); ?></div>
        <?php endif; ?>
        <div class="u-d-flex u-gap-8 u-wrap u-mt-10">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="ai_action" value="sync_docs" class="btn btn-primary btn-sm">
                    <i class="fas fa-cloud-arrow-down"></i> <?php echo $docs['ready'] ? 'Refresh docs' : 'Fetch docs'; ?>
                </button>
            </form>
            <?php if ($docs['ready']): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <button type="submit" name="ai_action" value="remove_docs" onclick="return confirm('Remove the cached Asterisk documentation?');" class="btn btn-secondary btn-sm">
                        <i class="fas fa-trash"></i> Remove docs
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<section id="ai-engineer-notices" class="u-pt-16 u-mb-20">
    <div class="u-d-flex u-jc-between u-ai-center u-wrap u-gap-8 u-mb-12">
        <h2 class="u-fs-16 u-m-0">Notices</h2>
        <?php if ($unread > 0): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="ai_action" value="mark_read" class="btn btn-secondary btn-sm">
                    <i class="fas fa-check"></i> Mark all as read
                </button>
            </form>
        <?php endif; ?>
    </div>
    <?php if ($notices === []): ?>
        <div class="alert alert-info">No notices yet.</div>
    <?php else: ?>
        <?php foreach ($notices as $n): ?>
            <?php
            $sev = (string) ($n['severity'] ?? 'info');
            $sevClass = $sev === 'critical' ? 'badge-danger' : ($sev === 'warn' ? 'badge-warning' : 'badge-info');
            ?>
            <div class="card u-p-12 u-mb-8">
                <div class="u-d-flex u-gap-8 u-ai-center u-wrap">
                    <span class="badge <?php echo $sevClass; ?>"><?php echo $h(strtoupper($sev)); ?></span>
                    <span class="u-fw-600"><?php echo $h((string) $n['title']); ?></span>
                    <?php if (empty($n['read_at'])): ?>
                        <span class="badge badge-primary">New</span>
                    <?php endif; ?>
                    <?php if (!empty($n['emailed_at'])): ?>
                        <span class="badge badge-secondary">E-mailed</span>
                    <?php endif; ?>
                    <span class="u-muted u-fs-12 u-ml-auto"><?php echo $h((string) $n['created_at']); ?></span>
                </div>
                <div class="u-fs-13 u-mt-4"><?php echo nl2br($h((string) $n['body'])); ?></div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
