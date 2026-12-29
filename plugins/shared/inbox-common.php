<?php

declare(strict_types=1);

/**
 * Shared L0 database, revision clock, chat-notice, and mobile projection helpers
 * for AiPBX messaging inbox plugins (`messenger`, `whatsapp`, `telegram`).
 *
 * Symlinked into `plugins/community/<slug>/lib/inbox-common.php` and embedded as
 * a regular file into each plugin archive by `build-catalog.php`. Guarded against
 * redeclaration when multiple messaging plugins load in the same PHP request.
 */
if (!trait_exists('PluginInboxDbTrait', false)) {
    trait PluginInboxDbTrait
    {
        private ?bool $deviceColumn = null;
        private ?bool $extensionColumn = null;

        private function query(string $sql, array $parameters = []): PDOStatement
        {
            $statement = $this->db->prepare($sql);
            $statement->execute($parameters);
            return $statement;
        }

        private function row(string $sql, array $parameters = []): ?array
        {
            return $this->query($sql, $parameters)->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        private function rows(string $sql, array $parameters = []): array
        {
            return $this->query($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
        }

        private function transaction(Closure $operation): mixed
        {
            for ($attempt = 0; ; $attempt++) {
                $this->db->beginTransaction();
                try {
                    $result = $operation();
                    $this->db->commit();
                    return $result;
                } catch (Throwable $failure) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    if ($attempt >= 2 || !$failure instanceof PDOException
                        || !in_array((int) ($failure->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                        throw $failure;
                    }
                    usleep(random_int(1000, 10000));
                }
            }
        }

        private function bumpRevisionClock(string $clockTable): int
        {
            $this->query("INSERT INTO {$clockTable} VALUES (1, 1) ON DUPLICATE KEY UPDATE revision = revision + 1");
            return (int) $this->query("SELECT revision FROM {$clockTable} WHERE id=1")->fetchColumn();
        }

        private function deviceFilter(string $alias = ''): string
        {
            $this->deviceColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'is_device'")->fetchColumn();
            return $this->deviceColumn ? ' AND ' . $alias . 'is_device=0' : '';
        }

        private function activeUser(string $alias = 'u.'): string
        {
            return $alias . 'is_active=1' . $this->deviceFilter($alias);
        }

        private function hasExtensionColumn(): bool
        {
            $this->extensionColumn ??= (bool) $this->query("SHOW COLUMNS FROM sys_users LIKE 'extension'")->fetchColumn();
            return $this->extensionColumn;
        }

        /**
         * @param list<int> $userIds
         * @return list<string>
         */
        private function extensionsForUsers(array $userIds): array
        {
            $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $v): bool => $v > 0)));
            if ($ids === [] || !$this->hasExtensionColumn()) {
                return [];
            }
            $ids = array_slice($ids, 0, 25);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->rows(
                "SELECT DISTINCT extension FROM sys_users WHERE id IN ({$placeholders}) AND is_active=1" . $this->deviceFilter(),
                $ids
            );
            $exts = [];
            foreach ($rows as $row) {
                $ext = trim((string) ($row['extension'] ?? ''));
                if (preg_match('/^[0-9]{2,16}$/D', $ext) === 1) {
                    $exts[] = $ext;
                }
            }
            return $exts;
        }

        /**
         * Best-effort chat & mobile push delivery via core PluginChat::notice() (AiPBX 1.87+).
         * Always called AFTER transaction commit; never throws into webhook/action handlers.
         *
         * @param list<int> $userIds
         */
        private function sendChatNotices(array $userIds, string $text, int $conversationId): void
        {
            if (!class_exists('PluginChat') && class_exists('PluginManager', false)) {
                $coreChat = dirname((string) (new ReflectionClass('PluginManager'))->getFileName()) . '/PluginChat.php';
                if (is_file($coreChat)) {
                    require_once $coreChat;
                }
            }
            if (!class_exists('PluginChat')) {
                return;
            }
            $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace("\0", '', $text)));
            if ($clean === '') {
                return;
            }
            $clean = mb_substr($clean, 0, 250);
            $focus = $conversationId > 0 ? (string) $conversationId : '';
            foreach ($this->extensionsForUsers($userIds) as $ext) {
                try {
                    PluginChat::notice(self::SLUG, $ext, $clean, $focus);
                } catch (Throwable) {
                    // Missing chat.notice scope, stopped chat daemon, or muted user must never affect inbox writes.
                }
            }
        }

        public static function filename(string $hint, string $extension): string
        {
            $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(str_replace('\\', '/', $hint), PATHINFO_FILENAME)) ?: 'attachment';
            return substr($base, 0, 120) . '.' . $extension;
        }
    }
}

if (!class_exists('PluginMobileInboxHelper', false)) {
    final class PluginMobileInboxHelper
    {
        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array<string, mixed>>
         */
        public static function projectMessages(array $rows, string $statusField): array
        {
            $messages = [];
            foreach ($rows as $m) {
                $hasMedia = !empty($m['has_media']);
                $messages[] = [
                    'id'           => (string) $m['id'],
                    'direction'    => (string) ($m['direction'] ?? 'in'),
                    'sender'       => (string) ($m['sender'] ?? ''),
                    'msg_type'     => (string) ($m['msg_type'] ?? 'text'),
                    'body'         => (string) ($m['body'] ?? ''),
                    'filename'     => (string) ($m['filename'] ?? ''),
                    'has_media'    => $hasMedia,
                    'media_id'     => $hasMedia ? (string) $m['id'] : '',
                    'status'       => (string) ($m[$statusField] ?? 'sent'),
                    'error_detail' => (string) ($m['error_detail'] ?? ''),
                    'created_at'   => (string) ($m['created_at'] ?? ''),
                ];
            }
            return $messages;
        }

        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array<string, string>>
         */
        public static function projectEvents(array $rows): array
        {
            $events = [];
            foreach ($rows as $e) {
                $events[] = [
                    'id'         => (string) $e['id'],
                    'event_type' => (string) ($e['event_type'] ?? ''),
                    'actor'      => (string) ($e['actor'] ?? ''),
                    'target'     => (string) ($e['target'] ?? ''),
                    'note'       => (string) ($e['note'] ?? ''),
                    'created_at' => (string) ($e['created_at'] ?? ''),
                ];
            }
            return $events;
        }

        /**
         * @param list<array<string, mixed>> $rows
         * @return list<array{id: int, name: string}>
         */
        public static function projectAgents(array $rows): array
        {
            $agents = [];
            foreach ($rows as $ag) {
                $agents[] = [
                    'id'   => (int) ($ag['id'] ?? 0),
                    'name' => (string) ($ag['name'] ?? ''),
                ];
            }
            return $agents;
        }

        public static function ensureRequestId(mixed $raw): string
        {
            $reqId = is_string($raw) ? $raw : '';
            return preg_match('/^[0-9a-f]{32}$/D', $reqId) === 1 ? $reqId : bin2hex(random_bytes(16));
        }
    }
}
