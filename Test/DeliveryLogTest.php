<?php

use Kanboard\Plugin\Primer\Model\DeliveryLog;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class DeliveryLogTest extends Base
{
    use PrimerHarness;

    private DeliveryLog $log;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->now = self::NOW;
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $this->log = new DeliveryLog($this->container);
    }

    public function testRecordInsertsDeliveryAndItems(): void
    {
        $this->assertInstanceOf(DeliveryLog::class, $this->container['primerDeliveryLog']);
        $timer = $this->container['primerTimer'];
        $this->assertSame(self::TIMER_STEP_MS, $timer());
        $this->assertSame(2 * self::TIMER_STEP_MS, $timer());

        $scope = ['project_id' => $this->project, 'swimlane_id' => $this->swimlanes['Design'], 'task_id' => 21];
        $result = $this->bundle("# Context\r\n\nCafé  \n");
        $this->log->record($scope, $this->users['member'], null, 500, $result, null, 40);

        $rows = $this->rows('primer_deliveries');
        $this->assertCount(1, $rows);
        $this->assertEquals($scope + [
            'id' => $rows[0]['id'],
            'user_id' => $this->users['member'],
            'as_of' => null,
            'budget' => 500,
            'tokens_estimate' => 23,
            'markdown_hash' => hash('sha256', $result['markdown']),
            'markdown_bytes' => strlen($result['markdown']),
            'outcome' => 'ok',
            'overflow_needed' => null,
            'overflow_usable' => null,
            'count' => 1,
            'duration_ms' => 40,
            'first_seen' => self::NOW,
            'last_seen' => self::NOW,
        ], $rows[0]);
        $this->assertNull($rows[0]['as_of']);

        $items = $this->rows('primer_delivery_items', 'position');
        $this->assertSame([0, 1, 2, 3, 4], array_map('intval', array_column($items, 'position')));
        $this->assertEquals(array_fill(0, 5, $rows[0]['id']), array_column($items, 'delivery_id'));
        $this->assertSame(['doc', 'provider', 'notes', 'replaced', 'provider'], array_column($items, 'kind'));
        $this->assertEquals([19, null, 12, 7, null], array_column($items, 'doc_id'));
        $this->assertEquals([3, null, 2, 8, null], array_column($items, 'revision'));
        $this->assertSame([null, 'live.status', null, null, 'live.queue'], array_column($items, 'provider_id'));
        $this->assertSame([null, hash('sha256', 'Zirconium Live'), null, null, null], array_column($items, 'section_hash'));
        $this->assertSame(['always', 'optional', 'optional', 'always', 'optional'], array_column($items, 'tier'));
        $this->assertSame(['project', 'task', 'task', 'global', 'project'], array_column($items, 'layer'));
        $this->assertSame([1, 1, 0, 0, 0], array_map('intval', array_column($items, 'included')));
    }

    public function testIdenticalRepeatCollapses(): void
    {
        $result = $this->bundle('Same');
        $this->record($result, duration: 40);
        $this->now += 60;
        $this->record($result, duration: 90);
        $this->assertRepeat(2, self::NOW + 60);

        $this->now += 60;
        $this->record($result, duration: 40);
        $this->assertRepeat(3, self::NOW + 120);
    }

    public function testChangedBundleStartsNewRow(): void
    {
        foreach (['A', 'B', 'A'] as $markdown) {
            $this->record($this->bundle($markdown));
        }

        $rows = $this->rows('primer_deliveries');
        $this->assertSame(array_map(static fn ($text) => hash('sha256', $text), ['A', 'B', 'A']), array_column($rows, 'markdown_hash'));
        $this->assertSame([1, 1, 1], array_map('intval', array_column($rows, 'count')));
    }

    public function testCollapseIsPerUserScopeModeOutcome(): void
    {
        $overflow = ['needed' => 81, 'usable' => 80];
        $result = $this->bundle('{"needed":81,"usable":80}');
        $this->record($result);
        $this->record($result, user: $this->users['manager']);
        $this->record($result, task: 22);
        $this->record($result, swimlane: $this->swimlanes['Design']);
        $this->log->record(['project_id' => $this->otherProject, 'task_id' => 21], $this->users['member'], null, 500, $result, null, 40);
        $this->record($result, asOf: self::NOW - 60);
        $this->log->record(['project_id' => $this->project, 'task_id' => 21], $this->users['member'], null, 500, null, $overflow, 40);

        $rows = $this->rows('primer_deliveries');
        $this->assertCount(7, $rows);
        $this->assertSame([hash('sha256', $result['markdown'])], array_values(array_unique(array_column($rows, 'markdown_hash'))));

        $this->record($result, asOf: self::NOW - 60);
        $rows = $this->rows('primer_deliveries');
        $this->assertCount(7, $rows);
        $this->assertSame(2, (int) $rows[5]['count']);
        $this->assertSame(self::NOW - 60, (int) $rows[5]['as_of']);
    }

    public function testCollapseKeyIncludesBudgetAndExactAsOf(): void
    {
        $result = $this->bundle('Same');
        $scope = ['project_id' => $this->project, 'task_id' => 21];
        foreach ([[null, 500], [null, 800], [self::NOW - 60, 500], [self::NOW - 120, 500], [self::NOW - 60, 800]] as [$asOf, $budget]) {
            $this->log->record($scope, $this->users['member'], $asOf, $budget, $result, null, 40);
        }

        $rows = $this->rows('primer_deliveries');
        $this->assertCount(5, $rows);
        $this->assertSame([500, 800, 500, 500, 800], array_map('intval', array_column($rows, 'budget')));
        $this->assertSame([null, null, self::NOW - 60, self::NOW - 120, self::NOW - 60],
            array_map(static fn ($v) => $v === null ? null : (int) $v, array_column($rows, 'as_of')));

        // A repeat of an older key still collapses into its own row.
        $this->log->record($scope, $this->users['member'], self::NOW - 60, 500, $result, null, 40);
        $this->log->record($scope, $this->users['member'], null, 500, $result, null, 40);
        $rows = $this->rows('primer_deliveries');
        $this->assertCount(5, $rows);
        $this->assertSame([2, 1, 2, 1, 1], array_map('intval', array_column($rows, 'count')));
    }

    public function testOverflowRecordsNeededAndUsable(): void
    {
        $data = ['usable' => 80, 'needed' => 91, 'docs' => [['id' => 19, 'title' => 'Zirconium Title']], 'budget' => 100];
        $this->log->record(['project_id' => $this->project], $this->users['member'], null, 100, null, $data, 47);

        $rows = $this->rows('primer_deliveries');
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('overflow', $row['outcome']);
        $this->assertSame(0, (int) $row['tokens_estimate']);
        $this->assertSame(0, (int) $row['markdown_bytes']);
        $this->assertSame(91, (int) $row['overflow_needed']);
        $this->assertSame(80, (int) $row['overflow_usable']);
        $this->assertSame(hash('sha256', '{"budget":100,"docs":[{"id":19,"title":"Zirconium Title"}],"needed":91,"usable":80}'), $row['markdown_hash']);
        $this->assertSame([], $this->rows('primer_delivery_items'));
    }

    public function testNoContentStored(): void
    {
        $this->record($this->bundle("Zirconium Title\nZirconium Body\nZirconium Live"));
        $deliveries = $this->rows('primer_deliveries');
        $items = $this->rows('primer_delivery_items');

        $this->assertCount(1, $deliveries);
        $this->assertCount(5, $items);
        foreach ([...$deliveries, ...$items] as $row) {
            foreach ($row as $column => $value) {
                $this->assertDoesNotMatchRegularExpression('/title|body/i', $column);
                $this->assertStringNotContainsString('Zirconium', (string) $value, $column);
            }
        }
    }

    public function testEmitCalledOncePerRecord(): void
    {
        $this->log = new class ($this->container) extends DeliveryLog {
            public array $events = [];
            public array $emittedDuringTransaction = [];

            protected function emit(array $summary): void
            {
                $this->events[] = $summary;
                $this->emittedDuringTransaction[] = $this->db->getConnection()->inTransaction();
            }
        };

        $result = $this->bundle('Same');
        $this->record($result);
        $this->record($result);

        $summary = [
            'project_id' => $this->project,
            'task_id' => 21,
            'user_id' => $this->users['member'],
            'outcome' => 'ok',
            'markdown_hash' => hash('sha256', 'Same'),
        ];
        $this->assertEquals([$summary + ['count' => 1], $summary + ['count' => 2]], $this->log->events);
        $this->assertSame([false, false], $this->log->emittedDuringTransaction);
    }

    public function testPruneDeletesOlderThanRetention(): void
    {
        $config = $this->container['configModel'];
        $this->assertFalse($config->exists('primer_delivery_retention_days'));
        $this->assertFalse($config->exists('primer_delivery_pruned_at'));
        $old = $this->insertDelivery($this->project, self::NOW - 181 * 86400);
        $recent = $this->insertDelivery($this->project, self::NOW - 179 * 86400);
        $boundary = $this->insertDelivery($this->project, self::NOW - 180 * 86400);
        $db = $this->container['db'];
        $pdo = $db->getConnection();

        // Prove that the prune deletes items explicitly even without an FK cascade.
        $foreignKeys = DB_DRIVER === 'sqlite' && (bool) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
        if ($foreignKeys) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
        }
        try {
            $this->record($this->bundle('Current'));
        } finally {
            if ($foreignKeys) {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }

        $this->assertFalse($db->table('primer_deliveries')->eq('id', $old)->exists());
        $this->assertSame(0, $db->table('primer_delivery_items')->eq('delivery_id', $old)->count());
        $this->assertTrue($db->table('primer_deliveries')->eq('id', $recent)->exists());
        $this->assertSame(1, $db->table('primer_delivery_items')->eq('delivery_id', $recent)->count());
        $this->assertTrue($db->table('primer_deliveries')->eq('id', $boundary)->exists());
        $this->assertSame(self::NOW, (int) $config->getOption('primer_delivery_pruned_at'));
    }

    public function testPruneRunsAtMostHourly(): void
    {
        $this->record($this->bundle('Current'));
        $old = $this->insertDelivery($this->project, self::NOW - 181 * 86400);
        $deliveries = $this->container['db']->table('primer_deliveries');
        $config = $this->container['configModel'];

        $this->now += 59 * 60;
        $this->record($this->bundle('Current'));
        $this->assertTrue($deliveries->eq('id', $old)->exists());
        $this->assertSame(self::NOW, (int) $config->getOption('primer_delivery_pruned_at'));

        $this->now += 60;
        $this->record($this->bundle('Current'));
        $this->assertFalse($deliveries->exists());
        $this->assertSame($this->now, (int) $config->getOption('primer_delivery_pruned_at'));
    }

    public function testRetentionZeroKeepsForever(): void
    {
        $config = $this->container['configModel'];
        $this->assertTrue($config->save(['primer_delivery_retention_days' => '0']));
        $old = $this->insertDelivery($this->project, self::NOW - 10 * 365 * 86400);

        $this->record($this->bundle('Current'));

        $this->assertTrue($this->container['db']->table('primer_deliveries')->eq('id', $old)->exists());
        $this->assertFalse($config->exists('primer_delivery_pruned_at'));
    }

    public function testPruneIsScopedToNothingElse(): void
    {
        $this->now = self::NOW - 181 * 86400;
        $this->container['primerDocModel']->create($this->otherProject, [
            'title' => 'Handbook', 'body' => 'Project reference',
        ], $this->users['outsider']);
        $old = $this->insertDelivery($this->otherProject, $this->now);
        $db = $this->container['db'];
        $this->now = self::NOW;

        $this->record($this->bundle('Current'));

        $this->assertFalse($db->table('primer_deliveries')->eq('id', $old)->exists());
        $this->assertSame(0, $db->table('primer_delivery_items')->eq('delivery_id', $old)->count());
        $this->assertSame(1, $db->table('primer_docs')->count());
        $this->assertSame(1, $db->table('primer_revisions')->count());
    }

    public function testRecordFailureIsSwallowedAndWarned(): void
    {
        $logger = $this->getMockBuilder(Psr\Log\AbstractLogger::class)
            ->addMethods(['getLevel'])->onlyMethods(['log'])->getMock();
        $logger->method('getLevel')->willReturn(Psr\Log\LogLevel::WARNING);
        $logger->expects($this->once())->method('log')->with(
            Psr\Log\LogLevel::WARNING,
            "Primer: delivery log write failed (PDOException) project {$this->project} task 21",
            []
        );
        $this->container['logger']->setLogger($logger);
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('ALTER TABLE primer_deliveries RENAME TO primer_deliveries_unavailable');
        try {
            $this->record($this->bundle('Current'));
            $this->assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('ALTER TABLE primer_deliveries_unavailable RENAME TO primer_deliveries');
        }
    }

    public function testThrowingWarningLoggerIsSwallowed(): void
    {
        $logger = $this->getMockBuilder(Psr\Log\AbstractLogger::class)
            ->addMethods(['getLevel'])->onlyMethods(['log'])->getMock();
        $logger->method('getLevel')->willReturn(Psr\Log\LogLevel::WARNING);
        $logger->expects($this->once())->method('log')->willThrowException(new RuntimeException('log sink down'));
        $this->container['logger']->setLogger($logger);
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('ALTER TABLE primer_deliveries RENAME TO primer_deliveries_unavailable');
        try {
            $this->record($this->bundle('Current'));
            $this->assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('ALTER TABLE primer_deliveries_unavailable RENAME TO primer_deliveries');
        }
    }

    public function testStreamWalksKeysetNewestFirstWithinLimit(): void
    {
        $result = $this->bundle('Same');
        for ($i = 0; $i < 1001; $i++) {
            // Same last_seen for most rows forces the id tie-break across batches.
            if ($i % 400 === 0) {
                $this->now++;
            }
            $this->log->record(['project_id' => $this->project, 'task_id' => 21], $this->users['member'], null, 500,
                ['markdown' => "Run $i"], null, 40);
        }
        $this->log->record(['project_id' => $this->otherProject, 'task_id' => 21], $this->users['member'], null, 500, $result, null, 40);

        $expected = [];
        foreach ([0, 500, 1000] as $offset) {
            $expected = array_merge($expected, $this->log->query($this->project, [], 500, $offset)['deliveries']);
        }
        $this->assertCount(1001, $expected);
        $this->assertSame($expected, iterator_to_array($this->log->stream($this->project, [], 5000), false));
        $this->assertSame(array_slice($expected, 0, 501), iterator_to_array($this->log->stream($this->project, [], 501), false));
        $filtered = iterator_to_array($this->log->stream($this->project, ['since' => self::NOW + 3], 5000), false);
        $this->assertSame(array_values(array_filter($expected, fn ($d) => $d['last_seen'] >= self::NOW + 3)), $filtered);
    }

    public function testQueryFiltersAndOrders(): void
    {
        $result = $this->bundle('Same');
        $this->record($result);
        $this->now += 60;
        $this->record($result, task: 22);
        $this->now += 60;
        $this->record($result, user: $this->users['manager']);
        $this->now += 60;
        $this->record($result);
        $this->log->record(['project_id' => $this->otherProject, 'task_id' => 21], $this->users['member'], null, 500, $result, null, 40);
        $this->assertTrue($this->container['userModel']->remove($this->users['manager']));

        $page = $this->log->query($this->project, [], 2, 1);
        $this->assertSame(3, $page['total']);
        $this->assertSame([self::NOW + 120, self::NOW + 60], array_column($page['deliveries'], 'last_seen'));
        $this->assertSame([null, 'member'], array_column($page['deliveries'], 'username'));
        $this->assertSame([21, 22], array_column($page['deliveries'], 'task_id'));

        $page = $this->log->query($this->project, ['task_id' => 21, 'user_id' => $this->users['member']], 10, 0);
        $this->assertSame(1, $page['total']);
        $row = $page['deliveries'][0];
        $this->assertSame(2, $row['count']);
        $this->assertSame(self::NOW + 180, $row['last_seen']);
        $this->assertSame(self::NOW, $row['first_seen']);
        $this->assertSame(['doc', 'provider', 'notes', 'replaced', 'provider'], array_column($row['items'], 'kind'));
        $this->assertEquals([
            'kind' => 'provider', 'doc_id' => null, 'revision' => null, 'provider_id' => 'live.status',
            'section_hash' => hash('sha256', 'Zirconium Live'), 'tier' => 'optional', 'layer' => 'task', 'included' => true,
        ], $row['items'][1]);

        $this->assertSame(2, $this->log->query($this->project, ['task_id' => 21], 10, 0)['total']);
        $this->assertSame(2, $this->log->query($this->project, ['user_id' => $this->users['member']], 10, 0)['total']);
        $filters = ['since' => self::NOW + 60, 'until' => self::NOW + 120];
        $page = $this->log->query($this->project, $filters, 10, 0);
        $this->assertSame(2, $page['total']);
        $this->assertSame([self::NOW + 120, self::NOW + 60], array_column($page['deliveries'], 'last_seen'));
        $this->assertSame(['deliveries' => [], 'total' => 2], $this->log->query($this->project, $filters, 10, 2));
    }

    private function record(array $result, int $duration = 40, ?int $user = null, int $task = 21, ?int $asOf = null, ?int $swimlane = null): void
    {
        $scope = ['project_id' => $this->project, 'task_id' => $task, 'swimlane_id' => $swimlane];
        $this->log->record($scope, $user ?? $this->users['member'], $asOf, 500, $result, null, $duration);
    }

    private function insertDelivery(int $projectId, int $lastSeen): int
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('primer_deliveries')->insert([
            'project_id' => $projectId, 'user_id' => $this->users['member'],
            'budget' => 500, 'tokens_estimate' => 23, 'markdown_hash' => hash('sha256', 'Old'),
            'markdown_bytes' => 3, 'outcome' => 'ok', 'duration_ms' => 40,
            'first_seen' => $lastSeen - 3 * 86400, 'last_seen' => $lastSeen,
        ]));
        $id = (int) $db->getLastId();
        $this->assertTrue($db->table('primer_delivery_items')->insert([
            'delivery_id' => $id, 'position' => 0, 'kind' => 'doc', 'doc_id' => 19, 'revision' => 3,
            'tier' => 'always', 'layer' => 'project', 'included' => 1,
        ]));

        return $id;
    }

    private function assertRepeat(int $count, int $lastSeen): void
    {
        $rows = $this->rows('primer_deliveries');
        $this->assertCount(1, $rows);
        $this->assertSame($count, (int) $rows[0]['count']);
        $this->assertSame(self::NOW, (int) $rows[0]['first_seen']);
        $this->assertSame($lastSeen, (int) $rows[0]['last_seen']);
        $this->assertSame(90, (int) $rows[0]['duration_ms']);
        $this->assertCount(5, $this->rows('primer_delivery_items'));
    }

    private function bundle(string $markdown): array
    {
        return [
            'markdown' => $markdown,
            'tokens_estimate' => 23,
            'docs' => [
                ['kind' => 'doc', 'id' => 19, 'revision' => 3, 'tier' => 'always', 'layer' => 'project',
                    'included' => true, 'title' => 'Zirconium Title', 'body' => 'Zirconium Body'],
                ['kind' => 'provider', 'id' => 'live.status', 'revision' => null, 'tier' => 'optional', 'layer' => 'task',
                    'included' => true, 'section_hash' => hash('sha256', 'Zirconium Live'), 'text' => 'Zirconium Live'],
                ['kind' => 'notes', 'id' => 12, 'revision' => 2, 'tier' => 'optional', 'layer' => 'task', 'included' => false],
                ['kind' => 'replaced', 'id' => 7, 'revision' => 8, 'tier' => 'always', 'layer' => 'global', 'included' => false],
                ['kind' => 'provider', 'id' => 'live.queue', 'revision' => null, 'tier' => 'optional', 'layer' => 'project', 'included' => false],
            ],
        ];
    }

    private function rows(string $table, string $order = 'id'): array
    {
        return $this->container['db']->getConnection()->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
}
