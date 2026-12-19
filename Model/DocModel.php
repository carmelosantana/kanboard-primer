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
    public const INVALIDATED_END_DATE = 1;

    public function create(?int $projectId, array $fields, int $userId): int
    {
        return $this->transaction(function () use ($projectId, $fields, $userId): int {
            $now = ($this->primerClock)();
            $docId = $this->insertDoc($projectId, $fields, $userId, $now);
            (new AttachmentModel($this->container))->attachDefault($docId, $projectId, $userId, $now);

            return $docId;
        });
    }

    public function save(
        int $docId,
        string $body,
        array $fields,
        int $userId,
        int $expectedRevision,
        bool $requireValid = false
    ): int {
        return $this->transaction(function () use ($docId, $body, $fields, $userId, $expectedRevision, $requireValid): int {
            $doc = $this->lockRevision($docId, $expectedRevision);
            $now = ($this->primerClock)();
            if ($requireValid && ((int) $doc['is_removed'] !== 0 || !$this->isValidAt($doc, $now))) {
                throw new InvalidArgumentException('Curated doc is unavailable.');
            }

            return $this->updateDoc($doc, $body, $fields, $userId, $now);
        });
    }

    /** Saves the editor's revision, validity and attachments within the same doc write. */
    public function saveCurated(
        int $projectId,
        ?int $docId,
        array $fields,
        int $userId,
        int $expectedRevision,
        ?array $desired,
        int $validFrom,
        ?int $validUntil
    ): int {
        return $this->transaction(function () use ($projectId, $docId, $fields, $userId, $expectedRevision, $desired, $validFrom, $validUntil): int {
            $now = ($this->primerClock)();
            $doc = $docId === null ? null : $this->lockRevision($docId, $expectedRevision);
            if (($doc === null && $expectedRevision !== 0)
                || ($doc !== null && ((int) $doc['project_id'] !== $projectId || $doc['kind'] !== 'curated' || (int) $doc['is_removed'] !== 0))) {
                throw new InvalidArgumentException('Invalid doc for this editor.');
            }

            $currentUntil = isset($doc['valid_until']) ? (int) $doc['valid_until'] : null;
            $validityChanged = $validFrom !== (int) ($doc['valid_from'] ?? $now) || $validUntil !== $currentUntil;
            if (isset($doc['invalidated_by']) && $validUntil !== $currentUntil) {
                throw new InvalidArgumentException('Invalidated docs keep their end date.', self::INVALIDATED_END_DATE);
            }
            if ($validityChanged && $validUntil !== null && $validUntil < $validFrom) {
                throw new InvalidArgumentException('Invalid validity window.');
            }

            $attachments = new AttachmentModel($this->container);
            $current = [];
            if ($docId !== null) {
                foreach ($attachments->liveAt($docId, $now) as $row) {
                    $current[$row['scope_type'].':'.$row['scope_id']] = $row;
                }
            }
            $target = $current;
            if ($desired !== null) {
                $target = [];
                foreach ($desired as $key => $row) {
                    $type = $row['scope_type'];
                    $scope = isset($current[$key]) ? $current[$key]['scope_id']
                        : $attachments->validateScope($projectId, $type, $row['scope_id'] ?? null);
                    $target[$type.':'.$scope] = ['scope_type' => $type, 'scope_id' => $scope];
                }
            }
            if ($target === [] && ($docId !== null || $desired !== null)) {
                throw new InvalidArgumentException('A doc must have at least one attachment.');
            }

            if ($docId === null) {
                $docId = $this->insertDoc($projectId, $fields, $userId, $now);
                if ($desired === null) {
                    $attachments->attachDefault($docId, $projectId, $userId, $now);
                }
            } else {
                $this->updateDoc($doc, $fields['body'], $fields, $userId, $now);
            }
            if ($validityChanged) {
                $this->setValidity($docId, $validFrom, $validUntil, $now);
            }
            foreach (array_diff_key($target, $current) as $row) {
                $attachments->attach($docId, $row['scope_type'], $row['scope_id'], $userId);
            }
            foreach (array_diff_key($current, $target) as $row) {
                $attachments->detach((int) $row['id']);
            }

            return $docId;
        });
    }

    private function setValidity(int $docId, int $validFrom, ?int $validUntil, int $now): void
    {
        $this->query('UPDATE primer_docs SET valid_from = ?, valid_until = ?, updated_at = ? WHERE id = ?',
            [$validFrom, $validUntil, $now, $docId]);
    }

    private function insertDoc(?int $projectId, array $fields, int $userId, int $now): int
    {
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

        return $docId;
    }

    private function lockRevision(int $docId, int $expectedRevision): array
    {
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

        return $doc;
    }

    private function updateDoc(array $doc, string $body, array $fields, int $userId, int $now): int
    {
        $docId = (int) $doc['id'];
        $projectId = $doc['project_id'] === null ? null : (int) $doc['project_id'];
        $metadata = $this->validateFields($fields + $doc, $projectId, $docId);
        $nextRevision = (int) $doc['current_revision'] + 1;
        $this->insertRevision($docId, $nextRevision, $body, $userId, $now);
        $this->query('UPDATE primer_docs SET title = ?, description = ?, tier = ?, replaces_id = ?,
            current_revision = ?, updated_at = ? WHERE id = ?',
            [...$metadata, $nextRevision, $now, $docId]);

        return $nextRevision;
    }

    /** Returns doc metadata and the selected revision, with note entries rebuilt through that revision. */
    public function get(int $docId, ?int $revision = null): ?array
    {
        $doc = $this->query('SELECT * FROM primer_docs WHERE id = ?', [$docId])->fetch(PDO::FETCH_ASSOC);
        if ($doc === false) {
            return null;
        }
        $row = $this->query('SELECT * FROM primer_revisions WHERE doc_id = ? AND number = ?',
            [$docId, $revision ?? $doc['current_revision']])->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        if ($doc['kind'] === 'notes') {
            $row = (new NoteModel($this->container))->rebuildRevision($row);
        }

        return $doc + ['revision' => $row];
    }

    public function revisionAt(int $docId, int $asOf): ?array
    {
        $row = $this->query('SELECT * FROM primer_revisions WHERE doc_id = ? AND created_at <= ?
            ORDER BY number DESC LIMIT 1', [$docId, $asOf])->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** The doc when it is live, curated and owned by a project: what the Context tab edits. */
    public function projectDoc(int $docId): ?array
    {
        $doc = $this->get($docId);

        return $doc === null || $doc['project_id'] === null || $doc['kind'] !== 'curated' || (int) $doc['is_removed'] !== 0 ? null : $doc;
    }

    public function history(int $docId, ?int $limit = null, int $offset = 0): array
    {
        $page = $limit === null ? '' : " LIMIT $limit OFFSET $offset";
        return $this->query('SELECT r.number, r.creator_id, r.created_at, r.hash, u.username
            FROM primer_revisions r LEFT JOIN users u ON u.id = r.creator_id
            WHERE r.doc_id = ? ORDER BY r.number DESC'.$page, [$docId])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function remove(int $docId): bool
    {
        return $this->transaction(function () use ($docId): bool {
            $now = ($this->primerClock)();

            return $this->query('UPDATE primer_docs SET is_removed = 1, removed_at = ?, updated_at = ?
                WHERE id = ? AND is_removed = 0', [$now, $now, $docId])->rowCount() === 1;
        });
    }

    public function invalidate(int $docId, int $userId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('An invalidation reason is required.');
        }
        $now = ($this->primerClock)();
        $this->query('UPDATE primer_docs
            SET valid_until = CASE WHEN valid_until IS NULL OR valid_until > ? THEN ? ELSE valid_until END,
                invalidated_by = ?, invalidated_reason = ?, updated_at = ?
            WHERE id = ? AND invalidated_by IS NULL', [$now, $now, $userId, $reason, $now, $docId]);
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

        return $this->query("SELECT DISTINCT d.* FROM primer_docs d
            JOIN primer_revisions r ON r.doc_id = d.id
                AND (r.number = d.current_revision OR (d.kind = 'notes' AND r.number < d.current_revision))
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

    /** Runs a doc write, joining the transaction when composing several Primer writes. */
    public function transaction(callable $operation): mixed
    {
        $pdo = $this->db->getConnection();
        if ($pdo->inTransaction()) {
            return $operation();
        }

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
