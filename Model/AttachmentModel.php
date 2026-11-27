<?php

namespace Kanboard\Plugin\Primer\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use PDOStatement;
use Throwable;

class AttachmentModel extends Base
{
    public function attach(int $docId, string $scopeType, int|string|null $scopeId, int $userId): void
    {
        $pdo = $this->db->getConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            // Serialize duplicate checks and inserts for this doc.
            $lock = DB_DRIVER === 'sqlite' ? '' : ' FOR UPDATE';
            if (DB_DRIVER === 'sqlite') {
                $this->query('UPDATE primer_docs SET id = id WHERE 1 = 0', []);
            }
            $doc = $this->query('SELECT project_id FROM primer_docs WHERE id = ?'.$lock, [$docId])->fetch(PDO::FETCH_ASSOC);
            if ($doc === false) {
                throw new InvalidArgumentException('Doc not found.');
            }

            $projectId = $doc['project_id'] === null ? null : (int) $doc['project_id'];
            $scopeId = $this->validateScope($projectId, $scopeType, $scopeId);
            $liveScopes = $this->query('SELECT scope_id FROM primer_attachments
                WHERE doc_id = ? AND scope_type = ? AND removed_at IS NULL'.$lock,
                [$docId, $scopeType])->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array($scopeId, $liveScopes, true)) {
                $this->insert($docId, $scopeType, $scopeId, $userId, ($this->primerClock)());
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /** Creates the first attachment inside the new doc's transaction. */
    public function attachDefault(int $docId, ?int $projectId, int $userId, int $createdAt): void
    {
        $this->insert(
            $docId,
            $projectId === null ? 'global' : 'project',
            $projectId === null ? null : (string) $projectId,
            $userId,
            $createdAt
        );
    }

    public function detach(int $attachmentId): void
    {
        $this->query('UPDATE primer_attachments SET removed_at = ? WHERE id = ? AND removed_at IS NULL',
            [($this->primerClock)(), $attachmentId]);
    }

    public function liveAt(int $docId, int $asOf): array
    {
        return $this->query('SELECT * FROM primer_attachments WHERE doc_id = ? AND created_at <= ?
            AND (removed_at IS NULL OR removed_at > ?) ORDER BY id', [$docId, $asOf, $asOf])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function validateScope(?int $projectId, string $scopeType, int|string|null $scopeId): ?string
    {
        if ($scopeType === 'global' && $projectId === null && $scopeId === null) {
            return null;
        }
        if ($scopeType === 'tag' && is_string($scopeId) && trim($scopeId) !== '' && mb_strlen($scopeId, 'UTF-8') <= 255) {
            return $scopeId;
        }

        $id = filter_var($scopeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($projectId === null || $id === false) {
            throw new InvalidArgumentException('Invalid attachment scope.');
        }

        $scopeProject = match ($scopeType) {
            'project' => $id,
            'swimlane' => $this->swimlaneModel->getById($id)['project_id'] ?? null,
            'column' => $this->columnModel->getById($id)['project_id'] ?? null,
            'category' => $this->categoryModel->getById($id)['project_id'] ?? null,
            'task' => $this->taskFinderModel->getById($id)['project_id'] ?? null,
            default => null,
        };
        if ($scopeProject === null || (int) $scopeProject !== $projectId) {
            throw new InvalidArgumentException('Invalid attachment scope.');
        }

        return (string) $id;
    }

    private function insert(int $docId, string $scopeType, ?string $scopeId, int $userId, int $createdAt): void
    {
        $this->query('INSERT INTO primer_attachments (doc_id, scope_type, scope_id, created_by, created_at)
            VALUES (?, ?, ?, ?, ?)', [$docId, $scopeType, $scopeId, $userId, $createdAt]);
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }
}
