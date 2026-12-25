<?php
declare(strict_types=1);

/**
 * Changes proposed by the engineers behind opencode: the audit trail, the
 * active-call guard, the Apply step and the undo step.
 *
 * A change is an ordinary AiEngineerActions plan (extension.create,
 * extension.delete, ivr.create, oncall.schedule). It is written to the plugin
 * store with the value before it ran. In `approval` mode an administrator
 * clicks Apply on the plugin page; in `automatic` mode the plugin applies it
 * at once, but the active-call guard still stands above the mode.
 *
 * The guard reads active calls from Asterisk before any Apply or Undo. While
 * calls are up, the change waits. No step here restarts Asterisk or ends a
 * call. Dropping calls needs the administrator to say so in clear words; that
 * consent is recorded in the change row.
 */

require_once __DIR__ . '/AiEngineer.php';
require_once __DIR__ . '/AiEngineerOpencode.php';
AiEngineer::ensureAuditLog();

final class AiEngineerChanges
{
    private const COLLECTION = 'changes';
    private const RECENT_LIMIT = 60;
    public const CONSENT_WORDS = 'Say "drop the calls now" only if you really want the calls ended.';

    /** For tests: replace the active-call reader. */
    public static $callProvider = null;

    // ------------------------------------------------------------------ guard

    /**
     * Count active calls right now. Returns null when Asterisk cannot be
     * asked (unknown, treated as "not safe to change").
     */
    public static function activeCalls(?callable $provider = null): ?int
    {
        $provider = $provider ?? self::$callProvider;
        if (is_callable($provider)) {
            $value = $provider();
            return is_int($value) ? max(0, $value) : null;
        }
        try {
            // Use the core AsteriskHelper rather than raw exec() so test locks,
            // error heuristics and CLI permissions are handled consistently.
            // An unreachable Asterisk or unparseable reply always returns null
            // (unknown, held safely), never 0.
            if (!class_exists('AsteriskHelper', false)) {
                $helperPath = AiEngineer::coreSrc('asterisk_helper.php');
                if (is_file($helperPath)) {
                    require_once $helperPath;
                }
            }
            if (!class_exists('AsteriskHelper', false)) {
                return null;
            }
            if (method_exists('AsteriskHelper', 'activeCallCount')) {
                $count = \AsteriskHelper::activeCallCount();
                return is_int($count) ? max(0, $count) : null;
            }
            if (method_exists('AsteriskHelper', 'execCLI')) {
                $res = \AsteriskHelper::execCLI('core show channels count');
                if (empty($res['success'])) {
                    return null;
                }
                if (preg_match('/^(\d+) active calls?$/m', (string) ($res['output'] ?? ''), $m)) {
                    return (int) $m[1];
                }
            }
            return null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @param array<mixed, mixed> $lines */
    public static function countChannelLines(array $lines): int
    {
        $n = 0;
        foreach ($lines as $line) {
            if (!is_string($line)) {
                continue;
            }
            $cols = explode('!', $line);
            if (count($cols) >= 14 && trim($cols[0]) !== '') {
                $n++;
            }
        }
        return $n;
    }

    /** True only when the administrator clearly said to drop or hang up calls right now. */
    public static function explicitDropConsent(string $request): bool
    {
        $q = trim($request);
        if ($q === '') {
            return false;
        }
        if (preg_match('/\b(?:don\'?t|do\s+not|never|without|unless|should\s+i|would\s+you|could\s+you)\b/i', $q)) {
            return false;
        }
        if (preg_match('/\bdrop\s+the\s+calls\s+now\b/i', $q)) {
            return true;
        }
        if (preg_match('/\bhang\s*up\s+call\s*\d+\b/i', $q)) {
            return true;
        }
        return false;
    }

    /**
     * Parse a plain-language change command: apply, discard or undo a named
     * change, or the last change. The caller passes the whole message to the
     * guard, so "drop the calls now" can be in the same message.
     *
     * @return array{op: string, id: string}|null
     */
    public static function parseCommand(string $request): ?array
    {
        $q = trim($request);
        if ($q === '' || str_contains($q, '?') || self::hasRefusal($q)) {
            return null;
        }
        $core = preg_replace(
            '/\b(?:drop|hang\s*up|disconnect|end)\s+(?:the\s+|all\s+|these\s+|those\s+|active\s+|current\s+|live\s+)*calls?\s+now\b/i',
            ' ',
            $q
        ) ?? $q;
        $core = (string) preg_replace('/\s+/', ' ', $core);
        $core = trim((string) preg_replace('/^(?:,|and|then|please)\b\s*/i', '', trim($core)));
        $core = trim((string) preg_replace('/[\s,]+(?:and|then)?\s*$/i', '', $core));
        $verbs = [
            'apply' => 'apply|approve',
            'discard' => 'discard|cancel|reject',
            'undo' => 'undo|revert|roll\s*back',
        ];
        foreach ($verbs as $op => $words) {
            if (preg_match('/^(?:please\s+)?(?:' . $words . ')\s+(?:the\s+)?(?:last|latest|recent)\s+change$/i', $core)) {
                return ['op' => $op, 'id' => ''];
            }
            if (preg_match('/^(?:please\s+)?(?:' . $words . ')\s+(?:the\s+)?change(?:\s+(?:number|no\.?))?\s*#?\s*([a-f0-9]{6,24})$/i', $core, $m)) {
                return ['op' => $op, 'id' => strtolower($m[1])];
            }
        }
        return null;
    }

    private static function hasRefusal(string $q): bool
    {
        return (bool) preg_match('/\b(?:don\'?t|do\s+not|never|should\s+i|would\s+you|could\s+you)\b/i', $q);
    }

    /** Newest change with a status, or null. */
    public static function latest(string $status): ?array
    {
        foreach (self::recent(self::RECENT_LIMIT) as $rec) {
            if (($rec['status'] ?? '') === $status) {
                return $rec;
            }
        }
        return null;
    }

    /**
     * Decide whether a change may be applied now.
     *
     * @return array{ok: bool, active: ?int, explicit: bool, note: string}
     */
    public static function guard(string $request, ?callable $provider = null): array
    {
        $explicit = self::explicitDropConsent($request);
        $active = self::activeCalls($provider);
        if ($active === null) {
            return [
                'ok' => false,
                'active' => null,
                'explicit' => $explicit,
                'note' => 'Could not read active calls, so the change waits. Apply it when Asterisk answers again.',
            ];
        }
        if ($active > 0 && !$explicit) {
            return [
                'ok' => false,
                'active' => $active,
                'explicit' => false,
                'note' => sprintf(
                    '%d call%s active now. The change waits until those calls end so no live call is dropped. %s',
                    $active,
                    $active === 1 ? ' is' : 's are',
                    self::CONSENT_WORDS
                ),
            ];
        }
        return [
            'ok' => true,
            'active' => $active,
            'explicit' => $explicit,
            'note' => $explicit && $active > 0
                ? sprintf('The administrator asked to drop calls; %d active call(s) recorded. No step here ends a call.', $active)
                : '',
        ];
    }

    // --------------------------------------------------------------- snapshot

    /**
     * The value before a change, as far as this plugin can read it. Never
     * throws: an unreadable value is recorded as null.
     *
     * @param array{action: string, arguments: array<string, mixed>} $plan
     * @return array<string, mixed>
     */
    public static function snapshot(array $plan): array
    {
        $action = (string) ($plan['action'] ?? '');
        $args = (array) ($plan['arguments'] ?? []);
        try {
            if ($action === 'extension.create' || $action === 'extension.delete') {
                $ext = (string) ($args['extension'] ?? '');
                $st = getDB()->prepare('SELECT id, username, full_name, extension, extension_type, is_active FROM sys_users WHERE extension = ? LIMIT 1');
                $st->execute([$ext]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return ['extension' => $ext, 'user' => is_array($row) ? $row : null];
            }
            if ($action === 'ivr.create') {
                $title = (string) ($args['title'] ?? '');
                $st = getDB()->prepare('SELECT id, title FROM pbx_ivrs WHERE title = ? LIMIT 1');
                $st->execute([$title]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return ['name' => $title, 'existing' => is_array($row) ? $row : null];
            }
            if ($action === 'oncall.schedule') {
                $title = (string) ($args['title'] ?? '');
                $st = getDB()->prepare('SELECT id, title FROM pbx_time_conditions WHERE title = ? LIMIT 1');
                $st->execute([$title]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return ['name' => $title, 'existing' => is_array($row) ? $row : null];
            }
        } catch (Throwable $e) {
        }
        return [];
    }

    // ---------------------------------------------------------------- propose

    /**
     * Store one proposed change with the old value. Nothing is applied here.
     *
     * @param array{action: string, arguments: array<string, mixed>, source?: string} $plan
     * @param array<string, mixed> $meta question, engineer, engineer_key, model, mode, job_id
     * @return array<string, mixed> the stored change
     */
    public static function propose(array $plan, array $meta): array
    {
        $id = substr(bin2hex(random_bytes(6)), 0, 12);
        $record = [
            'id' => $id,
            'created_at' => time(),
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            'engineer' => (string) ($meta['engineer'] ?? ''),
            'engineer_key' => (string) ($meta['engineer_key'] ?? ''),
            'model' => (string) ($meta['model'] ?? ''),
            'mode' => (string) ($meta['mode'] ?? 'approval'),
            'question' => trim((string) ($meta['question'] ?? '')),
            'job_id' => (string) ($meta['job_id'] ?? ''),
            'plan' => [
                'action' => (string) $plan['action'],
                'arguments' => (array) $plan['arguments'],
                'source' => (string) ($plan['source'] ?? 'opencode'),
            ],
            'before' => self::snapshot($plan),
            'after' => null,
            'status' => 'pending',
            'note' => '',
            'active_calls' => null,
            'explicit_calls_ok' => false,
            'result' => '',
            'safe_result' => '',
            'error' => '',
            'applied_at' => 0,
            'undone_at' => 0,
        ];
        self::put($record);
        self::audit($record, 'opencode.change', 'proposed');
        AiEngineerKnowledge::append('Change proposed', [
            self::describe($record),
            'Waiting for Apply on the plugin page. Nothing has changed yet.',
        ]);
        return $record;
    }

    /**
     * Apply one pending change through AiEngineerActions (the core services).
     * The active-call guard runs first. Consent must come from the current apply request,
     * never replayed from the original proposal prompt.
     *
     * @return array{success: bool, message?: string, error?: string, change?: array<string, mixed>}
     */
    public static function apply(string $id, ?callable $provider = null, ?string $request = null): array
    {
        if (!AiEngineerActions::isAdmin()) {
            return ['success' => false, 'error' => 'Administrator access is required.'];
        }
        return self::withChangeLock($id, static function () use ($id, $provider, $request): array {
            $rec = self::get($id);
            if ($rec === null) {
                return ['success' => false, 'error' => 'Change not found.'];
            }
            if (($rec['status'] ?? '') !== 'pending') {
                return ['success' => false, 'error' => 'This change is not waiting for Apply (status: ' . (string) ($rec['status'] ?? 'unknown') . ').'];
            }
            $g = self::guard((string) ($request ?? ''), $provider);
            $rec['active_calls'] = $g['active'];
            $rec['explicit_calls_ok'] = $g['explicit'];
            if (!$g['ok']) {
                $rec['note'] = $g['note'];
                self::put($rec);
                self::audit($rec, 'opencode.change', 'held');
                return ['success' => false, 'error' => $g['note'], 'pending' => true, 'change' => $rec];
            }

            $res = AiEngineerActions::execute((array) $rec['plan']);
            if (empty($res['success'])) {
                $rec['error'] = (string) ($res['error'] ?? 'The change failed.');
                $rec['note'] = '';
                self::put($rec);
                self::audit($rec, 'opencode.change', 'failed');
                return ['success' => false, 'error' => $rec['error'], 'change' => $rec];
            }
            $liveResult = (string) ($res['message'] ?? 'Change applied.');
            $safeResult = (string) ($res['safe_message'] ?? $liveResult);
            $rec['status'] = 'applied';
            $rec['applied_at'] = time();
            // Never persist one-time plaintext SIP passwords into sys_plugin_kv.
            $rec['result'] = $safeResult;
            $rec['safe_result'] = $safeResult;
            $after = [
                'action' => (string) $rec['plan']['action'],
                'summary' => mb_substr($rec['safe_result'], 0, 500),
                'active_calls' => $g['active'],
                'explicit_calls_ok' => $g['explicit'],
            ];
            if (isset($res['created']) && is_array($res['created'])) {
                $after['created'] = $res['created'];
            }
            $rec['after'] = $after;
            $rec['note'] = $g['note'];
            $rec['error'] = '';
            self::put($rec);
            self::audit($rec, 'opencode.change', 'applied');
            AiEngineerKnowledge::append('Change applied', [self::describe($rec), mb_substr($rec['safe_result'], 0, 300)]);
            return ['success' => true, 'message' => $liveResult, 'safe_message' => $safeResult, 'change' => $rec];
        });
    }

    public static function discard(string $id): array
    {
        if (!AiEngineerActions::isAdmin()) {
            return ['success' => false, 'error' => 'Administrator access is required.'];
        }
        return self::withChangeLock($id, static function () use ($id): array {
            $rec = self::get($id);
            if ($rec === null) {
                return ['success' => false, 'error' => 'Change not found.'];
            }
            if (($rec['status'] ?? '') !== 'pending') {
                return ['success' => false, 'error' => 'Only a pending change can be discarded.'];
            }
            $rec['status'] = 'discarded';
            self::put($rec);
            self::audit($rec, 'opencode.change', 'discarded');
            return ['success' => true, 'message' => 'Change discarded. Nothing was applied.'];
        });
    }

    /**
     * Undo one applied change through the same core services, with the same
     * active-call guard. Undo is best effort: a removed extension comes back
     * with a new SIP password because the old hash cannot be shown.
     */
    public static function undo(string $id, ?callable $provider = null, ?string $request = null): array
    {
        if (!AiEngineerActions::isAdmin()) {
            return ['success' => false, 'error' => 'Administrator access is required.'];
        }
        return self::withChangeLock($id, static function () use ($id, $provider, $request): array {
            $rec = self::get($id);
            if ($rec === null) {
                return ['success' => false, 'error' => 'Change not found.'];
            }
            if (($rec['status'] ?? '') !== 'applied') {
                return ['success' => false, 'error' => 'Only an applied change can be undone.'];
            }
            $g = self::guard((string) ($request ?? ''), $provider);
            $rec['active_calls'] = $g['active'];
            $rec['explicit_calls_ok'] = $g['explicit'];
            if (!$g['ok']) {
                $rec['note'] = $g['note'];
                self::put($rec);
                return ['success' => false, 'error' => $g['note'], 'change' => $rec];
            }
            $action = (string) ($rec['plan']['action'] ?? '');
            $args = (array) ($rec['plan']['arguments'] ?? []);
            $after = is_array($rec['after'] ?? null) ? $rec['after'] : [];
            try {
                $message = self::runUndo($action, $args, (array) ($rec['before'] ?? []), $after);
            } catch (Throwable $e) {
                $rec['error'] = $e->getMessage();
                self::put($rec);
                return ['success' => false, 'error' => 'Undo failed: ' . $e->getMessage(), 'change' => $rec];
            }
            $rec['status'] = 'undone';
            $rec['undone_at'] = time();
            $rec['note'] = trim(((string) ($rec['note'] ?? '')) . ' Undo: ' . $message);
            self::put($rec);
            self::audit($rec, 'opencode.change', 'undone');
            AiEngineerKnowledge::append('Change undone', [self::describe($rec), mb_substr($message, 0, 300)]);
            return ['success' => true, 'message' => $message, 'change' => $rec];
        });
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    private static function runUndo(string $action, array $args, array $before, array $after = []): string
    {
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        if ($csrf === '' || !function_exists('verifyCSRFToken') || !verifyCSRFToken($csrf)) {
            throw new RuntimeException('The session security token is missing. Reload the page and try again.');
        }
        if ($action === 'extension.create' || $action === 'extension.delete') {
            $ext = (string) ($args['extension'] ?? '');
            if ($action === 'extension.create') {
                $plan = AiEngineerActions::build('extension.delete', ['extension' => $ext], 'undo');
                if ($plan === null) {
                    throw new RuntimeException('There is no extension ' . $ext . ' to remove.');
                }
                $res = AiEngineerActions::execute($plan);
                if (empty($res['success'])) {
                    throw new RuntimeException((string) ($res['error'] ?? 'The undo failed.'));
                }
                return 'Extension ' . $ext . ' removed again. Changes wait for Apply.';
            }
            $name = trim((string) ($before['user']['full_name'] ?? ''));
            $plan = AiEngineerActions::build('extension.create', [
                'extension' => $ext,
                'name' => $name !== '' ? $name : ('Extension ' . $ext),
            ], 'undo');
            if ($plan === null) {
                throw new RuntimeException('The old extension number is not valid.');
            }
            $res = AiEngineerActions::execute($plan);
            if (empty($res['success'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'The undo failed.'));
            }
            return 'Extension ' . $ext . ' recreated with a new SIP password. Changes wait for Apply.';
        }
        if ($action === 'ivr.create') {
            if (!class_exists('IVRService', false)) {
                require_once AiEngineer::coreSrc('services/IVRService.php');
            }
            $title = (string) ($args['title'] ?? '');
            $ivrId = (int) ($after['created']['ivr_id'] ?? 0);
            if ($ivrId <= 0) {
                $st = getDB()->prepare('SELECT id FROM pbx_ivrs WHERE title = ? ORDER BY id DESC LIMIT 1');
                $st->execute([$title]);
                $ivrId = (int) $st->fetchColumn();
            }
            if ($ivrId <= 0) {
                throw new RuntimeException('The IVR "' . $title . '" was not found.');
            }
            $res = \IVRService::deleteIVR($ivrId, $csrf);
            if (is_array($res) && empty($res['success'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'The IVR could not be removed.'));
            }
            return 'IVR "' . $title . '" removed. Changes wait for Apply.';
        }
        if ($action === 'oncall.schedule') {
            if (!class_exists('TimeConditionService', false)) {
                require_once AiEngineer::coreSrc('services/TimeConditionService.php');
            }
            $title = (string) ($args['title'] ?? '');
            $tcId = (int) ($after['created']['tc_id'] ?? 0);
            if ($tcId <= 0) {
                $st = getDB()->prepare('SELECT id FROM pbx_time_conditions WHERE title = ? ORDER BY id DESC LIMIT 1');
                $st->execute([$title]);
                $tcId = (int) $st->fetchColumn();
            }
            if ($tcId <= 0) {
                throw new RuntimeException('The on-call schedule "' . $title . '" was not found.');
            }
            $res = \TimeConditionService::deleteTimeCondition($tcId, $csrf);
            if (is_array($res) && empty($res['success'])) {
                throw new RuntimeException((string) ($res['error'] ?? 'The time condition could not be removed.'));
            }
            $tgId = (int) ($after['created']['tg_id'] ?? 0);
            if ($tgId <= 0) {
                $groupTitle = $title . ' hours';
                $st = getDB()->prepare('SELECT id FROM pbx_time_groups WHERE title = ? ORDER BY id DESC LIMIT 1');
                $st->execute([$groupTitle]);
                $tgId = (int) $st->fetchColumn();
            }
            if ($tgId > 0) {
                $res = \TimeConditionService::deleteTimeGroup($tgId, $csrf);
                if (is_array($res) && empty($res['success'])) {
                    throw new RuntimeException((string) ($res['error'] ?? 'The time group could not be removed.'));
                }
            }
            return 'On-call schedule "' . $title . '" removed. Changes wait for Apply.';
        }
        throw new RuntimeException('This change type has no undo step.');
    }

    // ------------------------------------------------------------------ lists

    /** @return list<array<string, mixed>> pending changes, newest first */
    public static function pending(): array
    {
        return array_values(array_filter(self::all(), static fn(array $r): bool => ($r['status'] ?? '') === 'pending'));
    }

    /** @return list<array<string, mixed>> newest changes (any status) */
    public static function recent(int $limit = 15): array
    {
        return array_slice(self::all(), 0, max(1, min(self::RECENT_LIMIT, $limit)));
    }

    /** @return array<string, mixed>|null */
    public static function get(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{6,24}$/', $id)) {
            return null;
        }
        try {
            $row = PluginManager::kvGet(AiEngineer::SLUG, self::COLLECTION, $id);
        } catch (Throwable $e) {
            return null;
        }
        return is_array($row['value'] ?? null) ? (array) $row['value'] : null;
    }

    public static function describe(array $record): string
    {
        $action = (string) ($record['plan']['action'] ?? 'change');
        $args = (array) ($record['plan']['arguments'] ?? []);
        return match ($action) {
            'extension.create' => 'Add extension ' . (string) ($args['extension'] ?? '?') . ' for ' . (string) ($args['name'] ?? '?'),
            'extension.delete' => 'Remove extension ' . (string) ($args['extension'] ?? '?'),
            'ivr.create' => 'Create IVR "' . (string) ($args['title'] ?? '?') . '"' . (!empty($args['number']) ? ' on number ' . (string) $args['number'] : ''),
            'oncall.schedule' => 'Create on-call schedule "' . (string) ($args['title'] ?? '?') . '"',
            default => $action,
        };
    }

    // -------------------------------------------------------------- internals

    /** @return list<array<string, mixed>> */
    private static function all(): array
    {
        try {
            $rows = PluginManager::kvList(AiEngineer::SLUG, self::COLLECTION, 100);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $value = $row['value'] ?? null;
            if (is_array($value)) {
                $out[] = $value;
            }
        }
        usort($out, static fn(array $a, array $b): int => (int) ($b['created_at'] ?? 0) <=> (int) ($a['created_at'] ?? 0));
        $out = array_slice($out, 0, self::RECENT_LIMIT);
        return array_values(array_filter($out, static fn(array $r): bool => isset($r['id'])));
    }

    /** @return array<string, mixed> */
    private static function withChangeLock(string $id, callable $fn): array
    {
        $lockName = 'aipbx_aie_chg_' . substr(preg_replace('/[^a-f0-9]/', '', strtolower($id)) ?: '0', 0, 24);
        $locked = false;
        $db = null;
        try {
            if (function_exists('getDB')) {
                $cand = getDB();
                if ($cand instanceof PDO) {
                    $db = $cand;
                    $st = $db->prepare('SELECT GET_LOCK(?, 5)');
                    $st->execute([$lockName]);
                    if ((int) $st->fetchColumn() !== 1) {
                        return ['success' => false, 'error' => 'Another change operation is in progress. Try again in a moment.'];
                    }
                    $locked = true;
                }
            }
        } catch (Throwable $e) {
            // Standalone unit tests may run without MariaDB GET_LOCK.
        }
        try {
            return (array) $fn();
        } finally {
            if ($locked && $db instanceof PDO) {
                try {
                    $db->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (Throwable $e) {
                }
            }
        }
    }

    private static function put(array $record): void
    {
        PluginManager::kvSet(AiEngineer::SLUG, self::COLLECTION, (string) $record['id'], $record);
    }

    private static function audit(array $record, string $entity, string $event): void
    {
        if (!function_exists('writeAuditLog')) {
            return;
        }
        $label = sprintf(
            'Engineer change #%s %s by %s: %s (mode %s, active calls %s)',
            (string) $record['id'],
            $event,
            (string) ($record['engineer'] ?? 'engineer'),
            self::describe($record),
            (string) ($record['mode'] ?? ''),
            $record['active_calls'] === null ? 'unknown' : (string) $record['active_calls']
        );
        writeAuditLog('ai-engineer', $entity, (string) $record['id'], mb_substr($label, 0, 255), $event === 'proposed' ? 'create' : 'update', $_SESSION['user_id'] ?? null);
    }
}
