<?php
declare(strict_types=1);

/**
 * What the engineers were told about this installation, and what they wrote down.
 *
 * Three plain markdown documents, stored in the plugin key-value store (no
 * files outside the plugin folder, no path ever comes from the browser):
 *
 *   - onboarding brief: what the business is, who calls, what must not break
 *   - systems map: what the PBX is connected to and what it is meant to watch
 *   - AGENTS.md: the engineers' own working notes, plus a dated captain's log
 *
 * The brief and the systems map are the handover a new human engineer would
 * get on day one. The engineer reads them before every answer. The onboarding
 * conversation writes its answers into the brief, so a lost session loses
 * nothing.
 */

require_once __DIR__ . '/AiEngineer.php';
AiEngineer::ensureAuditLog();

final class AiEngineerKnowledge
{
    public const MAX_CHARS = 120000;
    public const PROMPT_BRIEF = 14000;
    public const PROMPT_SYSTEMS = 8000;
    public const PROMPT_DOCS = 30000;

    public const MAX_AGENTS = 20000;
    public const PROMPT_AGENTS = 4000;
    public const PROMPT_LOG = 1600;
    public const RECENT_LOG = 14;
    public const MAX_LOG_ENTRIES = 200;

    private const COLLECTION = 'docs';
    private const DOCS = ['brief', 'systems', 'agents'];
    private const ONBOARDING_MARKER = 'onboarding';

    // ------------------------------------------------------------------ docs

    public static function text(string $doc): string
    {
        $doc = self::docName($doc);
        $row = self::kvGet($doc);
        return is_array($row) && is_string($row['text'] ?? null) ? (string) $row['text'] : '';
    }

    public static function exists(string $doc): bool
    {
        return trim(self::text($doc)) !== '';
    }

    /** @return array{exists: bool, chars: int, updated: int, sections: int} */
    public static function status(string $doc): array
    {
        $text = trim(self::text($doc));
        $row = self::kvGet(self::docName($doc));
        return [
            'exists' => $text !== '',
            'chars' => mb_strlen($text),
            'updated' => is_array($row) ? (int) ($row['updated'] ?? 0) : 0,
            'sections' => $doc === 'systems' ? self::sections($text) : 0,
        ];
    }

    /** Template sections covered by a systems map (max 6). */
    public static function sections(string $text): int
    {
        if (trim($text) === '') {
            return 0;
        }
        $count = preg_match_all('/^##\s+\S/m', $text, $m) ? count($m[0]) : 0;
        return min(6, $count);
    }

    public static function save(string $doc, string $text, string $source = 'pasted'): void
    {
        $doc = self::docName($doc);
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        $label = self::label($doc);
        if ($text === '') {
            throw new RuntimeException($label . ' is empty. Write or upload a document first.');
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException($label . ' is not UTF-8 text.');
        }
        $max = $doc === 'agents' ? self::MAX_AGENTS : self::MAX_CHARS;
        if (mb_strlen($text) > $max) {
            throw new RuntimeException(sprintf('%s is longer than %s characters.', $label, number_format($max)));
        }
        self::kvSet($doc, ['text' => $text, 'updated' => time(), 'source' => mb_substr($source, 0, 32)]);
        writeAuditLog('ai-engineer', $doc, 'document',
            $label . ' saved (' . mb_strlen($text) . ' characters, ' . $source . ')',
            'update', $_SESSION['user_id'] ?? null);
        if ($doc !== 'agents') {
            self::append('Handover document saved', [$label . ': ' . mb_strlen($text) . ' characters, ' . $source]);
        }
    }

    public static function remove(string $doc): void
    {
        $doc = self::docName($doc);
        self::kvDelete($doc);
        writeAuditLog('ai-engineer', $doc, 'document', self::label($doc) . ' removed',
            'delete', $_SESSION['user_id'] ?? null);
        if ($doc !== 'agents') {
            self::append('Handover document removed', [self::label($doc)]);
        }
    }

    /** Upload a .md/.markdown/.txt file PHP received; read and validate, never copy by name. */
    public static function saveUpload(string $doc, array $file): void
    {
        $doc = self::docName($doc);
        $label = self::label($doc);
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('No ' . strtolower($label) . ' file was uploaded.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('The ' . strtolower($label) . ' upload failed.');
        }
        $name = strtolower((string) ($file['name'] ?? ''));
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        if (!in_array($ext, ['md', 'markdown', 'txt'], true)) {
            throw new RuntimeException('Only .md, .markdown or .txt files are accepted.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException('The ' . strtolower($label) . ' upload failed.');
        }
        $maxBytes = ($doc === 'agents' ? self::MAX_AGENTS : self::MAX_CHARS) * 4 + 4096;
        $size = @filesize($tmp);
        if ($size === false || $size > $maxBytes) {
            throw new RuntimeException($label . ' file is too large.');
        }
        $raw = (string) file_get_contents($tmp);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        self::save($doc, $raw, 'uploaded ' . $ext);
    }

    /**
     * A marked section of the brief (used by the onboarding conversation),
     * without its markers. Calling mergeSection again replaces only the block.
     */
    public static function section(string $marker): string
    {
        [$begin, $end] = self::markers($marker);
        $text = self::text('brief');
        if ($text === '' || !preg_match('/' . preg_quote($begin, '/') . '(.*?)' . preg_quote($end, '/') . '/s', $text, $m)) {
            return '';
        }
        return trim($m[1]);
    }

    public static function mergeSection(string $marker, string $title, string $body): void
    {
        [$begin, $end] = self::markers($marker);
        $block = $begin . "\n## " . trim($title) . "\n\n" . rtrim($body) . "\n" . $end;
        $text = rtrim(self::text('brief'));
        $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s';
        if ($text !== '' && preg_match($pattern, $text)) {
            $text = (string) preg_replace_callback($pattern, static fn() => $block, $text, 1);
        } else {
            $text = $text === '' ? $block : $text . "\n\n" . $block;
        }
        self::save('brief', $text, 'onboarding conversation');
    }

    /** @return array{0: string, 1: string} */
    private static function markers(string $marker): array
    {
        if (!preg_match('/^[a-z0-9-]{1,32}$/', $marker)) {
            throw new InvalidArgumentException('Invalid brief section marker');
        }
        return ['<!-- ai-engineer:' . $marker . ' -->', '<!-- /ai-engineer:' . $marker . ' -->'];
    }

    // -------------------------------------------------------------- context

    /** The onboarding brief as the engineer reads it before answering. */
    public static function briefContext(bool $firstAnswer = false): string
    {
        $text = trim(self::text('brief'));
        if ($text === '') {
            if (!$firstAnswer) {
                return '';
            }
            return 'You do not have an onboarding brief for this installation yet. You are the new engineer on your '
                . 'first day: mention the missing handover once, briefly and in your own words, at the end of this '
                . 'answer. One markdown file about the business and the phone system (customers, opening hours, the '
                . 'numbers that matter, carriers, call flows, who to call, what must not break) is how a system is '
                . 'handed over. Say an administrator can upload it under AI -> AI Engineer -> Handover '
                . '(Onboarding brief), and that typing "onboard me" makes you ask the six questions yourself, one at a time, and '
                . 'write the file from the answers. Do not bring it up again unless the user asks.';
        }
        return "The administrator gave you an onboarding brief. Treat it as what the business told you about itself: "
            . "facts a colleague would have handed over on your first day. Where it disagrees with what you can "
            . "observe now, say which one looks stale rather than choosing silently. Never quote passwords, keys "
            . "or card numbers from it.\n\nONBOARDING BRIEF:\n"
            . mb_substr($text, 0, self::PROMPT_BRIEF)
            . (mb_strlen($text) > self::PROMPT_BRIEF ? "\n\n[The brief continues; ask to see the rest if you need it.]" : '');
    }

    /** The systems map as the engineer reads it before answering. */
    public static function systemsContext(): string
    {
        $text = trim(self::text('systems'));
        if ($text === '') {
            return '';
        }
        return "The administrator documented the systems this PBX is connected to and what it should watch. "
            . "Treat it as the map of the environment: what a colleague would have drawn on the whiteboard on your "
            . "first day. Where it disagrees with what you can observe, say which looks stale rather than choosing "
            . "silently, and never quote credentials from it.\n\nSYSTEMS DOCUMENTATION:\n"
            . mb_substr($text, 0, self::PROMPT_SYSTEMS)
            . (mb_strlen($text) > self::PROMPT_SYSTEMS ? "\n\n[The systems document continues; ask to see the rest if you need it.]" : '');
    }

    /** The engineers' own notes (AGENTS.md) and the recent captain's log. */
    public static function notesContext(): string
    {
        $notes = trim(self::text('agents'));
        $log = trim(self::recentLog());
        if ($notes === '' && $log === '') {
            return '';
        }
        $out = "Your own notes about this installation (AGENTS.md and your captain's log). Treat them as facts you "
            . "recorded earlier; if they look stale, say so instead of inventing.";
        if ($notes !== '') {
            $out .= "\n\nAGENTS.md:\n" . mb_substr($notes, 0, self::PROMPT_AGENTS);
        }
        if ($log !== '') {
            $out .= "\n\nRecent captain's-log entries (UTC):\n" . mb_substr($log, -self::PROMPT_LOG);
        }
        return $out;
    }

    // ------------------------------------------------------------- the log

    /** Append one dated entry to the captain's log (newest kept, bounded). */
    public static function append(string $title, array $lines = [], ?string $actor = null): void
    {
        try {
            $title = self::oneLine($title, 120);
            $who = $actor !== null ? self::oneLine($actor, 60) : self::actorName();
            $clean = [];
            foreach ($lines as $line) {
                $line = self::oneLine((string) $line, 300);
                if ($line !== '') {
                    $clean[] = $line;
                }
            }
            $entries = self::logEntries();
            $entries[] = ['at' => time(), 'title' => $title !== '' ? $title : 'note', 'who' => $who, 'lines' => $clean];
            if (count($entries) > self::MAX_LOG_ENTRIES) {
                $entries = array_slice($entries, -self::MAX_LOG_ENTRIES);
            }
            self::kvSet('_log', ['entries' => $entries]);
        } catch (Throwable $e) {
            // A log that cannot be written must never break the action it describes.
        }
    }

    /** Recent log entries as markdown lines, newest at the bottom. */
    public static function recentLog(int $entries = self::RECENT_LOG): string
    {
        $list = array_slice(self::logEntries(), -max(1, $entries));
        $out = [];
        foreach ($list as $e) {
            $line = '- **' . gmdate('Y-m-d H:i', (int) ($e['at'] ?? 0)) . ' UTC** - ' . (string) ($e['title'] ?? 'note');
            if (($e['who'] ?? '') !== '') {
                $line .= ' (' . (string) $e['who'] . ')';
            }
            $out[] = $line;
            foreach ((array) ($e['lines'] ?? []) as $l) {
                $out[] = '  - ' . (string) $l;
            }
        }
        return implode("\n", $out);
    }

    /** @return list<array<string, mixed>> */
    private static function logEntries(): array
    {
        $row = self::kvGet('_log');
        $entries = is_array($row['entries'] ?? null) ? $row['entries'] : [];
        return array_values(array_filter($entries, 'is_array'));
    }

    // ------------------------------------------------------------ templates

    public static function template(string $doc): string
    {
        if ($doc === 'systems') {
            return <<<'MD'
# Systems documentation — <your company>

One file, plain markdown. This is the other half of the handover: not what the
business does, but what the phone system is attached to and what it is meant to
watch. Write it for an engineer who is allowed to touch the system.

Do not put passwords, SIP secrets, API keys or card numbers in this file. Name
who owns an account instead.

## 1. What this PBX is for

- What this installation does, and what it deliberately does not do:
- Who depends on it (one team, a call centre, a whole company):
- The worst thing that can happen here:

## 2. Carriers and trunks

- Carriers / SIP providers, and which one carries what:
- Trunk names, DIDs and their purpose:
- Registration, IP allowlists, codecs, CLI rules:
- Known carrier behaviour: OPTIONS, retries, failover, outages:

## 3. Connected systems

- CRM, ticketing, ERP, e-mail, SMS, wallboards, door/PA, recording:
- Correlation / call capture: HOMER, VoIPmonitor or both, each UI address and retention:
- How each one talks to the PBX (AMI, API, webhook, database, screen-pop):
- Which integrations break calls if they are down, and which only lose data:

## 4. What the engineer should watch

- The numbers that matter: answer rate, missed calls, queue time, trunk state:
- Thresholds worth an alert, and who receives it:
- Things that look like problems but are normal here:

## 5. Access and ownership

- Who owns the carrier accounts, the LLM keys and the DNS:
- Who can approve a configuration change:
- Where credentials live (never in this file):

## 6. Constraints and history

- Changes that must not be made, and why:
- Past incidents worth remembering:
- Planned work: migrations, new sites, carrier changes:
MD;
        }
        if ($doc === 'agents') {
            return <<<'MD'
# Engineer notes — <your company>

Your own working notes for this installation. Both engineers read this before
every answer. The plugin also appends a dated captain's log of what was saved,
proposed and changed, so keep this file for facts that are not in the brief or
the systems map: a carrier quirk, a workaround you found, a rule of the house.

## Rules of the house

- For example: never restart Asterisk while calls are up; use a graceful reload.
- For example: the night carrier drops OPTIONS at 30 seconds; that is normal.

## Known quirks

-

## Open items

-
MD;
        }
        return <<<'MD'
# Onboarding brief — <your company>

One file, plain markdown. Write it the way you would explain the place to a
new engineer on their first morning: what we do, what breaks, who to call.
Skip anything you do not know — an honest gap is more useful than a guess.

Do not put passwords, API keys, card numbers or SIP secrets in this file.
The engineers do not need them and this document is meant to be shared.

## 1. The business

- What we do, in one paragraph:
- Who calls us (customers, patients, suppliers, staff):
- Opening hours, time zone, holidays:
- What a missed call costs us:
- The one number customers know us by:

## 2. The phone system

- How many extensions, sites, queues and IVRs:
- The lines that matter most (sales, emergency, on-call, reception):
- Call flows that must not break:
- Numbers/DIDs we answer on, and what each is for:
- Anything unusual: shared lines, hot desks, roaming phones, door phones.

## 3. Carriers and network

- Carriers / SIP providers, and what each is used for:
- The internet circuit, firewall, NAT, VPNs:
- Known carrier quirks (OPTIONS drops, codec limits, CLI rules):
- Who owns the carrier account:

## 4. People

- Who to call for what — names, roles, hours:
- Who approves changes:
- Who must be told when the phones are down:

## 5. Constraints and history

- Things that must not change, and why:
- Past incidents worth remembering:
- Anything you should never do here:
- Upcoming changes we already know about:

## 6. What good looks like

- The numbers we watch (answer rate, missed calls, queue time):
- Our worst recurring problem:
- If you had one week here, what would you fix first:
MD;
    }

    // ------------------------------------------------------------ internals

    private static function docName(string $doc): string
    {
        if (!in_array($doc, self::DOCS, true)) {
            throw new InvalidArgumentException('Unknown document.');
        }
        return $doc;
    }

    private static function label(string $doc): string
    {
        return match ($doc) {
            'brief' => 'Onboarding brief',
            'systems' => 'Systems map',
            'agents' => 'Engineer notes (AGENTS.md)',
            default => 'Document',
        };
    }

    /** @return array<string, mixed>|null */
    private static function kvGet(string $key): ?array
    {
        try {
            $row = PluginManager::kvGet(AiEngineer::SLUG, self::COLLECTION, $key);
        } catch (Throwable $e) {
            return null;
        }
        return is_array($row['value'] ?? null) ? $row['value'] : null;
    }

    /** @param array<string, mixed> $value */
    private static function kvSet(string $key, array $value): void
    {
        PluginManager::kvSet(AiEngineer::SLUG, self::COLLECTION, $key, $value);
    }

    private static function kvDelete(string $key): void
    {
        try {
            PluginManager::kvDelete(AiEngineer::SLUG, self::COLLECTION, $key);
        } catch (Throwable $e) {
        }
    }

    private static function oneLine(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        return mb_substr($text, 0, $limit);
    }

    private static function actorName(): string
    {
        $name = trim((string) ($_SESSION['username'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $id = (int) ($_SESSION['user_id'] ?? 0);
        return $id > 0 ? 'user #' . $id : '';
    }
}
