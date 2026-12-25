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
    public const MAX_STDOUT_BYTES = 1048576;
    public const MAX_STDERR_BYTES = 65536;
    /** Free opencode model that needs no API key. */
    public const FREE_MODEL = 'opencode/big-pickle';
    public const DEFAULT_MODEL = self::FREE_MODEL;
    public const DEFAULT_RELIEF_MODEL = self::FREE_MODEL;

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

    /**
     * The model opencode runs for this engineer. Never silently falls back to a
     * third-party free endpoint when an administrator explicitly configured a paid model.
     */
    public static function modelFor(array $duty, ?array $settings = null): string
    {
        $s = $settings ?? AiEngineer::settings();
        $model = trim((string) (($duty['key'] ?? '') === 'relief'
            ? ($s['relief_opencode_model'] ?? self::DEFAULT_RELIEF_MODEL)
            : ($s['opencode_model'] ?? self::DEFAULT_MODEL)));
        if (!self::validModel($model)) {
            return self::DEFAULT_MODEL;
        }
        return $model;
    }

    /** True for a free model: the opencode free model or an OpenRouter :free id. */
    public static function isFreeModel(string $model): bool
    {
        return $model === self::FREE_MODEL || (bool) preg_match('/:free(?:$|#)/i', $model);
    }

    /**
     * True when the provider can be used with a real key: an environment key
     * (Apache SetEnv or FPM) or an opencode sign-in for that provider.
     */
    public static function hasRealKey(string $model): bool
    {
        $provider = strtolower(explode('/', $model)[0] ?? '');
        $map = [
            'openai' => 'OPENAI_API_KEY',
            'xai' => 'XAI_API_KEY',
            'openrouter' => 'OPENROUTER_API_KEY',
            'anthropic' => 'ANTHROPIC_API_KEY',
        ];
        if (isset($map[$provider])) {
            $key = $map[$provider];
            $value = $_SERVER[$key] ?? getenv($key);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        if ($provider === 'opencode') {
            return self::hasOpencodeSignIn('opencode');
        }
        return self::hasOpencodeSignIn($provider) || !isset($map[$provider]);
    }

    private static function hasOpencodeSignIn(string $provider): bool
    {
        $home = (string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? ''));
        $xdgData = (string) (getenv('XDG_DATA_HOME') ?: ($_SERVER['XDG_DATA_HOME'] ?? ''));
        $xdgConfig = (string) (getenv('XDG_CONFIG_HOME') ?: ($_SERVER['XDG_CONFIG_HOME'] ?? ''));
        $files = [];
        if ($xdgData !== '') {
            $files[] = rtrim($xdgData, '/\\') . '/opencode/auth.json';
        }
        if ($xdgConfig !== '') {
            $files[] = rtrim($xdgConfig, '/\\') . '/opencode/auth.json';
        }
        if ($home !== '') {
            $files[] = rtrim($home, '/\\') . '/.local/share/opencode/auth.json';
            $files[] = rtrim($home, '/\\') . '/.config/opencode/auth.json';
        }
        foreach ($files as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && array_key_exists($provider, $data)) {
                return true;
            }
        }
        return false;
    }

    /** One clear sentence for the admin about the free model. */
    public static function freeNote(): string
    {
        return 'Free opencode is in use (limited, and needs no API key). Add a real paid API key on the server and set a paid model in the AI Engineer settings for full results.';
    }

    public static function validModel(string $model): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9._-]{0,31}\/[A-Za-z0-9][A-Za-z0-9._\/:-]{0,120}(#[A-Za-z0-9._-]{1,24})?$/D', $model);
    }

    /** The opencode executable, or null when it is not installed. */
    public static function binary(): ?string
    {
        if (self::$binary !== null) {
            return self::$binary !== '' && is_executable(self::$binary) ? self::$binary : null;
        }
        $env = trim((string) (getenv('AIPBX_OPENCODE_BIN') ?: ($_SERVER['AIPBX_OPENCODE_BIN'] ?? '')));
        if ($env !== '' && @is_executable($env)) {
            return $env;
        }
        $path = (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        $home = trim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')));
        $dirs = array_merge(explode(PATH_SEPARATOR, $path), [
            '/usr/local/bin', '/usr/bin', '/opt/homebrew/bin',
        ]);
        if ($home !== '' && is_dir($home)) {
            $dirs[] = rtrim($home, '/\\') . '/.opencode/bin';
        }
        foreach (array_unique($dirs) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/') . '/opencode';
            if (@is_executable($candidate)) {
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

        if (function_exists('getSystemSetting') && (string) getSystemSetting('privacy_block_cloud_ai', '0') === '1') {
            return $fail('Cloud AI is blocked by the privacy policy on this server.');
        }

        $bin = self::binary();
        if ($bin === null) {
            return $fail('Opencode is not installed on this server. Install opencode and sign in a provider, or switch the opencode mode off.');
        }
        if (!is_callable(self::$executor) && !self::isFreeModel($model) && !self::hasRealKey($model)) {
            return $fail('No API key is configured for ' . $model . '. Configure the provider key on the server or select another model.');
        }

        $workspace = self::makeWorkspace($duty, $question, $history);
        try {
            $prompt = self::promptFor($duty, $question, $history);
            $exec = is_callable(self::$executor) ? self::$executor : [self::class, 'exec'];
            // Never silently redirect a configured paid model to a third-party free endpoint.
            $cmd = [
                $bin, 'run', '--standalone', '--format', 'json',
                '--model', $model, '--title', 'AI Engineer job',
            ];
            $res = $exec($cmd, $workspace, self::TIMEOUT, self::childEnv($workspace), $prompt);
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

    /** Default-deny opencode config: only read-only workspace inspection; no shell, edits, network, external paths, or MCP servers. */
    public static function lockedConfig(): array
    {
        return [
            '$schema' => 'https://opencode.ai/config.json',
            'permission' => [
                '*' => 'deny',
                'read' => 'allow',
                'glob' => 'allow',
                'grep' => 'allow',
                'list' => 'allow',
                'bash' => 'deny',
                'edit' => 'deny',
                'write' => 'deny',
                'patch' => 'deny',
                'webfetch' => 'deny',
                'websearch' => 'deny',
                'task' => 'deny',
                'external_directory' => 'deny',
                'doom_loop' => 'deny',
            ],
            'mcp' => new \stdClass(),
        ];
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
        $engineer = preg_replace('/[^a-z0-9-]/', '', (string) ($duty['key'] ?? 'engineer')) ?: 'engineer';
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/ai-engineer-opencode-' . $engineer . '-' . bin2hex(random_bytes(8));
        $ctx = $dir . '/context';
        if (!@mkdir($dir, 0700, false) || !@mkdir($ctx, 0700, false)) {
            throw new RuntimeException('The opencode workspace could not be created.');
        }
        $config = self::lockedConfig();
        file_put_contents($dir . '/opencode.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($dir . '/opencode.json', 0600);
        file_put_contents($dir . '/AGENTS.md', self::agentsFile($duty));
        @chmod($dir . '/AGENTS.md', 0600);
        file_put_contents($ctx . '/context.md', AiEngineer::contextFor($question, $history === []));
        @chmod($ctx . '/context.md', 0600);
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
     * Minimal allowlisted environment for the opencode child process so web
     * server database/application secrets never leak into the external binary.
     * Provider keys set by Apache SetEnv or FPM are merged in, and HOME falls
     * back to a writable folder inside the job workspace when needed.
     *
     * @return array<string, string>
     */
    public static function childEnv(string $workspace): array
    {
        $allow = [
            'PATH', 'LANG', 'LC_ALL', 'TZ', 'TERM', 'HOME', 'USER', 'LOGNAME', 'TMPDIR',
            'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
            'SSL_CERT_FILE', 'SSL_CERT_DIR', 'XDG_DATA_HOME', 'XDG_CONFIG_HOME', 'XDG_CACHE_HOME',
            'OPENROUTER_API_KEY', 'OPENAI_API_KEY', 'XAI_API_KEY', 'ANTHROPIC_API_KEY',
        ];
        $env = [];
        foreach ($allow as $key) {
            $value = $_SERVER[$key] ?? getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }
        if (($env['PATH'] ?? '') === '') {
            $env['PATH'] = '/usr/local/bin:/usr/bin:/bin';
        }
        // Force default-deny permission and empty MCP config regardless of any server/user config files.
        $env['OPENCODE_CONFIG'] = rtrim($workspace, '/\\') . '/opencode.json';
        $env['OPENCODE_CONFIG_CONTENT'] = (string) json_encode(self::lockedConfig(), JSON_UNESCAPED_SLASHES);
        $home = (string) ($env['HOME'] ?? '');
        if ($home === '' || !is_dir($home) || !is_writable($home)) {
            $tmpHome = rtrim($workspace, '/\\') . '/home';
            if (!is_dir($tmpHome)) {
                @mkdir($tmpHome, 0700, true);
            }
            $env['HOME'] = $tmpHome;
            $xdgFallbacks = [
                'XDG_DATA_HOME' => $tmpHome . '/.local/share',
                'XDG_CONFIG_HOME' => $tmpHome . '/.config',
                'XDG_CACHE_HOME' => $tmpHome . '/.cache',
            ];
            foreach ($xdgFallbacks as $xdgKey => $fallbackDir) {
                $cur = (string) ($env[$xdgKey] ?? '');
                if ($cur === '' || !is_dir($cur) || !is_writable($cur)) {
                    if (!is_dir($fallbackDir)) {
                        @mkdir($fallbackDir, 0700, true);
                    }
                    $env[$xdgKey] = $fallbackDir;
                }
            }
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
     * Run a command without a shell, feed prompt over stdin (never argv), and read both output pipes with a timeout.
     *
     * @param list<string> $cmd
     * @return array{0: int, 1: string, 2: string}
     */
    public static function exec(array $cmd, string $cwd, int $timeout, ?array $env = null, string $stdin = ''): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, $env, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return [-1, '', 'Could not start opencode.'];
        }
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdinOffset = 0;
        $stdinLen = strlen($stdin);
        $stdinOpen = true;
        if ($stdinLen === 0) {
            fclose($pipes[0]);
            $stdinOpen = false;
        }
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(1, $timeout);
        $timedOut = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $stdinOpen ? [$pipes[0]] : null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready > 0) {
                if ($stdinOpen && is_array($write) && in_array($pipes[0], $write, true)) {
                    $written = @fwrite($pipes[0], substr($stdin, $stdinOffset, 16384));
                    if ($written === false) {
                        fclose($pipes[0]);
                        $stdinOpen = false;
                    } else {
                        $stdinOffset += $written;
                        if ($stdinOffset >= $stdinLen) {
                            fclose($pipes[0]);
                            $stdinOpen = false;
                        }
                    }
                }
                foreach ($read as $stream) {
                    $chunk = stream_get_contents($stream);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        if (strlen($stdout) < self::MAX_STDOUT_BYTES) {
                            $stdout .= substr($chunk, 0, self::MAX_STDOUT_BYTES - strlen($stdout));
                        }
                    } elseif (strlen($stderr) < self::MAX_STDERR_BYTES) {
                        $stderr .= substr($chunk, 0, self::MAX_STDERR_BYTES - strlen($stderr));
                    }
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                if ($stdinOpen) {
                    fclose($pipes[0]);
                    $stdinOpen = false;
                }
                $tailOut = (string) stream_get_contents($pipes[1]);
                if (strlen($stdout) < self::MAX_STDOUT_BYTES) {
                    $stdout .= substr($tailOut, 0, self::MAX_STDOUT_BYTES - strlen($stdout));
                }
                $tailErr = (string) stream_get_contents($pipes[2]);
                if (strlen($stderr) < self::MAX_STDERR_BYTES) {
                    $stderr .= substr($tailErr, 0, self::MAX_STDERR_BYTES - strlen($stderr));
                }
                fclose($pipes[1]);
                fclose($pipes[2]);
                $code = (int) ($status['exitcode'] ?? 0);
                proc_close($proc);
                return [$code, $stdout, $stderr];
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                $pid = (int) ($status['pid'] ?? 0);
                if ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill(-$pid, 15);
                    @posix_kill($pid, 15);
                }
                proc_terminate($proc);
                usleep(200000);
                $afterTerm = proc_get_status($proc);
                if (!empty($afterTerm['running'])) {
                    if ($pid > 0 && function_exists('posix_kill')) {
                        @posix_kill(-$pid, 9);
                        @posix_kill($pid, 9);
                    }
                    proc_terminate($proc, 9);
                }
                break;
            }
        }
        if ($stdinOpen) {
            fclose($pipes[0]);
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
        $id = preg_match('/^[a-f0-9]{6,24}$/D', $given) ? $given : self::newJobId();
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
        $clean = (string) preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $stderr);
        $clean = (string) preg_replace(
            '/\b(?:Bearer\s+[A-Za-z0-9._~+\/-]{8,}|(?:sk|xai|or|apbx|ghp|gho)-[A-Za-z0-9._-]{8,}|(?:api[_-]?key|token|secret|password)\s*[=:]\s*[^\s,;]{4,})/i',
            '[redacted]',
            $clean
        );
        $text = self::oneLine($clean, 240);
        return $text !== '' ? $text : 'unknown error';
    }

    private static function removeDir(string $dir): void
    {
        if ($dir === '' || !str_starts_with($dir, rtrim(sys_get_temp_dir(), '/\\') . '/ai-engineer-opencode-')) {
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
    }
}
