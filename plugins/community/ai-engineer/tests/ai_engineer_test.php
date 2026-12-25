<?php

declare(strict_types=1);

/**
 * Standalone unit tests for the AI VoIP Engineer community plugin (no pdo_sqlite required).
 */

$auditEntries = [];

function writeAuditLog(string $module, string $entity, int|string $id, string $label, string $action, mixed $uid = null): void
{
    global $auditEntries;
    $auditEntries[] = compact('module', 'entity', 'id', 'label', 'action', 'uid');
}

function verifyCSRFToken(string $token): bool
{
    return $token !== '' && hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token);
}

class ExtensionService
{
    /** @var list<array<string, mixed>> */
    public static array $saved = [];

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, message: string}
     */
    public static function saveExtension(array $data): array
    {
        self::$saved[] = $data;
        return ['success' => true, 'message' => 'Extension ' . ($data['extension'] ?? '') . ' saved.'];
    }

    public static function removeExtension(int $userId, string $csrf): array
    {
        return ['success' => true, 'message' => 'Extension removed.'];
    }
}

final class FakeTurnStmt
{
    /** @var array<string, array<string, mixed>> */
    private array $rows;
    private string $sql;
    private mixed $lastResult = false;

    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(string $sql, array &$rows)
    {
        $this->sql = $sql;
        $this->rows = &$rows;
    }

    /** @param list<mixed> $params */
    public function execute(array $params = []): bool
    {
        if (str_starts_with(trim($this->sql), 'INSERT INTO')) {
            $turnId = (string) $params[1];
            if (isset($this->rows[$turnId])) {
                $e = new PDOException('Duplicate entry');
                $e->errorInfo = ['23000', 1062, 'Duplicate entry'];
                // PDOException::$code is string SQLSTATE for constraint violations
                $ref = new ReflectionProperty(Exception::class, 'code');
                $ref->setValue($e, '23000');
                throw $e;
            }
            $this->rows[$turnId] = [
                'user_id' => (int) $params[0],
                'turn_id' => $turnId,
                'action_id' => $params[2],
                'status' => 'processing',
                'response_json' => null,
            ];
            return true;
        }
        if (str_starts_with(trim($this->sql), 'SELECT *')) {
            $turnId = (string) ($params[0] ?? '');
            $this->lastResult = $this->rows[$turnId] ?? false;
            return true;
        }
        if (str_contains($this->sql, 'FROM sys_users WHERE extension = ?')) {
            global $fakeExtensionRows;
            $ext = (string) ($params[0] ?? '');
            $this->lastResult = $fakeExtensionRows[$ext] ?? false;
            return true;
        }
        if (str_starts_with(trim($this->sql), 'UPDATE')) {
            $turnId = (string) $params[count($params) - 1];
            if (isset($this->rows[$turnId])) {
                $this->rows[$turnId]['status'] = 'done';
                $this->rows[$turnId]['response_json'] = $params[0];
                $this->rows[$turnId]['reviewer_source'] = $params[5] ?? '';
            }
            return true;
        }
        $this->lastResult = false;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_ASSOC): mixed
    {
        return $this->lastResult;
    }

    public function fetchColumn(): mixed
    {
        return false;
    }
}

$fakeExtensionRows = [];
$fakeExecQueries = [];
$fakeTurnRows = [];
$fakeDb = new class ($fakeTurnRows) {
    /** @var array<string, array<string, mixed>> */
    public array $rows;

    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(array &$rows)
    {
        $this->rows = &$rows;
    }

    public function prepare(string $query): FakeTurnStmt
    {
        return new FakeTurnStmt($query, $this->rows);
    }

    public function exec(string $query): int|false
    {
        global $fakeExecQueries;
        $fakeExecQueries[] = $query;
        return 0;
    }
};

function getDB(): object
{
    global $fakeDb;
    return $fakeDb;
}

class PluginManager
{
    /** @var array<string, mixed> */
    public static array $settings = ['enabled' => '1', 'name' => 'Aster', 'relief_name' => 'Sage'];

    /** @var array<string, array<string, array<string, mixed>>> */
    public static array $kv = [];

    /** @return array<string, mixed> */
    public static function getAllSettings(string $slug, bool $decrypt = false): array
    {
        return self::$settings;
    }

    /** @return array<string, mixed>|null */
    public static function kvGet(string $slug, string $collection, string $itemKey): ?array
    {
        $value = self::$kv[$slug][$collection][$itemKey] ?? null;
        return is_array($value) ? ['value' => $value] : null;
    }

    public static function kvSet(string $slug, string $collection, string $itemKey, mixed $value): void
    {
        self::$kv[$slug][$collection][$itemKey] = $value;
    }

    /** @return list<array<string, mixed>> */
    public static function kvList(string $slug, string $collection, int $limit = 100): array
    {
        $out = [];
        foreach (self::$kv[$slug][$collection] ?? [] as $key => $value) {
            $out[] = ['key' => $key, 'value' => $value];
        }
        return $out;
    }

    public static function kvDelete(string $slug, string $collection, string $itemKey): bool
    {
        unset(self::$kv[$slug][$collection][$itemKey]);
        return true;
    }
}

class HealthService
{
    /** @var array<string, array<string, mixed>> */
    public static array $checks = [];

    /** @return array<string, array<string, mixed>> */
    public static function checks(): array
    {
        return self::$checks;
    }
}

class CallQualityService
{
    /** @var array<string, mixed> */
    public static array $status = ['capture' => false, 'last_rtcp' => null];
    /** @var list<array<string, mixed>> */
    public static array $summary = [];

    /** @return array<string, mixed> */
    public static function status(): array
    {
        return self::$status;
    }

    /** @return list<array<string, mixed>> */
    public static function summary(int $hours = 24): array
    {
        return self::$summary;
    }
}

class AsteriskHelper
{
    public static ?int $active = null;

    public static function activeCallCount(): ?int
    {
        return self::$active;
    }
}

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// 1. Settings validator accepts multi-account cloud ids and rejects invalid values.
$validate = require dirname(__DIR__) . '/admin/validate-settings.php';
$validate([
    'name' => 'Aster',
    'relief_name' => 'Sage',
    'model_source' => 'cloud:openai_2',
    'relief_model_source' => 'system',
    'relief_hours' => '22:00-07:00',
    'quiet_hours' => '23:00-06:30',
]);
$threw = false;
try {
    $validate([
        'name' => 'Aster',
        'relief_name' => 'Sage',
        'model_source' => 'cloud:bad/source',
        'relief_model_source' => 'system',
        'relief_hours' => '22:00-07:00',
        'quiet_hours' => '22:00-07:00',
    ]);
} catch (RuntimeException $e) {
    $threw = true;
}
assertTrue($threw, 'Invalid cloud model source must be rejected.');

// 2. User page visibility and POST actions require administrator role.
$visible = require dirname(__DIR__) . '/user/visible.php';
$_SESSION = ['user_id' => 2, 'user_role' => 'user', 'csrf_token' => 'tok-123'];
assertTrue($visible(['id' => 2, 'role' => 'user'], ['enabled' => '1']) === false, 'Regular user must not see /apps/ai-engineer.');
assertTrue($visible(['id' => 1, 'role' => 'admin'], ['enabled' => '1']) === true, 'Admin must see /apps/ai-engineer when enabled.');
assertTrue($visible(['id' => 1, 'role' => 'admin'], ['enabled' => '0']) === false, 'Disabled plugin hides /apps/ai-engineer.');

$userAction = require dirname(__DIR__) . '/user/action.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'mark_read', 'csrf_token' => 'tok-123'];
$denied = $userAction('ai-engineer', ['enabled' => '1'], ['id' => 2, 'role' => 'user']);
assertTrue(($denied['json']['success'] ?? true) === false && str_contains((string) ($denied['json']['error'] ?? ''), 'Administrator'), 'Non-admin cannot invoke mark_read or chat.');

// 3. Action planner: direct commands work; negated/conditional/question phrasing is refused.
$duty = ['key' => 'greg', 'name' => 'Aster', 'source' => 'system', 'relief' => false];
$add = AiEngineerActions::plan('Add extension 105 for Jane Doe', $duty);
assertTrue($add !== null && $add['action'] === 'extension.create' && $add['arguments']['extension'] === '105', 'Direct add extension command parsed.');
$del = AiEngineerActions::plan('Delete extension 105', $duty);
assertTrue($del !== null && $del['action'] === 'extension.delete' && $del['arguments']['extension'] === '105', 'Direct delete extension command parsed.');
assertTrue(AiEngineerActions::plan('Please do not delete extension 105, check why it failed', $duty) === null, 'Negated delete must NOT trigger extension.delete.');
assertTrue(AiEngineerActions::plan("Don't remove extension 105", $duty) === null, 'Contraction negation must NOT trigger extension.delete.');
assertTrue(AiEngineerActions::plan('Should I delete extension 105?', $duty) === null, 'Question must NOT trigger extension.delete.');

$ivr = AiEngineerActions::plan('Create IVR named Support on 700: press 1 extension 101, press 2 extension 102', $duty);
assertTrue($ivr !== null && $ivr['action'] === 'ivr.create' && count($ivr['arguments']['options']) === 2, 'Direct IVR rule parsed.');

$oncall = AiEngineerActions::parseModelReply('{"action":"oncall.schedule","arguments":{"title":"Night Duty","days":["mon","tue","wed","thu","fri"],"open":"09:00","close":"17:00","business":"extension:101","oncall":"extension:105","number":"750"}}');
assertTrue($oncall !== null && $oncall['action'] === 'oncall.schedule' && $oncall['arguments']['number'] === '750', 'Model oncall.schedule JSON parsed.');

// 4. extension.create redacts SIP password from safe_message and audit log.
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'admin-csrf-1'];
$exec = AiEngineerActions::execute($add);
assertTrue(!empty($exec['success']), 'extension.create executed.');
$generatedPass = (string) (ExtensionService::$saved[0]['sip_password'] ?? '');
assertTrue(strlen($generatedPass) === 16, 'Generated 16-char SIP password.');
assertTrue(str_contains((string) $exec['message'], $generatedPass), 'Live reply shows one-time SIP password.');
assertTrue(!str_contains((string) ($exec['safe_message'] ?? ''), $generatedPass), 'safe_message redacts SIP password.');
assertTrue(str_contains((string) ($exec['safe_message'] ?? ''), '[shown once]'), 'safe_message marks password as shown once.');
$lastAudit = $auditEntries[array_key_last($auditEntries)];
assertTrue(!str_contains((string) $lastAudit['label'], $generatedPass), 'Audit log must NEVER contain plaintext SIP password.');

// 5. Turn ledger blocks cross-user replay (IDOR protection), relies on migrations/versions.json (no runtime ALTER), and stores reviewer_source.
$_SESSION['user_id'] = 1;
$turnId = 'turn-12345678';
assertTrue(AiEngineerTurn::begin($turnId, '', 'hello', $duty) === null, 'First owner claims turn.');
$schemaProp = new ReflectionProperty(AiEngineerTurn::class, 'schemaChecked');
$schemaProp->setValue(null, false);
$fakeExecQueries = [];
AiEngineerTurn::ensureSchema();
assertTrue($fakeExecQueries === [], 'Runtime ensureSchema must never execute ALTER TABLE under the web DB role.');
$migFile = dirname(__DIR__) . '/migrations/versions.json';
$migJson = is_file($migFile) ? json_decode((string) file_get_contents($migFile), true) : null;
assertTrue(
    is_array($migJson)
    && ($migJson[0]['version'] ?? null) === 1
    && ($migJson[0]['steps'][0]['operation'] ?? null) === 'add_column'
    && ($migJson[0]['steps'][0]['table'] ?? null) === 'plg_ai_engineer_turns'
    && ($migJson[0]['steps'][0]['name'] ?? null) === 'user_id',
    'user_id column upgrade lives declaratively in migrations/versions.json.'
);
AiEngineerTurn::finish($turnId, ['success' => true, 'message' => 'safe answer', 'council' => ['with' => 'Sage', 'reviewed' => true, 'agreed' => true, 'reconciled' => false]], $duty, 'system', 'cloud:openai');
assertTrue(($fakeTurnRows[$turnId]['reviewer_source'] ?? '') === 'cloud:openai', 'reviewer_source is persisted in turn ledger.');
$sameUserReplay = AiEngineerTurn::begin($turnId, '', 'hello', $duty);
assertTrue(is_array($sameUserReplay) && !empty($sameUserReplay['idempotent']), 'Same user gets idempotent replay.');

$_SESSION['user_id'] = 99;
$blockedCrossUser = false;
try {
    AiEngineerTurn::begin($turnId, '', 'hello', $duty);
} catch (RuntimeException $e) {
    $blockedCrossUser = str_contains($e->getMessage(), 'another user');
}
assertTrue($blockedCrossUser, 'Different user must be blocked from replaying another user turn.');

// 6. Council deliberation agree + reconcile paths.
$agree = AiEngineerCouncil::deliberate(
    'Why one-way audio?',
    'context',
    'Check NAT external_media_address.',
    ['name' => 'Aster', 'source' => 'system'],
    ['name' => 'Sage', 'source' => 'cloud:openai'],
    static fn(string $src, string $prompt): string => '{"agree": true, "notes": "Sound."}'
);
assertTrue($agree['reviewed'] && $agree['agreed'] && !$agree['reconciled'], 'Council agree path works.');

$calls = 0;
$reconcile = AiEngineerCouncil::deliberate(
    'Why one-way audio?',
    'context',
    'Restart Asterisk.',
    ['name' => 'Aster', 'source' => 'system'],
    ['name' => 'Sage', 'source' => 'cloud:openai'],
    static function (string $src, string $prompt) use (&$calls): string {
        $calls++;
        return $calls === 1
            ? '{"agree": false, "notes": "Check RTP ports first.", "answer": "Check RTP ports 10000-12999 first."}'
            : 'Check RTP port forwarding (10000-12999 UDP) and external IP before restarting.';
    }
);
assertTrue($reconcile['reviewed'] && $reconcile['agreed'] && $reconcile['reconciled'] && str_contains($reconcile['text'], '10000-12999'), 'Council reconcile path works.');

// 7. Model source resolution: explicit cloud id passes through; "system" falls back cleanly to configured Cloud AI LLM accounts.
assertTrue(AiEngineer::resolveModelSelection('cloud:openai') === 'cloud:openai', 'Explicit cloud:<account> resolves directly.');
if (!class_exists('AiBindingService', false)) {
    eval('class AiBindingService { public static ?string $bound = null; public static function resolve(string $f, string $t, string $s = "global"): ?string { return self::$bound; } }');
}
if (!class_exists('CloudAiService', false)) {
    eval('class CloudAiService { public static array $llm = []; public static function withCap(string $cap): array { return $cap === "llm" ? self::$llm : []; } }');
}
AiBindingService::$bound = null;
CloudAiService::$llm = ['gemini', 'openai'];
assertTrue(AiEngineer::resolveModelSelection('system') === 'cloud:gemini', '"system" falls back to first configured Cloud AI LLM account.');
AiBindingService::$bound = 'cloud:openai';
assertTrue(AiEngineer::resolveModelSelection('system') === 'cloud:openai', '"system" honors legacy assistant/chat binding when configured.');
AiBindingService::$bound = null;
CloudAiService::$llm = [];
$noModelThrew = false;
try {
    AiEngineer::resolveModelSelection('system');
} catch (RuntimeException $e) {
    $noModelThrew = str_contains($e->getMessage(), 'Cloud AI');
}
assertTrue($noModelThrew, '"system" throws clear error when neither binding nor Cloud AI LLM account is configured.');

// 8. Handover documents: brief, systems map and notes save to KV, feed the prompt, and score readiness.
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'admin-csrf-1', 'username' => 'admin'];
$emptyReadiness = AiEngineerReadiness::report();
assertTrue($emptyReadiness['score'] === 0 && in_array('business brief', $emptyReadiness['missing'], true), 'Empty install has readiness 0 with missing handover.');

AiEngineerKnowledge::save('brief', "# Brief\n\n" . str_repeat('We answer calls for dental clinics. ', 20));
AiEngineerKnowledge::save('systems', "# Systems\n\n## 1. What this PBX is for\nMain line.\n\n## 2. Carriers and trunks\nCarrier A.\n\n## 3. Connected systems\nCRM.\n");
AiEngineerKnowledge::save('agents', "# Notes\n\nCarrier drops OPTIONS at 30 s; normal.\n");
assertTrue(AiEngineerKnowledge::status('brief')['exists'], 'Brief exists after save.');
assertTrue(AiEngineerKnowledge::status('systems')['sections'] === 3, 'Systems map counts three template sections.');
$fullReadiness = AiEngineerReadiness::report();
assertTrue($fullReadiness['score'] === 100 && $fullReadiness['missing'] === [], 'Brief + systems + notes gives readiness 100.');

$dutyForPrompt = ['key' => 'greg', 'name' => 'Aster', 'source' => 'system', 'relief' => false];
$prompt = AiEngineer::promptFor('Why do calls drop?', [], $dutyForPrompt);
assertTrue(str_contains($prompt, 'ONBOARDING BRIEF:') && str_contains($prompt, 'SYSTEMS DOCUMENTATION:'), 'Prompt includes the handover documents.');
assertTrue(str_contains($prompt, 'Carrier drops OPTIONS'), 'Prompt includes engineer notes (AGENTS.md).');
assertTrue(str_contains($prompt, 'Observability coverage'), 'Prompt includes the observability block.');

AiEngineerKnowledge::remove('systems');
assertTrue(!AiEngineerKnowledge::exists('systems'), 'Document can be removed.');

// 9. Onboarding: six plain questions write answers into the brief and skip them next time.
AiEngineerKnowledge::save('brief', '# Existing brief\n\nKept text.\n');
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'admin-csrf-1', 'username' => 'admin'];
$start = AiEngineerOnboarding::handle('onboard me');
assertTrue(is_string($start) && str_contains($start, 'Question 1 of 6'), 'onboard me starts the six-question interview.');
$reply = AiEngineerOnboarding::handle('We run a dental clinic and patients call us.');
assertTrue(is_string($reply) && str_contains($reply, 'Question 2 of 6'), 'Answer advances to the next question.');
assertTrue(str_contains(AiEngineerKnowledge::text('brief'), 'Kept text.'), 'Onboarding keeps the existing brief text.');
assertTrue(str_contains(AiEngineerKnowledge::text('brief'), 'dental clinic'), 'Onboarding writes the answer into the brief.');
$question = AiEngineerOnboarding::handle('Why is the trunk down?');
assertTrue($question === null, 'A real question is not swallowed as an onboarding answer.');
$paused = AiEngineerOnboarding::handle('later');
assertTrue(is_string($paused) && str_contains($paused, 'Paused') && !AiEngineerOnboarding::active(), 'later pauses onboarding and keeps answers.');
$resume = AiEngineerOnboarding::handle('onboard me');
assertTrue(is_string($resume) && str_contains($resume, 'Question 2 of 6'), 'Resume skips the answered question.');
AiEngineerOnboarding::cancel();

// 10. Asterisk reference docs: clean, sections, sync with a fake fetcher, search and prompt context.
$md = "---\ntitle: PJSIP through NAT\n---\n\n# PJSIP through NAT\n\nOne-way audio is usually a NAT problem. Check external_media_address and the RTP port range 10000-12999.\n\n## Configuration\n\nSet external_address on the transport so the SDP answers carry the public address.\n";
$cleaned = AiEngineerAsteriskDocs::clean($md);
assertTrue(!str_contains($cleaned, 'title: PJSIP') && str_contains($cleaned, 'One-way audio'), 'Docs clean strips frontmatter and keeps prose.');
$parsed = AiEngineerAsteriskDocs::sections($cleaned, 'PJSIP through NAT');
assertTrue(count($parsed) >= 2, 'Docs sections split at headings.');
$pageBody = $cleaned . '\n\n' . str_repeat('Additional detail about RTP media and NAT traversal for SIP calls. ', 6);
$synced = AiEngineerAsteriskDocs::sync(static fn(string $url): array => ['ok' => true, 'body' => $pageBody, 'error' => '']);
assertTrue($synced['saved'] === count(AiEngineerAsteriskDocs::PAGES), 'Fake fetch fills every curated page.');
$docStatus = AiEngineerAsteriskDocs::status();
assertTrue($docStatus['ready'] && $docStatus['pages'] === $docStatus['catalog'], 'Docs status is ready after sync.');
$hits = AiEngineerAsteriskDocs::search('why is there one-way audio?');
assertTrue($hits !== [] && str_contains($hits[0]['url'], 'docs.asterisk.org'), 'One-way audio question finds a cited Asterisk doc excerpt.');
assertTrue(AiEngineerAsteriskDocs::search('good morning') === [], 'Small talk does not drag docs into the prompt.');
assertTrue(str_contains(AiEngineerAsteriskDocs::contextFor('one-way audio'), 'CC BY-SA 3.0 US'), 'Docs context carries its licence.');
$obs = AiEngineerObservability::report();
assertTrue($obs['score'] > 0 && count($obs['parts']) === 6, 'Observability scores the readable sources.');
AiEngineerAsteriskDocs::remove();
assertTrue(!AiEngineerAsteriskDocs::status()['ready'], 'Docs cache can be removed.');

// 11. Observability reads core health results into the prompt when HealthService exists.
HealthService::$checks = [
    'asterisk' => ['status' => 'ok', 'message' => 'running', 'checked_at' => '2026-12-22 10:00:00'],
    'trunks' => ['status' => 'warn', 'message' => 'Trunk 1 not registered', 'checked_at' => '2026-12-22 10:00:00'],
];
$live = AiEngineerObservability::liveContext();
assertTrue(str_contains($live, 'Trunk 1 not registered'), 'Live health snapshot is injected into the engineer prompt.');
$healthPrompt = AiEngineerObservability::promptContext();
assertTrue(str_contains($healthPrompt, 'warning'), 'Observability prompt notes a warning health state.');

// 12. Admin actions: save_doc and add_note work through the action handler.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'tok-123', 'username' => 'admin'];
$_POST = ['ai_action' => 'save_doc', 'csrf_token' => 'tok-123', 'doc' => 'brief', 'doc_text' => "# Brief\n\n" . str_repeat('Warehouse line forwards to 105. ', 20)];
$adminAction = require dirname(__DIR__) . '/admin/action.php';
$saveRes = $adminAction('ai-engineer', ['enabled' => '1']);
assertTrue(isset($saveRes['message']) && str_contains(AiEngineerKnowledge::text('brief'), 'Warehouse line forwards'), 'Admin save_doc saves the brief.');
$_POST = ['ai_action' => 'add_note', 'csrf_token' => 'tok-123', 'note_title' => 'Test note', 'note_body' => 'Warehouse line forwards to 105.'];
$noteRes = $adminAction('ai-engineer', ['enabled' => '1']);
assertTrue(isset($noteRes['message']) && str_contains(AiEngineerKnowledge::recentLog(), 'Warehouse line forwards to 105.'), 'Admin add_note writes a captain\'s log entry.');
assertTrue(method_exists('AiEngineerAsteriskDocs', 'sync'), 'Docs sync action exists.');

// 13. Opencode settings, models and workspace.
$validate([
    'name' => 'Aster', 'relief_name' => 'Sage',
    'model_source' => 'system', 'relief_model_source' => 'system',
    'relief_hours' => '22:00-07:00', 'quiet_hours' => '22:00-07:00',
    'opencode_mode' => 'automatic',
    'opencode_model' => 'openai/gpt-5.4-mini',
    'relief_opencode_model' => 'opencode/big-pickle',
]);
$badModeThrew = false;
try {
    $validate(['name' => 'Aster', 'relief_name' => 'Sage', 'opencode_mode' => 'wild']);
} catch (RuntimeException $e) {
    $badModeThrew = true;
}
assertTrue($badModeThrew, 'Invalid opencode mode is rejected.');
$badModelThrew = false;
try {
    $validate(['name' => 'Aster', 'relief_name' => 'Sage', 'opencode_model' => 'not a model']);
} catch (RuntimeException $e) {
    $badModelThrew = true;
}
assertTrue($badModelThrew, 'Invalid opencode model is rejected.');
PluginManager::$settings['opencode_mode'] = 'approval';
PluginManager::$settings['opencode_model'] = 'openai/gpt-5.4-mini';
PluginManager::$settings['relief_opencode_model'] = 'xai/grok-4.5';
$ocSettings = AiEngineer::settings();
assertTrue($ocSettings['opencode_mode'] === 'approval', 'Opencode mode is read from settings.');
assertTrue(AiEngineerOpencode::enabled($ocSettings), 'Opencode is enabled in approval mode.');
assertTrue(AiEngineerOpencode::mode(['opencode_mode' => 'disabled']) === 'disabled', 'Disabled mode stays off.');
$reliefDuty = ['key' => 'relief', 'name' => 'Sage', 'source' => 'system', 'relief' => true];
assertTrue(AiEngineerOpencode::DEFAULT_MODEL === AiEngineerOpencode::FREE_MODEL && AiEngineerOpencode::isFreeModel(AiEngineerOpencode::FREE_MODEL), 'The default opencode model is the free model.');
assertTrue(AiEngineerOpencode::isFreeModel('openrouter/nvidia/nemotron-3.5-lightning:free') && !AiEngineerOpencode::isFreeModel('openai/gpt-5.4-mini'), 'Free model detection covers opencode free and OpenRouter :free ids.');
assertTrue(str_contains(AiEngineerOpencode::freeNote(), 'limited') && str_contains(AiEngineerOpencode::freeNote(), 'paid API key'), 'The free-model note says it is limited until a paid key is added.');
$savedOpenAiKey = $_SERVER['OPENAI_API_KEY'] ?? null;
$savedXaiKey = $_SERVER['XAI_API_KEY'] ?? null;
$savedHome = getenv('HOME');
putenv('HOME=/tmp/ai-engineer-no-auth-' . getmypid());
unset($_SERVER['OPENAI_API_KEY'], $_SERVER['XAI_API_KEY']);
putenv('OPENAI_API_KEY');
putenv('XAI_API_KEY');
assertTrue(AiEngineerOpencode::modelFor($duty, $ocSettings) === 'openai/gpt-5.4-mini', 'A paid model is never silently redirected to the free third-party model.');
assertTrue(AiEngineerOpencode::modelFor($reliefDuty, $ocSettings) === 'xai/grok-4.5', 'Relief paid model is never silently redirected to the free third-party model.');
AiEngineerOpencode::$binary = PHP_BINARY;
AiEngineerOpencode::$executor = null;
$noKeyFail = AiEngineerOpencode::run($duty, 'hello', []);
assertTrue(!$noKeyFail['ok'] && str_contains($noKeyFail['error'], 'No API key is configured'), 'Missing key for configured paid model fails closed instead of leaking context to free endpoint.');
AiEngineerOpencode::$binary = null;
$_SERVER['OPENAI_API_KEY'] = 'test-openai-key';
assertTrue(AiEngineerOpencode::modelFor($duty, $ocSettings) === 'openai/gpt-5.4-mini', 'On-duty engineer uses its paid model when the key is set.');
$_SERVER['XAI_API_KEY'] = 'test-xai-key';
assertTrue(AiEngineerOpencode::modelFor($reliefDuty, $ocSettings) === 'xai/grok-4.5', 'Relief engineer can use a different provider when its key is set.');
putenv($savedHome === false ? 'HOME' : 'HOME=' . $savedHome);
if ($savedOpenAiKey === null) { unset($_SERVER['OPENAI_API_KEY']); } else { $_SERVER['OPENAI_API_KEY'] = $savedOpenAiKey; }
if ($savedXaiKey === null) { unset($_SERVER['XAI_API_KEY']); } else { $_SERVER['XAI_API_KEY'] = $savedXaiKey; }
assertTrue(AiEngineerOpencode::validModel('openrouter/x-ai/grok-4.5'), 'Provider names with slashes are valid.');
assertTrue(AiEngineerOpencode::validModel('openrouter/nvidia/nemotron-3.5-lightning:free'), 'OpenRouter free model ids with a colon are valid.');
assertTrue(!AiEngineerOpencode::validModel('bad model'), 'Spaces in a model name are refused.');

$ws = AiEngineerOpencode::makeWorkspace($duty, 'Why do calls drop?', []);
$wsAgents = (string) @file_get_contents($ws . '/AGENTS.md');
$wsCtx = (string) @file_get_contents($ws . '/context/context.md');
$wsConfig = json_decode((string) @file_get_contents($ws . '/opencode.json'), true);
assertTrue(str_contains($wsAgents, 'Never start, stop or restart Asterisk') && str_contains($wsAgents, 'You are Aster'), 'Workspace AGENTS.md holds the rules and persona.');
assertTrue(str_contains($wsCtx, 'ONBOARDING BRIEF:'), 'Workspace context carries the handover.');
assertTrue(str_contains(AiEngineerOpencode::promptFor($duty, 'Why do calls drop?'), 'ONBOARDING BRIEF:'), 'The opencode prompt carries the handover even when the model reads no files.');
assertTrue(($wsConfig['permission']['*'] ?? '') === 'deny' && ($wsConfig['permission']['bash'] ?? '') === 'deny' && ($wsConfig['permission']['edit'] ?? '') === 'deny' && ($wsConfig['permission']['external_directory'] ?? '') === 'deny', 'Workspace config is default-deny for shell, edits, and external paths.');
$_SERVER['OPENCODE_CONFIG_CONTENT'] = '{"permission":{"*":"allow"}}';
$childEnv = AiEngineerOpencode::childEnv($ws);
unset($_SERVER['OPENCODE_CONFIG_CONTENT']);
assertTrue(isset($childEnv['HOME']) && $childEnv['HOME'] !== '', 'Opencode child environment always has a HOME.');
assertTrue(str_contains((string) ($childEnv['OPENCODE_CONFIG_CONTENT'] ?? ''), '"*":"deny"'), 'childEnv overrides OPENCODE_CONFIG_CONTENT with default-deny policy.');
assertTrue(($childEnv['OPENCODE_CONFIG'] ?? '') === $ws . '/opencode.json', 'childEnv pins OPENCODE_CONFIG to the isolated workspace file.');
$oldHome = getenv('HOME');
if ($oldHome !== false && (!is_dir($oldHome) || !is_writable($oldHome))) {
    assertTrue(str_starts_with($childEnv['HOME'], $ws), 'An unwritable HOME falls back inside the job workspace.');
}
$_SERVER['OPENROUTER_API_KEY'] = 'server-env-test';
putenv('AIPBX_INTERNAL_TEST_VAR=fixture-value');
$childEnv = AiEngineerOpencode::childEnv($ws);
assertTrue(($childEnv['OPENROUTER_API_KEY'] ?? '') === 'server-env-test', 'Apache SetEnv provider keys are passed to opencode.');
assertTrue(!array_key_exists('AIPBX_INTERNAL_TEST_VAR', $childEnv), 'Non-allowlisted server environment variables are excluded from opencode child env.');
unset($_SERVER['OPENROUTER_API_KEY']);
putenv('AIPBX_INTERNAL_TEST_VAR');

// 14. Opencode runner: parses the JSON event stream and a change block.
$seenCwd = '';
AiEngineerOpencode::$binary = PHP_BINARY;
AiEngineerOpencode::$executor = static function (array $cmd, string $cwd, int $timeout) use (&$seenCwd): array {
    $seenCwd = $cwd;
    return [0, json_encode(['type' => 'text', 'part' => ['type' => 'text', 'text' => 'The trunk 1 is not registered.']]) . "\n"
        . json_encode(['type' => 'tool', 'part' => ['type' => 'tool', 'tool' => 'read']]) . "\n", ''];
};
$ocRun = AiEngineerOpencode::run($duty, 'Why is the trunk down?', []);
assertTrue($ocRun['ok'] && str_contains($ocRun['answer'], 'trunk 1 is not registered') && $ocRun['tools'] === ['read'], 'Opencode JSON output is parsed with tool names.');
assertTrue($ocRun['plan'] === null, 'A plain diagnosis has no change plan.');
assertTrue($seenCwd !== '' && !is_dir($seenCwd), 'The job workspace is removed after the run.');

AiEngineerOpencode::$executor = static function (): array {
    $text = "I will add that extension.\n\n```json\n{\"action\":\"extension.create\",\"arguments\":{\"extension\":\"105\",\"name\":\"Jane Doe\"}}\n```";
    return [0, json_encode(['type' => 'text', 'part' => ['type' => 'text', 'text' => $text]]), ''];
};
$ocPlanRun = AiEngineerOpencode::run($duty, 'Add extension 105 for Jane Doe', []);
assertTrue($ocPlanRun['ok'] && is_array($ocPlanRun['plan']) && $ocPlanRun['plan']['action'] === 'extension.create', 'Opencode change block becomes a validated plan.');
assertTrue(str_contains($ocPlanRun['reply'], 'I will add that extension') && !str_contains($ocPlanRun['reply'], '```'), 'The change block is stripped from the reply.');
AiEngineerOpencode::$executor = static fn(): array => [1, '', 'model not found'];
$ocFail = AiEngineerOpencode::run($duty, 'hello', []);
assertTrue(!$ocFail['ok'] && str_contains($ocFail['error'], 'model not found'), 'A failed job reports the error.');
assertTrue(AiEngineerOpencode::parseOutput('plain text answer')['text'] === 'plain text answer', 'Plain text output still works.');
$extracted = AiEngineerOpencode::extractPlan("Here is my advice.\n\n```json\n{\"action\":\"not.real\",\"arguments\":{}}\n```");
assertTrue($extracted['plan'] === null && str_contains($extracted['text'], 'Here is my advice'), 'An unsupported action is not turned into a change.');

// 15. Active-call guard and consent words.
assertTrue(AiEngineerChanges::activeCalls(static fn(): int => 3) === 3, 'Active call count is read from the provider.');
assertTrue(AiEngineerChanges::countChannelLines(['PJSIP/101-0001!ctx!101!1!Up!app!101!101!3!0!0!12!101!abc', '2 active calls']) === 1, 'Only channel lines count as active calls.');
$held = AiEngineerChanges::guard('add extension 109', static fn(): int => 2);
assertTrue(!$held['ok'] && $held['active'] === 2 && str_contains($held['note'], 'waits'), 'A change waits while calls are active.');
$free = AiEngineerChanges::guard('add extension 109', static fn(): int => 0);
assertTrue($free['ok'] && $free['active'] === 0, 'A change can apply when no call is active.');
$unknown = AiEngineerChanges::guard('add extension 109', static fn() => null);
assertTrue(!$unknown['ok'] && $unknown['active'] === null, 'Unknown call state also holds the change.');
assertTrue(AiEngineerChanges::explicitDropConsent('drop the calls now'), 'Clear drop consent is accepted.');
assertTrue(AiEngineerChanges::explicitDropConsent('hang up call 3'), 'A named call hangup is accepted.');
assertTrue(!AiEngineerChanges::explicitDropConsent('Why did the call drop yesterday?'), 'Incidental drop wording is not drop consent.');
assertTrue(!AiEngineerChanges::explicitDropConsent('Do not drop the calls'), 'Negated drop words are not consent.');
assertTrue(!AiEngineerChanges::explicitDropConsent('add extension 109'), 'A normal request is not drop consent.');
$consent = AiEngineerChanges::guard('drop the calls now and add extension 109', static fn(): int => 2);
assertTrue($consent['ok'] && $consent['explicit'], 'Explicit consent lets the change through and is recorded.');
$cmdLast = AiEngineerChanges::parseCommand('apply the last change');
assertTrue($cmdLast === ['op' => 'apply', 'id' => ''], 'Plain-language chat can apply the last change.');
$cmdId = AiEngineerChanges::parseCommand('discard change #a3cb0838726d');
assertTrue($cmdId === ['op' => 'discard', 'id' => 'a3cb0838726d'], 'Plain-language chat can discard a named change.');
$cmdUndo = AiEngineerChanges::parseCommand('undo the last change');
assertTrue($cmdUndo === ['op' => 'undo', 'id' => ''], 'Plain-language chat can undo the last change.');
$cmdConsent = AiEngineerChanges::parseCommand('drop the calls now and apply change #a3cb0838726d');
assertTrue($cmdConsent === ['op' => 'apply', 'id' => 'a3cb0838726d'], 'Drop consent can sit in the same message as an apply command.');
assertTrue(AiEngineerChanges::parseCommand('Do not apply change #a3cb0838726d') === null, 'Negated apply words are not a command.');
assertTrue(AiEngineerChanges::parseCommand('apply extension 109') === null, 'A normal change request is not a change command.');
assertTrue(AiEngineerChanges::parseCommand('Should I undo the last change?') === null, 'A question is not a change command.');

// 16. Propose, apply, discard, undo and audit trail.
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'admin-csrf-1', 'username' => 'admin'];
$fakeExtensionRows = [];
$plan105 = AiEngineerActions::build('extension.create', ['extension' => '105', 'name' => 'Jane Doe'], 'opencode');
$rec105 = AiEngineerChanges::propose($plan105, ['question' => 'Add extension 105 for Jane Doe', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'openai/gpt-5.4-mini', 'mode' => 'approval', 'job_id' => 'job-1']);
assertTrue($rec105['status'] === 'pending' && $rec105['before']['extension'] === '105', 'Proposed change is stored pending with its before value.');
$pendingIds = array_column(AiEngineerChanges::pending(), 'id');
assertTrue(in_array($rec105['id'], $pendingIds, true), 'Pending change is listed.');
$heldApply = AiEngineerChanges::apply($rec105['id'], static fn(): int => 1);
assertTrue(empty($heldApply['success']) && !empty($heldApply['pending']), 'Apply is held while a call is active.');
$applied105 = AiEngineerChanges::apply($rec105['id'], static fn(): int => 0);
assertTrue(!empty($applied105['success']) && ($applied105['change']['status'] ?? '') === 'applied', 'Apply runs through AiEngineerActions when calls are clear.');
assertTrue(($applied105['change']['after']['active_calls'] ?? null) === 0 && ($applied105['change']['after']['summary'] ?? '') !== '', 'Applied change records its after value.');
$latestSavedPass = (string) (ExtensionService::$saved[array_key_last(ExtensionService::$saved)]['sip_password'] ?? '');
assertTrue($latestSavedPass !== '' && str_contains((string) ($applied105['message'] ?? ''), $latestSavedPass), 'Live apply reply shows one-time SIP password.');
$stored105 = AiEngineerChanges::get($rec105['id']);
assertTrue(is_array($stored105) && !str_contains((string) ($stored105['result'] ?? ''), $latestSavedPass) && str_contains((string) ($stored105['result'] ?? ''), '[shown once]'), 'Persisted change record never stores plaintext SIP password in sys_plugin_kv.');
$fakeExtensionRows['105'] = ['id' => 55, 'full_name' => 'Jane Doe'];
$undone105 = AiEngineerChanges::undo($rec105['id'], static fn(): int => 0);
assertTrue(!empty($undone105['success']) && ($undone105['change']['status'] ?? '') === 'undone', 'Applied change can be undone through the core service.');
assertTrue(empty(AiEngineerChanges::apply($rec105['id'], static fn(): int => 0)['success']), 'An undone change cannot be applied again.');

$plan106 = AiEngineerActions::build('extension.create', ['extension' => '106', 'name' => 'Sam'], 'opencode');
$rec106 = AiEngineerChanges::propose($plan106, ['question' => 'Add extension 106 for Sam', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'openai/gpt-5.4-mini', 'mode' => 'approval']);
$discarded = AiEngineerChanges::discard($rec106['id']);
assertTrue(!empty($discarded['success']) && (AiEngineerChanges::get($rec106['id'])['status'] ?? '') === 'discarded', 'A pending change can be discarded.');
$rec107 = AiEngineerChanges::propose($plan106, ['question' => 'drop the calls now and add extension 106', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'openai/gpt-5.4-mini', 'mode' => 'automatic']);
$staleApply = AiEngineerChanges::apply($rec107['id'], static fn(): int => 2);
assertTrue(empty($staleApply['success']) && !empty($staleApply['pending']), 'Stale consent in proposal question must NEVER bypass active-call guard on later apply.');
$consentApply = AiEngineerChanges::apply($rec107['id'], static fn(): int => 2, 'drop the calls now and apply change #' . $rec107['id']);
assertTrue(!empty($consentApply['success']) && !empty($consentApply['change']['explicit_calls_ok']), 'Explicit drop consent on the apply request is recorded on the change row.');
$plan109 = AiEngineerActions::build('extension.create', ['extension' => '109', 'name' => 'Pat'], 'opencode');
$rec109 = AiEngineerChanges::propose($plan109, ['question' => 'Add extension 109 for Pat', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'opencode/big-pickle', 'mode' => 'approval']);
$requestConsent = AiEngineerChanges::apply($rec109['id'], static fn(): int => 2, 'drop the calls now and apply change #' . $rec109['id']);
assertTrue(!empty($requestConsent['success']) && !empty($requestConsent['change']['explicit_calls_ok']), 'Consent in the apply message lets a held change through and is recorded.');
$rec110 = AiEngineerChanges::propose(AiEngineerActions::build('extension.create', ['extension' => '110', 'name' => 'Lee'], 'opencode'), ['question' => 'Add extension 110 for Lee', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'opencode/big-pickle', 'mode' => 'approval']);
assertTrue((AiEngineerChanges::latest('pending')['id'] ?? '') === $rec110['id'], 'Latest pending change is found for chat commands.');
$requestHeld = AiEngineerChanges::apply($rec110['id'], static fn(): int => 1, 'apply the last change');
assertTrue(empty($requestHeld['success']) && !empty($requestHeld['pending']), 'A chat apply without consent still waits while calls are active.');
$changeAudit = array_values(array_filter($auditEntries, static fn(array $a): bool => $a['entity'] === 'opencode.change'));
assertTrue(count($changeAudit) >= 5, 'Every change step writes to the audit log.');
assertTrue(!empty(AiEngineerChanges::recent(20)) && AiEngineerChanges::describe($rec105) === 'Add extension 105 for Jane Doe', 'Recent changes are listed with plain descriptions.');

// 17. Job audit rows and admin change actions.
AiEngineerOpencode::logJob(['id' => 'abcdef123456', 'engineer' => 'Aster', 'model' => 'opencode/big-pickle', 'mode' => 'approval', 'question' => 'Why is trunk 1 down?', 'status' => 'answered', 'tools' => ['read']]);
$jobs = AiEngineerOpencode::recentJobs(5);
assertTrue($jobs !== [] && $jobs[0]['id'] === 'abcdef123456' && $jobs[0]['tools'] === ['read'], 'Opencode job row is stored with tools and model.');
$jobAudit = array_values(array_filter($auditEntries, static fn(array $a): bool => $a['entity'] === 'opencode'));
assertTrue($jobAudit !== [], 'Opencode job writes to the core audit log.');
$plan108 = AiEngineerActions::build('extension.create', ['extension' => '108', 'name' => 'Pat'], 'opencode');
$rec108 = AiEngineerChanges::propose($plan108, ['question' => 'Add extension 108', 'engineer' => 'Aster', 'engineer_key' => 'greg', 'model' => 'openai/gpt-5.4-mini', 'mode' => 'approval']);
$_POST = ['ai_action' => 'discard_change', 'csrf_token' => 'tok-123', 'change_id' => $rec108['id']];
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'tok-123', 'username' => 'admin'];
$discardRes = $adminAction('ai-engineer', ['enabled' => '1']);
assertTrue(isset($discardRes['message']) && (AiEngineerChanges::get($rec108['id'])['status'] ?? '') === 'discarded', 'Admin discard_change action discards the change.');
assertTrue(method_exists('AiEngineerChanges', 'apply') && method_exists('AiEngineerChanges', 'undo'), 'Admin Apply and Undo actions exist.');
AiEngineerOpencode::$executor = null;
AiEngineerOpencode::$binary = null;

// 18. Security & runtime regressions: AsteriskHelper activeCalls, non-admin guard, and missing change command id.
AsteriskHelper::$active = null;
assertTrue(AiEngineerChanges::activeCalls() === null, 'activeCalls returns null when AsteriskHelper reports unknown.');
AsteriskHelper::$active = 2;
assertTrue(AiEngineerChanges::activeCalls() === 2, 'activeCalls delegates to core AsteriskHelper.');
AsteriskHelper::$active = null;

$_SESSION = ['user_id' => 2, 'user_role' => 'user', 'csrf_token' => 'tok-user'];
$nonAdminApply = AiEngineerChanges::apply($rec108['id'], static fn(): int => 0);
assertTrue(empty($nonAdminApply['success']) && str_contains((string) ($nonAdminApply['error'] ?? ''), 'Administrator'), 'Non-admin cannot invoke AiEngineerChanges::apply.');

$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'tok-123', 'username' => 'admin'];
PluginManager::$settings['opencode_mode'] = 'disabled';
$missingCmd = AiEngineer::chatSend('apply change #deadbeef', 'turn-missing-cmd-1');
assertTrue(!empty($missingCmd['success']) && ($missingCmd['change']['id'] ?? null) === 'deadbeef' && ($missingCmd['change']['status'] ?? '') === 'missing', 'Missing change id command preserves the requested id cleanly.');
assertTrue(str_contains((string) ($missingCmd['message'] ?? ''), 'AI -> AI Engineer -> Engineer') && !str_contains((string) ($missingCmd['message'] ?? ''), 'Integrations -> AI Engineer'), 'Missing change hint points to AI -> AI Engineer -> Engineer.');

// 19. Regression [H3]: Fallback/disabled chat change requests ALWAYS route through AiEngineerChanges (never direct execute).
$_SESSION = ['user_id' => 1, 'user_role' => 'admin', 'csrf_token' => 'tok-123', 'username' => 'admin'];
$savedBefore = count(ExtensionService::$saved);
PluginManager::$settings['opencode_mode'] = 'disabled';
$disabledRes = AiEngineer::chatSend('Add extension 112 for Alex Smith', 'turn-h3-disabled-1');
assertTrue(!empty($disabledRes['success']), 'Disabled mode change request succeeds.');
assertTrue(($disabledRes['change']['status'] ?? '') === 'proposed' && ($disabledRes['change']['action'] ?? '') === 'extension.create', 'Disabled mode proposes change instead of applying directly.');
assertTrue(count(ExtensionService::$saved) === $savedBefore, 'Disabled mode must NOT call ExtensionService::saveExtension directly.');
assertTrue(str_contains((string) ($disabledRes['message'] ?? ''), 'AI -> AI Engineer -> Engineer') && !str_contains((string) ($disabledRes['message'] ?? ''), 'Integrations -> AI Engineer'), 'Proposal hint points to AI -> AI Engineer -> Engineer.');
$disabledId = (string) ($disabledRes['change']['id'] ?? '');
assertTrue($disabledId !== '' && (AiEngineerChanges::get($disabledId)['status'] ?? '') === 'pending', 'Disabled mode proposal is stored pending in AiEngineerChanges.');

// Applying that pending proposal still enforces active-call guard and records Undo snapshot.
AsteriskHelper::$active = 1;
$heldChatApply = AiEngineer::chatSend('apply change #' . $disabledId, 'turn-h3-disabled-held-1');
assertTrue(!empty($heldChatApply['success']) && ($heldChatApply['change']['status'] ?? '') === 'pending', 'Apply via chat holds while calls are active.');
assertTrue(count(ExtensionService::$saved) === $savedBefore, 'Held apply must NOT call ExtensionService::saveExtension.');
AsteriskHelper::$active = 0;
$okChatApply = AiEngineer::chatSend('apply change #' . $disabledId, 'turn-h3-disabled-apply-1');
assertTrue(!empty($okChatApply['success']) && ($okChatApply['change']['status'] ?? '') === 'applied', 'Apply via chat succeeds when 0 calls are active.');
assertTrue(count(ExtensionService::$saved) === $savedBefore + 1, 'Approved apply executes ExtensionService::saveExtension once.');
assertTrue((AiEngineerChanges::get($disabledId)['status'] ?? '') === 'applied', 'Applied change is recorded for Undo.');

// Approval mode with opencode unavailable (fallback) also proposes instead of executing directly.
$savedBefore = count(ExtensionService::$saved);
PluginManager::$settings['opencode_mode'] = 'approval';
AiEngineerOpencode::$binary = '';
$approvalFallback = AiEngineer::chatSend('Add extension 113 for Mia Jones', 'turn-h3-approval-fallback-1');
assertTrue(!empty($approvalFallback['success']) && ($approvalFallback['change']['status'] ?? '') === 'proposed', 'Approval-mode fallback proposes change without applying.');
assertTrue(count(ExtensionService::$saved) === $savedBefore, 'Approval-mode fallback must NOT bypass approval gate.');
assertTrue((AiEngineerChanges::get((string) ($approvalFallback['change']['id'] ?? ''))['status'] ?? '') === 'pending', 'Approval-mode fallback proposal stays pending.');

// Automatic mode fallback routes through AiEngineerChanges::apply() with active-call guard & Undo.
$savedBefore = count(ExtensionService::$saved);
PluginManager::$settings['opencode_mode'] = 'automatic';
AsteriskHelper::$active = 2;
$autoHeld = AiEngineer::chatSend('Add extension 114 for Sam Lee', 'turn-h3-auto-held-1');
assertTrue(!empty($autoHeld['success']) && ($autoHeld['change']['status'] ?? '') === 'held', 'Automatic-mode fallback holds when calls are active.');
assertTrue(count(ExtensionService::$saved) === $savedBefore, 'Automatic-mode fallback must NOT mutate DB while calls are active.');
assertTrue(str_contains((string) ($autoHeld['message'] ?? ''), 'AI -> AI Engineer -> Engineer'), 'Held automatic fallback points to AI -> AI Engineer -> Engineer.');

AsteriskHelper::$active = 0;
$autoApplied = AiEngineer::chatSend('Add extension 115 for Nora Kim', 'turn-h3-auto-apply-1');
assertTrue(!empty($autoApplied['success']) && ($autoApplied['change']['status'] ?? '') === 'applied', 'Automatic-mode fallback applies via guard when 0 calls active.');
assertTrue(count(ExtensionService::$saved) === $savedBefore + 1, 'Automatic-mode fallback executes through core service once.');
$autoId = (string) ($autoApplied['change']['id'] ?? '');
$autoPass = (string) (ExtensionService::$saved[array_key_last(ExtensionService::$saved)]['sip_password'] ?? '');
assertTrue($autoPass !== '' && str_contains((string) ($autoApplied['message'] ?? ''), $autoPass), 'Automatic fallback live reply shows one-time SIP password.');
assertTrue(!str_contains((string) ($fakeTurnRows['turn-h3-auto-apply-1']['response_json'] ?? ''), $autoPass), 'Automatic fallback turn ledger never persists plaintext SIP password.');
assertTrue((AiEngineerChanges::get($autoId)['status'] ?? '') === 'applied', 'Automatic fallback change is recorded for Undo.');

// Destructive extension.delete is NEVER auto-applied even in automatic mode with 0 calls active.
$fakeExtensionRows['115'] = ['id' => 115, 'full_name' => 'Nora Kim'];
$autoDelete = AiEngineer::chatSend('Delete extension 115', 'turn-aie2-auto-delete-1');
assertTrue(!empty($autoDelete['success']) && ($autoDelete['change']['status'] ?? '') === 'proposed', 'Destructive extension.delete stays proposed even in automatic mode.');

AiEngineerOpencode::$binary = null;
AsteriskHelper::$active = null;
PluginManager::$settings['opencode_mode'] = 'disabled';

// 20. Regression [L7]: childEnv preserves preconfigured writable XDG_DATA_HOME / XDG_CONFIG_HOME when HOME is non-writable.
$xdgBase = sys_get_temp_dir() . '/ai-engineer-xdg-test-' . bin2hex(random_bytes(4));
$xdgWs = $xdgBase . '/ws';
$xdgData = $xdgBase . '/data';
$xdgConfig = $xdgBase . '/config';
$xdgMissingCache = $xdgBase . '/no-such-cache';
$unwritableHome = $xdgBase . '/no-such-home';
mkdir($xdgWs, 0700, true);
mkdir($xdgData . '/opencode', 0700, true);
mkdir($xdgConfig, 0700, true);
file_put_contents($xdgData . '/opencode/auth.json', '{"openai":{"type":"api"}}');

$envKeys = ['HOME', 'XDG_DATA_HOME', 'XDG_CONFIG_HOME', 'XDG_CACHE_HOME'];
$savedEnv = [];
$savedServer = [];
foreach ($envKeys as $k) {
    $savedEnv[$k] = getenv($k);
    $savedServer[$k] = array_key_exists($k, $_SERVER) ? $_SERVER[$k] : null;
}
try {
    $_SERVER['HOME'] = $unwritableHome;
    putenv('HOME=' . $unwritableHome);
    $_SERVER['XDG_DATA_HOME'] = $xdgData;
    putenv('XDG_DATA_HOME=' . $xdgData);
    $_SERVER['XDG_CONFIG_HOME'] = $xdgConfig;
    putenv('XDG_CONFIG_HOME=' . $xdgConfig);
    $_SERVER['XDG_CACHE_HOME'] = $xdgMissingCache;
    putenv('XDG_CACHE_HOME=' . $xdgMissingCache);

    $envOut = AiEngineerOpencode::childEnv($xdgWs);
    assertTrue($envOut['HOME'] === $xdgWs . '/home', 'Non-writable HOME falls back inside job workspace.');
    assertTrue($envOut['XDG_DATA_HOME'] === $xdgData, 'Preconfigured writable XDG_DATA_HOME is preserved when HOME is non-writable.');
    assertTrue($envOut['XDG_CONFIG_HOME'] === $xdgConfig, 'Preconfigured writable XDG_CONFIG_HOME is preserved when HOME is non-writable.');
    assertTrue($envOut['XDG_CACHE_HOME'] === $xdgWs . '/home/.cache', 'Non-writable XDG_CACHE_HOME falls back to workspace cache dir.');
    assertTrue(AiEngineerOpencode::hasRealKey('openai/gpt-5.4-mini'), 'hasRealKey detects provisioned auth.json in XDG_DATA_HOME.');
} finally {
    foreach ($envKeys as $k) {
        if ($savedEnv[$k] === false) {
            putenv($k);
        } else {
            putenv($k . '=' . $savedEnv[$k]);
        }
        if ($savedServer[$k] === null) {
            unset($_SERVER[$k]);
        } else {
            $_SERVER[$k] = $savedServer[$k];
        }
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($xdgBase, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($xdgBase);
}

echo "ai-engineer: all checks passed\n";
