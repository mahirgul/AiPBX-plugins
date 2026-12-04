<?php

declare(strict_types=1);

require_once __DIR__ . '/HubSpotCalls.php';

final class HubSpotDeliveryQueue
{
    /** @param callable(string, ?array=): array $request */
    public function __construct(private PDO $db, private Closure $request, private string $credentialHash)
    {
    }

    public static function enqueue(PDO $db, array $call, string $credentialHash): bool
    {
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO plg_hubspot_deliveries (call_key, status) VALUES (?, 'queued')")
                ->execute([$call['key']]);
            $db->prepare('INSERT INTO plg_hubspot_queue (call_key, credential_hash, payload, call_timestamp) VALUES (?, ?, ?, ?)')
                ->execute([$call['key'], $credentialHash, json_encode($call, JSON_THROW_ON_ERROR), $call['properties']['hs_timestamp']]);
            $db->commit();
            return true;
        } catch (Throwable $error) {
            $db->rollBack();
            if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                return false;
            }
            throw $error;
        }
    }

    public function tick(): ?array
    {
        $lock = (string) $this->db->query("SELECT CONCAT('aipbx_hubspot_', LEFT(SHA2(DATABASE(), 256), 24))")->fetchColumn();
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$lock]);
        if ((int) $stmt->fetchColumn() !== 1) {
            return null;
        }
        try {
            $this->recover();
            $cooldown = $this->db->prepare('SELECT 1 FROM plg_hubspot_queue WHERE credential_hash = ? AND rate_limited = 1 AND due_at > NOW() LIMIT 1');
            $cooldown->execute([$this->credentialHash]);
            if ($cooldown->fetchColumn() !== false) {
                return null;
            }

            $row = $this->db->query(
                "SELECT q.* FROM plg_hubspot_queue q JOIN plg_hubspot_deliveries d USING (call_key)
                 WHERE d.status = 'queued' AND q.due_at <= NOW()
                 ORDER BY q.due_at, d.created_at, q.call_key LIMIT 1"
            )->fetch(PDO::FETCH_ASSOC);
            return $row ? $this->dispatch($row) : null;
        } finally {
            $this->db->prepare('DO RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    private function recover(): void
    {
        // A worker might have died after HubSpot committed the call. A stale claim is
        // reviewable, even if the worker died before it submitted the request.
        $this->db->exec(
            "UPDATE plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
             SET d.status = 'review', q.payload = ''
             WHERE d.status = 'claimed' AND q.claimed_at < NOW() - INTERVAL 1 MINUTE"
        );
    }

    private function dispatch(array $row): array
    {
        $key = $row['call_key'];
        if (!hash_equals($this->credentialHash, $row['credential_hash'])) {
            return $this->finish($key, 'configuration_changed');
        }
        $call = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        try {
            $contact = HubSpotCalls::findContact($this->request, $call['number'], $call['raw_number']);
        } catch (HubSpotRateLimited $error) {
            return $this->defer($key, 'queued', $error->retryAfter, true);
        } catch (HubSpotRejected $error) {
            return $this->finish($key, 'rejected');
        } catch (RuntimeException $error) {
            if ($error instanceof PDOException) {
                throw $error;
            }
            if ((int) $row['attempts'] >= 4) {
                return $this->finish($key, 'lookup_failed');
            }
            return $this->defer($key, 'queued', 30 * (2 ** (int) $row['attempts']), false);
        }
        if ($contact === null) {
            return $this->finish($key, 'no_unique_match');
        }

        $claim = $this->db->prepare(
            "UPDATE plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
             SET d.status = 'claimed', q.contact_id = ?, q.claimed_at = NOW(), q.rate_limited = 0
             WHERE d.call_key = ? AND d.status = 'queued'"
        );
        $claim->execute([$contact, $key]);
        if ($claim->rowCount() === 0) {
            return ['status' => 'duplicate'];
        }
        try {
            $id = HubSpotCalls::writeCall($this->request, $call, $contact);
        } catch (HubSpotRateLimited $error) {
            return $this->defer($key, 'claimed', $error->retryAfter, true);
        } catch (HubSpotRejected $error) {
            return $this->finish($key, 'rejected');
        } catch (Throwable $error) {
            $this->db->prepare(
                "UPDATE plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
                 SET d.status = 'review', q.payload = '' WHERE d.call_key = ? AND d.status = 'claimed'"
            )->execute([$key]);
            return ['status' => 'review'];
        }
        return $this->finish($key, 'sent', $id);
    }

    private function defer(string $key, string $from, int $seconds, bool $rateLimited): array
    {
        $delay = max(1, min(86400, $seconds));
        $this->db->prepare(
            "UPDATE plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
             SET d.status = 'queued', q.due_at = NOW() + INTERVAL ? SECOND, q.claimed_at = NULL,
                 q.rate_limited = ?, q.attempts = q.attempts + ?
             WHERE d.call_key = ? AND d.status = ?"
        )->execute([$delay, (int) $rateLimited, (int) !$rateLimited, $key, $from]);
        return ['status' => $rateLimited ? 'rate_limited' : 'lookup_retry'];
    }

    private function finish(string $key, string $status, ?string $remoteId = null, ?string $expectedStatus = null): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'UPDATE plg_hubspot_deliveries SET status = ?, remote_id = ? WHERE call_key = ?'
                . ($expectedStatus === null ? '' : ' AND status = ?')
            );
            $params = [$status, $remoteId, $key];
            if ($expectedStatus !== null) {
                $params[] = $expectedStatus;
            }
            $stmt->execute($params);
            if ($stmt->rowCount() === 0) {
                $this->db->commit();
                return ['status' => 'already_processed'];
            }
            $this->db->prepare('DELETE FROM plg_hubspot_queue WHERE call_key = ?')->execute([$key]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $remoteId === null ? ['status' => $status] : ['status' => $status, 'remote_id' => $remoteId];
    }

    public function review(string $key): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.status, q.contact_id, q.call_timestamp, q.credential_hash
             FROM plg_hubspot_deliveries d JOIN plg_hubspot_queue q USING (call_key)
             WHERE d.call_key = ? AND d.status IN ('review', 'review_no_match', 'review_multiple')"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['contact_id'] === null) {
            return ['status' => 'review_unavailable'];
        }
        if (!hash_equals($this->credentialHash, $row['credential_hash'])) {
            return ['status' => 'configuration_changed'];
        }

        $result = HubSpotCalls::reconcile($this->request, $key, $row['contact_id'], $row['call_timestamp']);
        if ($result['status'] === 'sent') {
            return $this->finish($key, 'sent', $result['remote_id'], $row['status']);
        }
        $this->db->prepare('UPDATE plg_hubspot_deliveries SET status = ? WHERE call_key = ? AND status = ?')
            ->execute([$result['status'], $key, $row['status']]);
        return $result;
    }
}
