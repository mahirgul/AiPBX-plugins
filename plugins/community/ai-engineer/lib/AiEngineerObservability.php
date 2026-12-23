<?php
declare(strict_types=1);

/**
 * How much of the phone system the engineer can actually see.
 *
 * The model does not get better when a collector is installed; the evidence
 * does. This turns what the plugin can read into one number the administrator
 * can act on and one context block the model reads before it answers:
 *
 *   health          25  core health checks have run and report a state
 *   call quality    20  local call-quality (RTCP) data is captured and recent
 *   onboarding      20  a business brief is written
 *   systems map     15  the systems map has real sections
 *   notes           10  the engineers' own notes are written
 *   reference docs  10  the local Asterisk documentation cache is loaded
 *
 * Detection is passive: settings, the last stored health results, one bounded
 * query, and the plugin's own key-value store. No port scan, no login, no
 * shell command, and never a call to a collector's API. The score is not a
 * grade of the model. It says how much of the answer can be evidence instead
 * of theory, and the prompt block tells the engineer what it cannot see.
 */

require_once __DIR__ . '/AiEngineer.php';
require_once __DIR__ . '/AiEngineerKnowledge.php';
require_once __DIR__ . '/AiEngineerAsteriskDocs.php';
require_once __DIR__ . '/AiEngineerReadiness.php';

final class AiEngineerObservability
{
    public const HEALTH_MAX = 25;
    public const QUALITY_MAX = 20;
    public const BRIEF_MAX = 20;
    public const SYSTEMS_MAX = 15;
    public const NOTES_MAX = 10;
    public const DOCS_MAX = 10;

    /** @return array{score: int, temperature: string, parts: list<array<string, mixed>>, missing: list<string>, next: list<array<string, mixed>>} */
    public static function report(): array
    {
        $signals = [
            'health' => self::healthSignal(),
            'quality' => self::qualitySignal(),
            'brief' => self::docSignal('brief', true),
            'systems' => self::docSignal('systems', false),
            'notes' => self::docSignal('agents', false),
            'docs' => self::docsSignal(),
        ];
        $defs = [
            'health' => [self::HEALTH_MAX, 'Health checks', 'fa-heart-pulse'],
            'quality' => [self::QUALITY_MAX, 'Call quality data', 'fa-wave-square'],
            'brief' => [self::BRIEF_MAX, 'Business brief', 'fa-file-lines'],
            'systems' => [self::SYSTEMS_MAX, 'Systems map', 'fa-diagram-project'],
            'notes' => [self::NOTES_MAX, 'Engineer notes', 'fa-book'],
            'docs' => [self::DOCS_MAX, 'Asterisk reference docs', 'fa-book-open'],
        ];
        $factor = ['on' => 1.0, 'limited' => 0.6, 'down' => 0.2, 'off' => 0.0];

        $parts = [];
        $missing = [];
        $next = [];
        $score = 0;
        foreach ($defs as $key => [$max, $label, $icon]) {
            $sig = $signals[$key];
            $points = (int) round($max * ($factor[$sig['state']] ?? 0.0));
            $score += $points;
            $parts[] = [
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'points' => $points,
                'max' => $max,
                'state' => $sig['state'],
                'detail' => $sig['detail'],
                'note' => $sig['note'],
            ];
            if ($sig['state'] === 'off') {
                $missing[] = $label;
            }
            if ($points < $max) {
                $next[] = ['key' => $key, 'label' => $label, 'gain' => $max - $points, 'action' => $sig['next'], 'state' => $sig['state']];
            }
        }
        $score = max(0, min(100, $score));

        return [
            'score' => $score,
            'temperature' => AiEngineerReadiness::temperature($score),
            'parts' => $parts,
            'missing' => $missing,
            'next' => $next,
        ];
    }

    /**
     * What the engineer reads about its own sight. Always non-empty: saying
     * "I have no call quality data" is a better answer than inventing a
     * SIP ladder the model cannot see.
     */
    public static function promptContext(): string
    {
        $r = self::report();
        $lines = ['Observability coverage on this PBX: ' . $r['score'] . '/100 (' . $r['temperature'] . ').'];
        $notes = [];
        foreach ($r['parts'] as $part) {
            if ($part['state'] !== 'off' && trim((string) $part['note']) !== '') {
                $notes[] = '  - ' . $part['note'];
            }
        }
        if ($notes === []) {
            $lines[] = '- Nothing is monitored or documented yet: no health results, no call quality data, no handover '
                . 'documents and no reference docs. Do not describe packet loss, jitter or audio you cannot see. '
                . 'Ask for the exact symptom and the call or number involved, and name the one place the administrator '
                . 'should check.';
            return implode("\n", $lines);
        }
        $lines[] = 'What you can actually read, and its limits:';
        foreach ($notes as $note) {
            $lines[] = $note;
        }
        if ($r['missing'] !== []) {
            $lines[] = '- Not available: ' . implode(', ', $r['missing']) . '. Do not pretend to have read it. '
                . 'If one of them would settle the question, name it and the one step that enables it instead of guessing.';
        }
        $lines[] = '- Never claim to have opened a collector UI, run a packet capture, listened to audio or restarted a '
            . 'service. You only know what this prompt and the tools give you.';
        return implode("\n", $lines);
    }

    /**
     * A compact snapshot of the latest core health results and call quality,
     * injected into every answer so the engineer can diagnose instead of ask
     * the user to copy results by hand.
     */
    public static function liveContext(): string
    {
        $out = [];

        $checks = self::healthChecks();
        if ($checks !== []) {
            $by = ['ok' => [], 'warn' => [], 'fail' => [], 'unknown' => []];
            $checked = 0;
            foreach ($checks as $key => $c) {
                $status = strtolower((string) ($c['status'] ?? 'unknown'));
                if (!empty($c['checked_at'])) {
                    $checked++;
                }
                $bucket = isset($by[$status]) ? $status : 'unknown';
                $msg = trim((string) ($c['message'] ?? ''));
                $at = !empty($c['checked_at']) ? ' at ' . (string) $c['checked_at'] : '';
                $by[$bucket][] = (string) $key . ': ' . $status . $at . ($msg !== '' ? ' - ' . mb_substr($msg, 0, 180) : '');
            }
            if ($checked > 0 || $by['fail'] !== [] || $by['warn'] !== []) {
                $lines = ['Latest health check results (from the core health monitor):'];
                foreach (['fail', 'warn'] as $bucket) {
                    foreach (array_slice($by[$bucket], 0, 10) as $line) {
                        $lines[] = '  - ' . $line;
                    }
                }
                if ($by['fail'] === [] && $by['warn'] === []) {
                    $lines[] = '  - no failing or warning checks; ' . count($by['ok']) . ' check(s) report ok';
                } else {
                    $lines[] = '  - ' . count($by['ok']) . ' check(s) report ok';
                }
                $out[] = implode("\n", $lines);
            }
        }

        $quality = self::quality();
        if ($quality !== null) {
            $capture = !empty($quality['capture']);
            $last = $quality['last_rtcp'] ?? null;
            $line = 'Call quality capture: ' . ($capture ? 'on' : 'off')
                . ($last ? '; last RTCP report at ' . (string) $last : '; no RTCP report stored yet') . '.';
            $summary = $quality['summary'] ?? [];
            if (is_array($summary) && $summary !== []) {
                $poor = 0;
                $legs = 0;
                foreach ($summary as $row) {
                    $poor += (int) ($row['poor'] ?? 0);
                    $legs += (int) ($row['legs'] ?? 0);
                }
                $line .= ' Last 24 hours: ' . $legs . ' leg(s), ' . $poor . ' poor.';
            }
            $out[] = $line . ' You cannot open the collector or see RTP packets; use the numbers above and say what you cannot see.';
        }

        return $out === [] ? '' : implode("\n", $out);
    }

    // ------------------------------------------------------------- detection

    /** @return array{state: string, detail: string, note: string, next: string} */
    private static function healthSignal(): array
    {
        $checks = self::healthChecks();
        if ($checks === []) {
            return self::signal('off', 'No health check results stored yet.', '',
                'Run the health checks on the Health page, or wait for the next cron run.');
        }
        $checked = 0;
        $fail = 0;
        $warn = 0;
        $ok = 0;
        foreach ($checks as $c) {
            $status = strtolower((string) ($c['status'] ?? 'unknown'));
            if (!empty($c['checked_at'])) {
                $checked++;
            }
            if ($status === 'fail') {
                $fail++;
            } elseif ($status === 'warn') {
                $warn++;
            } elseif ($status === 'ok') {
                $ok++;
            }
        }
        if ($checked === 0) {
            return self::signal('off', 'No health check has run yet.', '', 'Run the health checks on the Health page.');
        }
        if ($fail > 0 || $warn > 0) {
            return self::signal('limited',
                sprintf('%d check(s) ok, %d warning, %d failing in the latest results.', $ok, $warn, $fail),
                'Core health results are readable: ' . $ok . ' ok, ' . $warn . ' warning, ' . $fail . ' failing. '
                    . 'The latest results are in your context; cite the check name and its message.',
                'Open the Health page and clear the failing or warning checks.');
        }
        return self::signal('on',
            sprintf('%d health check(s) report ok.', $ok),
            'Core health results are readable and all ' . $ok . ' checked item(s) report ok.',
            '');
    }

    /** @return array{state: string, detail: string, note: string, next: string} */
    private static function qualitySignal(): array
    {
        $q = self::quality();
        if ($q === null) {
            return self::signal('off', 'Call quality data is not readable.', '',
                'Check that the server database is reachable.');
        }
        $capture = !empty($q['capture']);
        $last = $q['last_rtcp'] ?? null;
        $recent = false;
        if (is_string($last) && $last !== '') {
            $ts = strtotime($last);
            $recent = $ts !== false && $ts >= time() - 86400;
        }
        if (!$capture) {
            return self::signal('off', 'Signaling capture is off.', '',
                'Turn on signaling capture so RTCP call quality reports are stored.');
        }
        if (!$recent) {
            return self::signal('limited', 'Capture is on, but no RTCP report arrived in the last 24 hours.',
                'Call quality capture is on, but no RTCP report arrived in the last 24 hours; you have no '
                    . 'packet-loss evidence for recent calls.',
                'Check that signaling capture is running and that calls carry RTCP.');
        }
        return self::signal('on', 'RTCP call quality reports are arriving (last: ' . (string) $last . ').',
            'Local call quality is measurable: RTCP reports arrived within the last 24 hours. Use the quality '
                . 'numbers in your context for loss or jitter; you still cannot see individual packets.',
            '');
    }

    /** @return array{state: string, detail: string, note: string, next: string} */
    private static function docSignal(string $doc, bool $isBrief): array
    {
        $st = AiEngineerKnowledge::status($doc);
        if (!$st['exists']) {
            return self::signal('off', 'missing', '',
                $isBrief
                    ? 'Type "onboard me" in the chat to answer six questions and write it, or upload a file on the AI Engineer page.'
                    : 'Upload a systems map on the AI Engineer page (template provided).');
        }
        if ($isBrief) {
            if ($st['chars'] >= 400) {
                return self::signal('on', sprintf('%s characters', number_format($st['chars'])),
                    'The onboarding brief is written and in your context.', '');
            }
            return self::signal('limited', sprintf('short (%s characters)', number_format($st['chars'])),
                'The onboarding brief exists but is short; it may not cover the business yet.',
                'Finish the onboarding conversation or extend the brief.');
        }
        if ($doc === 'systems') {
            if ($st['sections'] >= 3) {
                return self::signal('on', sprintf('%d template sections covered', $st['sections']),
                    'The systems map is written and in your context.', '');
            }
            if ($st['chars'] >= 300) {
                return self::signal('limited', sprintf('%d template section(s) covered', max(1, $st['sections'])),
                    'The systems map exists but covers only part of the template.',
                    'Add the missing sections from the template.');
            }
            return self::signal('limited', 'short', 'The systems map is short; it may not describe the environment.',
                'Fill in the systems map from the template.');
        }
        return self::signal('on', sprintf('%s characters', number_format($st['chars'])),
            'The engineers\' own notes (AGENTS.md) exist and are in your context.', '');
    }

    /** @return array{state: string, detail: string, note: string, next: string} */
    private static function docsSignal(): array
    {
        $st = AiEngineerAsteriskDocs::status();
        if (!$st['ready']) {
            return self::signal('off', 'no local reference docs', '',
                'Fetch the official Asterisk docs on the AI Engineer page (one click, needs internet once).');
        }
        $half = (int) ceil($st['catalog'] / 2);
        if ($st['pages'] >= $half) {
            return self::signal('on', sprintf('%d of %d pages cached', $st['pages'], $st['catalog']),
                'Official Asterisk reference docs are cached locally (' . $st['pages'] . ' of ' . $st['catalog']
                    . ' pages); relevant excerpts are added to your context per question.',
                '');
        }
        return self::signal('limited', sprintf('%d of %d pages cached', $st['pages'], $st['catalog']),
            'Only part of the Asterisk reference docs is cached.',
            'Refresh the reference docs on the AI Engineer page.');
    }

    // --------------------------------------------------------------- sources

    /** @return array<string, array<string, mixed>> */
    private static function healthChecks(): array
    {
        try {
            if (!class_exists('HealthService', false)) {
                $path = AiEngineer::coreSrc('services/HealthService.php');
                if (is_file($path)) {
                    require_once $path;
                }
            }
            if (class_exists('HealthService', false)) {
                $checks = HealthService::checks();
                return is_array($checks) ? $checks : [];
            }
        } catch (Throwable $e) {
        }
        return [];
    }

    /** @return array<string, mixed>|null */
    private static function quality(): ?array
    {
        try {
            if (!class_exists('CallQualityService', false)) {
                $path = AiEngineer::coreSrc('services/CallQualityService.php');
                if (is_file($path)) {
                    require_once $path;
                }
            }
            if (!class_exists('CallQualityService', false)) {
                return null;
            }
            $status = CallQualityService::status();
            $summary = [];
            try {
                $summary = CallQualityService::summary(24);
            } catch (Throwable $e) {
            }
            return [
                'capture' => !empty($status['capture']),
                'last_rtcp' => $status['last_rtcp'] ?? null,
                'summary' => is_array($summary) ? $summary : [],
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return array{state: string, detail: string, note: string, next: string} */
    private static function signal(string $state, string $detail, string $note, string $next): array
    {
        return ['state' => $state, 'detail' => $detail, 'note' => $note, 'next' => $next];
    }
}
