<?php
$selectedAgents = array_map('intval', $selectedAgents);
?>
<fieldset class="u-bd-none u-p-0 u-minw-0 u-m-0-0-20" data-agent-picker>
    <legend class="u-fw-600 u-p-0 u-mb-8">Agents</legend>
    <?php if (!$agents): ?>
        <p class="u-muted">No agents are available.</p>
    <?php else: ?>
        <div class="u-flex-gap u-wrap u-mb-10" data-agent-controls hidden>
            <label>
                <span>Find an agent</span>
                <input type="search" class="form-control" data-agent-search>
            </label>
            <label class="u-check-label">
                <input type="checkbox" class="u-accent" data-selected-only>
                Show selected only
            </label>
            <span class="badge badge-secondary" data-agent-count role="status"></span>
        </div>
        <div class="u-maxh-280 u-of-auto">
            <?php foreach ($agents as $agent): ?>
                <label class="u-check-label-6 u-p-8 u-border-bottom-1-solid-border-color" data-agent-row>
                    <input type="checkbox" class="u-accent" name="agents[]" value="<?= (int) $agent['id'] ?>"
                        <?= in_array((int) $agent['id'], $selectedAgents, true) ? 'checked' : '' ?>>
                    <span><?= $h($agent['name']) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <p class="u-muted u-mt-10" data-agent-empty hidden>No agents match this filter.</p>
    <?php endif; ?>
</fieldset>
