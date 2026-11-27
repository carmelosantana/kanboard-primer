<?php

use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class SchemaTest extends Base
{
    use PrimerHarness;

    private const BODY = 'Zirconium project handbook';
    private PDO $pdo;
    private int $docId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->pdo = $this->container['db']->getConnection();

        $now = ($this->container['primerClock'])();
        $user = $this->users['member'];
        $this->pdo->prepare('INSERT INTO primer_docs
            (project_id, title, description, kind, owner_id, tier, replaces_id, valid_from,
             valid_until, invalidated_by, invalidated_reason, current_revision, creator_id, created_at, updated_at)
            VALUES (?, ?, ?, ?, NULL, ?, NULL, ?, NULL, NULL, NULL, 1, ?, ?, ?)')
            ->execute([$this->project, 'Handbook', 'Project reference', 'curated', 'always', $now, $user, $now, $now]);
        $this->docId = (int) $this->pdo->query('SELECT id FROM primer_docs')->fetchColumn();

        $this->insertRevision();
        $this->pdo->prepare('INSERT INTO primer_attachments
            (doc_id, scope_type, scope_id, created_by, created_at, removed_at)
            VALUES (?, ?, ?, ?, ?, NULL)')
            ->execute([$this->docId, 'project', (string) $this->project, $user, $now]);
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        parent::tearDown();
    }

    public function testDuplicateRevisionNumberThrows(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionCode(DB_DRIVER === 'postgres' ? '23505' : '23000');

        $this->insertRevision();
    }

    public function testProjectDeletionCascades(): void
    {
        $doc = $this->pdo->query('SELECT position, is_removed FROM primer_docs')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int) $doc['position']);
        $this->assertSame(0, (int) $doc['is_removed']);

        $tables = ['primer_docs', 'primer_revisions', 'primer_attachments'];
        foreach ($tables as $table) {
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }

        $this->pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$this->project]);

        foreach ($tables as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }
        if (DB_DRIVER === 'sqlite') {
            $this->assertSame([], $this->matchingDocs('zirconium'));
        }
    }

    public function testDocRemovalTimestampDefaultsToNullAndSupportsDatesBeyond2038(): void
    {
        $this->assertNull($this->pdo->query('SELECT removed_at FROM primer_docs')->fetchColumn());

        $removedAt = 4102444800; // 2100-01-01 UTC
        $this->pdo->prepare('INSERT INTO primer_docs
            (project_id, title, description, kind, tier, valid_from, current_revision, creator_id,
             created_at, updated_at, is_removed, removed_at)
            SELECT project_id, title, description, kind, tier, valid_from, current_revision, creator_id,
                   created_at, updated_at, 1, ?
            FROM primer_docs WHERE id = ?')
            ->execute([$removedAt, $this->docId]);
        $this->assertSame(
            $removedAt,
            (int) $this->pdo->query('SELECT removed_at FROM primer_docs WHERE removed_at IS NOT NULL')->fetchColumn(),
        );
    }

    public function testFullTextSearchFindsRevisionBody(): void
    {
        $this->assertSame([$this->docId], $this->matchingDocs('zirconium'));

        if (DB_DRIVER === 'postgres') {
            // PostgreSQL can evaluate the search expression by scanning the table without the GIN index.
            $index = $this->pdo->query("SELECT indexdef FROM pg_indexes
                WHERE schemaname = current_schema() AND tablename = 'primer_revisions'
                  AND indexdef LIKE '%USING gin (to_tsvector(''simple''::regconfig, body))%'");
            $this->assertNotFalse($index->fetchColumn(), 'Revision body GIN index is missing');
        }
    }

    public function testSqliteFullTextIndexTracksRevisionUpdates(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite maintains its FTS table through revision triggers');
        }

        $body = 'Tungsten project handbook';
        $this->pdo->prepare('UPDATE primer_revisions SET body = ?, hash = ? WHERE doc_id = ?')
            ->execute([$body, hash('sha256', $body), $this->docId]);

        $this->assertSame([], $this->matchingDocs('zirconium'));
        $this->assertSame([$this->docId], $this->matchingDocs('tungsten'));
    }

    private function insertRevision(): void
    {
        $this->pdo->prepare('INSERT INTO primer_revisions (doc_id, number, body, hash, creator_id, created_at)
            VALUES (?, 1, ?, ?, ?, ?)')
            ->execute([
                $this->docId,
                self::BODY,
                hash('sha256', self::BODY),
                $this->users['member'],
                ($this->container['primerClock'])(),
            ]);
    }

    private function matchingDocs(string $query): array
    {
        $sql = match (DB_DRIVER) {
            'sqlite' => 'SELECT doc_id FROM primer_fts WHERE primer_fts MATCH ?',
            'mysql' => 'SELECT doc_id FROM primer_revisions WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE)',
            'postgres' => "SELECT doc_id FROM primer_revisions WHERE to_tsvector('simple', body) @@ plainto_tsquery('simple', ?)",
        };
        $search = $this->pdo->prepare($sql);
        $search->execute([$query]);

        return array_map('intval', $search->fetchAll(PDO::FETCH_COLUMN));
    }
}
