<?php
declare(strict_types=1);

require_once __DIR__ . '/OperatorPanel.php';

/**
 * Hang up, transfer and listen from the panel.
 *
 * The browser sends only an extension, the id of the call it showed and, for a transfer, a
 * number. Channel names are found here, from a fresh `core show channels concise`, with the
 * same call picker the tiles use, so the action hits the call the operator saw.
 *
 * Asterisk is reached through the core's own AMI helpers (web/src/services/AgentCallControl.php),
 * the ones the call-center agent page uses: sendAMICommand(), findCallerChannelForAgent() and
 * redirectAgentCaller(), which runs a transfer under the operator's outbound routes and
 * permission group.
 *
 * Every value that goes into an AMI line is digits or a channel name checked against a
 * whitelist: AMI lines end at CR/LF, so nothing else may reach them.
 *
 * The pure parts (roles, input checks, command strings, call lookup) are public and tested
 * in tests/actions.php without Asterisk.
 */
final class OperatorPanelActions
{
    /** ChanSpy options per listen mode. q: no beep for the spied channel; w: whisper; B: barge; E: stop when the call ends. */
    public const LISTEN = ['spy' => 'qE', 'whisper' => 'qwE', 'barge' => 'qBE'];

    private const ROLE_SETTING = ['control' => 'control_roles', 'listen' => 'listen_roles'];

    // ------------------------------------------------------------------ who may do what

    /** 'control' for hangup and transfer, 'listen' for the three ChanSpy modes, null for anything else. */
    public static function kindOf(string $action): ?string
    {
        if ($action === 'hangup' || $action === 'transfer') {
            return 'control';
        }
        return isset(self::LISTEN[$action]) ? 'listen' : null;
    }

    /** Roles the setting allows for $kind. read_only_admin never acts, whatever the setting says. */
    public static function rolesFor(array $settings, string $kind): array
    {
        $key = self::ROLE_SETTING[$kind] ?? null;
        if ($key === null) {
            return [];
        }
        $raw = (string) ($settings[$key] ?? 'admin,cc_manager');
        $roles = array_map('trim', explode(',', $raw));
        return array_values(array_filter($roles, static fn($r) => $r !== '' && $r !== 'read_only_admin'));
    }

    public static function may(array $user, array $settings, string $kind): bool
    {
        if (!OperatorPanel::userMayView($user, $settings)) {
            return false;
        }
        $roles = OperatorPanel::rolesOf($user);
        // A user holding read_only_admin never executes live call control unless also full admin.
        if (in_array('read_only_admin', $roles, true) && !in_array('admin', $roles, true)) {
            return false;
        }
        if (array_intersect($roles, self::rolesFor($settings, $kind)) === []) {
            return false;
        }
        if (!in_array('admin', $roles, true) && function_exists('hasNonReadOnlyModulePermission')) {
            if (!hasNonReadOnlyModulePermission('queue_monitor', 'access') && !in_array('cc_manager', $roles, true)) {
                // Non-admin custom roles must hold write-capable permission when core RBAC is active.
                return hasNonReadOnlyModulePermission('extensions', 'access');
            }
            if (in_array('cc_manager', $roles, true) && !hasNonReadOnlyModulePermission('queue_monitor', 'access')) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ input

    public static function cleanExt($v): ?string
    {
        $v = trim((string) $v);
        return preg_match('/^[0-9]{1,10}$/D', $v) ? $v : null;
    }

    /** A transfer target: digits with an optional leading +, spaces and dashes ignored. */
    public static function cleanTarget($v): ?string
    {
        $v = preg_replace('/[\s\-().]/', '', (string) $v);
        return preg_match('/^\+?[0-9]{1,32}$/D', $v) ? $v : null;
    }

    /** The uniqueid the tile carried: compared, never sent to Asterisk. */
    public static function cleanCallId($v): ?string
    {
        $v = (string) $v;
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $v) ? $v : null;
    }

    /** The extension's call whose device-leg uniqueid is $id, from callsByExtension(). */
    public static function findCall(array $calls, string $ext, string $id): ?array
    {
        foreach ($calls[$ext] ?? [] as $call) {
            if (($call['id'] ?? '') === $id && preg_match(OperatorPanel::DEVICE_RE, (string) ($call['leg'] ?? ''), $m) && $m[1] === $ext) {
                return $call;
            }
        }
        return null;
    }

    /** A channel name safe to put on an AMI line (PJSIP/…, Local/…@ctx-…;1). */
    public static function safeChannel(string $chan): bool
    {
        return preg_match('#^[A-Za-z0-9/_.@;:+-]{3,128}$#D', $chan) === 1;
    }

    // ------------------------------------------------------------------ AMI commands

    public static function hangupCommand(string $leg): ?string
    {
        if (!preg_match(OperatorPanel::DEVICE_RE, $leg)) {
            return null;
        }
        return "Action: Hangup\r\nChannel: {$leg}\r\nCause: 16\r\n\r\n";
    }

    /**
     * Rings the operator's own phones; when they answer, ChanSpy on the spied device leg.
     * Same shape as the core's spy_call (call-center supervisor): Local channel in
     * from-internal-pbx-ortak, no Priority (with Application, a Priority made Asterisk look for
     * an extension that does not exist).
     */
    public static function spyCommand(string $operatorExt, string $leg, string $mode): ?string
    {
        $flags = self::LISTEN[$mode] ?? null;
        if ($flags === null || self::cleanExt($operatorExt) === null || !preg_match(OperatorPanel::DEVICE_RE, $leg, $m)) {
            return null;
        }
        // ChanSpy matches by prefix: the full leg name follows exactly this call.
        return "Action: Originate\r\n"
            . "Channel: Local/{$operatorExt}@from-internal-pbx-ortak/n\r\n"
            . "Application: ChanSpy\r\n"
            . "Data: {$leg},{$flags}\r\n"
            . "CallerID: SPY: {$m[1]} <*90>\r\n"
            . "Async: true\r\n\r\n";
    }

    // ------------------------------------------------------------------ run

    /**
     * Runs one action. Returns ['ok' => true] or ['ok' => false, 'error' => <code>]; the page
     * turns the code into words.
     */
    public static function run(string $action, array $post, array $user, array $settings): array
    {
        $kind = self::kindOf($action);
        if ($kind === null) {
            return ['ok' => false, 'error' => 'unknown'];
        }
        if (!self::may($user, $settings, $kind)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $ext = self::cleanExt($post['ext'] ?? '');
        $id = self::cleanCallId($post['call_id'] ?? '');
        if ($ext === null || $id === null) {
            return ['ok' => false, 'error' => 'bad_request'];
        }
        $target = null;
        $operator = null;
        if ($action === 'transfer') {
            $target = self::cleanTarget($post['to'] ?? '');
            if ($target === null) {
                return ['ok' => false, 'error' => 'bad_target'];
            }
            if ($target === $ext) {
                return ['ok' => false, 'error' => 'same_target'];
            }
        } elseif ($kind === 'listen') {
            $operator = self::cleanExt($user['extension'] ?? '');
            if ($operator === null) {
                return ['ok' => false, 'error' => 'no_own_ext'];
            }
            if ($operator === $ext) {
                return ['ok' => false, 'error' => 'self'];
            }
        }
        if (!self::loadCore()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $allowedExts = OperatorPanel::scopedExtensionsFor($user);
        if ($allowedExts !== null && !isset($allowedExts[$ext])) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $lines = OperatorPanel::freshChannels();
        if ($lines === null) {
            return ['ok' => false, 'error' => 'no_asterisk'];
        }
        $call = self::findCall(OperatorPanel::callsByExtension(OperatorPanel::parseChannels($lines)), $ext, $id);
        if ($call === null) {
            return ['ok' => false, 'error' => 'gone'];
        }
        $leg = (string) $call['leg'];
        $talking = $call['state'] === 'talking' && $call['where'] === '';

        if ($action === 'hangup') {
            $ok = self::ami(self::hangupCommand($leg));
            $label = "Operator Panel: hung up the call of {$ext}";
        } elseif ($action === 'transfer') {
            if (!$talking) {
                return ['ok' => false, 'error' => 'not_talking'];
            }
            // The far end (across the Local pair of a queue call); null on a three-way bridge.
            $far = findCallerChannelForAgent($ext, $lines, $leg);
            if (!is_string($far) || !self::safeChannel($far)) {
                return ['ok' => false, 'error' => 'no_peer'];
            }
            $ok = redirectAgentCaller($far, $target, $user, getDB());
            $label = "Operator Panel: transferred the call of {$ext} to {$target}";
        } else {
            if ($call['state'] !== 'talking' || in_array((string) ($call['where'] ?? ''), ['voicemail', 'spy'], true)) {
                return ['ok' => false, 'error' => 'not_talking'];
            }
            $ok = self::ami(self::spyCommand($operator, $leg, $action));
            $label = "Operator Panel: {$action} on the call of {$ext} from {$operator}";
        }
        if (!$ok) {
            return ['ok' => false, 'error' => 'refused'];
        }
        OperatorPanel::invalidate();
        if (function_exists('writeAuditLog')) {
            writeAuditLog('plugins', 'operator-panel', $ext, $label, 'update', $user['id'] ?? null);
        }
        return ['ok' => true];
    }

    /** True when Asterisk answered Success. */
    private static function ami(?string $cmd): bool
    {
        if ($cmd === null) {
            return false;
        }
        $res = sendAMICommand($cmd);
        return is_string($res) && str_contains($res, 'Response: Success');
    }

    /**
     * The core's AMI helpers are plain functions (no class for the autoloader). Load them from
     * the core's services folder, found from a core class, and fail closed when it moved.
     */
    private static function loadCore(): bool
    {
        $need = ['sendAMICommand', 'findCallerChannelForAgent', 'redirectAgentCaller'];
        $have = static fn(): bool => count(array_filter($need, 'function_exists')) === count($need);
        if ($have()) {
            return true;
        }
        if (!class_exists('CcAsteriskSnapshot') || !defined('AMI_HOST')) {
            return false;
        }
        $file = dirname((string) (new ReflectionClass('CcAsteriskSnapshot'))->getFileName()) . '/AgentCallControl.php';
        if (!is_file($file)) {
            return false;
        }
        require_once $file;
        return $have();
    }
}
