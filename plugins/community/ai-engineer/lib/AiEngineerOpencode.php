<?php
declare(strict_types=1);

/**
 * Opencode behind Aster and Sage.
 *
 * Opencode is the harness (tool loop, file reads, one job per chat turn); the
 * engineers are the face and the guard rails. The plugin writes a small
 * workspace per job, runs `opencode run` headless on the server with the
 * engineer's own model (OpenAI, Grok, bigpickle, ...), and reads the answer
 * back. Opencode never edits PBX files and never changes the PBX by itself:
 * it can only propose one supported change as a JSON block, and the plugin
 * validates it, records the old value, and applies it through the core
 * services (see AiEngineerChanges).
 *
 * The toggle is off by default. `opencode_mode` is disabled, approval or
 * automatic. Opencode uses the server's own opencode installation and provider
 * sign-in (or OPENAI_API_KEY / XAI_API_KEY / OPENROUTER_API_KEY in the web
 * service environment); each engineer can use a different provider or the
 * same one.
 */

final class AiEngineerOpencode
{
    public const TIMEOUT = 90;
    public const MAX_JOBS = 40;
    public const MAX_PROMPT_CHARS = 24000;
    public const MAX_CONTEXT_CHARS = 14000;
    public const DEFAULT_MODEL = 'openai/gpt-5.4-mini';
    public const DEFAULT_RELIEF_MODEL = 'opencode/big-pickle';

    private const COLLECTION = 'jobs';

    /** For tests: replace the runner and the binary path. */
    public static $executor = null;
    public static ?string $binary = null;

    // ---------------------------------------------------------------- settings

    /** disabled | approval | automatic (anything else is disabled). */
    public static function mode(?array $settings = null): string
    {
        $raw = $settings ?? AiEngineer::settings();
        $mode = (string) ($raw['opencode_mode'] ?? 'disabled');
        return in_array($mode, ['disabled', 'approval', 'automatic'], true) ? $mode : 'disabled';
    }

    public static function enabled(?array $settings = null): bool
    {
        return self::mode($settings) !== 'disabled';
    }

    /** The opencode model for this engineer, e.g. openai/gpt-5.4-mini. */
    public static function modelFor(array $duty, ?array $settings = null): string
    {
        $s = $settings ?? AiEngineer::settings();
        $model = trim((string) (($duty['key'] ?? '') === 'relief'
            ? ($s['relief_opencode_model'] ?? self::DEFAULT_RELIEF_MODEL)
            : ($s['opencode_model'] ?? self::DEFAULT_MODEL)));
        return self::validModel($model) ? $model : self::DEFAULT_MODEL;
    }

    public static function validModel(string $model): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9._-]{0,31}\/[A-Za-z0-9][A-Za-z0-9._\/:-]{0,120}(#[A-Za-z0-9._-]{1,24})?$/', $model);
    }

    /** The opencode executable, or null when it is not installed. */
    public static function binary(): ?string
    {
        if (self::$binary !== null) {
            return self::$binary !== '' && is_executable(self::$binary) ? self::$binary : null;
        }
        $env = trim((string) (getenv('AIPBX_OPENCODE_BIN') ?: ''));
        if ($env !== '' && is_executable($env)) {
            return $env;
        }
        $path = (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        $dirs = array_merge(explode(PATH_SEPARATOR, $path), [
            '/usr/local/bin', '/usr/bin', '/opt/homebrew/bin', '/root/.opencode/bin',
        ]);
        foreach (array_unique($dirs) as $dir) {
            $candidate = rtrim($dir, '/') . '/opencode';
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    public static function available(): bool
    {
        return self::binary() !== null;
    }

    // -------------------------------------------------------------------- run

    /**
     * Run one opencode job for one chat turn.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param list<array{role: string, content: string}> $history
     * @return array{ok: bool, answer: string, plan: ?array<string, mixed>, reply: string,
     *               tools: list<string>, model: string, error: string, exit: int, duration_ms: int}
     */
    public static function run(array $duty, string $question, array $history = []): array
    {
        $model = self::modelFor($duty);
        $started = microtime(true);
        $fail = static fn(string $error, int $exit = -1): array => [
            'ok' => false, 'answer' => '', 'plan' => null, 'reply' => '', 'tools' => [],
            'model' => $model, 'error' => $error, 'exit' => $exit,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];

        $bin = self::binary();
        if ($bin === null) {
            return $fail('Opencode is not installed on this server. Install opencode and sign in a provider, or switch the opencode mode off.');
        }

        $workspace = self::makeWorkspace($duty, $question, $history);
        try {
            $prompt = self::promptFor($duty, $question, $history);
            $cmd = [
                $bin, 'run', '--standalone', '--format', 'json',
                '--model', $model, '--title', 'AI Engineer job', $prompt,
            ];
            $exec = is_callable(self::$executor) ? self::$executor : [self::class, 'exec'];
            $res = $exec($cmd, $workspace, self::TIMEOUT, self::childEnv($workspace));
            $exit = (int) ($res[0] ?? -1);
            $stdout = (string) ($res[1] ?? '');
            $stderr = (string) ($res[2] ?? '');
            if ($exit !== 0) {
                $why = trim($stderr) !== '' ? self::shortError($stderr) : 'exit code ' . $exit;
                return $fail('Opencode could not answer: ' . $why, $exit);
            }
            $parsed = self::parseOutput($stdout);
            $answer = trim($parsed['text']);
            if ($answer === '') {
                return $fail('Opencode returned an empty answer.', $exit);
            }
            $extracted = self::extractPlan($answer);
            return [
                'ok' => true,
                'answer' => $answer,
                'plan' => $extracted['plan'],
                'reply' => $extracted['text'],
                'tools' => $parsed['tools'],
                'model' => $model,
                'error' => '',
                'exit' => $exit,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        } finally {
            self::removeDir($workspace);
        }
    }

    /**
     * Build the small workspace for one job. It holds only generated text:
     * rules, the engineer's context, and the opencode config that denies shell
     * and file edits. It is removed when the job ends.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param list<array{role: string, content: string}> $history
     */
    public static function makeWorkspace(array $duty, string $question, array $history = []): string
    {
        $base = rtrim(sys_get_temp_dir(), '/\\') . '/ai-engineer-opencode';
        $engineer = preg_replace('/[^a-z0-9-]/', '', (string) ($duty['key'] ?? 'engineer')) ?: 'engineer';
        $dir = $base . '/' . $engineer . '-' . bin2hex(random_bytes(6));
        $ctx = $dir . '/context';
        if (!@mkdir($ctx, 0700, true) && !is_dir($ctx)) {
            throw new RuntimeException('The opencode workspace could not be created.');
        }
        $config = [
            '$schema' => 'https://opencode.ai/config.json',
            'permission' => [
                'bash' => 'deny',
                'edit' => 'deny',
                'webfetch' => 'deny',
                'task' => 'deny',
            ],
        ];
        file_put_contents($dir . '/opencode.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($dir . '/AGENTS.md', self::agentsFile($duty));
        file_put_contents($ctx . '/context.md', AiEngineer::contextFor($question, $history === []));
        return $dir;
    }

    /** The per-engineer AGENTS.md opencode reads before the job. */
    public static function agentsFile(array $duty): string
    {
        $name = (string) ($duty['name'] ?? AiEngineer::DEFAULT_NAME);
        $notes = trim(AiEngineerKnowledge::text('agents'));
        $out = "# " . $name . " - AI VoIP engineer workspace\n\n"
            . "Rules of the house:\n"
            . "- Read AGENTS.md and context/context.md first. The context has the handover, live health results, call quality data, reference excerpts and your notes.\n"
            . "- Never start, stop or restart Asterisk. Never drop a call. Changes take effect on new calls only and wait for Apply.\n"
            . "- You do not edit PBX files or the database. You answer, and when asked you propose at most one supported change as a JSON block. The plugin validates it, records the old value, checks active calls, and applies it through the core services.\n"
            . "- A change block is only a proposal. Nothing changes until the plugin applies it.\n"
            . "- In your reply, never say a change was created, applied, saved or done. Say that you propose it and the administrator must click Apply. Never invent a SIP password.\n"
            . "- The administrator may run the office but may not know telecom words. Explain any term you must use in one plain sentence.\n"
            . "- Answer in the language the administrator wrote in. Use short, concrete sentences.\n"
            . "- Never invent numbers about calls or extensions. If the evidence is missing, say so.\n"
            . "- Never quote passwords, SIP secrets, API keys or card numbers.\n\n"
            . AiEngineer::persona($duty);
        if ($notes !== '') {
            $out .= "\n\nEngineer notes:\n" . $notes;
        }
        return $out;
    }

    /**
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param list<array{role: string, content: string}> $history
     */
    public static function promptFor(array $duty, string $question, array $history = []): string
    {
        $name = (string) ($duty['name'] ?? AiEngineer::DEFAULT_NAME);
        $out = "You are working as " . $name . ", the AI VoIP engineer of this AiPBX phone system.\n"
            . "Read AGENTS.md and context/context.md in this workspace before you answer.\n"
            . "Your reply goes to an administrator who may run the office but may not know telecom words. Use short plain sentences.\n\n"
            . "If the administrator clearly asks for one of these changes, put exactly ONE change block at the end of your reply, after a blank line:\n"
            . "```json\n"
            . "{\"action\":\"<action name>\",\"arguments\":{...}}\n"
            . "```\n"
            . "Supported actions and arguments:\n"
            . "- extension.create: {\"extension\":\"105\",\"name\":\"Jane Doe\"}\n"
            . "- extension.delete: {\"extension\":\"105\"}\n"
            . "- ivr.create: {\"title\":\"Main Menu\",\"number\":\"700\",\"options\":[{\"digit\":\"1\",\"extension\":\"101\"}]}\n"
            . "- oncall.schedule: {\"title\":\"On-call schedule\",\"days\":[\"mon\",\"tue\",\"wed\",\"thu\",\"fri\"],\"open\":\"09:00\",\"close\":\"17:00\",\"business\":\"extension:101\",\"oncall\":\"extension:105\",\"number\":\"\"}\n"
            . "Rules for a change block: extension numbers and IVR numbers are 3 to 6 digits; open/close are 24-hour HH:MM; destinations are \"extension:<digits>\" or \"hangup\"; if the request is a question, a greeting or not one of these changes, write no change block and answer normally. Never propose more than one change in a turn.\n"
            . "Your reply is only a proposal: never say a change was created, applied, saved or done, and never invent a password. Say you propose it and the administrator must click Apply.\n\n";
        $context = trim(AiEngineer::contextFor($question, $history === []));
        if ($context !== '') {
            $out .= "Context for this question (also in context/context.md):\n"
                . mb_substr($context, 0, self::MAX_CONTEXT_CHARS)
                . "\n\n";
        }
        foreach ($history as $m) {
            $role = ($m['role'] ?? '') === 'user' ? 'Administrator' : $name;
            $out .= $role . ': ' . (string) ($m['content'] ?? '') . "\n";
        }
        $out .= 'Administrator: ' . trim($question) . "\n" . $name . ':';
        return mb_substr($out, 0, self::MAX_PROMPT_CHARS);
    }

    /**
     * Environment for the opencode child process. Provider keys set by Apache
     * SetEnv or FPM are merged in, and HOME falls back to a writable folder
     * inside the job workspace when the web user's home is not writable.
     *
     * @return array<string, string>
     */
    public static function childEnv(string $workspace): array
    {
        $env = [];
        foreach (getenv() as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }
        foreach (['OPENROUTER_API_KEY', 'OPENAI_API_KEY', 'XAI_API_KEY', 'ANTHROPIC_API_KEY', 'OPENCODE_CONFIG_CONTENT', 'OPENCODE_CONFIG'] as $key) {
            if (($env[$key] ?? '') !== '') {
                continue;
            }
            $value = $_SERVER[$key] ?? getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }
        $home = (string) ($env['HOME'] ?? '');
        if ($home === '' || !is_dir($home) || !is_writable($home)) {
            $tmpHome = rtrim($workspace, '/\\') . '/home';
            if (!is_dir($tmpHome)) {
                @mkdir($tmpHome . '/.local/share', 0700, true);
                @mkdir($tmpHome . '/.config', 0700, true);
                @mkdir($tmpHome . '/.cache', 0700, true);
            }
            $env['HOME'] = $tmpHome;
            $env['XDG_DATA_HOME'] = $tmpHome . '/.local/share';
            $env['XDG_CONFIG_HOME'] = $tmpHome . '/.config';
            $env['XDG_CACHE_HOME'] = $tmpHome . '/.cache';
        }
        return $env;
    }

    /**
     * Read the JSON event stream from `opencode run --format json`, or plain
     * text when the output is not JSON.
     *
     * @return array{text: string, tools: list<string>}
     */
    public static function parseOutput(string $stdout): array
    {
        $texts = [];
        $tools = [];
        $lines = preg_split('/\r?\n/', $stdout) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || ($line[0] !== '{' && $line[0] !== '[')) {
                continue;
            }
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }
            self::collectEvent($event, $texts, $tools);
        }
        if ($texts === []) {
            $whole = json_decode(trim($stdout), true);
            if (is_array($whole)) {
                self::collectEvent($whole, $texts, $tools);
            }
        }
        if ($texts === []) {
            $plain = trim((string) preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $stdout));
            return ['text' => $plain, 'tools' => array_values(array_unique($tools))];
        }
        return ['text' => implode('', $texts), 'tools' => array_values(array_unique($tools))];
    }

    /** @param array<mixed, mixed> $event @param list<string> $texts @param list<string> $tools */
    private static function collectEvent(array $event, array &$texts, array &$tools): void
    {
        if (array_is_list($event)) {
            foreach ($event as $child) {
                if (is_array($child)) {
                    self::collectEvent($child, $texts, $tools);
                }
            }
            return;
        }
        $type = strtolower((string) ($event['type'] ?? ''));
        $part = is_array($event['part'] ?? null) ? $event['part'] : null;
        if ($part !== null) {
            $pType = strtolower((string) ($part['type'] ?? ''));
            if (isset($part['text']) && is_string($part['text']) && ($type === 'text' || $pType === 'text' || $type === '')) {
                $texts[] = $part['text'];
            }
            if (isset($part['tool']) && is_string($part['tool']) && $part['tool'] !== '') {
                $tools[] = $part['tool'];
            }
            if (isset($part['name']) && is_string($part['name']) && str_contains($type, 'tool')) {
                $tools[] = $part['name'];
            }
        }
        if (isset($event['text']) && is_string($event['text']) && $event['text'] !== '' && ($type === 'text' || $type === 'assistant' || $type === 'result')) {
            $texts[] = $event['text'];
        }
        if (isset($event['tool']) && is_string($event['tool']) && $event['tool'] !== '' && str_contains($type, 'tool')) {
            $tools[] = $event['tool'];
        }
    }

    /**
     * Split a plain answer from its change block, if any. The block must be
     * one supported action with valid arguments; anything else is left as
     * normal answer text.
     *
     * @return array{plan: ?array<string, mixed>, text: string}
     */
    public static function extractPlan(string $answer): array
    {
        $text = trim($answer);
        $plan = null;
        if (preg_match_all('/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $m)) {
            foreach ($m[1] as $idx => $json) {
                $candidate = AiEngineerActions::parseModelReply($json);
                if ($candidate !== null) {
                    $plan = $candidate;
                    $text = trim((string) preg_replace('/' . preg_quote((string) $m[0][$idx], '/') . '/s', '', $text, 1));
                    break;
                }
            }
        }
        if ($plan === null && str_starts_with($text, '{')) {
            $candidate = AiEngineerActions::parseModelReply($text);
            if ($candidate !== null) {
                $plan = $candidate;
                $text = '';
            }
        }
        return ['plan' => $plan, 'text' => trim($text)];
    }

    /**
     * Run a command without a shell and read both output pipes with a timeout.
     *
     * @param list<string> $cmd
     * @return array{0: int, 1: string, 2: string}
     */
    public static function exec(array $cmd, string $cwd, int $timeout, ?array $env = null): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, $env, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return [-1, '', 'Could not start opencode.'];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(1, $timeout);
        $timedOut = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready > 0) {
                foreach ($read as $stream) {
                    $chunk = stream_get_contents($stream);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $code = (int) ($status['exitcode'] ?? 0);
                proc_close($proc);
                return [$code, $stdout, $stderr];
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($proc);
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $timedOut ? [-2, $stdout, 'Timed out after ' . $timeout . ' seconds.'] : [-1, $stdout, $stderr];
    }

    // ------------------------------------------------------------------- jobs

    /**
     * One audit row for an opencode job, kept in the plugin store and in the
     * core audit log.
     *
     * @param array<string, mixed> $job
     */
    public static function newJobId(): string
    {
        return substr(bin2hex(random_bytes(6)), 0, 12);
    }

    public static function logJob(array $job): string
    {
        $given = (string) ($job['id'] ?? '');
        $id = preg_match('/^[a-f0-9]{6,24}$/', $given) ? $given : self::newJobId();
        $job = [
            'id' => $id,
            'at' => time(),
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            'engineer' => (string) ($job['engineer'] ?? ''),
            'engineer_key' => (string) ($job['engineer_key'] ?? ''),
            'model' => (string) ($job['model'] ?? ''),
            'mode' => (string) ($job['mode'] ?? 'disabled'),
            'question' => self::oneLine((string) ($job['question'] ?? ''), 400),
            'status' => (string) ($job['status'] ?? 'answered'),
            'tools' => array_values(array_filter((array) ($job['tools'] ?? []), 'is_string')),
            'change_id' => (string) ($job['change_id'] ?? ''),
            'duration_ms' => (int) ($job['duration_ms'] ?? 0),
            'error' => self::oneLine((string) ($job['error'] ?? ''), 300),
        ];
        try {
            PluginManager::kvSet(AiEngineer::SLUG, self::COLLECTION, $id, $job);
            self::prune();
        } catch (Throwable $e) {
        }
        if (function_exists('writeAuditLog')) {
            $label = sprintf(
                'Opencode job: %s (%s) - %s%s',
                $job['engineer'] !== '' ? $job['engineer'] : 'engineer',
                $job['model'] !== '' ? $job['model'] : 'no model',
                $job['status'],
                $job['change_id'] !== '' ? ', change #' . $job['change_id'] : ''
            );
            writeAuditLog('ai-engineer', 'opencode', $id, mb_substr($label, 0, 255), 'execute', $_SESSION['user_id'] ?? null);
        }
        return $id;
    }

    /** @return list<array<string, mixed>> newest first */
    public static function recentJobs(int $limit = 15): array
    {
        try {
            $rows = PluginManager::kvList(AiEngineer::SLUG, self::COLLECTION, 100);
        } catch (Throwable $e) {
            return [];
        }
        $jobs = [];
        foreach ($rows as $row) {
            $value = $row['value'] ?? null;
            if (is_array($value)) {
                $jobs[] = $value;
            }
        }
        usort($jobs, static fn(array $a, array $b): int => (int) ($b['at'] ?? 0) <=> (int) ($a['at'] ?? 0));
        return array_slice($jobs, 0, max(1, min(100, $limit)));
    }

    private static function prune(): void
    {
        $rows = PluginManager::kvList(AiEngineer::SLUG, self::COLLECTION, 200);
        if (count($rows) <= self::MAX_JOBS) {
            return;
        }
        $oldest = $rows;
        usort($oldest, static fn(array $a, array $b): int => (int) (($a['value']['at'] ?? 0)) <=> (int) (($b['value']['at'] ?? 0)));
        foreach (array_slice($oldest, 0, count($rows) - self::MAX_JOBS) as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key !== '') {
                try {
                    PluginManager::kvDelete(AiEngineer::SLUG, self::COLLECTION, $key);
                } catch (Throwable $e) {
                }
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    private static function oneLine(string $text, int $limit): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_substr($text, 0, $limit);
    }

    private static function shortError(string $stderr): string
    {
        $text = self::oneLine((string) preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $stderr), 240);
        return $text !== '' ? $text : 'unknown error';
    }

    private static function removeDir(string $dir): void
    {
        if ($dir === '' || !str_starts_with($dir, rtrim(sys_get_temp_dir(), '/\\') . '/ai-engineer-opencode/')) {
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
        @rmdir(dirname($dir));
    }
}
