<?php

namespace Kanboard\Plugin\Primer\Model;

use Kanboard\Core\Base;
use PDO;
use PDOStatement;
use Throwable;

class DeliveryLog extends Base
{
    /** Deepest offset a paged read may ask for; narrow with filters beyond it. */
    public const MAX_OFFSET = 10000;
    /** Rows one JSONL export writes before its truncation marker. */
    public const EXPORT_MAX_ROWS = 10000;
    private const STREAM_BATCH = 500;

    public function record(
        array $scope,
        int $userId,
        ?int $asOf,
        int $budget,
        ?array $result,
        ?array $overflow,
        int $durationMs
    ): void {
        $projectId = $scope['project_id'];
        $taskId = $scope['task_id'] ?? null;
        $pdo = null;
        try {
            $swimlaneId = $scope['swimlane_id'] ?? null;
            $markdown = $result['markdown'] ?? '';
            $outcome = $overflow === null ? 'ok' : 'overflow';
            if ($overflow !== null) {
                ksort($overflow);
                $hash = hash('sha256', json_encode($overflow, JSON_THROW_ON_ERROR));
            } else {
                $hash = hash('sha256', $markdown);
            }

            $connection = $this->db->getConnection();
            $connection->beginTransaction();
            $pdo = $connection;
            if (DB_DRIVER === 'sqlite') {
                // Acquire the write lock before selecting to avoid upgrading a read transaction.
                $pdo->exec('UPDATE primer_deliveries SET count = count WHERE 1 = 0');
            }
            $now = ($this->primerClock)();
            $latest = $this->latestDelivery($projectId, $swimlaneId, $taskId, $userId, $asOf, $budget);
            $count = 0;
            if ($latest !== false && $latest['outcome'] === $outcome && $latest['markdown_hash'] === $hash) {
                $id = $latest['id'];
                $updated = $this->execute('UPDATE primer_deliveries SET count = count + 1, last_seen = ?,
                    duration_ms = CASE WHEN duration_ms < ? THEN ? ELSE duration_ms END WHERE id = ?',
                    [$now, $durationMs, $durationMs, $id]);
                if ($updated->rowCount() > 0) {
                    $count = (int) $this->execute('SELECT count FROM primer_deliveries WHERE id = ?', [$id])->fetchColumn();
                }
            }
            // A concurrent prune may have removed the repeat candidate after the lookup.
            if ($count === 0) {
                $this->execute('INSERT INTO primer_deliveries
                    (project_id, swimlane_id, task_id, user_id, as_of, budget, tokens_estimate, markdown_hash, markdown_bytes,
                     outcome, overflow_needed, overflow_usable, duration_ms, first_seen, last_seen)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                    $projectId, $swimlaneId, $taskId, $userId, $asOf, $budget, $result['tokens_estimate'] ?? 0,
                    $hash, strlen($markdown), $outcome, $overflow['needed'] ?? null, $overflow['usable'] ?? null,
                    $durationMs, $now, $now,
                ]);
                $this->insertItems($this->db->getLastId(), $result['docs'] ?? []);
                $count = 1;
            }
            $pdo->commit();

            $this->emit([
                'project_id' => $projectId,
                'task_id' => $taskId,
                'user_id' => $userId,
                'outcome' => $outcome,
                'markdown_hash' => $hash,
                'count' => $count,
            ]);
            $this->prune($pdo, $now);
        } catch (Throwable $error) {
            if ($pdo?->inTransaction()) {
                $pdo->rollBack();
            }
            try {
                $this->logger->warning('Primer: delivery log write failed ('.$error::class.") project $projectId task ".($taskId ?? 0));
            } catch (Throwable) {
                // Deliver-and-warn: a failing logger never fails the delivery.
            }
        }
    }

    private function prune(PDO $pdo, int $now): void
    {
        $retention = filter_var($this->configModel->getOption('primer_delivery_retention_days', 180),
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $retention = $retention === false ? 180 : $retention;
        $marker = 'primer_delivery_pruned_at';
        if ($retention === 0 || $now - (int) $this->configModel->getOption($marker, 0) < 3600) {
            return;
        }

        $pdo->beginTransaction();
        // Serialize the prune across requests, including the first run before the marker exists.
        $option = $this->db->escapeIdentifier('option');
        $value = $this->db->escapeIdentifier('value');
        $insert = DB_DRIVER === 'mysql' ? "ON DUPLICATE KEY UPDATE $value = $value" : "ON CONFLICT ($option) DO NOTHING";
        $this->execute("INSERT INTO settings ($option, $value) VALUES (?, '0') $insert", [$marker]);
        $lock = DB_DRIVER === 'sqlite' ? '' : ' FOR UPDATE';
        $prunedAt = (int) $this->execute("SELECT $value FROM settings WHERE $option = ?".$lock, [$marker])->fetchColumn();
        if ($now - $prunedAt >= 3600) {
            $cutoff = (int) max(PHP_INT_MIN, $now - $retention * 86400);
            // Hold expired parent rows stable while explicitly deleting their children.
            $this->execute('UPDATE primer_deliveries SET last_seen = last_seen WHERE last_seen < ?', [$cutoff]);
            $this->execute('DELETE FROM primer_delivery_items WHERE delivery_id IN (
                SELECT id FROM primer_deliveries WHERE last_seen < ?
            )', [$cutoff]);
            $this->execute('DELETE FROM primer_deliveries WHERE last_seen < ?', [$cutoff]);
            $this->execute("UPDATE settings SET $value = ? WHERE $option = ?", [$now, $marker]);
        }
        $pdo->commit();
    }

    public function query(int $projectId, array $filters, int $limit, int $offset): array
    {
        [$conditions, $params] = $this->conditions($projectId, $filters);
        $where = implode(' AND ', $conditions);
        $total = (int) $this->execute("SELECT COUNT(*) FROM primer_deliveries d WHERE $where", $params)->fetchColumn();

        return ['deliveries' => $this->fetchPage($where, $params, $limit, $offset), 'total' => $total];
    }

    /**
     * Newest first, keyset-paged on (last_seen, id): no COUNT and no OFFSET, at most $maxRows rows.
     */
    public function stream(int $projectId, array $filters, int $maxRows): \Generator
    {
        $cursor = null;
        while ($maxRows > 0) {
            [$conditions, $params] = $this->conditions($projectId, $filters);
            if ($cursor !== null) {
                $conditions[] = '(d.last_seen < ? OR (d.last_seen = ? AND d.id < ?))';
                array_push($params, $cursor[0], $cursor[0], $cursor[1]);
            }
            $batch = $this->fetchPage(implode(' AND ', $conditions), $params, min(self::STREAM_BATCH, $maxRows), 0);
            foreach ($batch as $delivery) {
                yield $delivery;
            }
            $maxRows -= count($batch);
            if (count($batch) < self::STREAM_BATCH) {
                return;
            }
            $last = end($batch);
            $cursor = [$last['last_seen'], $last['id']];
        }
    }

    private function conditions(int $projectId, array $filters): array
    {
        $conditions = ['d.project_id = ?'];
        $params = [$projectId];
        foreach (['task_id' => 'd.task_id = ?', 'user_id' => 'd.user_id = ?',
            'since' => 'd.last_seen >= ?', 'until' => 'd.last_seen <= ?'] as $filter => $condition) {
            if (isset($filters[$filter])) {
                $conditions[] = $condition;
                $params[] = $filters[$filter];
            }
        }

        return [$conditions, $params];
    }

    private function fetchPage(string $where, array $params, int $limit, int $offset): array
    {
        $deliveries = $this->execute("SELECT d.*, u.username FROM primer_deliveries d
            LEFT JOIN users u ON u.id = d.user_id WHERE $where
            ORDER BY d.last_seen DESC, d.id DESC LIMIT $limit OFFSET $offset", $params)->fetchAll(PDO::FETCH_ASSOC);
        $itemsByDelivery = $this->itemsByDelivery(array_column($deliveries, 'id'));

        foreach ($deliveries as &$delivery) {
            foreach (['id', 'project_id', 'swimlane_id', 'task_id', 'user_id', 'as_of', 'budget', 'tokens_estimate',
                'markdown_bytes', 'overflow_needed', 'overflow_usable', 'count', 'duration_ms', 'first_seen', 'last_seen'] as $column) {
                $delivery[$column] = isset($delivery[$column]) ? (int) $delivery[$column] : null;
            }
            $delivery['items'] = $itemsByDelivery[$delivery['id']] ?? [];
        }
        unset($delivery);

        return $deliveries;
    }

    protected function emit(array $summary): void
    {
    }

    private function latestDelivery(int $projectId, ?int $swimlaneId, ?int $taskId, int $userId, ?int $asOf, int $budget): array|false
    {
        // The repeat key: user, scope, budget and the exact replay time (null for live).
        $conditions = ['project_id = ?', 'user_id = ?', 'budget = ?'];
        $params = [$projectId, $userId, $budget];
        foreach (['swimlane_id' => $swimlaneId, 'task_id' => $taskId, 'as_of' => $asOf] as $column => $id) {
            if ($id === null) {
                $conditions[] = "$column IS NULL";
            } else {
                $conditions[] = "$column = ?";
                $params[] = $id;
            }
        }
        $where = implode(' AND ', $conditions);

        return $this->execute("SELECT id, outcome, markdown_hash FROM primer_deliveries WHERE $where
            ORDER BY last_seen DESC, id DESC LIMIT 1", $params)->fetch(PDO::FETCH_ASSOC);
    }

    private function insertItems(int $deliveryId, array $docs): void
    {
        if ($docs === []) {
            return;
        }
        $statement = $this->db->getConnection()->prepare('INSERT INTO primer_delivery_items
            (delivery_id, position, kind, doc_id, revision, provider_id, section_hash, tier, layer, included)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (array_values($docs) as $position => $doc) {
            $provider = $doc['kind'] === 'provider';
            $statement->execute([
                $deliveryId, $position, $doc['kind'], $provider ? null : $doc['id'], $provider ? null : $doc['revision'],
                $provider ? $doc['id'] : null, $provider ? ($doc['section_hash'] ?? null) : null,
                $doc['tier'], $doc['layer'], (int) $doc['included'],
            ]);
        }
    }

    private function itemsByDelivery(array $deliveryIds): array
    {
        if ($deliveryIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($deliveryIds), '?'));
        $items = $this->execute("SELECT delivery_id, kind, doc_id, revision, provider_id, section_hash, tier, layer, included
            FROM primer_delivery_items WHERE delivery_id IN ($placeholders) ORDER BY delivery_id, position", $deliveryIds);
        $grouped = [];
        while ($item = $items->fetch(PDO::FETCH_ASSOC)) {
            $deliveryId = $item['delivery_id'];
            unset($item['delivery_id']);
            $item['doc_id'] = isset($item['doc_id']) ? (int) $item['doc_id'] : null;
            $item['revision'] = isset($item['revision']) ? (int) $item['revision'] : null;
            $item['included'] = (bool) $item['included'];
            $grouped[$deliveryId][] = $item;
        }

        return $grouped;
    }

    private function execute(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }
}
