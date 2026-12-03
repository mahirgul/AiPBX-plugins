<?php

declare(strict_types=1);

/**
 * /plugins/cnam management page:
 * - Cache statistics & cleanup
 * - Interactive test lookup
 * - Provider status overview
 */
require_once dirname(__DIR__) . '/lib/Cnam.php';

$h = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$db = getDB();
$stats = Cnam::getStats($db);

$providerId = (string) ($settings['provider'] ?? 'bulkvs');
$provider = Cnam::provider($providerId, $settings);
$isConfigured = $provider ? $provider->configured() : ($providerId === 'phonebook_only');
$pluginSettingsLabel = t('cnam.provider_tab', 'Provider');
$pluginTabs = [
    'cnam-lookup' => ['label' => t('cnam.lookup_tab', 'Test Lookup'), 'icon' => 'fa-vial'],
    'cnam-cache' => ['label' => t('cnam.cache_tab', 'Cache'), 'icon' => 'fa-database'],
];
?>

<section id="cnam-lookup" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">Test CNAM Lookup</h2>
    <div class="u-flex-gap u-wrap u-mb-12">
        <span><strong>Active Provider:</strong> <?php echo $h(ucfirst($providerId)); ?></span>
        <?php if ($isConfigured): ?>
            <span class="badge badge-success"><i class="fas fa-check-circle"></i> Configured &amp; Ready</span>
        <?php else: ?>
            <span class="badge badge-warning"><i class="fas fa-exclamation-triangle"></i> Credentials Required</span>
        <?php endif; ?>
    </div>
    <p class="u-muted">Test your provider credentials and phonebook resolution with a sample phone number.</p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
        <input type="hidden" name="cnam_action" value="test_lookup">
        <div class="form-group">
            <label class="form-label" for="test_number">Phone Number (10/11 digits or E.164)</label>
            <input type="text" id="test_number" name="test_number" class="form-control" placeholder="+12125551234 or 12125551234" required>
        </div>
        <button type="submit" class="btn btn-primary">
            <i class="fas fa-search"></i> Test Lookup
        </button>
    </form>
    <p class="u-hint u-mt-12">
        When enabled, AiPBX invokes <code>sub-cnam-lookup</code> on inbound trunk calls.
        If the lookup fails or times out after two seconds, the call continues with its existing caller name.
    </p>
</section>

<section id="cnam-cache" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12">CNAM Cache &amp; Statistics</h2>
    <p class="u-muted">Inbound lookups are cached locally to reduce external API requests and provider costs.</p>
    <div class="u-flex-gap u-wrap u-mb-12">
        <span>Active cached numbers <strong><?php echo number_format($stats['active']); ?></strong></span>
        <span>Total cached records <strong><?php echo number_format($stats['total']); ?></strong></span>
        <span>Cache hits <strong><?php echo number_format($stats['total_hits']); ?></strong></span>
    </div>
    <div class="u-flex-gap u-wrap">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="cnam_action" value="purge_expired">
            <button type="submit" class="btn btn-secondary btn-sm">
                <i class="fas fa-broom"></i> Purge Expired
            </button>
        </form>
        <form method="post" onsubmit="return confirm('Clear entire CNAM cache? Subsequent lookups will query external APIs again.');">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
            <input type="hidden" name="cnam_action" value="clear_cache">
            <button type="submit" class="btn btn-danger btn-sm">
                <i class="fas fa-trash"></i> Clear All Cache
            </button>
        </form>
    </div>
</section>
