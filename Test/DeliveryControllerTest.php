<?php

use Kanboard\Controller\AppController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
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
            [$rows[0], 'viewer', 'overflow', self::NOW + 180],
            [$rows[1], 'manager', 'replay', self::NOW + 120],
            [$rows[2], 'member', '', self::NOW],
        ] as [$row, $username, $badge, $firstSeen]) {
            $this->assertStringContainsString($username, $row);
            preg_match_all('~<span class="kbx-badge[^"]*"[^>]*>([^<]+)</span>~', $row, $badges);
            $this->assertSame($badge === '' ? [] : [$badge], $badges[1]);
            $this->assertStringContainsString('/primer/task/'.$this->task.'/preview?as_of='.$firstSeen.'"', $row);
        }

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

    private function record(string $markdown, int $userId): void
    {
        $this->container['primerDeliveryLog']->record(
            ['project_id' => $this->project, 'task_id' => $this->task],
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

    private function visit(string $user, array $query = []): array
    {
        $this->signIn($user);
        $queryString = http_build_query($query);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/primer/task/'.$this->task.'/deliveries'.($queryString === '' ? '' : '?'.$queryString),
            'QUERY_STRING' => $queryString,
        ], $query);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;

        $controller = new DeliveryController($this->container);
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame('DeliveryController', $router->getController());
        $this->assertSame('task', $router->getAction());
        try {
            $controller->task();
        } catch (AccessForbiddenException $error) {
            (new AppController($this->container))->accessForbidden($error->hasLayout(), $error->getMessage());
        }

        return array_map(static fn (string $key) => (new ReflectionProperty(Response::class, $key))->getValue($response),
            ['httpStatusCode', 'httpBody']);
    }
}
