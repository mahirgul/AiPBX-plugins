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

    /** @return array<string, mixed> */
    public static function getAllSettings(string $slug, bool $decrypt = false): array
    {
        return self::$settings;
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

// 5. Turn ledger blocks cross-user replay (IDOR protection) and stores reviewer_source.
$_SESSION['user_id'] = 1;
$turnId = 'turn-12345678';
assertTrue(AiEngineerTurn::begin($turnId, '', 'hello', $duty) === null, 'First owner claims turn.');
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

echo "ai-engineer: all checks passed\n";
