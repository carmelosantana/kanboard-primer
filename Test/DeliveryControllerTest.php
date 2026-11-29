<?php

use Kanboard\Controller\AppController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Primer\Controller\ContextController;
use Kanboard\Plugin\Primer\Controller\DeliveryController;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class DeliveryControllerTest extends Base
{
    use PrimerHarness;

    private int $task;
    private int $now = self::NOW;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        $this->setUpPrimer();
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $this->task = (int) $this->container['taskCreationModel']->create([
            'title' => 'Review context', 'project_id' => $this->project,
        ]);
    }

    public function testTaskPageListsDeliveries(): void
    {
        $hash = '0123456789abcdef'.str_repeat('0', 48);
        $items = [
            ['kind' => 'doc', 'id' => 12, 'revision' => 3, 'tier' => 'always', 'layer' => 'project', 'included' => true],
            ['kind' => 'provider', 'id' => 'live.status', 'section_hash' => $hash,
                'tier' => 'optional', 'layer' => 'task', 'included' => true],
            ['kind' => 'doc', 'id' => 13, 'revision' => 2, 'tier' => 'optional', 'layer' => 'project', 'included' => false],
        ];
        $scope = ['project_id' => $this->project, 'task_id' => $this->task];
        $log = $this->container['primerDeliveryLog'];
        $result = ['markdown' => 'Context', 'tokens_estimate' => 23, 'docs' => $items];
        $log->record($scope, $this->users['member'], null, 8000, $result, null, 10);
        $this->now += 60;
        $log->record($scope, $this->users['member'], null, 8000, $result, null, 25);
        $this->now += 60;
        $log->record($scope, $this->users['manager'], self::NOW - 60, 8000, $result, null, 10);
        $this->now += 60;
        $log->record($scope, $this->users['viewer'], null, 4000, null, ['needed' => 3201, 'usable' => 3200], 10);

        // A project-level delivery must not appear in the task log.
        $log->record(['project_id' => $this->project], $this->users['outsider'], null, 8000, $result, null, 10);

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<h2>What agents saw</h2>', $html);
        $this->assertStringContainsString('plugins/Primer/Assets/css/primer.css', $html);
        $rows = $this->rows($html);
        $this->assertCount(3, $rows);

        foreach ([
            [$rows[0], 'viewer', 'overflow', self::NOW + 180, 'delivery time'],
            [$rows[1], 'manager', 'replay', self::NOW - 60, 'snapshot time'],
            [$rows[2], 'member', '', self::NOW, 'delivery time'],
        ] as [$row, $username, $badge, $asOf, $label]) {
            $this->assertStringContainsString($username, $row);
            preg_match_all('~<span class="kbx-badge[^"]*"[^>]*>([^<]+)</span>~', $row, $badges);
            $this->assertSame($badge === '' ? [] : [$badge], $badges[1]);
            $this->assertStringContainsString('/primer/task/'.$this->task.'/preview?as_of='.$asOf.'"', $row);
            $this->assertStringContainsString('title="'.t('Open the context as of the %s', $label).'"', $row);
        }
        $this->assertStringContainsString('Snapshot <time datetime="'.gmdate('c', self::NOW - 60).'">'
            .gmdate('Y-m-d H:i:s', self::NOW - 60).' UTC</time>', $rows[1]);
        $this->assertStringNotContainsString('Snapshot', $rows[0].$rows[2]);

        $this->assertStringContainsString('/primer/doc/12/history?revision=3', $rows[2]);
        $this->assertStringContainsString('live.status', $rows[2]);
        $this->assertStringContainsString('<code>0123456789ab</code>', $rows[2]);
        $this->assertStringNotContainsString($hash, $rows[2]);
        $this->assertStringContainsString('Included', $rows[2]);
        $this->assertStringContainsString('Dropped', $rows[2]);
        foreach (['8000', '23', '25 ms', '2'] as $metric) {
            $this->assertStringContainsString('<td>'.$metric.'</td>', $rows[2]);
        }
        foreach ([self::NOW, self::NOW + 60] as $seen) {
            $this->assertStringContainsString(gmdate('Y-m-d H:i:s', $seen).' UTC', $rows[2]);
        }
    }

    public function testTaskPageEscapes(): void
    {
        $userId = (int) $this->container['userModel']->create(['username' => '<script>x</script>']);
        $this->record('Context', $userId);

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function testTaskPageLinksOnlyScopedDocRevisions(): void
    {
        $items = [
            ['kind' => 'doc', 'id' => 12, 'revision' => 3, 'tier' => 'always', 'layer' => 'global', 'included' => true],
            ['kind' => 'doc', 'id' => 13, 'revision' => 2, 'tier' => 'always', 'layer' => 'project', 'included' => true],
        ];
        $this->container['primerDeliveryLog']->record(
            ['project_id' => $this->project, 'task_id' => $this->task],
            $this->users['member'], null, 8000, ['markdown' => 'Context', 'docs' => $items], null, 10
        );

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Doc #12 r3', $html);
        $this->assertStringNotContainsString('href="/primer/doc/12/history', $html);
        $this->assertStringContainsString('href="/primer/doc/13/history?revision=2&amp;to=2">Doc #13 r2</a>', $html);
    }

    public function testTaskPageLabelsDeletedUser(): void
    {
        $userId = $this->users['manager'];
        $this->record('Context', $userId);
        $this->assertTrue($this->container['userModel']->remove($userId));

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $rows = $this->rows($html);
        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('~<th scope="row">\s+user '.$userId.'\s+</th>~', $rows[0]);
    }

    public function testTaskPageAccess(): void
    {
        foreach (['viewer', 'outsider'] as $user) {
            [$status, $html] = $this->visit($user);
            $this->assertSame(403, $status);
            $this->assertStringNotContainsString('What agents saw', $html);
            $this->assertStringNotContainsString('plugins/Primer/Assets/css/primer.css', $html);
        }

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('No deliveries recorded yet.', $html);
    }

    public function testSidebarLinkOnlyForAuditors(): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET', 'PHP_SELF' => '/index.php']);
        $task = $this->container['taskFinderModel']->getById($this->task);
        foreach (['member' => true, 'viewer' => false] as $user => $canAudit) {
            $this->signIn($user);
            $html = $this->container['helper']->hook->render('template:task:sidebar:information', ['task' => $task]);
            $this->assertStringContainsString('Agent context', $html);
            $this->assertSame($canAudit, str_contains($html, 'What agents saw'));
            $this->assertSame($canAudit, str_contains($html, '/primer/task/'.$this->task.'/deliveries'));
        }
    }

    public function testTaskPagePaginates(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->record('Context '.$i, $this->users['member']);
            $this->now++;
        }

        [$status, $html] = $this->visit('member');
        $this->assertSame(200, $status);
        $rows = $this->rows($html);
        $this->assertCount(50, $rows);
        $this->assertStringContainsString('?as_of='.(self::NOW + 50).'"', $rows[0]);
        $this->assertStringContainsString('?as_of='.(self::NOW + 1).'"', $rows[49]);
        $this->assertStringContainsString('/primer/task/'.$this->task.'/deliveries?page=2"', $html);

        [$status, $html] = $this->visit('member', ['page' => '2']);
        $this->assertSame(200, $status);
        $rows = $this->rows($html);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('?as_of='.self::NOW.'"', $rows[0]);
        $this->assertStringContainsString('/primer/task/'.$this->task.'/deliveries?page=1"', $html);
    }

    public function testProjectTabFilters(): void
    {
        $otherTask = $this->createTask('Second task');
        $this->createTask('Task without deliveries');
        for ($i = 0; $i < 51; $i++) {
            $this->record('Context '.$i, $this->users['member']);
        }
        $this->record('Other task context', $this->users['manager'], $otherTask);
        $this->container['primerDeliveryLog']->record(
            ['project_id' => $this->project], $this->users['viewer'], null, 8000, ['markdown' => 'Project context'], null, 10
        );
        $context = 'primer/project/'.$this->project;
        $path = $context.'/deliveries';

        [$status, $html] = $this->visit('member', [], $path, 'project');
        $this->assertSame(200, $status);
        $this->assertCount(50, $this->rows($html));
        $this->assertStringContainsString('Second task', $html);
        $this->assertStringNotContainsString('Task without deliveries', $html);
        $this->assertStringContainsString('>viewer</option>', $html);
        $this->assertStringNotContainsString('>outsider</option>', $html);
        $this->assertStringContainsString('manager', $this->rows($html)[1]);
        $this->assertStringContainsString('viewer', $this->rows($html)[0]);
        [$status, $html] = $this->visit('viewer', [], $path, 'project');
        $this->assertSame(403, $status);

        $filters = ['user_id' => $this->users['member'], 'task_id' => $this->task];
        $filterQuery = http_build_query($filters, '', '&amp;');
        [$status, $html] = $this->visit('member', $filters, $path, 'project');
        $this->assertSame(200, $status);
        $this->assertCount(50, $this->rows($html));
        foreach ($this->rows($html) as $row) {
            $this->assertStringContainsString('member', $row);
        }
        $this->assertStringContainsString('/'.$path.'/export?'.$filterQuery.'"', $html);
        $this->assertStringContainsString('/'.$path.'?'.$filterQuery.'&amp;page=2"', $html);
        [, $html] = $this->visit('member', $filters + ['page' => 2], $path, 'project');
        $this->assertCount(1, $this->rows($html));

        foreach ([['user_id' => $this->users['manager']], ['task_id' => $otherTask]] as $filter) {
            [$status, $html] = $this->visit('member', $filter, $path, 'project');
            $this->assertSame(200, $status);
            $this->assertCount(1, $this->rows($html));
            $this->assertStringContainsString('manager', $this->rows($html)[0]);
        }

        foreach (['member' => true, 'viewer' => false] as $user => $canAudit) {
            [$status, $html] = $this->visit($user, [], $context, 'index');
            $this->assertSame(200, $status);
            $this->assertSame($canAudit, str_contains($html, 'href="/'.$path.'">Deliveries</a>'));
        }
    }

    public function testJsonlExport(): void
    {
        $otherTask = $this->createTask('Second task');
        $this->record('Other task context', $this->users['member'], $otherTask);
        for ($i = 0; $i < 501; $i++) {
            $this->record('Context '.$i, $this->users['member']);
        }
        $filters = ['task_id' => $this->task];
        $log = $this->container['primerDeliveryLog'];
        $expected = array_merge($log->query($this->project, $filters, 500, 0)['deliveries'],
            $log->query($this->project, $filters, 500, 500)['deliveries']);
        $this->assertCount(501, $expected);

        [$status, $body, $headers] = $this->visit('member', $filters, 'primer/project/'.$this->project.'/deliveries/export', 'export');
        $this->assertSame(200, $status);
        $this->assertSame('attachment; filename="primer-deliveries-'.$this->project.'.jsonl"', $headers['Content-Disposition']);
        $this->assertStringEndsWith("\n", $body);
        $lines = explode("\n", substr($body, 0, -1));
        $this->assertSame($expected, array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    }

    public function testJsonlExportStopsAtRowCeilingWithMarker(): void
    {
        $max = Kanboard\Plugin\Primer\Model\DeliveryLog::EXPORT_MAX_ROWS;
        $pdo = $this->container['db']->getConnection();
        $insert = $pdo->prepare('INSERT INTO primer_deliveries (project_id, task_id, user_id, budget, tokens_estimate,
            markdown_hash, markdown_bytes, outcome, duration_ms, first_seen, last_seen) VALUES (?, ?, ?, 8000, 1, ?, 1, ?, 1, ?, ?)');
        $pdo->beginTransaction();
        for ($i = 0; $i <= $max; $i++) {
            $insert->execute([$this->project, $this->task, $this->users['member'], hash('sha256', (string) $i), 'ok', self::NOW + $i, self::NOW + $i]);
        }
        $pdo->commit();

        [$status, $body] = $this->visit('member', [], 'primer/project/'.$this->project.'/deliveries/export', 'export');
        $this->assertSame(200, $status);
        $lines = explode("\n", substr($body, 0, -1));
        $this->assertCount($max + 1, $lines);
        $this->assertSame(self::NOW + $max, json_decode($lines[0], true)['last_seen']);
        $this->assertSame(self::NOW + 1, json_decode($lines[$max - 1], true)['last_seen']);
        $this->assertSame(['truncated' => true, 'max_rows' => $max], json_decode($lines[$max], true));
    }

    public function testPagesBeyondTheOffsetCeilingFallBackToTheFirstPage(): void
    {
        $this->record('Context', $this->users['member']);
        $maxPage = intdiv(Kanboard\Plugin\Primer\Model\DeliveryLog::MAX_OFFSET, 50) + 1;
        [, $html] = $this->visit('member', ['page' => (string) $maxPage]);
        $this->assertCount(0, $this->rows($html));
        [, $html] = $this->visit('member', ['page' => (string) ($maxPage + 1)]);
        $this->assertCount(1, $this->rows($html));
    }

    public function testJsonlExportAccess(): void
    {
        $this->record('Context', $this->users['member']);
        [$status, , $headers, $output] = $this->visit('viewer', [], 'primer/project/'.$this->project.'/deliveries/export', 'export');
        $this->assertSame(403, $status);
        $this->assertArrayNotHasKey('Content-Disposition', $headers);
        $this->assertSame('', $output);
    }

    private function createTask(string $title): int
    {
        return (int) $this->container['taskCreationModel']->create(['title' => $title, 'project_id' => $this->project]);
    }

    private function record(string $markdown, int $userId, ?int $taskId = null): void
    {
        $this->container['primerDeliveryLog']->record(
            ['project_id' => $this->project, 'task_id' => $taskId ?? $this->task],
            $userId, null, 8000, ['markdown' => $markdown], null, 10
        );
    }

    private function rows(string $html): array
    {
        preg_match_all('~<tr data-primer-delivery>(.*?)</tr>~s', $html, $matches);

        return $matches[1];
    }

    private function signIn(string $user): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
    }

    private function visit(string $user, array $query = [], ?string $path = null, string $action = 'task'): array
    {
        $this->signIn($user);
        $queryString = http_build_query($query);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/'.($path ?? 'primer/task/'.$this->task.'/deliveries').($queryString === '' ? '' : '?'.$queryString),
            'QUERY_STRING' => $queryString,
        ], $query);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;

        $controller = $action === 'index' ? new ContextController($this->container) : new DeliveryController($this->container);
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame($action === 'index' ? 'ContextController' : 'DeliveryController', $router->getController());
        $this->assertSame($action, $router->getAction());
        ob_start();
        try {
            $controller->{$action}();
        } catch (AccessForbiddenException $error) {
            (new AppController($this->container))->accessForbidden($error->hasLayout(), $error->getMessage());
        } finally {
            $output = ob_get_clean();
        }

        [$status, $body, $headers] = array_map(static fn (string $key) => (new ReflectionProperty(Response::class, $key))->getValue($response),
            ['httpStatusCode', 'httpBody', 'httpHeaders']);

        return [$status, $body.$output, $headers, $output];
    }
}
