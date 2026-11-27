<?php

namespace Kanboard\Plugin\Primer\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

class DocModel extends Base
{
    public function create(?int $projectId, array $fields, int $userId): int
    {
        return $this->write(function () use ($projectId, $fields, $userId): int {
            $now = ($this->primerClock)();
            $metadata = $this->validateFields($fields + [
                'title' => '',
                'description' => '',
                'tier' => 'optional',
                'replaces_id' => null,
            ], $projectId);
            $this->query("INSERT INTO primer_docs
                (title, description, tier, replaces_id, project_id, kind, current_revision,
                 valid_from, creator_id, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, 'curated', 1, ?, ?, ?, ?)",
                [...$metadata, $projectId, $now, $userId, $now, $now]);
            $docId = (int) $this->db->getLastId();
            $this->insertRevision($docId, 1, $fields['body'] ?? '', $userId, $now);
            (new AttachmentModel($this->container))->attachDefault($docId, $projectId, $userId, $now);

            return $docId;
        });
    }

    public function save(int $docId, string $body, array $fields, int $userId, int $expectedRevision): int
    {
        return $this->write(function () use ($docId, $body, $fields, $userId, $expectedRevision): int {
            $sql = 'SELECT * FROM primer_docs WHERE id = ?';
            if (DB_DRIVER !== 'sqlite') {
                $sql .= ' FOR UPDATE';
            }
            $doc = $this->query($sql, [$docId])->fetch(PDO::FETCH_ASSOC);
            if ($doc === false) {
                throw new InvalidArgumentException('Doc not found.');
            }
            $currentRevision = (int) $doc['current_revision'];
            if ($currentRevision !== $expectedRevision) {
                throw new RevisionConflict($currentRevision);
            }

            $projectId = $doc['project_id'] === null ? null : (int) $doc['project_id'];
            $metadata = $this->validateFields($fields + $doc, $projectId, $docId);
            $now = ($this->primerClock)();
            $nextRevision = $currentRevision + 1;
            $this->insertRevision($docId, $nextRevision, $body, $userId, $now);
            $this->query('UPDATE primer_docs SET title = ?, description = ?, tier = ?, replaces_id = ?,
                current_revision = ?, updated_at = ? WHERE id = ?',
                [...$metadata, $nextRevision, $now, $docId]);

            return $nextRevision;
        });
    }

    /** Returns the doc metadata with the selected revision row under the revision key. */
    public function get(int $docId, ?int $revision = null): ?array
    {
        $doc = $this->query('SELECT * FROM primer_docs WHERE id = ?', [$docId])->fetch(PDO::FETCH_ASSOC);
        if ($doc === false) {
            return null;
        }
        $row = $this->query('SELECT * FROM primer_revisions WHERE doc_id = ? AND number = ?',
            [$docId, $revision ?? $doc['current_revision']])->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $doc + ['revision' => $row];
    }

    public function revisionAt(int $docId, int $asOf): ?array
    {
        $row = $this->query('SELECT * FROM primer_revisions WHERE doc_id = ? AND created_at <= ?
            ORDER BY number DESC LIMIT 1', [$docId, $asOf])->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function invalidate(int $docId, int $userId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('An invalidation reason is required.');
        }
        $now = ($this->primerClock)();
        $this->query('UPDATE primer_docs SET valid_until = ?, invalidated_by = ?, invalidated_reason = ?,
            updated_at = ? WHERE id = ?', [$now, $userId, $reason, $now, $docId]);
    }

    public function isValidAt(array $doc, int $asOf): bool
    {
        return $doc['valid_from'] <= $asOf && ($doc['valid_until'] === null || $doc['valid_until'] > $asOf);
    }

    /** Searches the current bodies and returns matching doc metadata in the requested namespace. */
    public function search(?int $projectId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        [$scope, $params] = $this->projectScope($projectId);
        [$join, $match] = match (DB_DRIVER) {
            'sqlite' => ['JOIN primer_fts ON primer_fts.rowid = r.id', 'primer_fts MATCH ?'],
            'mysql' => ['', 'MATCH (r.body) AGAINST (? IN NATURAL LANGUAGE MODE)'],
            'postgres' => ['', "to_tsvector('simple', r.body) @@ plainto_tsquery('simple', ?)"],
        };
        if (DB_DRIVER === 'sqlite') {
            // Quote each term so punctuation and FTS operators in user text are treated literally.
            $terms = preg_split('/\s+/', $query);
            $query = implode(' ', array_map(static fn (string $term): string => '"'.str_replace('"', '""', $term).'"', $terms));
        }

        return $this->query("SELECT d.* FROM primer_docs d
            JOIN primer_revisions r ON r.doc_id = d.id AND r.number = d.current_revision
            $join WHERE $scope AND d.is_removed = 0 AND $match ORDER BY d.title, d.id",
            [...$params, $query])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function validateFields(array $fields, ?int $projectId, ?int $docId = null): array
    {
        $title = trim($fields['title']);
        $description = $fields['description'];
        $tier = $fields['tier'];
        $replacesId = $fields['replaces_id'];
        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
            throw new InvalidArgumentException('A title must have 1 to 255 characters.');
        }
        if (mb_strlen($description, 'UTF-8') > 200) {
            throw new InvalidArgumentException('A description must have at most 200 characters.');
        }
        if (!in_array($tier, ['always', 'optional'], true)) {
            throw new InvalidArgumentException('Invalid doc tier.');
        }

        [$scope, $params] = $this->projectScope($projectId);
        $titles = $this->query("SELECT d.id, d.title FROM primer_docs d WHERE $scope", $params)->fetchAll(PDO::FETCH_ASSOC);
        $foldedTitle = mb_convert_case($title, MB_CASE_FOLD, 'UTF-8');
        foreach ($titles as $existing) {
            if ((int) $existing['id'] !== $docId && mb_convert_case($existing['title'], MB_CASE_FOLD, 'UTF-8') === $foldedTitle) {
                throw new InvalidArgumentException('A doc with this title already exists.');
            }
        }

        if ($replacesId !== null) {
            if (filter_var($replacesId, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException('A replacement must be a doc in the same project or global.');
            }
            $target = $this->query("SELECT d.id FROM primer_docs d
                WHERE d.id = ? AND (d.project_id IS NULL OR $scope)", [$replacesId, ...$params])->fetchColumn();
            if ($target === false || (int) $target === $docId) {
                throw new InvalidArgumentException('A replacement must be another doc in the same project or global.');
            }
        }

        return [$title, $description, $tier, $replacesId];
    }

    private function projectScope(?int $projectId): array
    {
        return $projectId === null ? ['d.project_id IS NULL', []] : ['d.project_id = ?', [$projectId]];
    }

    private function insertRevision(int $docId, int $number, string $body, int $userId, int $now): void
    {
        $this->query('INSERT INTO primer_revisions (doc_id, number, body, hash, creator_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?)', [$docId, $number, $body, hash('sha256', $body), $userId, $now]);
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    private function write(callable $operation): int
    {
        $pdo = $this->db->getConnection();
        // Serialize title checks with writes, even in a namespace that has no docs yet.
        $mysqlLock = "CONCAT('primer-docs:', SHA1(DATABASE()))";
        if (DB_DRIVER === 'mysql' && (int) $pdo->query("SELECT GET_LOCK($mysqlLock, 10)")->fetchColumn() !== 1) {
            throw new RuntimeException('Unable to acquire the Primer doc write lock.');
        }

        try {
            $pdo->beginTransaction();
            match (DB_DRIVER) {
                'sqlite' => $pdo->exec('UPDATE primer_docs SET current_revision = current_revision WHERE 1 = 0'),
                'postgres' => $pdo->exec('LOCK TABLE primer_docs IN SHARE ROW EXCLUSIVE MODE'),
                'mysql' => null,
            };

            $result = $operation();
            $pdo->commit();

            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } finally {
            if (DB_DRIVER === 'mysql') {
                $pdo->query("DO RELEASE_LOCK($mysqlLock)");
            }
        }
    }
}
