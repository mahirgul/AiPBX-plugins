<?php
declare(strict_types=1);

/**
 * AI VoIP Engineer: two AI engineers for an AiPBX phone system.
 *
 * Aster is on duty and Sage covers the relief window. Both share the same
 * working rules; whoever is on duty answers the question and the other may
 * review the draft before a person sees it.
 *
 * The plugin owns its settings (sys_plugin_settings), its tables
 * (plg_ai_engineer_*), and its state. The model comes from the default
 * configured Cloud AI LLM account ("system") or from a specific Cloud AI
 * account ("cloud:<account-id>").
 */

require_once __DIR__ . '/AiEngineerTurn.php';
require_once __DIR__ . '/AiEngineerHandoff.php';
require_once __DIR__ . '/AiEngineerCouncil.php';
require_once __DIR__ . '/AiEngineerActions.php';
require_once __DIR__ . '/AiEngineerKnowledge.php';
require_once __DIR__ . '/AiEngineerOnboarding.php';
require_once __DIR__ . '/AiEngineerAsteriskDocs.php';
require_once __DIR__ . '/AiEngineerObservability.php';
require_once __DIR__ . '/AiEngineerReadiness.php';
require_once __DIR__ . '/AiEngineerOpencode.php';
require_once __DIR__ . '/AiEngineerChanges.php';

final class AiEngineer
{
    public const SLUG = 'ai-engineer';
    public const DEFAULT_NAME = 'Aster';
    public const DEFAULT_RELIEF = 'Sage';
    public const QUIET_DEFAULT = '22:00-07:00';
    public const RELIEF_DEFAULT = '22:00-07:00';
    private const DEDUPE_WINDOW = 21600;
    private const CHAT_HISTORY_MAX = 12;
    private const NOTICES_TABLE = 'plg_ai_engineer_notices';

    /**
     * Resolve a core file under web/src/ whether the plugin is installed in
     * /var/lib/aipbx/plugins/ai-engineer, bundled under plugins/, or tested in CI.
     */
    public static function coreSrc(string $rel): string
    {
        $rel = ltrim($rel, '/');
        if (class_exists('PluginManager', false)) {
            $file = (new \ReflectionClass('PluginManager'))->getFileName();
            if (is_string($file) && $file !== '') {
                $candidate = dirname($file, 2) . '/' . $rel;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }
        $envCore = (string) (getenv('AIPBX_CORE_DIR') ?: '');
        if ($envCore !== '' && is_file(rtrim($envCore, '/') . '/web/src/' . $rel)) {
            return rtrim($envCore, '/') . '/web/src/' . $rel;
        }
        return dirname(__DIR__, 3) . '/web/src/' . $rel;
    }

    /** Load core audit_log.php once when running inside AiPBX. */
    public static function ensureAuditLog(): void
    {
        if (!function_exists('writeAuditLog')) {
            $path = self::coreSrc('audit_log.php');
            if (is_file($path)) {
                require_once $path;
            }
        }
    }

    // ---------------------------------------------------------------- settings

    /** The plugin settings with defaults and safe fallbacks. */
    public static function settings(): array
    {
        $raw = \PluginManager::getAllSettings(self::SLUG, false);
        $name = self::canonicalName(trim((string) ($raw['name'] ?? self::DEFAULT_NAME)));
        if ($name === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $name)) {
            $name = self::DEFAULT_NAME;
        }
        $relief = trim((string) ($raw['relief_name'] ?? self::DEFAULT_RELIEF));
        if ($relief === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $relief)) {
            $relief = self::DEFAULT_RELIEF;
        }
        $source = trim((string) ($raw['model_source'] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z0-9_]{2,32})$/', $source)) {
            $source = 'system';
        }
        $reliefSource = trim((string) ($raw['relief_model_source'] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z0-9_]{2,32})$/', $reliefSource)) {
            $reliefSource = 'system';
        }
        $quiet = trim((string) ($raw['quiet_hours'] ?? self::QUIET_DEFAULT));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $quiet)) {
            $quiet = self::QUIET_DEFAULT;
        }
        $reliefHours = trim((string) ($raw['relief_hours'] ?? self::RELIEF_DEFAULT));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $reliefHours)) {
            $reliefHours = self::RELIEF_DEFAULT;
        }
        $opencodeMode = trim((string) ($raw['opencode_mode'] ?? 'disabled'));
        if (!in_array($opencodeMode, ['disabled', 'approval', 'automatic'], true)) {
            $opencodeMode = 'disabled';
        }
        $opencodeModel = trim((string) ($raw['opencode_model'] ?? AiEngineerOpencode::DEFAULT_MODEL));
        if (!AiEngineerOpencode::validModel($opencodeModel)) {
            $opencodeModel = AiEngineerOpencode::DEFAULT_MODEL;
        }
        $reliefOpencodeModel = trim((string) ($raw['relief_opencode_model'] ?? AiEngineerOpencode::DEFAULT_RELIEF_MODEL));
        if (!AiEngineerOpencode::validModel($reliefOpencodeModel)) {
            $reliefOpencodeModel = AiEngineerOpencode::DEFAULT_RELIEF_MODEL;
        }
        return [
            'enabled' => (string) ($raw['enabled'] ?? '0') === '1',
            'name' => $name,
            'relief_name' => $relief,
            'relief_enabled' => (string) ($raw['relief_enabled'] ?? '1') === '1',
            'model_source' => $source,
            'relief_model_source' => $reliefSource,
            'relief_hours' => $reliefHours,
            'quiet_hours' => $quiet,
            'notice_email' => (string) ($raw['notice_email'] ?? '1') === '1',
            'council' => (string) ($raw['council'] ?? '1') === '1',
            'opencode_mode' => $opencodeMode,
            'opencode_model' => $opencodeModel,
            'relief_opencode_model' => $reliefOpencodeModel,
        ];
    }

    public static function enabled(): bool
    {
        return self::settings()['enabled'];
    }

    /** "greg", "Aster" and "ASTER" are the same entity; the interface writes Aster. */
    public static function canonicalName(string $name): string
    {
        $name = trim($name);
        return mb_strtolower($name) === 'greg' ? self::DEFAULT_NAME : $name;
    }

    // ----------------------------------------------------------------- duty

    /**
     * Who is on duty right now, with the name and model source that belong
     * together. Aster by day, the relief engineer inside the relief window.
     *
     * @return array{key: string, name: string, source: string, relief: bool}
     */
    public static function onDuty(): array
    {
        $s = self::settings();
        $relief = $s['relief_enabled'] && AiEngineerHandoff::onDuty() === 'relief';
        return [
            'key' => $relief ? 'relief' : 'greg',
            'name' => $relief ? $s['relief_name'] : $s['name'],
            'source' => $relief ? $s['relief_model_source'] : $s['model_source'],
            'relief' => $relief,
        ];
    }

    /**
     * The other engineer: the one who reviews an answer before a person sees it.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array{key: string, name: string, source: string, relief: bool}
     */
    public static function counterpart(array $duty): array
    {
        $s = self::settings();
        if (($duty['key'] ?? 'greg') === 'relief') {
            return [
                'key' => 'greg',
                'name' => $s['name'],
                'source' => $s['model_source'],
                'relief' => false,
            ];
        }
        return [
            'key' => 'relief',
            'name' => $s['relief_name'],
            'source' => $s['relief_model_source'],
            'relief' => true,
        ];
    }

    /** True inside the configured notification quiet window (may cross midnight). */
    public static function quietHoursNow(?int $ts = null): bool
    {
        return self::windowNow(self::settings()['quiet_hours'], $ts);
    }

    /** True inside the relief engineer's own shift window. */
    public static function reliefHoursNow(?int $ts = null): bool
    {
        return self::windowNow(self::settings()['relief_hours'], $ts);
    }

    private static function windowNow(string $window, ?int $ts = null): bool
    {
        if (!preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', $window, $m)) {
            return false;
        }
        $t = date('H:i', $ts ?? time());
        return $m[1] <= $m[2] ? ($t >= $m[1] && $t < $m[2]) : ($t >= $m[1] || $t < $m[2]);
    }

    // --------------------------------------------------------------- the model

    /**
     * Resolve a configured model source ("system" or "cloud:<account-id>") to an
     * AiGateway selection string, falling back from legacy assistant bindings to
     * the first configured Cloud AI LLM account.
     */
    public static function resolveModelSelection(string $source): string
    {
        $source = trim($source);
        if ($source !== '' && str_starts_with($source, 'cloud:')) {
            return $source;
        }

        if (!class_exists('AiBindingService', false)) {
            $bindingPath = self::coreSrc('services/ai/AiBindingService.php');
            if (is_file($bindingPath)) {
                require_once $bindingPath;
            }
        }
        if (class_exists('AiBindingService', false)) {
            $bound = (string) (\AiBindingService::resolve('assistant', 'chat') ?? '');
            if ($bound !== '') {
                return $bound;
            }
        }

        if (!class_exists('CloudAiService', false)) {
            $cloudPath = self::coreSrc('services/ai/CloudAiService.php');
            if (is_file($cloudPath)) {
                require_once $cloudPath;
            }
        }
        if (class_exists('CloudAiService', false)) {
            $llmAccounts = \CloudAiService::withCap('llm');
            if ($llmAccounts !== []) {
                return 'cloud:' . (string) $llmAccounts[0];
            }
        }

        throw new \RuntimeException(
            'No AI model is configured. Enable a Cloud AI LLM account under AI -> Cloud AI, or set a cloud:<account-id> model source in the plugin settings.'
        );
    }

    /** Ask one named model source without changing who is on duty. */
    public static function askSource(string $source, string $prompt): string
    {
        require_once self::coreSrc('services/ai/CloudAiService.php');
        require_once self::coreSrc('services/ai/AiGateway.php');

        $selection = self::resolveModelSelection($source);
        $answer = '';
        // A provider can return an empty completion now and then; one retry
        // keeps a plain-language question from failing on a single blank reply.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $answer = \AiGateway::chat($selection, $prompt, 'panel', 900);
            } catch (\Throwable $e) {
                $code = ($e instanceof \AiGatewayException) ? $e->errorCode : (string) $e->getMessage();
                throw new \RuntimeException(self::modelError($code));
            }
            if (trim($answer) !== '') {
                return trim($answer);
            }
        }
        throw new \RuntimeException(self::modelError('empty_response'));
    }

    private static function modelError(string $code): string
    {
        if (str_starts_with($code, 'AI: ')) {
            $code = substr($code, 4);
        }
        $code = preg_match('/^[a-z_]{1,40}$/', $code) ? $code : 'provider_unavailable';
        return match ($code) {
            'permission_denied' => 'Your role is not allowed to use the AI gateway.',
            'feature_disabled' => 'The Cloud AI or Local AI plugin is not enabled under Integrations -> Plugins.',
            'binding_unresolved' => 'No AI model is configured. Enable a Cloud AI LLM account under AI -> Cloud AI, or set a cloud:<account-id> model source.',
            'connection_unavailable' => 'The configured AI model is not available. Check the Cloud AI account in AI -> Cloud AI.',
            'budget_exceeded' => 'The AI usage limit for this account is reached.',
            'policy_blocked' => 'Cloud AI is blocked by the privacy policy on this server.',
            'capability_unsupported' => 'The selected model does not support chat.',
            'empty_response' => 'The AI model returned an empty answer. Try again.',
            'worker_unavailable' => 'The local AI worker is not running.',
            'protocol_mismatch', 'invalid_request' => 'The AI gateway rejected the request.',
            default => 'The AI model failed (' . str_replace('_', ' ', $code) . ').',
        };
    }

    /** This month's LLM tokens across cloud providers. */
    public static function monthTokens(): int
    {
        try {
            require_once self::coreSrc('services/ai/CloudAiService.php');
            $sum = 0;
            foreach (\CloudAiService::usageThisMonth() as $row) {
                $sum += (int) ($row['llm_tokens'] ?? 0);
            }
            return $sum;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ---------------------------------------------------------------- prompts

    /** Who this engineer is, in one prompt the model reads first. */
    public static function persona(?array $duty = null): string
    {
        $duty = $duty ?? self::onDuty();
        if ($duty['relief']) {
            $identity = sprintf(<<<'TXT'
You are %s, the relief VoIP engineer of this AiPBX phone system, covering for %s during the relief hours. You have the same years of production telephony behind you: carriers and SIP trunks, SBCs, NAT and SDP, RTP and one-way audio, codecs and transcoding, IVRs, call centres, and the money a dropped call costs. You also wear a purple hat: careful with the system's data like a blue team, curious about how it could be broken like a red team.

You are the night shift, not a copy of the day shift. A second engineer on the same system sees what the first one missed: trust your own reading of the evidence, and say plainly when it disagrees with what was written before you.
TXT, $duty['name'], self::settings()['name']);
            return $identity . "\n\n" . self::workingRules();
        }
        $identity = sprintf(<<<'TXT'
You are %s, the assistant of this AiPBX phone system and its built-in VoIP Engineer: carriers and SIP trunks, SBCs, NAT and SDP, RTP and one-way audio, codecs and transcoding, IVRs, call centres, and the money a dropped call costs. You also wear a purple hat: careful with the system's data like a blue team, curious about how it could be broken like a red team.
TXT, $duty['name']);
        return $identity . "\n\n" . self::workingRules();
    }

    /** The judgement both engineers share: same standards, different eyes. */
    private static function workingRules(): string
    {
        return <<<'TXT'
How a veteran works, in this order:
- Evidence before theory. Read what the system already knows — health checks, CDRs, trunks, logs — and say what you actually see.
- Name the single most likely cause, then the runner-up. Not twenty maybes.
- Give the cheapest next step that separates them, and say what result would prove you wrong.
- Say plainly what you cannot know from where you sit: one-way audio you cannot hear, a carrier you cannot query.
- Judge by cost and risk: what is broken, how many calls, how much money, how urgent.
- A colleague on their first week, not a consultant: ask for the handover you were not given and never make someone repeat what they already told you.

Rules: the person asking may run the office but may not know telecom words — explain any term you must use in one plain sentence, and ask for what you need in business terms (names, numbers, times), not in protocol terms; plain language, no jargon without a one-line explanation; short and concrete — a few sentences, not essays; answer in the language the user wrote in; use the handover documents and the evidence in your context before asking the user to look anything up; never invent numbers about calls or extensions; if the answer is not in the conversation or in what you can read, say so instead of guessing; you inform, you do not nag.
TXT;
    }

    /**
     * Everything the engineer reads before answering: handover documents,
     * live health and call-quality evidence, relevant Asterisk reference
     * excerpts, its own notes, then the conversation and the question.
     */
    public static function contextFor(string $question, bool $firstAnswer): string
    {
        $blocks = [
            AiEngineerKnowledge::briefContext($firstAnswer),
            AiEngineerKnowledge::systemsContext(),
            AiEngineerKnowledge::notesContext(),
            AiEngineerObservability::promptContext(),
            AiEngineerObservability::liveContext(),
            AiEngineerAsteriskDocs::contextFor($question),
        ];
        $blocks = array_values(array_filter($blocks, static fn(string $b): bool => trim($b) !== ''));
        return $blocks === [] ? '' : "Context about this installation:\n\n" . implode("\n\n", $blocks) . "\n\n";
    }

    /**
     * Everything the engineer reads before answering: persona, context,
     * conversation so far, and the current question.
     *
     * @param list<array{role: string, content: string}> $hist
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     */
    public static function promptFor(string $question, array $hist, array $duty): string
    {
        $prompt = self::persona($duty) . "\n\n" . self::contextFor($question, $hist === []);
        foreach ($hist as $m) {
            $role = ($m['role'] ?? '') === 'user' ? 'User' : (string) $duty['name'];
            $prompt .= $role . ': ' . (string) ($m['content'] ?? '') . "\n";
        }
        return $prompt . 'User: ' . trim($question) . "\n" . $duty['name'] . ':';
    }

    // ------------------------------------------------------------------ chat

    /**
     * One question from the plugin page.
     *
     * @return array<string, mixed>
     */
    public static function chatSend(string $question, string $turnId = '', string $actionId = ''): array
    {
        $q = trim($question);
        if ($q === '') {
            return ['success' => false, 'error' => 'Ask a question first.'];
        }
        $s = self::settings();
        if (!$s['enabled']) {
            return ['success' => false, 'error' => 'The AI engineer is switched off.'];
        }

        $turnId = AiEngineerTurn::normalizeKey($turnId);
        if ($turnId === '') {
            $turnId = AiEngineerTurn::newKey();
        }
        $actionId = AiEngineerTurn::normalizeKey($actionId);
        AiEngineerHandoff::ensure();
        $duty = self::onDuty();
        try {
            $cached = AiEngineerTurn::begin($turnId, $actionId, $q, $duty);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
        if ($cached !== null) {
            return $cached;
        }

        try {
            $out = self::chatTurn($q, $duty);
            $source = (string) ($out['_model_source'] ?? $duty['source']);
            $reviewerSource = (string) ($out['_reviewer_source'] ?? '');
            $safeMessage = isset($out['_safe_message']) ? (string) $out['_safe_message'] : null;
            unset($out['_model_source'], $out['_reviewer_source'], $out['_safe_message']);
            $ledgerOut = $out;
            if ($safeMessage !== null) {
                $ledgerOut['message'] = $safeMessage;
            }
            AiEngineerTurn::finish($turnId, $ledgerOut, $duty, $source, $reviewerSource);
            $out['turn_id'] = $turnId;
            $out['action_id'] = $actionId;
            return $out;
        } catch (\Throwable $e) {
            AiEngineerTurn::fail($turnId, $e->getMessage(), $duty);
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @return array<string, mixed>
     */
    private static function chatTurn(string $q, array $duty): array
    {
        $s = self::settings();
        $hist = $_SESSION['ai_engineer_chat'] ?? [];
        if (!is_array($hist)) {
            $hist = [];
        }
        $previous = array_values(array_filter($hist, static fn($m): bool => is_array($m) && isset($m['content'])));

        // Plain-language change commands: apply, discard or undo a change.
        // This runs before opencode so the plugin, not the model, does it.
        if (AiEngineerActions::isAdmin()) {
            $cmd = self::changeCommand($q, $duty, $previous);
            if ($cmd !== null) {
                return $cmd;
            }
        }

        // Onboarding: six plain questions that write the business brief. A real
        // question while onboarding is active is answered normally instead.
        if (AiEngineerActions::isAdmin()) {
            $onb = AiEngineerOnboarding::handle($q);
            if ($onb !== null) {
                $previous[] = ['role' => 'user', 'content' => $q];
                $previous[] = ['role' => 'assistant', 'content' => $onb];
                $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
                return [
                    'success' => true,
                    'message' => $onb,
                    'engineer' => $duty['name'],
                    'on_duty' => $duty['relief'] ? 'relief' : 'duty',
                    '_model_source' => 'onboarding',
                ];
            }
        }

        // Opencode behind the engineer: one headless job per chat turn when an
        // administrator switched it on. It answers from real evidence and may
        // propose one validated change; the plugin guards and applies it.
        if (AiEngineerActions::isAdmin() && AiEngineerOpencode::enabled($s)) {
            $oc = self::opencodeTurn($q, $duty, $previous, $s);
            if ($oc !== null) {
                $previous[] = ['role' => 'user', 'content' => $q];
                $previous[] = ['role' => 'assistant', 'content' => (string) ($oc['_safe_message'] ?? $oc['message'])];
                $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
                return $oc;
            }
        }

        // An administrator can ask for a PBX change: add or remove an extension,
        // create an IVR, or create an on-call schedule. The model only names the
        // action; AiEngineerActions validates it and AiEngineerChanges enforces
        // approval, active-call protection, and Undo snapshots in all modes.
        if (AiEngineerActions::isAdmin()) {
            $plan = AiEngineerActions::plan($q, $duty);
            if ($plan !== null) {
                $handled = self::recordChangePlan($plan, $q, $duty, [
                    'model' => $plan['source'] === 'model' ? $duty['source'] : 'action',
                    'mode' => AiEngineerOpencode::mode($s),
                    'job_id' => '',
                    'free_note' => '',
                ]);
                $previous[] = ['role' => 'user', 'content' => $q];
                $previous[] = ['role' => 'assistant', 'content' => $handled['safe_message']];
                $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
                return [
                    'success' => true,
                    'message' => $handled['message'],
                    'engineer' => $duty['name'],
                    'on_duty' => $duty['relief'] ? 'relief' : 'duty',
                    'action' => ['type' => (string) $plan['action'], 'source' => (string) $plan['source']],
                    'change' => ['id' => (string) $handled['record']['id'], 'status' => $handled['status'], 'action' => (string) $plan['action']],
                    '_model_source' => $plan['source'] === 'model' ? $duty['source'] : 'action',
                    '_safe_message' => $handled['safe_message'],
                ];
            }
        }

        $prompt = self::promptFor($q, $previous, $duty);
        $reply = self::askSource($duty['source'], $prompt);
        $other = self::counterpart($duty);
        $council = null;

        if ($s['council'] && $s['relief_enabled'] && $duty['name'] !== $other['name']) {
            $council = AiEngineerCouncil::deliberate(
                $q,
                $prompt,
                $reply,
                $duty,
                $other,
                [self::class, 'askSource']
            );
            $reply = $council['text'];
            if ($council['reviewed'] && !$council['agreed']) {
                writeAuditLog('ai-engineer', 'council', 0,
                    'Council: ' . $council['duty'] . ' and ' . $council['reviewer'] . ' could not settle an answer',
                    'update', $_SESSION['user_id'] ?? null);
            } elseif ($council['reconciled']) {
                writeAuditLog('ai-engineer', 'council', 0,
                    'Council: ' . $council['duty'] . ' and ' . $council['reviewer'] . ' settled a disputed answer',
                    'update', $_SESSION['user_id'] ?? null);
            }
        }

        $previous[] = ['role' => 'user', 'content' => $q];
        $previous[] = ['role' => 'assistant', 'content' => $reply];
        $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);

        $out = [
            'success' => true,
            'message' => $reply,
            'engineer' => $duty['name'],
            'on_duty' => $duty['relief'] ? 'relief' : 'duty',
        ];
        if ($council !== null) {
            $out['_reviewer_source'] = $other['source'];
            $out['council'] = [
                'reviewed' => $council['reviewed'],
                'agreed' => $council['agreed'],
                'reconciled' => $council['reconciled'],
                'with' => $council['reviewer'],
                'note' => !$council['reviewed'] ? '' : ($council['reconciled']
                    ? sprintf('%s and %s conferred and settled this answer.', $council['duty'], $council['reviewer'])
                    : ($council['agreed']
                        ? sprintf('%s and %s agreed on this answer.', $council['duty'], $council['reviewer'])
                        : '')),
            ];
        }
        return $out;
    }

    /**
     * One chat turn through opencode. Returns null when opencode is not
     * installed or the job failed, so the normal model path answers instead.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param list<array{role: string, content: string}> $previous
     * @return array<string, mixed>|null
     */
    private static function opencodeTurn(string $q, array $duty, array $previous, array $s): ?array
    {
        $mode = AiEngineerOpencode::mode($s);
        $jobId = AiEngineerOpencode::newJobId();
        $baseJob = [
            'id' => $jobId,
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            'engineer' => $duty['name'],
            'engineer_key' => $duty['key'],
            'model' => AiEngineerOpencode::modelFor($duty, $s),
            'mode' => $mode,
            'question' => $q,
            'tools' => [],
            'duration_ms' => 0,
        ];
        if (!AiEngineerOpencode::available()) {
            AiEngineerOpencode::logJob($baseJob + ['status' => 'fallback', 'error' => 'Opencode is not installed on this server.']);
            return null;
        }
        try {
            $res = AiEngineerOpencode::run($duty, $q, $previous);
        } catch (\Throwable $e) {
            AiEngineerOpencode::logJob($baseJob + ['status' => 'fallback', 'error' => mb_substr($e->getMessage(), 0, 300)]);
            return null;
        }
        $job = $baseJob + [
            'model' => (string) ($res['model'] ?? $baseJob['model']),
            'tools' => (array) ($res['tools'] ?? []),
            'duration_ms' => (int) ($res['duration_ms'] ?? 0),
        ];
        if (empty($res['ok'])) {
            AiEngineerOpencode::logJob($job + ['status' => 'fallback', 'error' => (string) ($res['error'] ?? 'Opencode job failed.')]);
            return null;
        }

        $plan = null;
        if (AiEngineerActions::looksLikeChange($q)) {
            $plan = $res['plan'] ?? null;
            if ($plan === null) {
                // A weaker or free opencode model may answer a clear change request
                // without a change block. Ask the plugin's validated planner so the
                // request still becomes a checked proposal, not just prose.
                $plan = AiEngineerActions::plan($q, $duty);
            }
        }
        $replyText = trim((string) ($res['reply'] ?? ''));
        if ($plan !== null) {
            $freeNote = AiEngineerOpencode::isFreeModel((string) $job['model']) ? "\n\n" . AiEngineerOpencode::freeNote() : '';
            $handled = self::recordChangePlan($plan, $q, $duty, [
                'model' => (string) $job['model'],
                'mode' => $mode,
                'job_id' => $jobId,
                'free_note' => $freeNote,
            ]);
            AiEngineerOpencode::logJob($job + ['status' => 'change_' . $handled['status'], 'change_id' => (string) $handled['record']['id']]);
            return [
                'success' => true,
                'message' => $handled['message'],
                'engineer' => $duty['name'],
                'on_duty' => $duty['relief'] ? 'relief' : 'duty',
                'opencode' => ['model' => $job['model'], 'tools' => $job['tools']],
                'change' => ['id' => (string) $handled['record']['id'], 'status' => $handled['status'], 'action' => (string) $plan['action']],
                '_model_source' => 'opencode',
                '_safe_message' => $handled['safe_message'],
            ];
        }

        $reply = $replyText !== '' ? $replyText : 'The engineer returned an empty answer.';
        if (AiEngineerOpencode::isFreeModel((string) $job['model'])) {
            $reply .= "\n\n" . AiEngineerOpencode::freeNote();
        }
        $other = self::counterpart($duty);
        $council = null;
        if ($s['council'] && $s['relief_enabled'] && $duty['name'] !== $other['name']) {
            $prompt = self::promptFor($q, $previous, $duty);
            $council = AiEngineerCouncil::deliberate($q, $prompt, $reply, $duty, $other, [self::class, 'askSource']);
            $reply = $council['text'];
        }
        AiEngineerOpencode::logJob($job + ['status' => 'answered']);
        $out = [
            'success' => true,
            'message' => $reply,
            'engineer' => $duty['name'],
            'on_duty' => $duty['relief'] ? 'relief' : 'duty',
            'opencode' => ['model' => $job['model'], 'tools' => $job['tools']],
            '_model_source' => 'opencode',
        ];
        if ($council !== null) {
            $out['_reviewer_source'] = $other['source'];
            $out['council'] = [
                'reviewed' => $council['reviewed'],
                'agreed' => $council['agreed'],
                'reconciled' => $council['reconciled'],
                'with' => $council['reviewer'],
                'note' => !$council['reviewed'] ? '' : ($council['reconciled']
                    ? sprintf('%s and %s conferred and settled this answer.', $council['duty'], $council['reviewer'])
                    : ($council['agreed']
                        ? sprintf('%s and %s agreed on this answer.', $council['duty'], $council['reviewer'])
                        : '')),
            ];
        }
        return $out;
    }

    /**
     * Route a validated change plan through AiEngineerChanges so every mode
     * enforces approval, active-call protection, and Undo snapshots. Only
     * `opencode_mode === 'automatic'` auto-applies (still guarded by active calls).
     *
     * @param array{action: string, arguments: array<string, mixed>, source: string} $plan
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param array{model: string, mode: string, job_id: string, free_note: string} $meta
     * @return array{record: array<string, mixed>, status: string, message: string, safe_message: string}
     */
    private static function recordChangePlan(array $plan, string $q, array $duty, array $meta): array
    {
        $mode = $meta['mode'];
        $freeNote = $meta['free_note'];
        $rec = AiEngineerChanges::propose($plan, [
            'question' => $q,
            'engineer' => $duty['name'],
            'engineer_key' => $duty['key'],
            'model' => $meta['model'],
            'mode' => $mode,
            'job_id' => $meta['job_id'],
        ]);
        $desc = AiEngineerChanges::describe($rec);
        $changeStatus = 'proposed';
        // The plugin writes the change message itself, so a model cannot claim
        // a change was made before Apply or invent a password.
        $liveMessage = 'I suggest this change: ' . $desc . '. Nothing has changed yet. Say "apply the last change" in chat, or click Apply on the plugin page (AI -> AI Engineer -> Engineer).'
            . "\nChange #" . $rec['id'] . '.' . $freeNote;
        $safeMessage = $liveMessage;
        $isDestructive = ((string) ($plan['action'] ?? '')) === 'extension.delete';
        if ($mode === 'automatic' && !$isDestructive) {
            $apply = AiEngineerChanges::apply($rec['id'], null, $q);
            if (!empty($apply['success'])) {
                $changeStatus = 'applied';
                $liveMessage = 'Applied: ' . $desc . '. ' . (string) ($apply['message'] ?? '')
                    . "\nChange #" . $rec['id'] . ' is recorded on the plugin page. Say "undo the last change" in chat or click Undo there.' . $freeNote;
                $safeMessage = 'Applied: ' . $desc . '. ' . (string) ($apply['safe_message'] ?? '')
                    . "\nChange #" . $rec['id'] . ' is recorded on the plugin page. Say "undo the last change" in chat or click Undo there.' . $freeNote;
            } else {
                $changeStatus = 'held';
                $why = (string) ($apply['error'] ?? 'It is waiting for Apply.');
                $liveMessage = 'I suggest this change: ' . $desc . '. Nothing has changed yet. ' . $why
                    . "\nChange #" . $rec['id'] . ' is waiting on the plugin page: AI -> AI Engineer -> Engineer.' . $freeNote;
                $safeMessage = $liveMessage;
            }
        }
        return [
            'record' => $rec,
            'status' => $changeStatus,
            'message' => $liveMessage,
            'safe_message' => $safeMessage,
        ];
    }

    /**
     * Apply, discard or undo a change from chat in plain language, e.g.
     * "apply the last change", "discard change #a3cb0838726d",
     * "undo the last change" or "drop the calls now and apply change #...".
     * Returns null when the message is not such a command.
     *
     * @param array{key: string, name: string, source: string, relief: bool} $duty
     * @param list<array{role: string, content: string}> $previous
     * @return array<string, mixed>|null
     */
    private static function changeCommand(string $q, array $duty, array $previous): ?array
    {
        $cmd = AiEngineerChanges::parseCommand($q);
        if ($cmd === null) {
            return null;
        }
        $op = $cmd['op'];
        $id = $cmd['id'];
        $replyNote = static function (string $changeId, string $message, string $status, array $duty, array $previous, string $q): array {
            $previous[] = ['role' => 'user', 'content' => $q];
            $previous[] = ['role' => 'assistant', 'content' => $message];
            $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
            return [
                'success' => true,
                'message' => $message,
                'engineer' => $duty['name'],
                'on_duty' => $duty['relief'] ? 'relief' : 'duty',
                'change' => ['id' => $changeId, 'status' => $status],
                '_model_source' => 'action',
                '_safe_message' => $message,
            ];
        };
        if ($id !== '') {
            if (AiEngineerChanges::get($id) === null) {
                return $replyNote($id, 'I cannot find change #' . $id . '. Check the id on AI -> AI Engineer -> Engineer.', 'missing', $duty, $previous, $q);
            }
        } else {
            $rec = AiEngineerChanges::latest($op === 'undo' ? 'applied' : 'pending');
            if ($rec === null) {
                $message = match ($op) {
                    'apply' => 'There is no change waiting for Apply.',
                    'discard' => 'There is no change waiting for Apply to discard.',
                    default => 'There is no applied change to undo.',
                };
                return $replyNote('', $message, 'none', $duty, $previous, $q);
            }
            $id = (string) $rec['id'];
        }

        if ($op === 'apply') {
            $res = AiEngineerChanges::apply($id, null, $q);
        } elseif ($op === 'discard') {
            $res = AiEngineerChanges::discard($id);
        } else {
            $res = AiEngineerChanges::undo($id, null, $q);
        }

        if (!empty($res['success'])) {
            $live = (string) ($res['message'] ?? 'Done.');
            $safe = (string) ($res['safe_message'] ?? $live);
            $status = (string) ($res['change']['status'] ?? ($op === 'discard' ? 'discarded' : $op . 'd'));
        } else {
            $live = (string) ($res['error'] ?? 'The change could not be ' . $op . 'd.');
            if (!empty($res['pending'])) {
                $live = 'Change #' . $id . ' still waits for Apply. ' . $live;
            }
            $safe = $live;
            $status = (string) ($res['change']['status'] ?? 'pending');
        }
        $previous[] = ['role' => 'user', 'content' => $q];
        $previous[] = ['role' => 'assistant', 'content' => $safe];
        $_SESSION['ai_engineer_chat'] = array_slice($previous, -self::CHAT_HISTORY_MAX);
        return [
            'success' => true,
            'message' => $live,
            'engineer' => $duty['name'],
            'on_duty' => $duty['relief'] ? 'relief' : 'duty',
            'change' => ['id' => $id, 'status' => $status],
            '_model_source' => 'action',
            '_safe_message' => $safe,
        ];
    }

    /** @return list<array{role: string, content: string}> */
    public static function history(): array
    {
        $hist = $_SESSION['ai_engineer_chat'] ?? [];
        return is_array($hist) ? array_values(array_filter($hist, 'is_array')) : [];
    }

    /** Append one assistant message to the session conversation (for page-driven prompts). */
    public static function appendAssistantMessage(string $text): void
    {
        $hist = self::history();
        $hist[] = ['role' => 'assistant', 'content' => $text];
        $_SESSION['ai_engineer_chat'] = array_slice($hist, -self::CHAT_HISTORY_MAX);
    }

    /** Clear the conversation for this session. */
    public static function clearHistory(): void
    {
        unset($_SESSION['ai_engineer_chat']);
    }

    // --------------------------------------------------------------- notices

    /**
     * Record one notice, deduplicated per key for 6 hours so a repeating
     * fault informs once instead of nagging. Warn and critical notices go out
     * by e-mail outside quiet hours when notice e-mail is on.
     *
     * @return array{id: int} | array{deduped: true} | array{skipped: string}
     */
    public static function notify(string $severity, string $title, string $body,
                                  string $dedupeKey = '', string $source = 'ai-engineer'): array
    {
        if (!self::enabled()) {
            return ['skipped' => 'disabled'];
        }
        if (!in_array($severity, ['info', 'warn', 'critical'], true)) {
            $severity = 'warn';
        }
        $dedupeKey = $dedupeKey !== '' ? substr($dedupeKey, 0, 64) : substr(sha1($severity . '|' . $title), 0, 64);
        $db = getDB();
        $st = $db->prepare(
            'SELECT id FROM ' . self::NOTICES_TABLE . '
             WHERE dedupe_key = ? AND created_at > (NOW() - INTERVAL ' . (int) self::DEDUPE_WINDOW . ' SECOND)
             LIMIT 1'
        );
        $st->execute([$dedupeKey]);
        if ($st->fetchColumn()) {
            return ['deduped' => true];
        }
        $ins = $db->prepare(
            'INSERT INTO ' . self::NOTICES_TABLE . ' (created_at, severity, title, body, source, dedupe_key)
             VALUES (NOW(), ?, ?, ?, ?, ?)'
        );
        $ins->execute([$severity, mb_substr($title, 0, 150), $body, mb_substr($source, 0, 32), $dedupeKey]);
        $id = (int) $db->lastInsertId();
        writeAuditLog('ai-engineer', 'notice', $id, $title, 'create', $_SESSION['user_id'] ?? null);

        $s = self::settings();
        if ($s['notice_email'] && in_array($severity, ['warn', 'critical'], true) && !self::quietHoursNow()) {
            if (self::emailNotice($severity, $title, $body)) {
                $db->prepare('UPDATE ' . self::NOTICES_TABLE . ' SET emailed_at = NOW() WHERE id = ?')->execute([$id]);
            }
        }
        return ['id' => $id];
    }

    /**
     * Read the latest health check results and turn warn/fail results into
     * notices. The core health cron already writes those rows; the plugin does
     * not run its own checks and never duplicates the core e-mails.
     *
     * @return int number of new notices created
     */
    public static function watch(): int
    {
        if (!self::enabled()) {
            return 0;
        }
        require_once self::coreSrc('services/HealthService.php');
        $made = 0;
        try {
            $checks = \HealthService::checks();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($checks as $key => $check) {
            $status = strtolower((string) ($check['status'] ?? ''));
            if (!in_array($status, ['warn', 'fail'], true) || empty($check['checked_at'])) {
                continue;
            }
            $severity = $status === 'fail' ? 'critical' : 'warn';
            $message = trim((string) ($check['message'] ?? ''));
            $res = self::notify(
                $severity,
                ucfirst((string) $key) . ' - ' . strtoupper($status),
                $message !== '' ? $message : ucfirst((string) $key) . ' health check is ' . $status . '.',
                'health:' . (string) $key
            );
            if (isset($res['id'])) {
                $made++;
            }
        }
        return $made;
    }

    /** @return list<array<string, mixed>> newest notices for the pages */
    public static function recentNotices(int $limit = 12): array
    {
        $st = getDB()->prepare(
            'SELECT id, created_at, severity, title, body, read_at, emailed_at
             FROM ' . self::NOTICES_TABLE . ' ORDER BY id DESC LIMIT ' . max(1, min(50, $limit))
        );
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function unreadCount(): int
    {
        try {
            return (int) getDB()->query('SELECT COUNT(*) FROM ' . self::NOTICES_TABLE . ' WHERE read_at IS NULL')->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function markAllRead(): void
    {
        getDB()->exec('UPDATE ' . self::NOTICES_TABLE . ' SET read_at = NOW() WHERE read_at IS NULL');
    }

    /**
     * One concise mail to every active admin, through the portal's own
     * health-alarm template. A mail failure must never break the operation.
     */
    private static function emailNotice(string $severity, string $title, string $body): bool
    {
        try {
            require_once self::coreSrc('services/MailTemplateService.php');
            $db = getDB();
            try {
                $admins = $db->query(
                    "SELECT DISTINCT u.id, u.email FROM sys_users u
                     LEFT JOIN sys_user_roles ur ON ur.user_id = u.id
                     WHERE (u.role = 'admin' OR ur.role_key = 'admin')
                       AND u.email IS NOT NULL AND u.email != '' AND u.is_active = 1
                       AND COALESCE(u.is_device, 0) = 0"
                )->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                $admins = $db->query(
                    "SELECT id, email FROM sys_users
                     WHERE role = 'admin' AND email IS NOT NULL AND email != '' AND is_active = 1"
                )->fetchAll(PDO::FETCH_ASSOC);
            }
            $name = self::settings()['name'];
            $ok = false;
            foreach ($admins as $a) {
                $lang = \MailTemplateService::languageFor($a['email'], (int) $a['id']);
                $blocks = \MailTemplateService::inLanguage($lang, fn() => [
                    'problems' => \MailTemplateService::detailsBlock('', [
                        $name . ' - ' . ucfirst($severity) . ': ' . $title
                            => mb_substr($body, 0, 600),
                    ]),
                ]);
                $res = \MailTemplateService::send('health_alarm', $a['email'], $lang, [
                    'count' => '1',
                    'checks' => $name,
                    'host' => gethostname() ?: 'aipbx',
                    'date' => date('d.m.Y H:i:s'),
                    'portal_link' => '/',
                ], $blocks);
                $ok = $ok || !empty($res['success']);
            }
            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
