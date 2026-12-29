<?php

declare(strict_types=1);

// Resolve core services through the host loader, independent of the plugin installation path.
$coreSrc = dirname((string)(new ReflectionClass('PluginManager'))->getFileName(), 2);
require_once $coreSrc . '/helpers.php';
require_once $coreSrc . '/asterisk_helper.php';
require_once $coreSrc . '/services/AsteriskSettingsService.php';
require_once $coreSrc . '/sync/DialplanDestinationBuilder.php';
require_once $coreSrc . '/services/WebhookService.php';
require_once __DIR__ . '/lib/NumberParser.php';
require_once __DIR__ . '/lib/CampaignPolicy.php';
require_once __DIR__ . '/lib/DispositionClassifier.php';

/**
 * Core service for the `auto-dialer` plugin.
 *
 * Uses `plg_autodial_campaigns` and `plg_autodial_numbers` tables created via `schema.sql`.
 */
final class AutoDialerService
{
    public const ALLOWED_DEST_TYPES = [
        'queue',
        'ivr',
        'extension',
        'ring_group',
        'announcement',
        'ai_app',
    ];

    /** Destinations where AI talks with the person called: it should know who that is. */
    public const AI_DEST_TYPES = ['ai_app'];

    /**
     * Ensure the plugin's `plg_*` tables exist.
     */
    public static function ensureSchema(): void
    {
        if (class_exists('PluginManager')) {
            PluginManager::applyPluginSchema('auto-dialer', __DIR__);
        }
    }

    /**
     * Return all campaigns with aggregated number counts.
     *
     * @return list<array<string, mixed>>
     */
    public static function listCampaigns(): array
    {
        self::ensureSchema();
        $db = getDB();
        $sql = "SELECT c.*,
                    COUNT(n.id) AS total_numbers,
                    SUM(CASE WHEN n.status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN n.status IN ('dialing', 'answered') THEN 1 ELSE 0 END) AS dialing_count,
                    SUM(CASE WHEN n.status = 'review' THEN 1 ELSE 0 END) AS review_count,
                    SUM(CASE WHEN n.status = 'dialing' AND n.call_result = 'AMI_UNCONFIRMED' THEN 1 ELSE 0 END) AS ami_unconfirmed_count,
                    SUM(CASE WHEN n.status IN ('pending', 'failed') AND n.call_result = 'AMI_UNAVAILABLE' THEN 1 ELSE 0 END) AS ami_unavailable_count,
                    SUM(CASE WHEN n.status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN n.status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
                    SUM(CASE WHEN n.status = 'dnc' THEN 1 ELSE 0 END) AS dnc_count,
                    SUM(CASE WHEN n.dtmf_digit <> '' AND n.dtmf_digit <> 'TIMEOUT' THEN 1 ELSE 0 END) AS dtmf_count,
                    SUM(CASE WHEN n.amd_status = 'HUMAN' THEN 1 ELSE 0 END) AS human_count,
                    SUM(CASE WHEN n.amd_status = 'MACHINE' THEN 1 ELSE 0 END) AS machine_count
                FROM plg_autodial_campaigns c
                LEFT JOIN plg_autodial_numbers n ON n.campaign_id = c.id
                GROUP BY c.id
                ORDER BY c.id DESC";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getCampaign(int $id): ?array
    {
        self::ensureSchema();
        $stmt = getDB()->prepare('SELECT * FROM plg_autodial_campaigns WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Create a new campaign and sync the dialplan immediately.
     *
     * @param array<string, mixed> $input
     */
    public static function createCampaign(array $input): int
    {
        self::ensureSchema();
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Campaign name is required.');
        }

        $destType = (string)($input['dest_type'] ?? 'queue');
        if (!in_array($destType, self::ALLOWED_DEST_TYPES, true)) {
            $destType = 'queue';
        }
        $destId = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)($input['dest_id'] ?? '')));
        if ($destId === '') {
            throw new \InvalidArgumentException('Please select a target destination.');
        }

        $callerId = preg_replace('/[^0-9+]/', '', trim((string)($input['caller_id'] ?? '')));
        $maxConcurrent = max(1, min(50, (int)($input['max_concurrent'] ?? 2)));
        $queuePacing = !empty($input['queue_free_agent_pacing']) ? 1 : 0;
        $maxRetries = max(0, min(10, (int)($input['max_retries'] ?? 2)));
        $retryInterval = max(30, min(86400, (int)($input['retry_interval_sec'] ?? 300)));
        $amdEnabled = !empty($input['amd_enabled']) ? 1 : 0;
        $amdAction = (($input['amd_machine_action'] ?? 'hangup') === 'play_sound') ? 'play_sound' : 'hangup';
        $amdSound = preg_replace('/[^a-zA-Z0-9_\/-]/', '', trim((string)($input['amd_machine_sound'] ?? '')));

        self::ensureSchema();
        self::validateCampaignExt($input);

        $db = getDB();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                "INSERT INTO plg_autodial_campaigns
                 (name, status, caller_id, max_concurrent, queue_free_agent_pacing, max_retries, retry_interval_sec, amd_enabled, amd_machine_action, amd_machine_sound, dest_type, dest_id)
                 VALUES (?, 'paused', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                mb_substr($name, 0, 120),
                $callerId,
                $maxConcurrent,
                $queuePacing,
                $maxRetries,
                $retryInterval,
                $amdEnabled,
                $amdAction,
                $amdSound,
                $destType,
                $destId,
            ]);
            $campId = (int)$db->lastInsertId();

            self::saveCampaignExt($campId, $input, isset($input['_owner']) ? (int)$input['_owner'] : null, false);

            // Optional bulk numbers submitted during campaign creation
            if (!empty($input['numbers_bulk'])) {
                self::importNumbersFromText($campId, (string)$input['numbers_bulk']);
            }
            if ($ownTx && $db->inTransaction()) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        self::syncDialplan();
        return $campId;
    }

    public static function setCampaignStatus(int $campaignId, string $status): void
    {
        if (!in_array($status, ['running', 'paused', 'completed'], true)) {
            return;
        }
        $stmt = getDB()->prepare('UPDATE plg_autodial_campaigns SET status = ? WHERE id = ?');
        $stmt->execute([$status, $campaignId]);
        if ($status === 'running' && self::campaignExt($campaignId)['source_type'] === 'db') {
            self::importFromDb($campaignId);
        }
        self::syncDialplan();
    }

    public static function deleteCampaign(int $campaignId): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM plg_autodial_attempts WHERE campaign_id = ?')->execute([$campaignId]);
            $db->prepare('DELETE FROM plg_autodial_numbers WHERE campaign_id = ?')->execute([$campaignId]);
            $db->prepare('DELETE FROM plg_autodial_number_ext WHERE campaign_id = ?')->execute([$campaignId]);
            $db->prepare('DELETE FROM plg_autodial_campaign_ext WHERE campaign_id = ?')->execute([$campaignId]);
            $db->prepare('DELETE FROM plg_autodial_campaigns WHERE id = ?')->execute([$campaignId]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        self::syncDialplan();
    }

    public static function resetCampaignNumbers(int $campaignId, bool $onlyFailed = true): int
    {
        $db = getDB();
        $db->prepare("UPDATE plg_autodial_campaigns SET status = 'paused' WHERE id = ?")->execute([$campaignId]);
        if ($onlyFailed) {
            $stmt = $db->prepare(
                "UPDATE plg_autodial_numbers
                 SET status = 'pending', attempts = 0, call_result = '', amd_status = '', amd_cause = '', dtmf_digit = '',
                     hangup_cause = 0, sip_code = '', ring_sec = 0, next_attempt_at = NULL
                 WHERE campaign_id = ? AND status = 'failed'"
            );
        } else {
            $stmt = $db->prepare(
                "UPDATE plg_autodial_numbers
                 SET status = 'pending', attempts = 0, call_result = '', amd_status = '', amd_cause = '', dtmf_digit = '',
                     hangup_cause = 0, sip_code = '', ring_sec = 0, duration = 0, next_attempt_at = NULL
                 WHERE campaign_id = ? AND status NOT IN ('dialing', 'answered', 'review', 'reviewed', 'dnc')"
            );
        }
        $stmt->execute([$campaignId]);
        // A number called again reports its new result again.
        $db->prepare("UPDATE plg_autodial_number_ext e JOIN plg_autodial_numbers n ON n.id = e.number_id
                      SET e.reported = 0, e.report_error = '', e.agent = '' WHERE e.campaign_id = ? AND n.status = 'pending'")
           ->execute([$campaignId]);
        return $stmt->rowCount();
    }

    public static function closeAttemptReview(int $campaignId, int $numberId, int $attempt): bool
    {
        $stmt = getDB()->prepare(
            "UPDATE plg_autodial_numbers SET status = 'reviewed'
             WHERE campaign_id = ? AND id = ? AND attempts = ? AND status = 'review'"
        );
        $stmt->execute([$campaignId, $numberId, $attempt]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Parse lines of `number[,contact_name[,notes]]` and add them; a number already in the
     * campaign is not added again.
     */
    public static function importNumbersFromText(int $campaignId, string $rawText): int
    {
        self::ensureSchema();
        require_once __DIR__ . '/lib/NumberParser.php';

        if (strlen($rawText) > AutoDialerNumberParser::MAX_INPUT_BYTES) {
            throw new \InvalidArgumentException('Number list exceeds maximum allowed size (4 MB).');
        }

        $serviceEnforced = class_exists('PluginManager', false)
            && method_exists('PluginManager', 'isServiceEnforced')
            && method_exists('PluginManager', 'callServiceHook')
            && PluginManager::isServiceEnforced('auto-dialer');

        if ($serviceEnforced) {
            $resp = PluginManager::callServiceHook('auto-dialer', 'parseNumbers', ['raw_text' => $rawText]);
            if (!is_array($resp) || empty($resp['ok']) || !isset($resp['rows']) || !is_array($resp['rows'])) {
                throw new \RuntimeException((string) ($resp['error'] ?? 'Isolated Auto Dialer number parser failed.'));
            }
            $rows = $resp['rows'];
        } else {
            $rows = AutoDialerNumberParser::parseText($rawText);
        }

        if (count($rows) > AutoDialerNumberParser::MAX_ROWS) {
            throw new \InvalidArgumentException('Number list exceeds maximum allowed row count (' . AutoDialerNumberParser::MAX_ROWS . ').');
        }

        $added = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (self::addNumber($campaignId, (string) ($row['phone'] ?? ''), (string) ($row['name'] ?? ''), (string) ($row['notes'] ?? ''))) {
                $added++;
            }
        }
        return $added;
    }

    /**
     * One number into a campaign. Its key is the external id, else the number: a key the
     * campaign already has is skipped (a database source read again adds only new rows).
     */
    public static function addNumber(int $campaignId, string $rawPhone, string $name = '', string $notes = '', string $externalId = ''): bool
    {
        require_once __DIR__ . '/lib/NumberParser.php';
        $phone = AutoDialerNumberParser::normalizeDialablePhone($rawPhone);
        if ($phone === '') {
            return false;
        }
        $rawExternalId = trim($externalId);
        $externalId = mb_substr($rawExternalId, 0, 120);
        if ($rawExternalId !== '') {
            $key = mb_strlen($rawExternalId) <= 117
                ? 'id:' . $rawExternalId
                : 'ih:' . hash('sha256', $rawExternalId);
        } else {
            $key = 'tel:' . mb_substr($phone, 0, 116);
        }
        $db = getDB();
        $seen = $db->prepare('SELECT 1 FROM plg_autodial_number_ext WHERE campaign_id = ? AND ext_key = ?');
        $seen->execute([$campaignId, $key]);
        if ($seen->fetchColumn()) {
            return false;
        }
        if ($externalId === '') {
            // Numbers added before 1.3 have no key row.
            $old = $db->prepare('SELECT 1 FROM plg_autodial_numbers WHERE campaign_id = ? AND phone_number = ? LIMIT 1');
            $old->execute([$campaignId, $phone]);
            if ($old->fetchColumn()) {
                return false;
            }
        }
        $isSuppressed = self::isDnc($phone);
        $initStatus = $isSuppressed ? 'dnc' : 'pending';
        $initResult = $isSuppressed ? 'DNC' : '';
        $db->prepare("INSERT INTO plg_autodial_numbers (campaign_id, phone_number, contact_name, notes, status, call_result) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$campaignId, $phone, mb_substr(trim($name), 0, 120), mb_substr(trim($notes), 0, 255), $initStatus, $initResult]);
        $numId = (int)$db->lastInsertId();
        try {
            $db->prepare('INSERT INTO plg_autodial_number_ext (number_id, campaign_id, ext_key, external_id) VALUES (?, ?, ?, ?)')
                ->execute([$numId, $campaignId, $key, $externalId]);
        } catch (\PDOException $e) {
            // Added at the same moment by another run.
            $db->prepare('DELETE FROM plg_autodial_numbers WHERE id = ?')->execute([$numId]);
            return false;
        }
        return true;
    }

    /**
     * List numbers for a campaign.
     *
     * @return list<array<string, mixed>>
     */
    public static function listNumbers(int $campaignId, int $limit = 200, bool $reviewFirst = false): array
    {
        $limit = max(1, min(100000, $limit));
        $order = $reviewFirst ? "n.status = 'review' DESC, n.id DESC" : 'n.id DESC';
        $stmt = getDB()->prepare(
            "SELECT n.*, COALESCE(e.external_id, '') AS external_id, COALESCE(e.agent, '') AS agent,
                    COALESCE(e.report_error, '') AS report_error
             FROM plg_autodial_numbers n LEFT JOIN plg_autodial_number_ext e ON e.number_id = n.id
             WHERE n.campaign_id = ? ORDER BY {$order} LIMIT {$limit}"
        );
        $stmt->execute([$campaignId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ---- 1.5.0: Do Not Call (DNC) suppression list & attempt history -----------------

    public static function isDnc(string $rawPhone): bool
    {
        $phone = AutoDialerNumberParser::normalizeDialablePhone($rawPhone);
        if ($phone === '') {
            return false;
        }
        $stmt = getDB()->prepare('SELECT 1 FROM plg_autodial_dnc WHERE phone_number = ? LIMIT 1');
        $stmt->execute([$phone]);
        return (bool) $stmt->fetchColumn();
    }

    public static function addDnc(string $rawPhone, string $reason = '', string $source = 'manual', ?int $campaignId = null): bool
    {
        self::ensureSchema();
        $phone = AutoDialerNumberParser::normalizeDialablePhone($rawPhone);
        if ($phone === '') {
            return false;
        }
        $src = in_array($source, ['manual', 'csv', 'opt_out'], true) ? $source : 'manual';
        $db = getDB();
        $stmt = $db->prepare(
            'INSERT IGNORE INTO plg_autodial_dnc (phone_number, reason, source, campaign_id) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$phone, mb_substr(trim($reason), 0, 255), $src, $campaignId]);
        $inserted = $stmt->rowCount() === 1;

        // Immediately suppress any queued pending calls for this number across all campaigns.
        $resLabel = $src === 'opt_out' ? 'DNC_OPTOUT' : 'DNC';
        $db->prepare(
            "UPDATE plg_autodial_numbers SET status = 'dnc', call_result = ?, next_attempt_at = NULL
             WHERE phone_number = ? AND status = 'pending'"
        )->execute([$resLabel, $phone]);

        return $inserted;
    }

    public static function importDncFromText(string $rawText, string $defaultReason = ''): int
    {
        self::ensureSchema();
        if (strlen($rawText) > AutoDialerNumberParser::MAX_INPUT_BYTES) {
            throw new \InvalidArgumentException('DNC list exceeds maximum allowed size (4 MB).');
        }
        $lines = preg_split('/\R/', $rawText) ?: [];
        $added = 0;
        $first = true;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $delim = (str_contains($line, ';') && !str_contains($line, ',')) ? ';' : ',';
            $parts = str_getcsv($line, $delim, '"', '\\');
            $rawPhone = trim((string) ($parts[0] ?? ''));
            if ($first && preg_match('/^(phone|number|numara|telefon|tel)$/i', $rawPhone)) {
                $first = false;
                continue;
            }
            $first = false;
            $reason = trim((string) ($parts[1] ?? ''));
            if ($reason === '') {
                $reason = $defaultReason;
            }
            if (self::addDnc($rawPhone, $reason, 'csv')) {
                $added++;
            }
        }
        return $added;
    }

    public static function removeDnc(int $dncId): bool
    {
        self::ensureSchema();
        $stmt = getDB()->prepare('DELETE FROM plg_autodial_dnc WHERE id = ?');
        $stmt->execute([$dncId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listDnc(int $limit = 500, string $search = ''): array
    {
        self::ensureSchema();
        $limit = max(1, min(5000, $limit));
        $search = trim($search);
        $db = getDB();
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $like = '%' . $escaped . '%';
            $stmt = $db->prepare(
                "SELECT * FROM plg_autodial_dnc WHERE phone_number LIKE ? ESCAPE '\\\\' OR reason LIKE ? ESCAPE '\\\\' ORDER BY id DESC LIMIT {$limit}"
            );
            $stmt->execute([$like, $like]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        return $db->query("SELECT * FROM plg_autodial_dnc ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function countDnc(): int
    {
        self::ensureSchema();
        return (int) getDB()->query('SELECT COUNT(*) FROM plg_autodial_dnc')->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listAttempts(int $campaignId, int $limit = 200): array
    {
        self::ensureSchema();
        $limit = max(1, min(5000, $limit));
        $stmt = getDB()->prepare(
            "SELECT a.*, n.phone_number, n.contact_name
             FROM plg_autodial_attempts a
             LEFT JOIN plg_autodial_numbers n ON n.id = a.number_id
             WHERE a.campaign_id = ?
             ORDER BY a.id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([$campaignId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private static function countRecentAttempts(PDO $db, int $campaignId, int $windowSec = 60): int
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM plg_autodial_attempts WHERE campaign_id = ? AND started_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)'
        );
        $stmt->execute([$campaignId, max(1, $windowSec)]);
        return (int) $stmt->fetchColumn();
    }

    private static function recordAttemptStart(PDO $db, int $campaignId, int $numId, int $attemptNo, string $callerIdUsed): void
    {
        $db->prepare(
            "INSERT INTO plg_autodial_attempts (campaign_id, number_id, attempt_no, caller_id_used, status, call_result)
             VALUES (?, ?, ?, ?, 'dialing', 'AMI_UNCONFIRMED')"
        )->execute([$campaignId, $numId, $attemptNo, mb_substr($callerIdUsed, 0, 64)]);
    }

    /**
     * Exact SQL-aggregated outcome category statistics across all rows of a campaign
     * (accurate even when a campaign exceeds the 500-row UI page slice).
     *
     * @return array<string, int>
     */
    public static function campaignOutcomeStats(int $campaignId): array
    {
        self::ensureSchema();
        $stats = [
            'total' => 0,
            'processed' => 0,
            'answered' => 0,
            'machine' => 0,
            'noanswer' => 0,
            'rejected' => 0,
            'busy' => 0,
            'invalid' => 0,
            'dnc' => 0,
            'dialing' => 0,
            'review' => 0,
            'pending' => 0,
        ];
        $stmt = getDB()->prepare(
            "SELECT status, call_result, amd_status, hangup_cause, sip_code,
                    (attempts > 0) AS has_attempts, COUNT(*) AS cnt
             FROM plg_autodial_numbers
             WHERE campaign_id = ?
             GROUP BY status, call_result, amd_status, hangup_cause, sip_code, (attempts > 0)"
        );
        $stmt->execute([$campaignId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $cnt = (int) ($row['cnt'] ?? 0);
            if ($cnt <= 0) {
                continue;
            }
            $stats['total'] += $cnt;
            $cat = AutoDialerDisposition::outcomeCategory($row);
            if (isset($stats[$cat])) {
                $stats[$cat] += $cnt;
            }
            if ((string) ($row['status'] ?? 'pending') !== 'pending' || !empty($row['has_attempts'])) {
                $stats['processed'] += $cnt;
            }
        }
        return $stats;
    }

    /**
     * Chronological attempt history grouped by number_id for the Call Detail Modal.
     * When $numberIds is provided, restricts the query to those numbers so large campaigns
     * never truncate timelines for displayed rows.
     *
     * @param list<int> $numberIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function attemptsGroupedByNumber(int $campaignId, int $limit = 1000, array $numberIds = []): array
    {
        self::ensureSchema();
        $limit = max(1, min(5000, $limit));
        $ids = array_values(array_unique(array_filter(array_map('intval', $numberIds), static fn (int $v): bool => $v > 0)));
        if ($ids !== []) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = getDB()->prepare(
                "SELECT * FROM plg_autodial_attempts
                 WHERE campaign_id = ? AND number_id IN ({$ph})
                 ORDER BY number_id ASC, attempt_no ASC, id ASC
                 LIMIT {$limit}"
            );
            $stmt->execute(array_merge([$campaignId], $ids));
        } else {
            $stmt = getDB()->prepare(
                "SELECT * FROM plg_autodial_attempts
                 WHERE campaign_id = ?
                 ORDER BY number_id ASC, attempt_no ASC, id ASC
                 LIMIT {$limit}"
            );
            $stmt->execute([$campaignId]);
        }
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $nid = (int) ($row['number_id'] ?? 0);
            if ($nid > 0) {
                $grouped[$nid][] = $row;
            }
        }
        return $grouped;
    }

    /**
     * Resolve MixMonitor recording CDR IDs for a list of uniqueids when the signed-in user
     * is permitted to listen to call recordings. Playback itself still goes through
     * `/api/cc_audio.php?id=<cdr_id>`, which enforces full per-call RBAC and audit logging.
     *
     * @param list<string> $uniqueIds
     * @param array<string, mixed> $user
     * @return array<string, int> uniqueid => cdrs.id
     */
    public static function recordingMapForUniqueIds(array $uniqueIds, array $user): array
    {
        $role = function_exists('userEffectiveRole') ? (string) userEffectiveRole() : (string) ($user['role'] ?? '');
        $canListen = ($role === 'admin') || !empty($user['can_listen_recordings']);
        if (!$canListen) {
            return [];
        }
        $clean = [];
        foreach ($uniqueIds as $u) {
            $u = trim((string) $u);
            if ($u !== '' && strlen($u) <= 64 && preg_match('/^[A-Za-z0-9._-]+$/D', $u) === 1) {
                $clean[$u] = $u;
            }
        }
        if ($clean === []) {
            return [];
        }
        $vals = array_values(array_slice($clean, 0, 500));
        $ph = implode(',', array_fill(0, count($vals), '?'));
        try {
            $stmt = getDB()->prepare(
                "SELECT id, call_id, linkedid FROM cdrs
                 WHERE recording_path IS NOT NULL AND recording_path <> ''
                   AND (call_id IN ({$ph}) OR linkedid IN ({$ph}))
                 ORDER BY id DESC"
            );
            $stmt->execute(array_merge($vals, $vals));
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $cdrId = (int) ($row['id'] ?? 0);
                if ($cdrId <= 0) {
                    continue;
                }
                foreach ([(string) ($row['call_id'] ?? ''), (string) ($row['linkedid'] ?? '')] as $key) {
                    if ($key !== '' && isset($clean[$key]) && !isset($map[$key])) {
                        $map[$key] = $cdrId;
                    }
                }
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function updateAttempt(PDO $db, int $numId, int $attemptNo, array $fields, bool $markEnded = false): void
    {
        $sets = [];
        $params = [];
        foreach (['status', 'call_result', 'amd_status', 'dtmf_digit', 'agent', 'sip_code', 'uniqueid'] as $col) {
            if (array_key_exists($col, $fields)) {
                $sets[] = "`{$col}` = ?";
                $params[] = (string) $fields[$col];
            }
        }
        if (array_key_exists('hangup_cause', $fields)) {
            $sets[] = '`hangup_cause` = ?';
            $params[] = max(0, min(255, (int) $fields['hangup_cause']));
        }
        if (array_key_exists('ring_sec', $fields)) {
            $sets[] = '`ring_sec` = GREATEST(COALESCE(`ring_sec`, 0), ?)';
            $params[] = max(0, min(3600, (int) $fields['ring_sec']));
        }
        if (array_key_exists('duration', $fields)) {
            $sets[] = '`duration` = GREATEST(`duration`, ?)';
            $params[] = max(0, (int) $fields['duration']);
        }
        if ($markEnded) {
            $sets[] = '`ended_at` = NOW()';
        }
        if ($sets === []) {
            return;
        }
        $params[] = $numId;
        $params[] = $attemptNo;
        $db->prepare('UPDATE plg_autodial_attempts SET ' . implode(', ', $sets) . ' WHERE number_id = ? AND attempt_no = ?')
           ->execute($params);
    }

    /**
     * Count available (logged-in, unpaused, not-in-use, not-ringing) agents in a queue,
     * minus any callers currently waiting in that queue.
     */
    public static function countAvailableQueueAgents(string $queueIdOrName): int
    {
        $db = getDB();
        $stmt = is_numeric($queueIdOrName)
            ? $db->prepare('SELECT queue_name FROM pbx_queues WHERE id = ?')
            : $db->prepare('SELECT queue_name FROM pbx_queues WHERE queue_name = ?');
        $stmt->execute([$queueIdOrName]);
        $queueName = (string)($stmt->fetchColumn() ?: $queueIdOrName);
        $queueName = preg_replace('/[^a-zA-Z0-9_-]/', '', $queueName);
        if ($queueName === '') {
            return 0;
        }

        // In unit-test mode without live Asterisk, return 1 so test ticks can proceed
        if (getenv('AIPBX_NO_ASTERISK') === '1') {
            return 1;
        }

        $res = AsteriskHelper::execCLI("queue show {$queueName}");
        $output = (string)($res['output'] ?? '');
        if ($output === '') {
            return 0;
        }

        $waitingCallers = 0;
        $freeAgents = 0;
        foreach (explode("\n", $output) as $line) {
            $clean = trim((string)preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", '', $line));
            if ($clean === '') {
                continue;
            }
            if (preg_match('/^[a-zA-Z0-9_-]+\s+has\s+(\d+)\s+calls/i', $clean, $m)) {
                $waitingCallers = (int)$m[1];
                continue;
            }
            if (preg_match('/^\d+\.\s/', $clean)) {
                continue;
            }
            if (preg_match('/(?:PJSIP|Local)\/([0-9a-zA-Z_-]+)/i', $clean)) {
                $isPaused = (bool)preg_match('/\(paused\b/i', $clean);
                $isUnavailable = stripos($clean, '(Unavailable)') !== false || stripos($clean, '(Invalid)') !== false;
                $isBusy = (bool)preg_match('/\((In use|Busy|Ring\+Inuse|On Hold)\)/i', $clean);
                $isRinging = !$isBusy && stripos($clean, '(Ringing)') !== false;
                if (!$isPaused && !$isUnavailable && !$isBusy && !$isRinging) {
                    $freeAgents++;
                }
            }
        }

        return max(0, $freeAgents - $waitingCallers);
    }

    /**
     * Run one dialer cycle across all running campaigns.
     *
     * @param array<string, mixed> $settings
     * @return int Number of calls originated in this tick
     */
    public static function tickCampaigns(array $settings = []): int
    {
        self::ensureSchema();
        $db = getDB();
        $lock = (string) $db->query("SELECT CONCAT('aipbx_autodial_', LEFT(SHA2(DATABASE(), 256), 24))")->fetchColumn();
        $acquire = $db->prepare('SELECT GET_LOCK(?, 0)');
        $acquire->execute([$lock]);
        if ((int) $acquire->fetchColumn() !== 1) {
            return 0;
        }
        try {
            return self::runCycle($db, $settings);
        } finally {
            $db->prepare('DO RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    /** Tests can inject a fixed clock for deterministic schedule-window evaluation. */
    public static ?\Closure $nowProvider = null;

    private static function runCycle(PDO $db, array $settings): int
    {
        self::refreshDueSources();

        $dialTimeoutSec = max(10, min(120, (int)($settings['dial_timeout_sec'] ?? 30)));
        $defaultCid = preg_replace('/[^0-9+]/', '', trim((string)($settings['default_caller_id'] ?? ''))) ?? '';
        self::reconcileAttempts($db, max(90, $dialTimeoutSec + 30));

        $now = self::$nowProvider !== null ? (self::$nowProvider)() : new \DateTimeImmutable('now');

        // Process running campaigns
        $campaigns = $db->query("SELECT * FROM plg_autodial_campaigns WHERE status = 'running' ORDER BY id ASC")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $originatedTotal = 0;

        foreach ($campaigns as $camp) {
            $campId = (int)$camp['id'];
            $ext = self::campaignExt($campId);

            // Suppress any pending numbers that have been added to the DNC list.
            $db->prepare(
                "UPDATE plg_autodial_numbers n
                 JOIN plg_autodial_dnc d ON d.phone_number = n.phone_number
                 SET n.status = 'dnc', n.call_result = 'DNC', n.next_attempt_at = NULL
                 WHERE n.campaign_id = ? AND n.status = 'pending'"
            )->execute([$campId]);

            // Calling-window schedule check: wait quietly without pausing or completing.
            if (!AutoDialerCampaignPolicy::isWithinSchedule($ext, $now)) {
                continue;
            }

            $maxConc = max(1, (int)$camp['max_concurrent']);

            // Queue Free-Agent Pacing: cap concurrency to available idle agents in the target queue
            if ($camp['dest_type'] === 'queue' && !empty($camp['queue_free_agent_pacing'])) {
                $freeAgents = self::countAvailableQueueAgents((string)$camp['dest_id']);
                $maxConc = min($maxConc, $freeAgents);
                if ($maxConc <= 0) {
                    continue;
                }
            }

            $activeStmt = $db->prepare("SELECT COUNT(*) FROM plg_autodial_numbers WHERE campaign_id = ? AND status IN ('dialing', 'answered')");
            $activeStmt->execute([$campId]);
            $activeDialing = (int)$activeStmt->fetchColumn();

            $slots = $maxConc - $activeDialing;
            if ($slots <= 0) {
                continue;
            }

            // Calls-Per-Minute (CPM) rate cap across a rolling 60-second window.
            $maxCpm = max(0, (int)($ext['max_cpm'] ?? 0));
            if ($maxCpm > 0) {
                $recent = self::countRecentAttempts($db, $campId, 60);
                $cpmSlots = max(0, $maxCpm - $recent);
                if ($cpmSlots <= 0) {
                    continue;
                }
                $slots = min($slots, $cpmSlots);
            }

            $dueStmt = $db->prepare(
                "SELECT * FROM plg_autodial_numbers
                 WHERE campaign_id = ?
                   AND status = 'pending'
                   AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())
                 ORDER BY id ASC
                 LIMIT " . (int)$slots
            );
            $dueStmt->execute([$campId]);
            $dueNumbers = $dueStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            if (empty($dueNumbers)) {
                // Check if campaign has any remaining pending or dialing numbers at all
                $remStmt = $db->prepare("SELECT COUNT(*) FROM plg_autodial_numbers WHERE campaign_id = ? AND status IN ('pending', 'dialing', 'answered', 'review')");
                $remStmt->execute([$campId]);
                if ((int)$remStmt->fetchColumn() === 0) {
                    if ($ext['source_type'] !== 'db' || $ext['refresh_min'] <= 0) {
                        $db->prepare("UPDATE plg_autodial_campaigns SET status = 'completed' WHERE id = ? AND status = 'running'")->execute([$campId]);
                    }
                }
                continue;
            }

            $cidPool = AutoDialerCampaignPolicy::parseCallerIdPool((string)($ext['caller_id_pool'] ?? ''));
            $rotStmt = $db->prepare('SELECT COUNT(*) FROM plg_autodial_attempts WHERE campaign_id = ?');
            $rotStmt->execute([$campId]);
            $rotIdx = (int)$rotStmt->fetchColumn();

            foreach ($dueNumbers as $numRow) {
                $numId = (int)$numRow['id'];
                $phone = AutoDialerNumberParser::normalizeDialablePhone((string)$numRow['phone_number']);
                if ($phone === '') {
                    $db->prepare("UPDATE plg_autodial_numbers SET status = 'failed', call_result = 'INVALID' WHERE id = ?")->execute([$numId]);
                    continue;
                }
                if (self::isDnc($phone)) {
                    $db->prepare("UPDATE plg_autodial_numbers SET status = 'dnc', call_result = 'DNC', next_attempt_at = NULL WHERE id = ?")->execute([$numId]);
                    continue;
                }

                // Atomically mark as dialing and increment attempts
                $upd = $db->prepare(
                    "UPDATE plg_autodial_numbers n JOIN plg_autodial_campaigns c ON c.id = n.campaign_id
                     SET n.status = 'dialing', n.attempts = n.attempts + 1, n.last_attempt_at = NOW(),
                         n.uniqueid = '', n.call_result = 'AMI_UNCONFIRMED', n.amd_status = '', n.amd_cause = '', n.dtmf_digit = '', n.duration = 0
                     WHERE n.id = ? AND n.attempts = ? AND n.status = 'pending' AND c.status = 'running'
                       AND (n.next_attempt_at IS NULL OR n.next_attempt_at <= NOW())"
                );
                $upd->execute([$numId, (int) $numRow['attempts']]);
                if ($upd->rowCount() === 0) {
                    continue;
                }

                $attempt = (int)$numRow['attempts'] + 1;
                $chosenCid = AutoDialerCampaignPolicy::pickCallerId($cidPool, $rotIdx++, (string)($camp['caller_id'] ?? ''), $defaultCid);
                self::recordAttemptStart($db, $campId, $numId, $attempt, $chosenCid);

                $amiVars = [];
                if ($cidPool !== [] && $chosenCid !== '') {
                    $amiVars['__AUTODIAL_CID'] = $chosenCid;
                }
                $safeName = AutoDialerCampaignPolicy::sanitizeDialplanVar((string)($numRow['contact_name'] ?? ''), 60);
                if ($safeName !== '') {
                    $amiVars['__AUTODIAL_CONTACT_NAME'] = $safeName;
                }
                $safeNotes = AutoDialerCampaignPolicy::sanitizeDialplanVar((string)($numRow['notes'] ?? ''), 120);
                if ($safeNotes !== '') {
                    $amiVars['__AUTODIAL_NOTES'] = $safeNotes;
                }

                $dispatch = self::originate(
                    sprintf('Local/dial_%d_%s_%d_%d@aipbx-autodial-out/n', $numId, $phone, $campId, $attempt),
                    'aipbx-autodial-amd',
                    sprintf('route_%d_%d_%d_%s', $campId, $numId, $attempt, $phone),
                    $dialTimeoutSec,
                    "autodial-{$numId}-{$attempt}",
                    $amiVars
                );
                if ($dispatch === 'queued') {
                    $db->prepare("UPDATE plg_autodial_numbers SET call_result = 'AMI_QUEUED'
                                  WHERE id = ? AND attempts = ? AND status = 'dialing'")
                       ->execute([$numId, $attempt]);
                    self::updateAttempt($db, $numId, $attempt, ['call_result' => 'AMI_QUEUED']);
                    $originatedTotal++;
                } elseif ($dispatch === 'rejected' || $dispatch === 'unavailable') {
                    self::markAttemptFailed(
                        $numId,
                        $attempt,
                        (int) $camp['max_retries'],
                        (int) $camp['retry_interval_sec'],
                        $dispatch === 'rejected' ? 'ORIGINATE_FAILED' : 'AMI_UNAVAILABLE',
                        $ext
                    );
                }
            }
        }

        self::reportResults();
        return $originatedTotal;
    }

    private static function reconcileAttempts(PDO $db, int $stuckTimeoutSec): void
    {
        $rows = $db->query(
            "SELECT id, campaign_id, attempts, status, call_result, phone_number
             FROM plg_autodial_numbers WHERE status IN ('dialing', 'answered')
               AND last_attempt_at < NOW() - INTERVAL {$stuckTimeoutSec} SECOND"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return;
        }

        $channels = AsteriskHelper::execCLI('core show channels concise', true);
        if (empty($channels['success'])) {
            return; // Cannot even establish whether the attempt is still active.
        }
        $output = (string) ($channels['output'] ?? '');
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $campaign = (int) $row['campaign_id'];
            $attempt = (int) $row['attempts'];
            $phone = preg_replace('/[^0-9+]/', '', (string) $row['phone_number']);
            $prefix = preg_quote("Local/dial_{$id}_{$phone}_{$campaign}_{$attempt}@aipbx-autodial-out", '/');
            if (preg_match('/^' . $prefix . '-[^!\r\n]+;[12]!/m', $output)) {
                if ($row['status'] === 'dialing') {
                    $db->prepare("UPDATE plg_autodial_numbers SET call_result = 'AMI_ACTIVE'
                                  WHERE id = ? AND attempts = ? AND status = 'dialing'")
                       ->execute([$id, $attempt]);
                }
                continue;
            }
            if ($row['status'] === 'answered') {
                $db->prepare("UPDATE plg_autodial_numbers SET status = 'completed' WHERE id = ? AND status = 'answered' AND attempts = ?")
                   ->execute([$id, $attempt]);
                self::updateAttempt($db, $id, $attempt, ['status' => 'completed'], true);
                continue;
            }
            // An absent channel may already have connected and ended. Only a
            // definite AMI rejection or the matching dialplan failure can retry.
            $reason = in_array($row['call_result'], ['AMI_QUEUED', 'AMI_ACTIVE'], true)
                ? 'CALL_OUTCOME_UNCONFIRMED'
                : 'AMI_UNCONFIRMED';
            $db->prepare("UPDATE plg_autodial_numbers SET status = 'review', call_result = ?, next_attempt_at = NULL
                          WHERE id = ? AND attempts = ? AND status = 'dialing'")
               ->execute([$reason, $id, $attempt]);
            self::updateAttempt($db, $id, $attempt, ['status' => 'review', 'call_result' => $reason], true);
        }
    }

    /** Tests can substitute the AMI dispatch result. */
    public static ?\Closure $originator = null;

    /**
     * @param array<string, string> $variables
     * @return 'queued'|'rejected'|'unavailable'|'unconfirmed'
     */
    private static function originate(string $channel, string $context, string $exten, int $dialTimeoutSec, string $actionId, array $variables = []): string
    {
        if (self::$originator !== null) {
            return (self::$originator)($channel, $context, $exten, $actionId, $variables);
        }
        if (!defined('AMI_HOST') || !defined('AMI_USER') || !defined('AMI_PASS')) {
            return 'unavailable';
        }
        $fp = @fsockopen((string) AMI_HOST, defined('AMI_PORT') ? (int) AMI_PORT : 5038, $errno, $errstr, 3);
        if (!$fp) {
            return 'unavailable';
        }
        stream_set_timeout($fp, 5);
        try {
            $login = "Action: Login\r\nActionID: autodial-login\r\nUsername: " . AMI_USER . "\r\nSecret: " . AMI_PASS . "\r\nEvents: off\r\n\r\n";
            if (@fwrite($fp, $login) !== strlen($login) || self::readAmiResponse($fp, 'autodial-login') !== 'Success') {
                return 'unavailable';
            }
            $timeoutMs = ($dialTimeoutSec + 5) * 1000;
            $request = "Action: Originate\r\nActionID: {$actionId}\r\nChannel: {$channel}\r\nContext: {$context}\r\nExten: {$exten}\r\n"
                . "Priority: 1\r\nTimeout: {$timeoutMs}\r\nAsync: true\r\n";
            foreach ($variables as $vk => $vv) {
                $safeKey = preg_replace('/[^A-Za-z0-9_]/', '', (string) $vk) ?? '';
                $safeVal = str_replace(["\r", "\n"], '', (string) $vv);
                if ($safeKey !== '' && $safeVal !== '') {
                    $request .= "Variable: {$safeKey}={$safeVal}\r\n";
                }
            }
            $request .= "\r\n";
            if (@fwrite($fp, $request) !== strlen($request)) {
                return 'unconfirmed';
            }
            return match (self::readAmiResponse($fp, $actionId)) {
                'Success' => 'queued',
                'Error' => 'rejected',
                default => 'unconfirmed',
            };
        } finally {
            fclose($fp);
        }
    }

    /** @param resource $fp */
    private static function readAmiResponse($fp, string $actionId): ?string
    {
        $frame = [];
        for ($count = 0; $count < 128 && ($line = fgets($fp, 4096)) !== false; $count++) {
            if (trim($line) === '') {
                if (($frame['ActionID'] ?? null) === $actionId && isset($frame['Response'])) {
                    return $frame['Response'];
                }
                $frame = [];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $frame[$parts[0]] = trim($parts[1]);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $ext
     * @param array<string, mixed> $telemetry Optional hangup_cause, sip_code, ring_sec, uniqueid
     */
    public static function markAttemptFailed(
        int $numId,
        int $attempts,
        int $maxRetries,
        int $retryIntervalSec,
        string $result,
        array $ext = [],
        bool $forceFinal = false,
        array $telemetry = []
    ): void {
        $db = getDB();
        $delaySec = AutoDialerCampaignPolicy::resolveRetryInterval($result, $retryIntervalSec, $ext);
        $hc = max(0, min(255, (int) ($telemetry['hangup_cause'] ?? 0)));
        $sip = substr((string) ($telemetry['sip_code'] ?? ''), 0, 40);
        $ringSec = max(0, min(3600, (int) ($telemetry['ring_sec'] ?? 0)));
        $uniqueId = substr(trim((string) ($telemetry['uniqueid'] ?? '')), 0, 64);

        // Total allowed tries = 1 initial + max_retries (skipped immediately when $forceFinal is true, e.g. INVALID_NUMBER)
        if (!$forceFinal && $attempts <= $maxRetries) {
            $stmt = $db->prepare(
                "UPDATE plg_autodial_numbers
                 SET status = 'pending',
                     call_result = ?,
                     hangup_cause = ?,
                     sip_code = ?,
                     ring_sec = ?,
                     uniqueid = CASE WHEN ? <> '' THEN ? ELSE uniqueid END,
                     next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND)
                 WHERE id = ? AND status IN ('dialing', 'answered', 'review') AND attempts = ?"
            );
            $stmt->execute([$result, $hc, $sip, $ringSec, $uniqueId, $uniqueId, $delaySec, $numId, $attempts]);
        } else {
            $stmt = $db->prepare(
                "UPDATE plg_autodial_numbers
                 SET status = 'failed',
                     call_result = ?,
                     hangup_cause = ?,
                     sip_code = ?,
                     ring_sec = ?,
                     uniqueid = CASE WHEN ? <> '' THEN ? ELSE uniqueid END,
                     next_attempt_at = NULL
                 WHERE id = ? AND status IN ('dialing', 'answered', 'review') AND attempts = ?"
            );
            $stmt->execute([$result, $hc, $sip, $ringSec, $uniqueId, $uniqueId, $numId, $attempts]);
        }
        $attFields = [
            'status' => 'failed',
            'call_result' => $result,
            'hangup_cause' => $hc,
            'sip_code' => $sip,
            'ring_sec' => $ringSec,
        ];
        if ($uniqueId !== '') {
            $attFields['uniqueid'] = $uniqueId;
        }
        self::updateAttempt($db, $numId, $attempts, $attFields, true);
    }

    /**
     * Handle real-time dialplan callbacks from Asterisk (`/api/plugins/auto-dialer/callback`).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function handleCallback(array $params): array
    {
        self::ensureSchema();
        $numId = (int)($params['num_id'] ?? 0);
        $event = trim((string)($params['event'] ?? ''));
        if ($numId <= 0 || $event === '') {
            return ['success' => false, 'error' => 'Missing num_id or event'];
        }

        $db = getDB();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT n.*, c.max_retries, c.retry_interval_sec, c.amd_machine_action
                 FROM plg_autodial_numbers n
                 JOIN plg_autodial_campaigns c ON c.id = n.campaign_id
                 WHERE n.id = ? FOR UPDATE"
            );
            $stmt->execute([$numId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => false, 'error' => 'Number record not found'];
            }

            if ((int)($params['attempt'] ?? 0) !== (int)$row['attempts'] || (int)$row['attempts'] <= 0) {
                return ['success' => true, 'state' => 'stale_attempt'];
            }
            // What the AI understood (an AI application's request, "none", "_end"), stored with the
            // result: also when the other leg's hang-up has already finished the row.
            $ai = preg_match('/^[a-z0-9_-]{1,40}$/', (string)($params['ai'] ?? '')) ? (string)$params['ai'] : '';
            if ($event === 'hangup' && $ai !== '' && ($params['leg'] ?? '') !== 'outbound'
                && in_array($row['status'], ['dialing', 'answered', 'review', 'completed'], true)) {
                $db->prepare('UPDATE plg_autodial_numbers SET call_result = ? WHERE id = ?')
                   ->execute([substr('AI:' . ($ai === '_end' ? 'ended' : $ai), 0, 32), $numId]);
            }
            if (!in_array($row['status'], ['dialing', 'answered', 'review'], true)) {
                return ['success' => true, 'state' => 'already_finished'];
            }
            $uniqueId = substr(trim((string)($params['uniqueid'] ?? $row['uniqueid'] ?? '')), 0, 64);
            $ext = self::campaignExt((int)$row['campaign_id']);

            if ($event === 'dial_failed') {
                // Only mark failed if it wasn't already answered/completed
                if ($row['status'] === 'answered') {
                    return ['success' => true, 'state' => 'already_completed'];
                }
                $dialStatus = strtoupper(trim((string)($params['dialstatus'] ?? 'NOANSWER')));
                if ($dialStatus === 'ANSWER') {
                    return ['success' => true, 'state' => 'answered'];
                }
                $hangupCause = max(0, min(255, (int)($params['hangup_cause'] ?? 0)));
                $rawSipCause = (string)($params['sip_code'] ?? '');
                $ringSec = max(0, min(3600, (int)($params['ring_sec'] ?? 0)));
                $classified = AutoDialerDisposition::classifyDialFailure($dialStatus, $hangupCause, $rawSipCause);

                self::markAttemptFailed(
                    $numId,
                    (int)$row['attempts'],
                    (int)$row['max_retries'],
                    (int)$row['retry_interval_sec'],
                    $classified['result'],
                    $ext,
                    $classified['permanent'],
                    [
                        'hangup_cause' => $classified['hangup_cause'],
                        'sip_code' => $classified['sip_code'],
                        'ring_sec' => $ringSec,
                        'uniqueid' => $uniqueId,
                    ]
                );
                return [
                    'success' => true,
                    'state' => $classified['permanent'] ? 'permanent_failed' : 'retry_or_failed',
                    'dialstatus' => $dialStatus,
                    'result' => $classified['result'],
                    'hangup_cause' => $classified['hangup_cause'],
                    'sip_code' => $classified['sip_code'],
                    'permanent' => $classified['permanent'],
                ];
            }

            if ($event === 'answered') {
                $amdStatus = strtoupper(trim((string)($params['amd_status'] ?? 'HUMAN')));
                $amdCause = substr(trim((string)($params['amd_cause'] ?? '')), 0, 64);
                $ringSec = max(0, min(3600, (int)($params['ring_sec'] ?? 0)));
                $sipCode = AutoDialerDisposition::parseSipCause((string)($params['sip_code'] ?? ''));
                if ($sipCode === '') {
                    $sipCode = '200 OK';
                }
                $hangupCause = max(0, min(255, (int)($params['hangup_cause'] ?? 16))) ?: 16;
                $callResult = 'ANSWERED';
                if ($amdStatus === 'MACHINE') {
                    $callResult = ($row['amd_machine_action'] === 'play_sound') ? 'MACHINE_MSG' : 'MACHINE_HANGUP';
                }
                $upd = $db->prepare(
                    "UPDATE plg_autodial_numbers
                     SET status = 'answered',
                         call_result = ?,
                         amd_status = ?,
                         amd_cause = ?,
                         hangup_cause = ?,
                         sip_code = ?,
                         ring_sec = GREATEST(COALESCE(ring_sec, 0), ?),
                         uniqueid = ?,
                         next_attempt_at = NULL
                     WHERE id = ?"
                );
                $upd->execute([$callResult, $amdStatus, $amdCause, $hangupCause, $sipCode, $ringSec, $uniqueId, $numId]);
                $attFields = [
                    'status' => 'answered',
                    'call_result' => $callResult,
                    'amd_status' => $amdStatus,
                    'hangup_cause' => $hangupCause,
                    'sip_code' => $sipCode,
                    'ring_sec' => $ringSec,
                ];
                if ($uniqueId !== '') {
                    $attFields['uniqueid'] = $uniqueId;
                }
                self::updateAttempt($db, $numId, (int)$row['attempts'], $attFields);
                return ['success' => true, 'state' => 'answered', 'amd_status' => $amdStatus];
            }

            if ($event === 'dtmf') {
                $rawDigit = trim((string)($params['digit'] ?? ''));
                $digit = AutoDialerCampaignPolicy::normalizeDigit($rawDigit);
                $storedDigit = $digit !== '' ? $digit : 'TIMEOUT';
                $optoutDigit = AutoDialerCampaignPolicy::normalizeDigit((string)($ext['dtmf_optout_digit'] ?? ''));
                $isOptout = ($optoutDigit !== '' && $digit !== '' && $digit === $optoutDigit);
                $dtmfResult = $isOptout ? 'DNC_OPTOUT' : ('DTMF:' . $storedDigit);

                $db->prepare(
                    "UPDATE plg_autodial_numbers
                     SET status = 'answered',
                         dtmf_digit = ?,
                         call_result = ?,
                         uniqueid = CASE WHEN uniqueid = '' THEN ? ELSE uniqueid END
                     WHERE id = ?"
                )->execute([$storedDigit, $dtmfResult, $uniqueId, $numId]);

                self::updateAttempt($db, $numId, (int)$row['attempts'], [
                    'status' => 'answered',
                    'dtmf_digit' => $storedDigit,
                    'call_result' => $dtmfResult,
                ]);

                if ($isOptout) {
                    self::addDnc((string)$row['phone_number'], 'Opt-out via DTMF ' . $digit, 'opt_out', (int)$row['campaign_id']);
                    return ['success' => true, 'state' => 'dnc_optout', 'digit' => $storedDigit];
                }
                return ['success' => true, 'state' => 'dtmf_recorded', 'digit' => $storedDigit];
            }

            if ($event === 'hangup') {
                // The outbound leg has no final AI or agent data. Keep the call
                // open until the answered leg supplies its result.
                if (($params['leg'] ?? '') === 'outbound') {
                    return ['success' => true, 'state' => 'outbound_closed'];
                }
                $duration = max(0, (int)($params['duration'] ?? 0));
                $agent = preg_replace('/[^0-9A-Za-z_.-]/', '', (string)($params['agent'] ?? '')) ?? '';
                $hangupCause = max(0, min(255, (int)($params['hangup_cause'] ?? 0)));
                $effectiveHc = $hangupCause > 0 ? $hangupCause : ((int)($row['hangup_cause'] ?? 0) ?: 16);

                // Optional retry when AMD detected an answering machine with hangup action.
                if ($ai === ''
                    && strtoupper((string)$row['amd_status']) === 'MACHINE'
                    && (string)$row['amd_machine_action'] === 'hangup'
                    && !empty($ext['retry_machine'])) {
                    $db->prepare('UPDATE plg_autodial_numbers SET duration = GREATEST(duration, ?), hangup_cause = ?, uniqueid = CASE WHEN uniqueid = \'\' THEN ? ELSE uniqueid END WHERE id = ?')
                       ->execute([$duration, $effectiveHc, $uniqueId, $numId]);
                    self::updateAttempt($db, $numId, (int)$row['attempts'], ['duration' => $duration, 'hangup_cause' => $effectiveHc]);
                    self::markAttemptFailed(
                        $numId,
                        (int)$row['attempts'],
                        (int)$row['max_retries'],
                        (int)$row['retry_interval_sec'],
                        'MACHINE_HANGUP',
                        $ext,
                        false,
                        [
                            'hangup_cause' => $effectiveHc,
                            'sip_code' => (string)($row['sip_code'] ?? '') ?: '200 OK',
                            'ring_sec' => (int)($row['ring_sec'] ?? 0),
                            'uniqueid' => $uniqueId,
                        ]
                    );
                    $scheduled = (int)$row['attempts'] <= (int)$row['max_retries'];
                    return ['success' => true, 'state' => $scheduled ? 'machine_retry_scheduled' : 'machine_failed'];
                }

                $upd = $db->prepare(
                    "UPDATE plg_autodial_numbers
                     SET call_result = CASE WHEN ? = 1 THEN call_result WHEN status = 'answered' THEN call_result ELSE 'ANSWERED' END,
                         status = 'completed',
                         duration = GREATEST(duration, ?),
                         hangup_cause = ?,
                         sip_code = CASE WHEN COALESCE(sip_code, '') = '' THEN '200 OK' ELSE sip_code END,
                         uniqueid = CASE WHEN uniqueid = '' THEN ? ELSE uniqueid END
                     WHERE id = ?"
                );
                $upd->execute([$ai !== '' ? 1 : 0, $duration, $effectiveHc, $uniqueId, $numId]);
                if ($agent !== '') {
                    $db->prepare("UPDATE plg_autodial_number_ext SET agent = ? WHERE number_id = ? AND agent = ''")
                       ->execute([substr($agent, 0, 40), $numId]);
                }
                $finalResult = $ai !== ''
                    ? substr('AI:' . ($ai === '_end' ? 'ended' : $ai), 0, 32)
                    : ($row['status'] === 'answered' && $row['call_result'] !== '' ? (string)$row['call_result'] : 'ANSWERED');
                $attHangup = [
                    'status' => 'completed',
                    'call_result' => $finalResult,
                    'duration' => $duration,
                    'hangup_cause' => $effectiveHc,
                    'agent' => substr($agent, 0, 40),
                ];
                if ($uniqueId !== '') {
                    $attHangup['uniqueid'] = $uniqueId;
                }
                self::updateAttempt($db, $numId, (int)$row['attempts'], $attHangup, true);
                return ['success' => true, 'state' => 'hangup_recorded'];
            }

            return ['success' => false, 'error' => 'Unknown event'];
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            if ($db->inTransaction()) { $db->commit(); }
        }
    }

    /**
     * Build and write `/etc/asterisk/pbx/extensions_plugin_auto-dialer.conf`.
     */
    public static function syncDialplan(?array $settings = null): void
    {
        self::ensureSchema();
        if ($settings === null && class_exists('PluginManager')) {
            $settings = PluginManager::getAllSettings('auto-dialer', false);
        }
        $settings = $settings ?? [];

        $callbackToken = PluginManager::getSetting('auto-dialer', '_callback_token');
        if (!preg_match('/^[a-f0-9]{64}$/D', $callbackToken)) {
            $callbackToken = bin2hex(random_bytes(32));
            PluginManager::setSetting('auto-dialer', '_callback_token', $callbackToken, true);
        }

        $defaultCid = preg_replace('/[^0-9+]/', '', trim((string)($settings['default_caller_id'] ?? '')));
        $dialTimeout = max(10, min(120, (int)($settings['dial_timeout_sec'] ?? 30)));
        $amdArgs = AsteriskSettingsService::amdDialplanArgs();

        $campaigns = getDB()->query('SELECT * FROM plg_autodial_campaigns ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $lines = [
            '; Auto-generated by AiPBX Plugin: auto-dialer',
            '',
            '[aipbx-autodial-out]',
            'exten => _dial_X.,1,NoOp(AutoDialer Outbound Leg: ${EXTEN})',
            ' same => n,Set(__AUTODIAL_NUM_ID=${CUT(EXTEN,_,2)})',
            ' same => n,Set(__AUTODIAL_ATTEMPT=${CUT(EXTEN,_,5)})',
            ' same => n,Set(__AUTODIAL_PHONE=${FILTER(0-9+,${CUT(EXTEN,_,3)})})',
            ' same => n,ExecIf($[${REGEX("^\\+?[0-9]{7,15}$" ${AUTODIAL_PHONE})} = 0]?Hangup())',
            ' same => n,Set(__TRANSFER_CONTEXT=aipbx-transfer-denied)',
            ' same => n,Set(CHANNEL(hangup_handler_push)=aipbx-autodial-hangup,s,1(outbound))',
            ' same => n,Set(CDR(direction)=outbound)',
        ];
        if ($defaultCid !== '') {
            $lines[] = " same => n,Set(CALLERID(num)={$defaultCid})";
        }
        // The campaign's own caller ID on the leg the callee sees (dial_<num>_<phone>_<campaign>).
        foreach ($campaigns as $c) {
            $campCid = preg_replace('/[^0-9+]/', '', (string)($c['caller_id'] ?? ''));
            if ($campCid !== '') {
                $lines[] = ' same => n,ExecIf($["${CUT(EXTEN,_,4)}" = "' . (int)$c['id'] . '"]?Set(CALLERID(num)=' . $campCid . '))';
            }
        }
        // Pooled Caller ID rotated per attempt overrides the single campaign CID when set.
        $lines[] = ' same => n,ExecIf($["${FILTER(0-9+,${AUTODIAL_CID})}" != ""]?Set(CALLERID(num)=${FILTER(0-9+,${AUTODIAL_CID})}))';
        $lines[] = ' same => n,Set(__AD_DIAL_START=${EPOCH})';
        $lines[] = " same => n,Dial(Local/\${AUTODIAL_PHONE}@from-internal-pbx/n,{$dialTimeout},g)";
        $lines[] = ' same => n,GotoIf($["${DIALSTATUS}" = "ANSWER"]?done)';
        $lines[] = ' same => n,Set(AD_RING_SEC=${IF($["${AD_DIAL_START}" != ""]?$[${EPOCH}-${AD_DIAL_START}]:0)})';
        $lines[] = ' same => n,Set(AD_HC=${FILTER(0-9,${HANGUPCAUSE})})';
        $lines[] = ' same => n,Set(AD_HK=${CUT(HANGUPCAUSE_KEYS(),\\,,1)})';
        $lines[] = ' same => n,Set(AD_SIP=)';
        $lines[] = ' same => n,ExecIf($["${AD_HK}" != ""]?Set(AD_SIP=${FILTER(A-Za-z0-9 ._-,${HANGUPCAUSE(${AD_HK},tech)})}))';
        $lines[] = " same => n,Set(CURLOPT(userpwd)=autodialer:{$callbackToken})";
        $lines[] = ' same => n,Set(AD_CB=${CURL(http://127.0.0.1/api/plugins/auto-dialer/callback?num_id=${AUTODIAL_NUM_ID}&attempt=${AUTODIAL_ATTEMPT}&event=dial_failed&dialstatus=${DIALSTATUS}&hangup_cause=${AD_HC}&sip_code=${URIENCODE(${AD_SIP})}&ring_sec=${AD_RING_SEC}&uniqueid=${UNIQUEID})})';
        $lines[] = ' same => n,Set(CURLOPT(userpwd)=)';
        $lines[] = ' same => n(done),Hangup()';
        $lines[] = '';

        $lines[] = '[aipbx-autodial-amd]';
        $lines[] = 'exten => _route_X.,1,NoOp(AutoDialer Answered Leg: ${EXTEN})';
        $lines[] = ' same => n,Set(__AUTODIAL_CAMP_ID=${CUT(EXTEN,_,2)})';
        $lines[] = ' same => n,Set(__AUTODIAL_NUM_ID=${CUT(EXTEN,_,3)})';
        $lines[] = ' same => n,Set(__AUTODIAL_ATTEMPT=${CUT(EXTEN,_,4)})';
        $lines[] = ' same => n,Set(__AUTODIAL_PHONE=${FILTER(0-9+,${CUT(EXTEN,_,5)})})';
        // This leg's hang-up reports too, with the AI result (AI_INTENT) when an AI application talked.
        $lines[] = ' same => n,Set(CHANNEL(hangup_handler_push)=aipbx-autodial-hangup,s,1(answered))';
        $lines[] = ' same => n,Goto(aipbx-autodial-camp-${AUTODIAL_CAMP_ID},s,1)';
        $lines[] = '';

        foreach ($campaigns as $c) {
            $cid = (int)$c['id'];
            $lines[] = "[aipbx-autodial-camp-{$cid}]";
            // Letters, digits, space and . _ + - only: anything else in a name would be read as dialplan.
            $campName = trim((string)preg_replace('/[^A-Za-z0-9 ._+-]/', '', toCleanAscii((string)$c['name'])));
            $lines[] = "exten => s,1,NoOp(AutoDialer Campaign #{$cid}: {$campName})";
            $lines[] = ' same => n,Answer()';
            $lines[] = ' same => n,Set(AD_RING_SEC=${IF($["${AD_DIAL_START}" != ""]?$[${EPOCH}-${AD_DIAL_START}]:0)})';
            if (!empty($c['caller_id'])) {
                $campCid = preg_replace('/[^0-9+]/', '', (string)$c['caller_id']);
                if ($campCid !== '') {
                    $lines[] = " same => n,Set(CALLERID(num)={$campCid})";
                }
            }

            if (!empty($c['amd_enabled'])) {
                $lines[] = " same => n,AMD({$amdArgs})";
                $lines[] = ' same => n,NoOp(AMD Result: status=${AMDSTATUS} cause=${AMDCAUSE})';
                $lines[] = " same => n,Set(CURLOPT(userpwd)=autodialer:{$callbackToken})";
                $lines[] = ' same => n,Set(AD_CB=${CURL(http://127.0.0.1/api/plugins/auto-dialer/callback?num_id=${AUTODIAL_NUM_ID}&attempt=${AUTODIAL_ATTEMPT}&event=answered&amd_status=${AMDSTATUS}&amd_cause=${URIENCODE(${AMDCAUSE})}&ring_sec=${AD_RING_SEC}&sip_code=200+OK&hangup_cause=16&uniqueid=${UNIQUEID})})';
                $lines[] = ' same => n,Set(CURLOPT(userpwd)=)';
                $lines[] = ' same => n,GotoIf($["${AMDSTATUS}" = "MACHINE"]?machine:human)';

                // MACHINE branch
                $lines[] = ' same => n(machine),NoOp(AutoDialer AMD detected MACHINE)';
                if (($c['amd_machine_action'] ?? 'hangup') === 'play_sound' && !empty($c['amd_machine_sound'])) {
                    $snd = preg_replace('/[^a-zA-Z0-9_\/-]/', '', (string)$c['amd_machine_sound']);
                    $sndPath = str_starts_with($snd, 'custom/') ? $snd : 'custom/' . $snd;
                    $lines[] = ' same => n,WaitForSilence(1500,1,15)';
                    $lines[] = " same => n,Playback({$sndPath})";
                }
                $lines[] = ' same => n,Hangup()';

                // HUMAN / NOTSURE branch
                $lines[] = ' same => n(human),NoOp(AutoDialer AMD detected HUMAN -> routing to destination)';
            } else {
                $lines[] = " same => n,Set(CURLOPT(userpwd)=autodialer:{$callbackToken})";
                $lines[] = ' same => n,Set(AD_CB=${CURL(http://127.0.0.1/api/plugins/auto-dialer/callback?num_id=${AUTODIAL_NUM_ID}&attempt=${AUTODIAL_ATTEMPT}&event=answered&amd_status=BYPASSED&amd_cause=DISABLED&ring_sec=${AD_RING_SEC}&sip_code=200+OK&hangup_cause=16&uniqueid=${UNIQUEID})})';
                $lines[] = ' same => n,Set(CURLOPT(userpwd)=)';
            }

            $cext = self::campaignExt($cid);
            $dtmfEnabled = !empty($cext['dtmf_enabled']);
            $dtmfConnect = AutoDialerCampaignPolicy::normalizeDigit((string)($cext['dtmf_connect_digit'] ?? ''));
            $dtmfOptout = AutoDialerCampaignPolicy::normalizeDigit((string)($cext['dtmf_optout_digit'] ?? ''));
            $dtmfTimeout = max(3, min(30, (int)($cext['dtmf_timeout_sec'] ?? 8)));
            $dtmfRawSnd = preg_replace('/[^a-zA-Z0-9_\/-]/', '', (string)($cext['dtmf_sound'] ?? '')) ?? '';
            $dtmfSndPath = $dtmfRawSnd !== '' ? (str_starts_with($dtmfRawSnd, 'custom/') ? $dtmfRawSnd : 'custom/' . $dtmfRawSnd) : 'beep';

            if ($dtmfEnabled) {
                $lines[] = ' same => n,Set(AD_DTMF=)';
                $lines[] = " same => n,Read(AD_DTMF,{$dtmfSndPath},1,,2,{$dtmfTimeout})";
                $lines[] = ' same => n,Set(AD_DTMF=${FILTER(0-9*#,${AD_DTMF})})';
                $lines[] = " same => n,Set(CURLOPT(userpwd)=autodialer:{$callbackToken})";
                $lines[] = ' same => n,Set(AD_CB=${CURL(http://127.0.0.1/api/plugins/auto-dialer/callback?num_id=${AUTODIAL_NUM_ID}&attempt=${AUTODIAL_ATTEMPT}&event=dtmf&digit=${URIENCODE(${AD_DTMF})}&uniqueid=${UNIQUEID})})';
                $lines[] = ' same => n,Set(CURLOPT(userpwd)=)';
                if ($dtmfOptout !== '') {
                    $lines[] = ' same => n,GotoIf($["${AD_DTMF}" = "' . $dtmfOptout . '"]?ad_dtmf_end)';
                }
                if ($dtmfConnect !== '') {
                    $lines[] = ' same => n,GotoIf($["${AD_DTMF}" = "' . $dtmfConnect . '"]?ad_dtmf_connect:ad_dtmf_end)';
                    $lines[] = ' same => n(ad_dtmf_connect),NoOp(AutoDialer Press-' . $dtmfConnect . ' matched -> routing to destination)';
                }
            }

            if (!$dtmfEnabled || $dtmfConnect !== '') {
                if (in_array((string)$c['dest_type'], self::AI_DEST_TYPES, true)) {
                    // The AI application (its lookups) and the external agent (X-AiPBX-Caller) see the person called.
                    $lines[] = ' same => n,ExecIf($["${AUTODIAL_PHONE}" != ""]?Set(CALLERID(num)=${AUTODIAL_PHONE}))';
                }
                $destLines = buildDestinationLines((string)$c['dest_type'], (string)$c['dest_id']);
                foreach (explode("\n", (string)$destLines) as $dl) {
                    if (trim($dl) !== '') {
                        $lines[] = $dl;
                    }
                }
            }
            $lines[] = $dtmfEnabled ? ' same => n(ad_dtmf_end),Hangup()' : ' same => n,Hangup()';
            $lines[] = '';
        }

        $lines[] = '[aipbx-autodial-hangup]';
        // Who took the call: the queue member (Local/1001@...) or the extension dialled.
        $lines[] = 'exten => s,1,Set(AD_AG=${CUT(MEMBERINTERFACE,@,1)})';
        $lines[] = ' same => n,Set(AD_AG=${IF($["${AD_AG}" != ""]?${CUT(AD_AG,/,2)}:${DIALEDPEERNUMBER})})';
        $lines[] = ' same => n,Set(AD_AG=${CUT(AD_AG,@,1)})';
        // A ringed extension is "7410-sip/sip:7410@host": keep the extension, not "7410sipsip7410".
        $lines[] = ' same => n,Set(AD_AG=${CUT(AD_AG,/,1)})';
        $lines[] = ' same => n,Set(AD_AG=${CUT(AD_AG,-,1)})';
        $lines[] = " same => n,Set(CURLOPT(userpwd)=autodialer:{$callbackToken})";
        $lines[] = ' same => n,Set(AD_H=${CURL(http://127.0.0.1/api/plugins/auto-dialer/callback?num_id=${AUTODIAL_NUM_ID}&attempt=${AUTODIAL_ATTEMPT}&event=hangup&leg=${ARG1}&duration=${CDR(billsec)}&hangup_cause=${FILTER(0-9,${HANGUPCAUSE})}&uniqueid=${UNIQUEID}&ai=${FILTER(a-z0-9_-,${AI_INTENT})}&agent=${FILTER(0-9A-Za-z_.-,${AD_AG})})})';
        $lines[] = ' same => n,Set(CURLOPT(userpwd)=)';
        $lines[] = ' same => n,Return()';

        $content = implode("\n", $lines) . "\n";
        if (function_exists('writeConfWithRollback')) {
            // Like every other sync: the previous file comes back if Asterisk rejects the new one.
            writeConfWithRollback('extensions_plugin_auto-dialer.conf', $content, function () {
                AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], 'auto-dialer');
            }, 'auto-dialer');
        } elseif (function_exists('writePBXConf')) {
            writePBXConf('extensions_plugin_auto-dialer.conf', $content);
            AsteriskHelper::reloadDialplan();
        }
    }
    // ---- 1.3.0: number source, managers, results -------------------------------------

    /** Variables a write-back template may use (besides date and time). */
    public const RESULT_VARS = ['result', 'attempts', 'duration', 'ring_sec', 'hangup_cause', 'sip_code', 'amd', 'dtmf', 'agent', 'called_at', 'campaign', 'phone', 'name', 'external_id', 'fallback_message'];
    public const SOURCE_TYPES = ['text', 'db'];
    /** Results delivered per worker tick; the rest follow on the next ones. */
    public const REPORT_BATCH = 100;

    /** Saved queries API (PluginData::savedQuery) was introduced in AiPBX 1.82.29. */
    private static function hasPluginData(): bool
    {
        if (!class_exists('PluginData')) {
            $file = dirname((string)(new ReflectionClass('PluginManager'))->getFileName()) . '/PluginData.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
        return class_exists('PluginData') && method_exists('PluginData', 'savedQuery') && method_exists('PluginData', 'savedQueries');
    }

    public static function normalizeSql(string $sql): string
    {
        return (string) preg_replace('/\s+/', ' ', trim(rtrim(trim($sql), ';')));
    }

    private static function matchSavedQuery(int $dbId, string $sql, string $mode): ?string
    {
        if ($dbId <= 0 || trim($sql) === '' || !self::hasPluginData()) {
            return null;
        }
        $target = self::normalizeSql($sql);
        try {
            foreach (PluginData::savedQueries('auto-dialer', $mode) as $summary) {
                if ((int)($summary['external_db_id'] ?? 0) !== $dbId) {
                    continue;
                }
                $key = (string)($summary['query_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $full = PluginData::savedQuery('auto-dialer', $key, $mode);
                if ($full && self::normalizeSql((string)($full['query_sql'] ?? '')) === $target) {
                    return $key;
                }
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    /**
     * The campaign's 1.3+ settings; defaults for a campaign made before (text, admin only).
     * Automatically maps legacy 1.3.x SQL queries to matching Saved Queries and preserves
     * any unmatched SQL so it can be shown in the panel.
     *
     * @return array<string, mixed>
     */
    public static function campaignExt(int $campaignId): array
    {
        self::ensureSchema();
        $db = getDB();
        $st = $db->prepare('SELECT * FROM plg_autodial_campaign_ext WHERE campaign_id = ?');
        $st->execute([$campaignId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $ext = [
            'campaign_id' => $campaignId,
            'owner_user_id' => $row['owner_user_id'] ?? null,
            'manager_users' => (string)($row['manager_users'] ?? ''),
            'manager_roles' => (string)($row['manager_roles'] ?? ''),
            'source_type' => (string)($row['source_type'] ?? 'text'),
            'query_key' => (string)($row['query_key'] ?? ''),
            'refresh_min' => (int)($row['refresh_min'] ?? 0),
            'last_refresh_at' => $row['last_refresh_at'] ?? null,
            'last_error' => (string)($row['last_error'] ?? ''),
            'webhook' => array_key_exists('webhook', $row) ? (int)$row['webhook'] : 1,
            'writeback_key' => (string)($row['writeback_key'] ?? ''),
            'schedule_days' => (string)($row['schedule_days'] ?? ''),
            'schedule_start_time' => (string)($row['schedule_start_time'] ?? ''),
            'schedule_end_time' => (string)($row['schedule_end_time'] ?? ''),
            'schedule_start_date' => (string)($row['schedule_start_date'] ?? ''),
            'schedule_end_date' => (string)($row['schedule_end_date'] ?? ''),
            'max_cpm' => max(0, (int)($row['max_cpm'] ?? 0)),
            'caller_id_pool' => (string)($row['caller_id_pool'] ?? ''),
            'dtmf_enabled' => !empty($row['dtmf_enabled']) ? 1 : 0,
            'dtmf_sound' => (string)($row['dtmf_sound'] ?? ''),
            'dtmf_connect_digit' => (string)($row['dtmf_connect_digit'] ?? ''),
            'dtmf_optout_digit' => (string)($row['dtmf_optout_digit'] ?? ''),
            'dtmf_timeout_sec' => max(3, min(30, (int)($row['dtmf_timeout_sec'] ?? 8) ?: 8)),
            'retry_busy_sec' => max(0, (int)($row['retry_busy_sec'] ?? 0)),
            'retry_noanswer_sec' => max(0, (int)($row['retry_noanswer_sec'] ?? 0)),
            'retry_machine' => !empty($row['retry_machine']) ? 1 : 0,
            'fallback_channel' => (string)($row['fallback_channel'] ?? ''),
            'fallback_template' => (string)($row['fallback_template'] ?? ''),
            'legacy_db_id' => (int)($row['db_id'] ?? 0),
            'legacy_query_sql' => trim((string)($row['query_sql'] ?? '')),
            'legacy_writeback_db_id' => (int)($row['writeback_db_id'] ?? 0),
            'legacy_writeback_sql' => trim((string)($row['writeback_sql'] ?? '')),
            'legacy_read_unmatched' => false,
            'legacy_write_unmatched' => false,
        ];
        if ($campaignId > 0 && $row !== []) {
            if ($ext['source_type'] === 'db' && $ext['query_key'] === '' && $ext['legacy_db_id'] > 0 && $ext['legacy_query_sql'] !== '') {
                $matched = self::matchSavedQuery($ext['legacy_db_id'], $ext['legacy_query_sql'], 'read');
                if ($matched !== null) {
                    $db->prepare('UPDATE plg_autodial_campaign_ext SET query_key = ? WHERE campaign_id = ?')->execute([$matched, $campaignId]);
                    $ext['query_key'] = $matched;
                } else {
                    $ext['legacy_read_unmatched'] = true;
                }
            }
            if ($ext['writeback_key'] === '' && $ext['legacy_writeback_db_id'] > 0 && $ext['legacy_writeback_sql'] !== '') {
                $matched = self::matchSavedQuery($ext['legacy_writeback_db_id'], $ext['legacy_writeback_sql'], 'write');
                if ($matched !== null) {
                    $db->prepare('UPDATE plg_autodial_campaign_ext SET writeback_key = ? WHERE campaign_id = ?')->execute([$matched, $campaignId]);
                    $ext['writeback_key'] = $matched;
                } else {
                    $ext['legacy_write_unmatched'] = true;
                }
            }
        }
        return $ext;
    }

    /**
     * Campaigns upgraded from <=1.3.6 that still have unmapped legacy read/write-back SQL.
     *
     * @param list<array<string, mixed>> $campaigns
     * @return array<int, array<string, mixed>> keyed by campaign_id
     */
    public static function legacyUnmatchedCampaigns(array $campaigns): array
    {
        $out = [];
        foreach ($campaigns as $c) {
            $cid = (int)($c['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $ext = self::campaignExt($cid);
            if (!empty($ext['legacy_read_unmatched']) || !empty($ext['legacy_write_unmatched'])) {
                $out[$cid] = $ext + ['campaign_name' => (string)($c['name'] ?? "#{$cid}")];
            }
        }
        return $out;
    }

    /**
     * Validates external source and write-back settings before writing campaign rows.
     *
     * @param array<string, mixed> $input
     */
    public static function validateCampaignExt(array $input): void
    {
        $source = in_array($input['source_type'] ?? 'text', self::SOURCE_TYPES, true) ? (string)($input['source_type'] ?? 'text') : 'text';
        $queryKey = trim((string)($input['query_key'] ?? ''));
        if ($source === 'db') {
            if (!self::hasPluginData()) {
                throw new \InvalidArgumentException('Database sources need AiPBX 1.82.29 or later.');
            }
            if ($queryKey === '' || PluginData::savedQuery('auto-dialer', $queryKey, 'read') === null) {
                throw new \InvalidArgumentException('Select an active saved read query from Integration -> Database Connections.');
            }
        }
        $wbKey = trim((string)($input['writeback_key'] ?? ''));
        if ($wbKey !== '') {
            if (!self::hasPluginData()) {
                throw new \InvalidArgumentException('Writing results back needs AiPBX 1.82.29 or later.');
            }
            if (PluginData::savedQuery('auto-dialer', $wbKey, 'write') === null) {
                throw new \InvalidArgumentException('Select an active saved write query from Integration -> Database Connections.');
            }
        }
        $startDate = AutoDialerCampaignPolicy::normalizeDate((string)($input['schedule_start_date'] ?? ''));
        $endDate = AutoDialerCampaignPolicy::normalizeDate((string)($input['schedule_end_date'] ?? ''));
        if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
            throw new \InvalidArgumentException('Schedule end date must be on or after start date.');
        }
        $dtmfConnect = AutoDialerCampaignPolicy::normalizeDigit((string)($input['dtmf_connect_digit'] ?? ''));
        $dtmfOptout = AutoDialerCampaignPolicy::normalizeDigit((string)($input['dtmf_optout_digit'] ?? ''));
        if (!empty($input['dtmf_enabled']) && $dtmfConnect !== '' && $dtmfConnect === $dtmfOptout) {
            throw new \InvalidArgumentException('DTMF connect digit and DNC opt-out digit must be different.');
        }
    }

    /**
     * Saves who manages the campaign, where its numbers come from, calling window,
     * pacing, Caller ID pool, Press-1/DTMF prompt, disposition retries, fallback and results.
     * Uses ON DUPLICATE KEY UPDATE instead of REPLACE INTO so legacy 1.3.x SQL columns
     * remain intact on upgraded installations.
     *
     * @param array<string, mixed> $input
     */
    public static function saveCampaignExt(int $campaignId, array $input, ?int $ownerId = null, bool $syncDialplan = true): void
    {
        if (self::getCampaign($campaignId) === null) {
            throw new \InvalidArgumentException('Campaign not found.');
        }
        self::validateCampaignExt($input);
        $old = self::campaignExt($campaignId);
        $ids = static fn($v): string => implode(',', array_unique(array_filter(array_map('intval', (array)$v))));
        $roles = static fn($v): string => implode(',', array_unique(array_filter(array_map(
            static fn($r): string => preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$r)) ?? '', (array)$v))));
        $source = in_array($input['source_type'] ?? 'text', self::SOURCE_TYPES, true) ? (string)($input['source_type'] ?? 'text') : 'text';
        $queryKey = trim((string)($input['query_key'] ?? ''));
        $wbKey = trim((string)($input['writeback_key'] ?? ''));

        $schedDays = AutoDialerCampaignPolicy::normalizeDays($input['schedule_days'] ?? '');
        $schedStartTime = AutoDialerCampaignPolicy::normalizeTime((string)($input['schedule_start_time'] ?? ''));
        $schedEndTime = AutoDialerCampaignPolicy::normalizeTime((string)($input['schedule_end_time'] ?? ''));
        $schedStartDate = AutoDialerCampaignPolicy::normalizeDate((string)($input['schedule_start_date'] ?? ''));
        $schedEndDate = AutoDialerCampaignPolicy::normalizeDate((string)($input['schedule_end_date'] ?? ''));
        $maxCpm = max(0, min(600, (int)($input['max_cpm'] ?? 0)));
        $cidPool = implode("\n", AutoDialerCampaignPolicy::parseCallerIdPool((string)($input['caller_id_pool'] ?? '')));
        $dtmfEnabled = !empty($input['dtmf_enabled']) ? 1 : 0;
        $dtmfSound = preg_replace('/[^a-zA-Z0-9_\/-]/', '', trim((string)($input['dtmf_sound'] ?? ''))) ?? '';
        $dtmfConnect = AutoDialerCampaignPolicy::normalizeDigit((string)($input['dtmf_connect_digit'] ?? ''));
        $dtmfOptout = AutoDialerCampaignPolicy::normalizeDigit((string)($input['dtmf_optout_digit'] ?? ''));
        $dtmfTimeout = max(3, min(30, (int)($input['dtmf_timeout_sec'] ?? 8) ?: 8));
        $retryBusy = max(0, min(86400, (int)($input['retry_busy_sec'] ?? 0)));
        $retryNoAnswer = max(0, min(86400, (int)($input['retry_noanswer_sec'] ?? 0)));
        $retryMachine = !empty($input['retry_machine']) ? 1 : 0;
        $fbChanRaw = strtolower(trim((string)($input['fallback_channel'] ?? '')));
        $fallbackChannel = in_array($fbChanRaw, AutoDialerCampaignPolicy::FALLBACK_CHANNELS, true) ? $fbChanRaw : '';
        $fallbackTemplate = mb_substr(trim((string)($input['fallback_template'] ?? '')), 0, 1000);

        getDB()->prepare(
            'INSERT INTO plg_autodial_campaign_ext
             (campaign_id, owner_user_id, manager_users, manager_roles, source_type, query_key, refresh_min,
              last_refresh_at, last_error, webhook, writeback_key,
              schedule_days, schedule_start_time, schedule_end_time, schedule_start_date, schedule_end_date,
              max_cpm, caller_id_pool, dtmf_enabled, dtmf_sound, dtmf_connect_digit, dtmf_optout_digit, dtmf_timeout_sec,
              retry_busy_sec, retry_noanswer_sec, retry_machine, fallback_channel, fallback_template)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
              owner_user_id = VALUES(owner_user_id),
              manager_users = VALUES(manager_users),
              manager_roles = VALUES(manager_roles),
              source_type = VALUES(source_type),
              query_key = VALUES(query_key),
              refresh_min = VALUES(refresh_min),
              last_refresh_at = VALUES(last_refresh_at),
              last_error = VALUES(last_error),
              webhook = VALUES(webhook),
              writeback_key = VALUES(writeback_key),
              schedule_days = VALUES(schedule_days),
              schedule_start_time = VALUES(schedule_start_time),
              schedule_end_time = VALUES(schedule_end_time),
              schedule_start_date = VALUES(schedule_start_date),
              schedule_end_date = VALUES(schedule_end_date),
              max_cpm = VALUES(max_cpm),
              caller_id_pool = VALUES(caller_id_pool),
              dtmf_enabled = VALUES(dtmf_enabled),
              dtmf_sound = VALUES(dtmf_sound),
              dtmf_connect_digit = VALUES(dtmf_connect_digit),
              dtmf_optout_digit = VALUES(dtmf_optout_digit),
              dtmf_timeout_sec = VALUES(dtmf_timeout_sec),
              retry_busy_sec = VALUES(retry_busy_sec),
              retry_noanswer_sec = VALUES(retry_noanswer_sec),
              retry_machine = VALUES(retry_machine),
              fallback_channel = VALUES(fallback_channel),
              fallback_template = VALUES(fallback_template)'
        )->execute([
            $campaignId, $ownerId ?? $old['owner_user_id'], $ids($input['manager_users'] ?? []), $roles($input['manager_roles'] ?? []),
            $source, $source === 'db' ? $queryKey : '',
            $source === 'db' ? max(0, min(1440, (int)($input['refresh_min'] ?? 0))) : 0,
            $old['last_refresh_at'], (string)$old['last_error'], empty($input['webhook']) ? 0 : 1,
            $wbKey,
            $schedDays, $schedStartTime, $schedEndTime, $schedStartDate, $schedEndDate,
            $maxCpm, $cidPool, $dtmfEnabled, $dtmfSound, $dtmfConnect, $dtmfOptout, $dtmfTimeout,
            $retryBusy, $retryNoAnswer, $retryMachine, $fallbackChannel, $fallbackTemplate,
        ]);
        if ($syncDialplan) {
            self::syncDialplan();
        }
    }

    /**
     * Whether this user may see and run the campaign: an administrator always; else its
     * creator, a user it names, or a user with a role it names.
     *
     * @param array<string, mixed> $user
     */
    public static function canManage(int $campaignId, array $user): bool
    {
        $roles = function_exists('userRoles') ? userRoles() : [(string)($user['role'] ?? '')];
        if (in_array('admin', $roles, true)) {
            return true;
        }
        $ext = self::campaignExt($campaignId);
        $uid = (int)($user['id'] ?? 0);
        return $uid > 0 && ((int)$ext['owner_user_id'] === $uid
            || in_array((string)$uid, explode(',', (string)$ext['manager_users']), true)
            || array_intersect($roles, array_filter(explode(',', (string)$ext['manager_roles']))) !== []);
    }

    /**
     * The campaigns this user manages (all of them for an administrator).
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public static function campaignsFor(array $user): array
    {
        return array_values(array_filter(self::listCampaigns(), static fn(array $c): bool => self::canManage((int)$c['id'], $user)));
    }

    /** Running campaigns whose database source is due again ("every N minutes"). */
    public static function refreshDueSources(): void
    {
        $rows = getDB()->query(
            "SELECT e.campaign_id FROM plg_autodial_campaign_ext e
             JOIN plg_autodial_campaigns c ON c.id = e.campaign_id
             WHERE c.status = 'running' AND e.source_type = 'db' AND e.refresh_min > 0
               AND (e.last_refresh_at IS NULL OR e.last_refresh_at < DATE_SUB(NOW(), INTERVAL e.refresh_min MINUTE))"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($rows as $id) {
            self::importFromDb((int)$id);
        }
    }

    /**
     * Reads the campaign's query and adds the rows it does not have yet.
     * Columns (any case): phone (or the first column), name, external_id, notes.
     * :campaign in the query is the campaign id.
     */
    public static function importFromDb(int $campaignId): int
    {
        $ext = self::campaignExt($campaignId);
        if ($ext['source_type'] !== 'db' || !self::hasPluginData()) {
            return 0;
        }
        $added = 0;
        $error = '';
        try {
            $queryKey = (string)($ext['query_key'] ?? '');
            if ($queryKey === '' && !empty($ext['legacy_read_unmatched'])) {
                throw new \RuntimeException('Legacy 1.3.x read query must be saved under Integration -> Database Connections -> Saved Queries.');
            }
            $rows = PluginData::runSavedQuery('auto-dialer', $queryKey, ['campaign' => (string)$campaignId]);
            foreach ($rows as $row) {
                $row = array_change_key_case($row, CASE_LOWER);
                $phone = (string)($row['phone'] ?? $row['number'] ?? reset($row));
                if (self::addNumber($campaignId, $phone, (string)($row['name'] ?? ''), (string)($row['notes'] ?? ''), (string)($row['external_id'] ?? ''))) {
                    $added++;
                }
            }
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
        }
        getDB()->prepare('UPDATE plg_autodial_campaign_ext SET last_refresh_at = NOW(), last_error = ? WHERE campaign_id = ?')
            ->execute([$error, $campaignId]);
        return $added;
    }

    /**
     * The result of a finished number as variables (webhook data, write-back template).
     *
     * @param array<string, mixed> $r numbers row joined with its ext row and campaign name
     * @return array<string, string>
     */
    public static function resultValues(array $r): array
    {
        return [
            'result' => (string)($r['call_result'] !== '' ? $r['call_result'] : strtoupper((string)$r['status'])),
            'attempts' => (string)(int)$r['attempts'],
            'duration' => (string)(int)$r['duration'],
            'ring_sec' => (string)(int)($r['ring_sec'] ?? 0),
            'hangup_cause' => (string)(int)($r['hangup_cause'] ?? 0),
            'sip_code' => (string)($r['sip_code'] ?? ''),
            'amd' => (string)$r['amd_status'],
            'dtmf' => (string)($r['dtmf_digit'] ?? ''),
            'agent' => (string)$r['agent'],
            'called_at' => (string)($r['last_attempt_at'] ?? ''),
            'campaign' => (string)$r['campaign_id'],
            'phone' => (string)$r['phone_number'],
            'name' => (string)$r['contact_name'],
            'external_id' => (string)$r['external_id'],
        ];
    }

    /**
     * Delivers finished numbers once: the webhook event autodial.result and, when the
     * campaign has one, its write-back. A failed write-back is kept on the number and
     * shown on the page; it is not tried again on every tick. A worker stopped between
     * claiming and finishing leaves the row claimed (2): delivered at most once, never twice.
     */
    public static function reportResults(int $limit = self::REPORT_BATCH): int
    {
        $db = getDB();
        $rows = $db->query(
            "SELECT n.*, e.external_id, e.agent, c.name AS campaign_name, x.webhook, COALESCE(x.writeback_key, '') AS writeback_key,
                    COALESCE(x.fallback_channel, '') AS fallback_channel, COALESCE(x.fallback_template, '') AS fallback_template
             FROM plg_autodial_number_ext e
             JOIN plg_autodial_numbers n ON n.id = e.number_id
             JOIN plg_autodial_campaigns c ON c.id = e.campaign_id
             LEFT JOIN plg_autodial_campaign_ext x ON x.campaign_id = e.campaign_id
             WHERE e.reported = 0 AND n.status IN ('completed', 'failed', 'dnc')
             ORDER BY e.number_id ASC LIMIT " . max(1, $limit)
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Each row is claimed (reported = 2) before delivery: a second worker or the page's
        // "run now" running at the same moment skips it, so a result goes out at most once.
        $claim = $db->prepare('UPDATE plg_autodial_number_ext SET reported = 2 WHERE number_id = ? AND reported = 0');
        $extCache = [];
        foreach ($rows as $r) {
            $claim->execute([(int)$r['id']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $values = self::resultValues($r);
            $fallbackChannel = strtolower(trim((string)($r['fallback_channel'] ?? '')));
            $fallbackMsg = '';
            $fallbackPayload = null;
            if ($fallbackChannel !== ''
                && AutoDialerCampaignPolicy::isUnreachableResult($values['result'], (string)$r['status'])) {
                $fallbackMsg = AutoDialerCampaignPolicy::renderFallbackTemplate(
                    (string)($r['fallback_template'] ?? ''),
                    $values + [
                        'campaign_name' => (string)$r['campaign_name'],
                        'notes' => (string)($r['notes'] ?? ''),
                    ]
                );
                $fallbackPayload = [
                    'triggered' => true,
                    'channel' => $fallbackChannel,
                    'message' => $fallbackMsg,
                ];
            }
            $values['fallback_message'] = $fallbackMsg;

            $error = '';
            if ((int)($r['webhook'] ?? 1) === 1 && class_exists('WebhookService')) {
                $payload = $values + [
                    'campaign_name' => (string)$r['campaign_name'],
                    'number_id' => (int)$r['id'],
                ];
                if ($fallbackPayload !== null) {
                    $payload['fallback'] = $fallbackPayload;
                }
                WebhookService::emit('autodial.result', $payload);
            }
            $cid = (int)$r['campaign_id'];
            $wbKey = (string)($r['writeback_key'] ?? '');
            if ($wbKey === '') {
                $extCache[$cid] ??= self::campaignExt($cid);
                $wbKey = (string)($extCache[$cid]['writeback_key'] ?? '');
            }
            if ($wbKey !== '' && self::hasPluginData()) {
                try {
                    PluginData::runSavedWrite('auto-dialer', $wbKey, $values);
                } catch (\Throwable $e) {
                    $error = mb_substr($e->getMessage(), 0, 255);
                }
            } elseif (!empty($extCache[$cid]['legacy_write_unmatched'])) {
                $error = 'Legacy 1.3.x write-back SQL must be saved under Integration -> Database Connections -> Saved Queries.';
            }
            $db->prepare('UPDATE plg_autodial_number_ext SET reported = 1, report_error = ? WHERE number_id = ?')->execute([$error, (int)$r['id']]);
        }
        return count($rows);
    }
}
