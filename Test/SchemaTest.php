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

    public function testDeliveryTablesExist(): void
    {
        $taskId = $this->createDeliveryTask();
        $deliveryId = $this->insertDelivery($taskId);
        $expected = [
            'id' => $deliveryId,
            'project_id' => $this->project,
            'swimlane_id' => $this->swimlanes['Default'],
            'task_id' => $taskId,
            'user_id' => $this->users['member'],
            'as_of' => 4102444700,
            'budget' => 1000,
            'tokens_estimate' => 150,
            'markdown_hash' => hash('sha256', self::BODY),
            'markdown_bytes' => strlen(self::BODY),
            'outcome' => 'ok',
            'overflow_needed' => null,
            'overflow_usable' => null,
            'count' => 1,
            'duration_ms' => 12,
            'first_seen' => 4102444800,
            'last_seen' => 4102444801,
        ];
        $this->assertEquals($expected, $this->pdo->query('SELECT * FROM primer_deliveries')->fetch(PDO::FETCH_ASSOC));

        $doc = [
            'delivery_id' => $deliveryId,
            'position' => 0,
            'kind' => 'doc',
            'doc_id' => $this->docId,
            'revision' => 1,
            'provider_id' => null,
            'section_hash' => null,
            'tier' => 'always',
            'layer' => 'project',
            'included' => 1,
        ];
        $provider = [
            'delivery_id' => $deliveryId,
            'position' => 1,
            'kind' => 'provider',
            'doc_id' => null,
            'revision' => null,
            'provider_id' => 'example',
            'section_hash' => hash('sha256', 'Example section'),
            'tier' => 'optional',
            'layer' => 'task',
            'included' => 1,
        ];
        $this->insertDeliveryItem($doc);
        $this->insertDeliveryItem($provider);
        $items = $this->pdo->query('SELECT * FROM primer_delivery_items ORDER BY position')->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(2, $items);
        $this->assertGreaterThan(0, (int) $items[0]['id']);
        $this->assertGreaterThan(0, (int) $items[1]['id']);
        $this->assertNotEquals($items[0]['id'], $items[1]['id']);
        unset($items[0]['id'], $items[1]['id']);
        $this->assertEquals([$doc, $provider], $items);
    }

    public function testProjectDeleteCascadesDeliveries(): void
    {
        if (DB_DRIVER === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->assertSame(1, (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn());
        }

        $deliveryId = $this->insertDelivery();
        $this->insertDeliveryItem([
            'delivery_id' => $deliveryId,
            'position' => 0,
            'kind' => 'doc',
            'doc_id' => $this->docId,
            'revision' => 1,
            'provider_id' => null,
            'section_hash' => null,
            'tier' => 'always',
            'layer' => 'project',
            'included' => 1,
        ]);

        $this->pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$this->project]);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM primer_deliveries')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM primer_delivery_items')->fetchColumn());
    }

    public function testTaskDeleteKeepsDeliveries(): void
    {
        $taskId = $this->createDeliveryTask();
        $deliveryId = $this->insertDelivery($taskId);

        $this->pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$taskId]);

        $delivery = $this->pdo->prepare('SELECT task_id FROM primer_deliveries WHERE id = ?');
        $delivery->execute([$deliveryId]);
        $this->assertSame($taskId, (int) $delivery->fetchColumn());
    }

    public function testSchemaVersionIsTwo(): void
    {
        $this->assertSame(2, \Kanboard\Plugin\Primer\Schema\VERSION);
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

    private function createDeliveryTask(): int
    {
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Review context',
            'project_id' => $this->project,
        ]);
        $this->assertGreaterThan(0, $taskId);

        return $taskId;
    }

    private function insertDelivery(?int $taskId = null): int
    {
        $this->pdo->prepare('INSERT INTO primer_deliveries
            (project_id, swimlane_id, task_id, user_id, as_of, budget, tokens_estimate,
             markdown_hash, markdown_bytes, outcome, overflow_needed, overflow_usable,
             duration_ms, first_seen, last_seen)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?)')
            ->execute([
                $this->project,
                $taskId === null ? null : $this->swimlanes['Default'],
                $taskId,
                $this->users['member'],
                4102444700,
                1000,
                150,
                hash('sha256', self::BODY),
                strlen(self::BODY),
                'ok',
                12,
                4102444800,
                4102444801,
            ]);

        return (int) $this->pdo->query('SELECT id FROM primer_deliveries')->fetchColumn();
    }

    private function insertDeliveryItem(array $item): void
    {
        $this->pdo->prepare('INSERT INTO primer_delivery_items
            (delivery_id, position, kind, doc_id, revision, provider_id, section_hash, tier, layer, included)
            VALUES (:delivery_id, :position, :kind, :doc_id, :revision, :provider_id, :section_hash, :tier, :layer, :included)')
            ->execute($item);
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
