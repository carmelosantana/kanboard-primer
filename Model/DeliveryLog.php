<?php

namespace Kanboard\Plugin\Primer\Model;

use Kanboard\Core\Base;
use PDO;
use PDOStatement;
use Throwable;

class DeliveryLog extends Base
{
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
            $latest = $this->latestDelivery($projectId, $swimlaneId, $taskId, $userId, $asOf);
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
            $this->logger->warning('Primer: delivery log write failed ('.$error::class.") project $projectId task ".($taskId ?? 0));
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
        $conditions = ['d.project_id = ?'];
        $params = [$projectId];
        foreach (['task_id' => 'd.task_id = ?', 'user_id' => 'd.user_id = ?',
            'since' => 'd.last_seen >= ?', 'until' => 'd.last_seen <= ?'] as $filter => $condition) {
            if (isset($filters[$filter])) {
                $conditions[] = $condition;
                $params[] = $filters[$filter];
            }
        }
        $where = implode(' AND ', $conditions);
        $total = (int) $this->execute("SELECT COUNT(*) FROM primer_deliveries d WHERE $where", $params)->fetchColumn();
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

        return ['deliveries' => $deliveries, 'total' => $total];
    }

    protected function emit(array $summary): void
    {
    }

    private function latestDelivery(int $projectId, ?int $swimlaneId, ?int $taskId, int $userId, ?int $asOf): array|false
    {
        $conditions = ['project_id = ?', 'user_id = ?', $asOf === null ? 'as_of IS NULL' : 'as_of IS NOT NULL'];
        $params = [$projectId, $userId];
        foreach (['swimlane_id' => $swimlaneId, 'task_id' => $taskId] as $column => $id) {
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
