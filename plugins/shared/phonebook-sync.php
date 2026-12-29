<?php

declare(strict_types=1);

/**
 * Shared L0 phonebook reconciliation, field sanitization, XXE-safe XML loader,
 * and scheduled sync worker state machine for AiPBX directory sync plugins
 * (`carddav-sync`, `exchange-ews-sync`, `ldap-sync`, `outlook-sync`, `google-workspace`).
 *
 * Symlinked into `plugins/community/<slug>/lib/phonebook-sync.php` so `build-catalog.php`
 * packages a physical file inside each `.zip`. Guarded with `class_exists(..., false)` so
 * multiple in-process directory plugins can load in the same PHP request without collision.
 */
if (!class_exists('PluginPhonebookSync', false)) {
    final class PluginPhonebookSync
    {
        public const APPROVAL_SECONDS = 900;
        public const FIELDS = [
            'display_name',
            'first_name',
            'last_name',
            'company',
            'phone_work',
            'phone_mobile',
            'phone_other',
            'email',
        ];
        public const LIMITS = [
            'display_name' => 150,
            'first_name'   => 80,
            'last_name'    => 80,
            'company'      => 120,
            'phone_work'   => 40,
            'phone_mobile' => 40,
            'phone_other'  => 40,
            'email'        => 191,
        ];

        public static function cleanText(mixed $value, int $max): string
        {
            if (!is_string($value)) {
                return '';
            }
            $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
            return mb_substr($clean, 0, $max);
        }

        public static function cleanPhone(
            mixed $value,
            bool $stripTelPrefix = false,
            bool $normalizePunctuation = false,
            bool $requireDigit = false
        ): string {
            if (!is_string($value)) {
                return '';
            }
            $raw = trim($value);
            if ($stripTelPrefix) {
                $raw = preg_replace('/^tel:/i', '', $raw) ?? $raw;
            }
            $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $raw) ?? '');
            if ($normalizePunctuation) {
                $clean = preg_replace('/[\-\(\)\/\.]+/', ' ', $clean) ?? $clean;
            }
            $clean = preg_replace('/[^0-9+*# ]/', '', $clean) ?? '';
            if ($normalizePunctuation) {
                $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');
            } else {
                $clean = trim($clean);
            }
            if ($clean === '' || ($requireDigit && preg_match('/\d/', $clean) !== 1)) {
                return '';
            }
            return mb_substr($clean, 0, self::LIMITS['phone_work']);
        }

        /**
         * Parses untrusted XML with external entity resolution and DOCTYPE/ENTITY declarations
         * strictly disabled (XXE defense-in-depth).
         */
        public static function loadSafeXml(string $xml, string $doctypeError, string $invalidXmlError): DOMXPath
        {
            if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
                throw new RuntimeException($doctypeError);
            }
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $prev = libxml_use_internal_errors(true);
            $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if (!$ok) {
                throw new RuntimeException($invalidXmlError);
            }
            if ($dom->doctype !== null) {
                throw new RuntimeException($doctypeError);
            }
            return new DOMXPath($dom);
        }

        /**
         * Computes insert/update/delete diffs so `phonebook_contacts` matches `$incoming`.
         *
         * @param array<string, array<string, mixed>> $existing external_id => row (with id)
         * @param array<string, array<string, string>> $incoming external_id => row
         * @return array{insert: list<array<string, mixed>>, update: list<array<string, mixed>>, delete: list<int>}
         */
        public static function plan(array $existing, array $incoming, bool $trackExternalIdChange = false): array
        {
            $plan = ['insert' => [], 'update' => [], 'delete' => []];
            $seenInsertKeys = [];
            foreach ($incoming as $ext => $row) {
                $old = $existing[$ext] ?? null;
                if ($old === null) {
                    if ($trackExternalIdChange) {
                        $dedupKey = strtolower((string) ($row['external_id'] ?? $ext));
                        if (isset($seenInsertKeys[$dedupKey])) {
                            continue;
                        }
                        $seenInsertKeys[$dedupKey] = true;
                    }
                    $plan['insert'][] = $row;
                    continue;
                }
                $needsUpdate = $trackExternalIdChange
                    && (string) ($old['external_id'] ?? '') !== (string) ($row['external_id'] ?? '');
                if (!$needsUpdate) {
                    foreach (self::FIELDS as $f) {
                        if ((string) ($old[$f] ?? '') !== $row[$f]) {
                            $needsUpdate = true;
                            break;
                        }
                    }
                }
                if ($needsUpdate) {
                    $plan['update'][] = $row + ['id' => (int) $old['id']];
                }
            }
            foreach ($existing as $ext => $old) {
                if (!isset($incoming[(string) $ext])) {
                    $plan['delete'][] = (int) $old['id'];
                }
            }
            return $plan;
        }

        /**
         * Applies a computed phonebook diff inside a database transaction scoped strictly to `$source`.
         *
         * @param array{insert: list<array<string, mixed>>, update: list<array<string, mixed>>, delete: list<int>} $plan
         * @return array{insert: int, update: int, delete: int}
         */
        public static function apply(PDO $db, string $source, array $plan, bool $upsertExternalId = false): array
        {
            $cols = self::FIELDS;
            $insertSql = 'INSERT INTO phonebook_contacts (source, external_id, ' . implode(', ', $cols) . ') VALUES (?, ?'
                . str_repeat(', ?', count($cols)) . ')';
            if ($upsertExternalId) {
                $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
                if ($driver === 'sqlite') {
                    $insertSql .= ' ON CONFLICT(source, external_id) DO UPDATE SET '
                        . implode(', ', array_map(static fn (string $c): string => "$c = excluded.$c", $cols));
                } else {
                    $insertSql .= ' ON DUPLICATE KEY UPDATE '
                        . implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", $cols));
                }
                $updateSql = 'UPDATE phonebook_contacts SET external_id = ?, '
                    . implode(', ', array_map(static fn (string $c): string => "$c = ?", $cols))
                    . ' WHERE id = ? AND source = ?';
            } else {
                $updateSql = 'UPDATE phonebook_contacts SET '
                    . implode(', ', array_map(static fn (string $c): string => "$c = ?", $cols))
                    . ' WHERE id = ? AND source = ?';
            }

            $ins = $db->prepare($insertSql);
            $upd = $db->prepare($updateSql);
            $del = $db->prepare('DELETE FROM phonebook_contacts WHERE id = ? AND source = ?');

            $db->beginTransaction();
            try {
                // Delete before insert so case-only external_id changes never collide on MySQL UNIQUE(source, external_id).
                foreach ($plan['delete'] as $id) {
                    $del->execute([$id, $source]);
                }
                foreach ($plan['update'] as $r) {
                    $fieldVals = array_map(static fn (string $c): string => (string) $r[$c], $cols);
                    if ($upsertExternalId) {
                        $upd->execute([(string) $r['external_id'], ...$fieldVals, $r['id'], $source]);
                    } else {
                        $upd->execute([...$fieldVals, $r['id'], $source]);
                    }
                }
                foreach ($plan['insert'] as $r) {
                    $ins->execute([
                        $source,
                        (string) $r['external_id'],
                        ...array_map(static fn (string $c): string => (string) $r[$c], $cols),
                    ]);
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            return [
                'insert' => count($plan['insert']),
                'update' => count($plan['update']),
                'delete' => count($plan['delete']),
            ];
        }

        /**
         * Reads existing phonebook rows belonging to `$source`, keyed by `external_id`.
         *
         * @return array<string, array<string, mixed>>
         */
        public static function existing(
            PDO $db,
            string $source,
            ?Closure $canonicalizeExtId = null,
            ?Closure $isCanonicalExtId = null
        ): array {
            $st = $db->prepare('SELECT id, external_id, ' . implode(', ', self::FIELDS) . ' FROM phonebook_contacts WHERE source = ?');
            $st->execute([$source]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rawExt = (string) ($r['external_id'] ?? '');
                if ($canonicalizeExtId !== null && $isCanonicalExtId !== null) {
                    $isCanon = (bool) $isCanonicalExtId($rawExt);
                    $canonKey = $isCanon ? $rawExt : (string) $canonicalizeExtId($rawExt);
                    if (!isset($out[$canonKey]) || $isCanon) {
                        $out[$canonKey] = $r;
                    }
                } else {
                    $out[$rawExt] = $r;
                }
            }
            return $out;
        }

        /**
         * Binds bulk-delete / source-change approval to the exact sorted diff plan shown to the admin.
         *
         * @return array{approval: string, requires_approval: bool, found: int, insert: int, update: int, delete: int, examples: list<string>, source_changed: bool}
         */
        public static function reviewPlan(
            array $plan,
            array $existing,
            int $found,
            string $sourceFingerprint,
            ?string $previousSource
        ): array {
            usort($plan['insert'], static fn (array $a, array $b): int => strcmp((string) $a['external_id'], (string) $b['external_id']));
            usort($plan['update'], static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            sort($plan['delete'], SORT_NUMERIC);
            $deletions = count($plan['delete']);
            $sourceChanged = $previousSource !== null && $previousSource !== $sourceFingerprint && $existing !== [];
            $bulkDelete = $deletions >= 50 || ($deletions >= 2 && $deletions * 5 >= count($existing));
            $names = array_column($existing, 'display_name', 'id');
            return [
                'approval'          => hash('sha256', json_encode([$sourceFingerprint, count($existing), $found, $plan], JSON_THROW_ON_ERROR)),
                'requires_approval' => $sourceChanged || $bulkDelete || ($previousSource === null && $deletions > 0),
                'found'             => $found,
                'insert'            => count($plan['insert']),
                'update'            => count($plan['update']),
                'delete'            => $deletions,
                'examples'          => array_map(static fn (int $id): string => (string) ($names[$id] ?? ''), array_slice($plan['delete'], 0, 10)),
                'source_changed'    => $sourceChanged,
            ];
        }

        /**
         * Reconciles an incoming contact snapshot against `phonebook_contacts` with bulk-delete safety.
         *
         * @param array<string, array<string, string>> $incoming
         * @return array<string, mixed>
         */
        public static function reconcile(
            PDO $db,
            string $sourceSlug,
            array $incoming,
            string $sourceFingerprint,
            ?string $previousSource,
            ?string $approval,
            bool $preview,
            string $emptyError,
            bool $upsertExternalId = false,
            ?Closure $canonicalizeExtId = null,
            ?Closure $isCanonicalExtId = null
        ): array {
            $existing = self::existing($db, $sourceSlug, $canonicalizeExtId, $isCanonicalExtId);
            if ($incoming === [] && $existing !== []) {
                throw new RuntimeException($emptyError);
            }
            $plan = self::plan($existing, $incoming, $upsertExternalId);
            $review = self::reviewPlan($plan, $existing, count($incoming), $sourceFingerprint, $previousSource);
            $approved = $approval !== null && hash_equals($review['approval'], $approval);
            if ($preview || ($approval !== null && !$approved) || ($review['requires_approval'] && !$approved)) {
                return ['preview' => true] + $review;
            }
            return self::apply($db, $sourceSlug, $plan, $upsertExternalId) + [
                'found'              => count($incoming),
                'source_fingerprint' => $sourceFingerprint,
            ];
        }

        /**
         * Delegates contact fetching to the isolated systemd plugin service when enforced by core.
         * Returns null when service isolation is not enforced so the caller can fall back to `fetchLocal()`.
         *
         * @param array<string, mixed> $cfg
         * @return array<string, array<string, string>>|null
         */
        public static function fetchViaServiceIfEnforced(
            string $slug,
            string $hookName,
            array $cfg,
            int $max,
            bool $preview,
            string $fallbackError
        ): ?array {
            if (class_exists('PluginManager', false)
                && method_exists('PluginManager', 'isServiceEnforced')
                && method_exists('PluginManager', 'callServiceHook')
                && PluginManager::isServiceEnforced($slug)
            ) {
                $res = PluginManager::callServiceHook($slug, $hookName, [
                    'config'  => $cfg,
                    'max'     => $max,
                    'preview' => $preview,
                ], 65000);
                if (empty($res['ok'])) {
                    throw new RuntimeException((string) ($res['error'] ?? $fallbackError));
                }
                return is_array($res['rows'] ?? null) ? $res['rows'] : [];
            }
            return null;
        }

        /**
         * Executes one contact sync iteration (on-demand `run_now` or scheduled interval) and updates
         * `source_fingerprint` + `$lastRunKey` in plugin KV state. Assumes caller holds the DB mutex.
         *
         * @param array<string, mixed> $cfg
         * @param mixed $request
         * @param callable(array<string, mixed>): string $fingerprintFn
         * @param callable(array<string, mixed>): array<string, array<string, string>> $fetchFn
         * @param callable(PDO, array<string, array<string, string>>, string, ?string, ?string, bool): array<string, mixed> $reconcileFn
         */
        public static function executeSyncCycle(
            PDO $db,
            string $slug,
            array $cfg,
            mixed $request,
            callable $fingerprintFn,
            callable $fetchFn,
            callable $reconcileFn,
            string $changedDuringReadError,
            string $lastRunKey = 'last_run',
            string $runNowKey = 'run_now'
        ): void {
            PluginManager::kvDelete($slug, 'state', $runNowKey);
            try {
                $previousSource = PluginManager::kvGet($slug, 'state', 'source_fingerprint')['value'] ?? null;
                $currentSource = $fingerprintFn($cfg);
                $incoming = $fetchFn($cfg);
                if ($currentSource !== $fingerprintFn(PluginManager::getAllSettings($slug))) {
                    throw new RuntimeException($changedDuringReadError);
                }
                $reqArr = is_array($request) ? $request : null;
                $approval = $reqArr !== null ? ($reqArr['approval'] ?? null) : null;
                $expired = $approval !== null && (int) ($reqArr['expires'] ?? 0) <= time();
                $result = $reconcileFn(
                    $db,
                    $incoming,
                    $currentSource,
                    is_string($previousSource) ? $previousSource : null,
                    !$expired && is_string($approval) ? $approval : null,
                    !empty($reqArr['preview']) || $expired
                );
                if (isset($result['source_fingerprint'])) {
                    PluginManager::kvSet($slug, 'state', 'source_fingerprint', $result['source_fingerprint']);
                    unset($result['source_fingerprint']);
                }
                PluginManager::kvSet($slug, 'state', $lastRunKey, ['at' => time(), 'ok' => empty($result['preview'])] + $result);
            } catch (Throwable $e) {
                PluginManager::kvSet($slug, 'state', $lastRunKey, [
                    'at'    => time(),
                    'ok'    => false,
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
            }
        }

        /**
         * Full `worker/tick.php` runner for single-purpose directory sync plugins.
         *
         * @param array<string, mixed> $cfg
         * @param callable(array<string, mixed>): string $fingerprintFn
         * @param callable(array<string, mixed>): array<string, array<string, string>> $fetchFn
         * @param callable(PDO, array<string, array<string, string>>, string, ?string, ?string, bool): array<string, mixed> $reconcileFn
         */
        public static function runWorkerTick(
            string $slug,
            array $cfg,
            bool $shouldRunScheduled,
            int $intervalMinutes,
            callable $fingerprintFn,
            callable $fetchFn,
            callable $reconcileFn,
            string $changedDuringReadError
        ): void {
            $request = PluginManager::kvGet($slug, 'state', 'run_now')['value'] ?? null;
            if (!$request && !$shouldRunScheduled) {
                return;
            }
            if (!preg_match('/^[a-z0-9-]+$/D', $slug)) {
                return;
            }
            $db = getDB();
            $lock = "SHA2(CONCAT(DATABASE(), ':aipbx:{$slug}'), 256)";
            if ((int) $db->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
                return;
            }
            try {
                $every = max(5, $intervalMinutes) * 60;
                $state = PluginManager::kvGet($slug, 'state', 'last_run')['value'] ?? [];
                if (!$request && time() - (int) ($state['at'] ?? 0) < $every) {
                    return;
                }
                self::executeSyncCycle(
                    $db,
                    $slug,
                    $cfg,
                    $request,
                    $fingerprintFn,
                    $fetchFn,
                    $reconcileFn,
                    $changedDuringReadError
                );
            } finally {
                $db->query("SELECT RELEASE_LOCK($lock)");
            }
        }
    }
}
