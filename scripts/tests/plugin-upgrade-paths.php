<?php

declare(strict_types=1);

/**
 * Plugin schema & upgrade-path verification suite for AiPBX-plugins.
 *
 * Always runs static contract checks (no DB required):
 *  - Every schema-bearing plugin passes AiPBX's PluginManager::parseAndValidatePluginSchemaSql()
 *  - Every CREATE TABLE uses IF NOT EXISTS for idempotent re-sync on upgrade
 *  - No two plugins collide on plg_* table names
 *  - Every plugin with migrations/versions.json validates with PluginSchemaMigrations::load(),
 *    declares its tables in plugin.json, sets requires_aipbx >= 1.82.29, and keeps schema.sql
 *    in sync with added columns.
 *
 * When DB credentials are provided (PLUGIN_UPGRADE_DSN or DB_HOST+DB_NAME), also runs live
 * MariaDB upgrade-path tests:
 *  - Legacy auto-dialer 1.3.6 (without query_key/writeback_key) -> current upgrade with rows
 *  - Populated-table upgrade/re-apply idempotency for every schema-bearing community plugin.
 */

$repoRoot = dirname(__DIR__, 2);
$coreDir = getenv('AIPBX_CORE_DIR') ?: (dirname($repoRoot) . '/AiPBX');
$pluginManagerFile = $coreDir . '/web/src/core/PluginManager.php';
$schemaValidatorFile = $coreDir . '/web/src/core/PluginSchemaValidator.php';
$migrationsFile = $coreDir . '/web/src/core/PluginSchemaMigrations.php';

if ((!is_file($schemaValidatorFile) && !is_file($pluginManagerFile)) || !is_file($migrationsFile)) {
    fwrite(STDERR, "AiPBX core files not found under {$coreDir}\n");
    exit(1);
}

$extractSelfContainedValidator = static function (string $file, string $method): ?callable {
    if (!is_file($file)) {
        return null;
    }
    $source = (string) file_get_contents($file);
    $pattern = '/public static function ' . preg_quote($method, '/') . '\(string \$rawSql\): array\s*\{(.*?)\n    \}/s';
    if (!preg_match($pattern, $source, $match)) {
        return null;
    }
    // Extracted method bodies that call another class cannot run standalone here.
    if (str_contains($match[1], 'PluginSchemaValidator::')) {
        return null;
    }
    /** @var callable(string): list<array{table: string, sql: string}> $fn */
    $fn = eval('return static function (string $rawSql): array {' . $match[1] . "\n};");
    return $fn;
};

$validateSchema = $extractSelfContainedValidator($schemaValidatorFile, 'parseAndValidate')
    ?? $extractSelfContainedValidator($pluginManagerFile, 'parseAndValidatePluginSchemaSql');
if ($validateSchema === null) {
    fwrite(STDERR, "Could not locate self-contained plugin schema validator under {$coreDir}\n");
    exit(1);
}

require_once $migrationsFile;

function assertUpgrade(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$communityDir = $repoRoot . '/plugins/community';
$entries = scandir($communityDir);
assertUpgrade(is_array($entries), "Could not scan {$communityDir}");

/** @var array<string, string> $tableOwners table => plugin slug */
$tableOwners = [];
/** @var array<string, array{dir: string, manifest: array<string, mixed>, statements: list<array{table: string, sql: string}>, tables: list<string>, versions: array<int, array{sql: list<string>, checksum: string}>}> $schemaPlugins */
$schemaPlugins = [];
$staticChecks = 0;

foreach ($entries as $slug) {
    if ($slug === '.' || $slug === '..') {
        continue;
    }
    $pluginDir = $communityDir . '/' . $slug;
    if (!is_dir($pluginDir)) {
        continue;
    }
    $manifestPath = $pluginDir . '/plugin.json';
    assertUpgrade(is_file($manifestPath), "{$slug}: missing plugin.json");
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    assertUpgrade(is_array($manifest), "{$slug}: invalid plugin.json");
    assertUpgrade(($manifest['slug'] ?? '') === $slug, "{$slug}: manifest slug mismatch");
    assertUpgrade(
        is_string($manifest['version'] ?? null) && preg_match('/^\d+\.\d+\.\d+$/', $manifest['version']) === 1,
        "{$slug}: invalid semver version"
    );
    $staticChecks++;

    $schemaFile = '';
    foreach ([$pluginDir . '/schema.sql', $pluginDir . '/migrations/install.sql'] as $candidate) {
        if (is_file($candidate)) {
            $schemaFile = $candidate;
            break;
        }
    }
    if ($schemaFile === '') {
        assertUpgrade(!is_file($pluginDir . '/migrations/versions.json'), "{$slug}: has migrations/versions.json without schema.sql");
        continue;
    }

    $rawSql = (string) file_get_contents($schemaFile);
    $statements = $validateSchema($rawSql);
    assertUpgrade($statements !== [], "{$slug}: schema.sql produced zero statements");
    $tables = array_column($statements, 'table');

    foreach ($statements as $st) {
        assertUpgrade(
            preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', ltrim($st['sql'])) === 1,
            "{$slug}: table {$st['table']} must use CREATE TABLE IF NOT EXISTS for safe upgrades"
        );
        if (isset($tableOwners[$st['table']])) {
            assertUpgrade(false, "{$slug}: table {$st['table']} collides with plugin {$tableOwners[$st['table']]}");
        }
        $tableOwners[$st['table']] = $slug;
        $staticChecks++;
    }

    $versions = PluginSchemaMigrations::load($pluginDir, $tables);
    if ($versions !== []) {
        $declared = $manifest['tables'] ?? [];
        assertUpgrade(
            is_array($declared) && array_diff($tables, $declared) === [],
            "{$slug}: migrations/versions.json requires all schema tables to be declared in plugin.json['tables']"
        );
        $reqAipbx = (string) ($manifest['requires_aipbx'] ?? '');
        assertUpgrade(
            $reqAipbx !== '' && version_compare($reqAipbx, '1.82.29', '>='),
            "{$slug}: migrations/versions.json requires plugin.json['requires_aipbx'] >= 1.82.29 (got '{$reqAipbx}')"
        );

        // Verify every add_column migration also exists in schema.sql so fresh and upgraded installs match.
        $rawVersions = json_decode((string) file_get_contents($pluginDir . '/migrations/versions.json'), true);
        foreach ($rawVersions as $entry) {
            foreach ($entry['steps'] as $step) {
                if (($step['operation'] ?? '') === 'add_column') {
                    $col = (string) $step['name'];
                    assertUpgrade(
                        preg_match('/`?' . preg_quote($col, '/') . '`?\s+[A-Z]+/i', $rawSql) === 1,
                        "{$slug}: migrated column '{$col}' is missing from schema.sql"
                    );
                    $staticChecks++;
                }
            }
        }
    }

    $schemaPlugins[$slug] = [
        'dir' => $pluginDir,
        'manifest' => $manifest,
        'statements' => $statements,
        'tables' => $tables,
        'versions' => $versions,
    ];
}

assertUpgrade(count($schemaPlugins) >= 9, 'Expected at least 9 schema-bearing community plugins.');

$seedSpecs = [
    'ai-engineer' => [
        'table' => 'plg_ai_engineer_notices',
        'insert' => "INSERT INTO `plg_ai_engineer_notices` (`created_at`, `severity`, `title`, `body`, `source`, `dedupe_key`) VALUES (NOW(), 'warn', 'Trunk offline', 'Trunk 1 not registered', 'ai-engineer', 'health:trunks')",
        'where' => "`dedupe_key` = 'health:trunks'",
    ],
    'cnam' => [
        'table' => 'plg_cnam_cache',
        'insert' => "INSERT INTO `plg_cnam_cache` (`caller_number`, `caller_name`, `source`, `created_at`, `expires_at`) VALUES ('+15550001111', 'ACME Corp', 'bulkvs', NOW(), DATE_ADD(NOW(), INTERVAL 7 DAY))",
        'where' => "`caller_number` = '+15550001111'",
    ],
    'hubspot' => [
        'table' => 'plg_hubspot_deliveries',
        'insert' => "INSERT INTO `plg_hubspot_deliveries` (`call_key`, `status`, `remote_id`) VALUES (REPEAT('a', 64), 'sent', 'hs-101')",
        'where' => "`call_key` = REPEAT('a', 64)",
    ],
    'call-mail-notification' => [
        'table' => 'plg_call_mail_calls',
        'insert' => "INSERT INTO `plg_call_mail_calls` (`linkedid`, `data_json`, `extensions_json`, `completed`) VALUES ('1766740502.1', '{}', '{}', 1)",
        'where' => "`linkedid` = '1766740502.1'",
    ],
    'messenger' => [
        'table' => 'plg_msg_pages',
        'insert' => "INSERT INTO `plg_msg_pages` (`page_id`, `page_name`, `label`, `enabled`) VALUES ('100020003000', 'Support Page', 'Main', 1)",
        'where' => "`page_id` = '100020003000'",
    ],
    'sms' => [
        'table' => 'plg_sms_numbers',
        'insert' => "INSERT INTO `plg_sms_numbers` (`number`, `provider`, `label`) VALUES ('+15551234567', 'twilio', 'Support SMS')",
        'where' => "`number` = '+15551234567'",
    ],
    'telegram' => [
        'table' => 'plg_tg_agents',
        'insert' => "INSERT INTO `plg_tg_agents` (`user_id`) VALUES (42)",
        'where' => "`user_id` = 42",
    ],
    'voip-billing' => [
        'table' => 'plg_billing_providers',
        'insert' => "INSERT INTO `plg_billing_providers` (`name`, `provider`, `base_url`, `api_key_encrypted`) VALUES ('Primary Billing', 'clientfence', 'https://billing.example.test', 'enc:test')",
        'where' => "`name` = 'Primary Billing'",
    ],
    'visual-ivr' => [
        'table' => 'plg_visual_ivr_flows',
        'insert' => "INSERT INTO `plg_visual_ivr_flows` (`name`, `description`, `internal_number`, `is_active`, `draft_json`) VALUES ('Main Visual IVR', 'Upgrade test flow', '7901', 1, '{\"nodes\":[]}')",
        'where' => "`internal_number` = '7901'",
    ],
    'whatsapp' => [
        'table' => 'plg_wa_numbers',
        'insert' => "INSERT INTO `plg_wa_numbers` (`phone_number_id`, `display_number`, `waba_id`, `label`, `enabled`) VALUES ('9988776655', '+15559876543', 'waba-1', 'Support WA', 1)",
        'where' => "`phone_number_id` = '9988776655'",
    ],
    'zendesk' => [
        'table' => 'plg_zendesk_deliveries',
        'insert' => "INSERT INTO `plg_zendesk_deliveries` (`call_key`, `status`, `remote_id`) VALUES (REPEAT('b', 64), 'sent', 'zd-202')",
        'where' => "`call_key` = REPEAT('b', 64)",
    ],
];

foreach ($schemaPlugins as $slug => $meta) {
    if ($slug === 'auto-dialer') {
        continue;
    }
    assertUpgrade(isset($seedSpecs[$slug]), "{$slug}: missing seed spec in plugin-upgrade-paths.php");
    assertUpgrade(
        in_array($seedSpecs[$slug]['table'], $meta['tables'], true),
        "{$slug}: seed spec table {$seedSpecs[$slug]['table']} is not created by schema.sql"
    );
    $staticChecks++;
}

// Optional live MariaDB upgrade-path checks
$dsn = getenv('PLUGIN_UPGRADE_DSN') ?: '';
$dbUser = getenv('PLUGIN_UPGRADE_USER') ?: (getenv('DB_USER') ?: '');
$dbPass = getenv('PLUGIN_UPGRADE_PASSWORD') ?: (getenv('DB_PASS') ?: '');
$dbName = getenv('DB_NAME') ?: 'asterisk_test';

if ($dsn === '' && getenv('DB_HOST') && getenv('DB_NAME')) {
    $host = getenv('DB_HOST');
    $port = getenv('DB_PORT') ?: '3306';
    $dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
}

if ($dsn === '') {
    echo "plugin-upgrade-paths: {$staticChecks} static checks passed across " . count($schemaPlugins) . " schema plugins (set PLUGIN_UPGRADE_DSN or DB_HOST+DB_NAME for live MariaDB tests)\n";
    exit(0);
}

if (!defined('DB_NAME')) {
    if (preg_match('/dbname=([^;]+)/i', $dsn, $m)) {
        define('DB_NAME', $m[1]);
    } else {
        define('DB_NAME', $dbName);
    }
}

$db = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Ensure sys_plugin_schema_versions exists when running against a fresh test DB
$db->exec(
    "CREATE TABLE IF NOT EXISTS `sys_plugin_schema_versions` (
        `plugin_slug` VARCHAR(64) NOT NULL,
        `version` INT UNSIGNED NOT NULL,
        `checksum` CHAR(64) NOT NULL,
        `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`plugin_slug`, `version`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$liveChecks = 0;

// Clean any pre-existing plg_* tables owned by our test plugins before starting
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (array_keys($tableOwners) as $tbl) {
    $db->exec("DROP TABLE IF EXISTS `{$tbl}`");
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$db->exec('DELETE FROM `sys_plugin_schema_versions`');

// ---------------------------------------------------------------------------
// Scenario 1: Legacy Auto Dialer 1.3.6 -> Current upgrade with existing rows
// ---------------------------------------------------------------------------
$db->exec("CREATE TABLE `plg_autodial_campaigns` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(120) NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'paused',
    `caller_id` VARCHAR(64) NOT NULL DEFAULT '',
    `max_concurrent` INT NOT NULL DEFAULT 2,
    `queue_free_agent_pacing` TINYINT(1) NOT NULL DEFAULT 1,
    `max_retries` INT NOT NULL DEFAULT 2,
    `retry_interval_sec` INT NOT NULL DEFAULT 300,
    `amd_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `amd_machine_action` VARCHAR(20) NOT NULL DEFAULT 'hangup',
    `amd_machine_sound` VARCHAR(160) NOT NULL DEFAULT '',
    `dest_type` VARCHAR(32) NOT NULL DEFAULT 'queue',
    `dest_id` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$db->exec("CREATE TABLE `plg_autodial_numbers` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `campaign_id` INT NOT NULL,
    `phone_number` VARCHAR(40) NOT NULL,
    `contact_name` VARCHAR(120) NOT NULL DEFAULT '',
    `notes` VARCHAR(255) NOT NULL DEFAULT '',
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `attempts` INT NOT NULL DEFAULT 0,
    `call_result` VARCHAR(32) NOT NULL DEFAULT '',
    `amd_status` VARCHAR(24) NOT NULL DEFAULT '',
    `amd_cause` VARCHAR(64) NOT NULL DEFAULT '',
    `duration` INT NOT NULL DEFAULT 0,
    `uniqueid` VARCHAR(64) NOT NULL DEFAULT '',
    `last_attempt_at` DATETIME DEFAULT NULL,
    `next_attempt_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_camp_status` (`campaign_id`, `status`, `next_attempt_at`),
    INDEX `idx_phone` (`phone_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Exact 1.3.6 schema: NO query_key and NO writeback_key
$db->exec("CREATE TABLE `plg_autodial_campaign_ext` (
    `campaign_id` INT PRIMARY KEY,
    `owner_user_id` INT DEFAULT NULL,
    `manager_users` VARCHAR(500) NOT NULL DEFAULT '',
    `manager_roles` VARCHAR(500) NOT NULL DEFAULT '',
    `source_type` VARCHAR(10) NOT NULL DEFAULT 'text',
    `refresh_min` INT NOT NULL DEFAULT 0,
    `last_refresh_at` DATETIME DEFAULT NULL,
    `last_error` VARCHAR(255) NOT NULL DEFAULT '',
    `webhook` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$db->exec("CREATE TABLE `plg_autodial_number_ext` (
    `number_id` BIGINT PRIMARY KEY,
    `campaign_id` INT NOT NULL,
    `ext_key` VARCHAR(120) NOT NULL,
    `external_id` VARCHAR(120) NOT NULL DEFAULT '',
    `agent` VARCHAR(40) NOT NULL DEFAULT '',
    `reported` TINYINT(1) NOT NULL DEFAULT 0,
    `report_error` VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE KEY `uniq_campaign_key` (`campaign_id`, `ext_key`),
    INDEX `idx_reported` (`reported`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Seed legacy 1.3.6 campaigns (text-list + DB-backed) & numbers
$db->exec("INSERT INTO `plg_autodial_campaigns` (`id`, `name`, `status`, `dest_type`, `dest_id`) VALUES
    (10, 'Legacy Text Campaign', 'paused', 'queue', 'support_q'),
    (11, 'Legacy DB Campaign', 'paused', 'queue', 'support_q')");
$db->exec("INSERT INTO `plg_autodial_campaign_ext` (`campaign_id`, `source_type`, `refresh_min`, `webhook`) VALUES
    (10, 'text', 0, 1),
    (11, 'db', 15, 1)");
$db->exec("INSERT INTO `plg_autodial_numbers` (`id`, `campaign_id`, `phone_number`, `contact_name`, `status`) VALUES
    (100, 10, '+905551112233', 'Alice Legacy', 'pending'),
    (101, 11, '+905554445566', 'Bob Legacy', 'completed')");
$db->exec("INSERT INTO `plg_autodial_number_ext` (`number_id`, `campaign_id`, `ext_key`, `external_id`, `reported`) VALUES
    (100, 10, '+905551112233', '', 0),
    (101, 11, 'crm-42', 'crm-42', 1)");

// Apply current auto-dialer schema + migrations
$ad = $schemaPlugins['auto-dialer'];
foreach ($ad['statements'] as $st) {
    $db->exec($st['sql']);
}
assertUpgrade(PluginSchemaMigrations::pending($db, 'auto-dialer', $ad['versions']) !== [], 'auto-dialer: expected pending migration v1 on legacy 1.3.6 schema');
PluginSchemaMigrations::apply($db, 'auto-dialer', $ad['versions']);
assertUpgrade(PluginSchemaMigrations::pending($db, 'auto-dialer', $ad['versions']) === [], 'auto-dialer: expected 0 pending migrations after apply');

// Verify new columns exist and legacy rows survived intact
$cols = $db->query("SHOW COLUMNS FROM `plg_autodial_campaign_ext`")->fetchAll(PDO::FETCH_COLUMN, 0);
foreach (['query_key', 'writeback_key', 'schedule_days', 'schedule_start_time', 'max_cpm', 'caller_id_pool', 'dtmf_enabled', 'dtmf_optout_digit', 'retry_busy_sec', 'fallback_channel'] as $needCol) {
    assertUpgrade(in_array($needCol, $cols, true), "auto-dialer: {$needCol} missing after 1.3.6 upgrade");
}
$numCols = $db->query("SHOW COLUMNS FROM `plg_autodial_numbers`")->fetchAll(PDO::FETCH_COLUMN, 0);
foreach (['dtmf_digit', 'hangup_cause', 'sip_code', 'ring_sec'] as $needNumCol) {
    assertUpgrade(in_array($needNumCol, $numCols, true), "auto-dialer: {$needNumCol} missing on plg_autodial_numbers after upgrade");
}
$dncExists = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'plg_autodial_dnc'")->fetchColumn();
$attExists = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'plg_autodial_attempts'")->fetchColumn();
assertUpgrade($dncExists === 1 && $attExists === 1, 'auto-dialer: plg_autodial_dnc or plg_autodial_attempts missing after 1.3.6 upgrade');
$attCols = $db->query("SHOW COLUMNS FROM `plg_autodial_attempts`")->fetchAll(PDO::FETCH_COLUMN, 0);
foreach (['hangup_cause', 'sip_code', 'ring_sec', 'uniqueid'] as $needAttCol) {
    assertUpgrade(in_array($needAttCol, $attCols, true), "auto-dialer: {$needAttCol} missing on plg_autodial_attempts after upgrade");
}

$campCount = (int) $db->query("SELECT COUNT(*) FROM `plg_autodial_campaign_ext` WHERE `campaign_id` IN (10, 11)")->fetchColumn();
$numCount = (int) $db->query("SELECT COUNT(*) FROM `plg_autodial_numbers` WHERE `id` IN (100, 101)")->fetchColumn();
assertUpgrade($campCount === 2 && $numCount === 2, 'auto-dialer: legacy 1.3.6 rows lost during upgrade');

// Verify new columns are writable on upgraded legacy rows
$db->prepare("UPDATE `plg_autodial_campaign_ext` SET `query_key` = ?, `writeback_key` = ? WHERE `campaign_id` = 11")
    ->execute(['crm_leads', 'crm_results']);
$row = $db->query("SELECT `query_key`, `writeback_key` FROM `plg_autodial_campaign_ext` WHERE `campaign_id` = 11")->fetch();
assertUpgrade(($row['query_key'] ?? '') === 'crm_leads' && ($row['writeback_key'] ?? '') === 'crm_results', 'auto-dialer: upgraded columns not writable');

// Re-apply idempotency check
foreach ($ad['statements'] as $st) {
    $db->exec($st['sql']);
}
PluginSchemaMigrations::apply($db, 'auto-dialer', $ad['versions']);
assertUpgrade((int) $db->query("SELECT COUNT(*) FROM `plg_autodial_campaign_ext`")->fetchColumn() === 2, 'auto-dialer: idempotent re-apply altered row count');
$liveChecks += 6;

// ---------------------------------------------------------------------------
// Scenario 2: All remaining schema-bearing plugins populated upgrade/re-apply
// ---------------------------------------------------------------------------
foreach ($schemaPlugins as $slug => $meta) {
    if ($slug === 'auto-dialer') {
        continue;
    }
    foreach ($meta['statements'] as $st) {
        $db->exec($st['sql']);
    }
    PluginSchemaMigrations::apply($db, $slug, $meta['versions']);

    assertUpgrade(isset($seedSpecs[$slug]), "{$slug}: missing seed spec in plugin-upgrade-paths.php");
    $spec = $seedSpecs[$slug];
    $db->exec($spec['insert']);

    // Simulate upgrade re-sync on populated tables
    foreach ($meta['statements'] as $st) {
        $db->exec($st['sql']);
    }
    PluginSchemaMigrations::apply($db, $slug, $meta['versions']);
    assertUpgrade(PluginSchemaMigrations::pending($db, $slug, $meta['versions']) === [], "{$slug}: pending migrations remained after apply");

    $kept = (int) $db->query("SELECT COUNT(*) FROM `{$spec['table']}` WHERE {$spec['where']}")->fetchColumn();
    assertUpgrade($kept === 1, "{$slug}: seeded row in {$spec['table']} did not survive schema re-apply");
    $liveChecks++;
}

echo "plugin-upgrade-paths: {$staticChecks} static checks + {$liveChecks} live MariaDB upgrade checks passed across " . count($schemaPlugins) . " schema plugins\n";
