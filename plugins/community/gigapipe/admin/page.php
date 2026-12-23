<?php
declare(strict_types=1);

/**
 * Admin page content for /plugins/gigapipe, below the core settings form.
 * The administrator does not need to open Gigapipe or write a query here:
 * the page checks the connection, draws the 24-hour activity chart and shows
 * the newest warning lines.
 *
 * @var array<string, mixed> $settings
 * @var string $csrf_token
 */

require_once dirname(__DIR__) . '/lib/Gigapipe.php';

$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$s = \Gigapipe::settings(is_array($settings ?? null) ? $settings : null);
$cached = \Gigapipe::cached();
$csrf = $h($csrf_token ?? '');

$state = 'unknown';
$stateText = 'Not checked yet';
$stateClass = 'badge-secondary';
$stateMessage = 'Click "Test connection" after you start the setup files.';
if ($s['password'] === '') {
    $state = 'unconfigured';
    $stateText = 'Not set up';
    $stateMessage = 'Download the setup files below. A random password is made for you.';
} elseif (is_array($cached)) {
    $state = (string) ($cached['state'] ?? 'unknown');
    $stateText = match ($state) {
        'connected' => 'Connected',
        'auth' => 'Login refused',
        'unreachable' => 'Cannot reach it',
        default => 'Not checked yet',
    };
    $stateClass = $state === 'connected' ? 'badge-success' : ($state === 'unreachable' && !empty($cached['ok']) ? 'badge-success' : 'badge-danger');
    $stateMessage = (string) ($cached['message'] ?? '');
} elseif (!empty($s['on'])) {
    $stateMessage = 'Click "Test connection" to check the address, login and password.';
}

$connected = $state === 'connected';
$chart = $connected ? \Gigapipe::chart($s, 24) : null;
$lines = $connected ? \Gigapipe::lines($s, 60, 12, \Gigapipe::ERROR_FILTER) : null;
$svg = $chart !== null && !empty($chart['ok']) ? \Gigapipe::svgChart($chart) : '';
$lastCheck = is_array($cached) && !empty($cached['at']) ? date('Y-m-d H:i:s', (int) $cached['at']) : '';
?>

<section id="gigapipe-connection" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><i class="fas fa-chart-column"></i> Gigapipe log store</h2>
    <p class="u-muted u-fs-13">
        This plugin ships your own private Gigapipe log store (Gigapipe + ClickHouse + a small phone log collector).
        The AI engineers read it for you and answer in plain words. You do not need to open Gigapipe, learn a log
        query language or install a dashboard tool.
    </p>

    <div class="card u-p-16 u-mb-16">
        <div class="u-d-flex u-gap-8 u-wrap u-ai-center u-mb-8">
            <span class="badge <?php echo $stateClass; ?>"><?php echo $h($stateText); ?></span>
            <span class="u-fs-13"><?php echo $h($stateMessage); ?></span>
        </div>
        <div class="u-muted u-fs-12">
            Address: <code><?php echo $h($s['url']); ?></code> ·
            Log label (job): <code><?php echo $h($s['job']); ?></code> ·
            Login: <code><?php echo $h($s['login']); ?></code>
            <?php if ($lastCheck !== ''): ?> · Last check: <?php echo $h($lastCheck); ?><?php endif; ?>
        </div>
        <?php if (!$s['on']): ?>
            <p class="u-mt-8"><span class="badge badge-secondary">Engineers read logs: off</span>
            Turn on "Let the AI engineers read logs" above to give them the log evidence.</p>
        <?php endif; ?>
        <div class="u-d-flex u-gap-8 u-wrap u-mt-12">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="gp_action" value="test_connection" class="btn btn-secondary btn-sm">
                    <i class="fas fa-plug"></i> Test connection
                </button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button type="submit" name="gp_action" value="download_setup" class="btn btn-primary btn-sm">
                    <i class="fas fa-download"></i> Download setup files (.zip)
                </button>
            </form>
        </div>
    </div>

    <div class="card u-p-16 u-mb-16">
        <div class="u-fw-600 u-fs-13 u-mb-8"><i class="fas fa-rocket"></i> One-time setup (about two minutes, on the PBX server)</div>
        <?php if ($connected): ?>
            <p class="u-fs-13 u-m-0">Your log store is connected. The setup step is done. Do not run it again.</p>
        <?php else: ?>
            <ol class="u-fs-13 u-m-0">
                <li>Click <strong>Download setup files (.zip)</strong>. If no password is set, one is made and saved for you.</li>
                <li>Copy the zip to the PBX server and run these three lines:
                    <pre class="u-mt-4 u-mb-4">unzip gigapipe-setup.zip -d gigapipe-setup
cd gigapipe-setup
sudo bash install.sh</pre>
                </li>
                <li>Come back here and click <strong>Test connection</strong>.</li>
            </ol>
            <p class="u-muted u-fs-12 u-mt-8">
                The zip contains the Gigapipe stack (Gigapipe + ClickHouse), a random login and password, and a collector
                that forwards handset syslog (UDP 5514) and Asterisk warning lines to the store. Docker and Docker Compose
                are needed on the server. If AiPBX runs in a container, set "Gigapipe address" above to an address the
                container can reach.
            </p>
        <?php endif; ?>
    </div>

    <?php if ($connected): ?>
        <div class="card u-p-16 u-mb-16">
            <div class="u-fw-600 u-fs-13 u-mb-8"><i class="fas fa-chart-column"></i> Log lines per hour (last 24 hours)</div>
            <?php if ($chart !== null && !empty($chart['ok'])): ?>
                <div class="u-fs-13 u-mb-8">
                    <strong><?php echo (int) $chart['total']; ?></strong> line(s) in 24 hours
                    <?php if (!empty($chart['hosts'])): ?>
                        · sources: <code><?php echo $h(implode(', ', array_slice($chart['hosts'], 0, 8))); ?></code>
                    <?php endif; ?>
                </div>
                <?php if ($svg !== ''): ?>
                    <div><?php echo $svg; /* built only from escaped labels and numbers */ ?></div>
                <?php else: ?>
                    <p class="u-muted u-fs-13">No log lines in the last 24 hours yet. Check that phones send syslog to UDP 5514 and that the collector service is running.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="u-muted u-fs-13">The chart could not be read now: <?php echo $h($chart['error'] ?? 'no answer'); ?></p>
            <?php endif; ?>
        </div>

        <div class="card u-p-16 u-mb-16">
            <div class="u-fw-600 u-fs-13 u-mb-8"><i class="fas fa-triangle-exclamation"></i> Newest warning or error lines (last 60 minutes)</div>
            <?php if ($lines !== null && !empty($lines['ok'])): ?>
                <?php if ($lines['lines'] === []): ?>
                    <p class="u-muted u-fs-13 u-m-0">No warning or error lines in the last 60 minutes.</p>
                <?php else: ?>
                    <table class="data-table">
                        <thead><tr><th>Time</th><th>Source</th><th>Line</th></tr></thead>
                        <tbody>
                        <?php foreach ($lines['lines'] as $l): ?>
                            <tr>
                                <td><?php echo $h($l['clock']); ?></td>
                                <td><?php echo $h(trim($l['source'] . ' ' . $l['host'])); ?></td>
                                <td><?php echo $h($l['line']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php else: ?>
                <p class="u-muted u-fs-13">The newest lines could not be read now: <?php echo $h($lines['error'] ?? 'no answer'); ?></p>
            <?php endif; ?>
            <p class="u-muted u-fs-12 u-mt-8">
                Ask the AI engineer in plain words about these logs, for example "any phone errors today?" or "why did the front desk phone fail to register?".
                <a href="/apps/ai-engineer">Open the AI engineer chat</a>.
            </p>
        </div>
    <?php endif; ?>
</section>
