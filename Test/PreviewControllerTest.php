<?php

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Primer\Api\PrimerProcedure;
use Kanboard\Plugin\Primer\Controller\PreviewController;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class PreviewControllerTest extends Base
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
        $this->task = (int) $this->container['taskCreationModel']->create(['title' => 'Review context', 'project_id' => $this->project]);
    }

    public function testTaskSidebarRequiresReadAccess(): void
    {
        foreach (['viewer' => true, 'outsider' => false] as $user => $canRead) {
            $this->signIn($user);
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET', 'PHP_SELF' => '/index.php']);
            $task = $this->container['taskFinderModel']->getById($this->task);
            $html = $this->container['helper']->hook->render('template:task:sidebar:information', ['task' => $task]);
            $this->assertSame($canRead, str_contains($html, 'Agent context'));
            $this->assertSame($canRead, str_contains($html, '/primer/task/'.$this->task.'/preview'));
            $this->assertSame($canRead, preg_match('~<i class="fa fa-fw fa-[^"]+" aria-hidden="true"></i>Notes</a>~', $html) === 1);
        }
    }

    public function testPreviewMatchesContextGetAndReplaysEarlierRevision(): void
    {
        $docs = $this->container['primerDocModel'];
        $id = $docs->create($this->project, [
            'title' => 'Handbook', 'tier' => 'always', 'body' => '**Earlier** <b>literal</b> &amp;',
        ], $this->users['member']);
        $docs->create($this->project, [
            'title' => 'Long appendix', 'body' => str_repeat('Appendix ', 1500),
        ], $this->users['member']);
        $this->now += 86400;
        $docs->save($id, '**Current**', [], $this->users['member'], 1);
        $this->container['configModel']->save(['primer_default_budget' => '9000']);

        foreach ([['', 0, 'Current'], [gmdate('Y-m-d', self::NOW + 86400), 4000, 'Earlier']] as [$asOf, $budget, $body]) {
            $params = $budget === 0 ? [] : ['budget' => (string) $budget, 'as_of' => $asOf];
            [$status, $html] = $this->visit('viewer', $params);
            $this->assertSame(200, $status);
            $result = (new PrimerProcedure(new PrimerApiModel($this->container)))
                ->contextGet(task_id: $this->task, budget: $budget, as_of: $asOf);
            $this->assertMatchesRegularExpression('~<pre data-primer-markdown>(.*?)</pre>~s', $html);
            preg_match('~<pre data-primer-markdown>(.*?)</pre>~s', $html, $source);
            $this->assertSame($result['markdown'], html_entity_decode($source[1], ENT_QUOTES, 'UTF-8'));
            $this->assertStringNotContainsString('<b>literal</b>', $source[1]);
            $this->assertStringContainsString('&lt;strong&gt;'.$body.'&lt;/strong&gt;', $html);
            $this->assertStringContainsString('Estimated tokens: '.$result['tokens_estimate'], $html);
            $this->assertStringContainsString('plugins/Primer/Assets/css/primer.css', $html);
            $this->assertStringContainsString('<ul class="primer-preview-list">', $html);
            $this->assertStringContainsString('Included', $html);
            $this->assertStringContainsString('Not included', $html);
            $this->assertMatchesRegularExpression('~name="as_of"[^>]*value="'.preg_quote($asOf, '~').'"~', $html);
            preg_match_all('~<option value="(\d+)"~', $html, $options);
            $this->assertSame(['0', '4000', '8000', '16000', '32000'], $options[1]);
        }
    }

    public function testLiveReplayAndOverflowPreviewsDoNotRecordDeliveries(): void
    {
        $this->container['primerDocModel']->create($this->project, [
            'title' => 'Required guide', 'tier' => 'always', 'body' => str_repeat('Directions ', 1500),
        ], $this->users['member']);
        $this->now += 3600;

        foreach ([
            [[], true],
            [['as_of' => (string) ($this->now - 1800)], true],
            [['budget' => '4000'], false],
        ] as [$query, $hasBundle]) {
            [$status, $html] = $this->visit('member', $query);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('Required guide', $html);
            $this->assertSame($hasBundle, str_contains($html, 'data-primer-markdown'));
        }

        $this->assertSame(0, $this->container['db']->table('primer_deliveries')->count());
    }

    public function testOverflowRendersItsListAndNoBundle(): void
    {
        $this->container['primerDocModel']->create($this->project, [
            'title' => 'Required <guide>', 'tier' => 'always', 'body' => str_repeat('Directions ', 1500),
        ], $this->users['member']);
        [$status, $html] = $this->visit('viewer', ['budget' => '4000']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Required &lt;guide&gt;', $html);
        $this->assertStringContainsString('3200', $html);
        $this->assertStringContainsString('project', $html);
        $this->assertStringContainsString('<ul class="primer-preview-list">', $html);
        $this->assertStringNotContainsString('data-primer-markdown', $html);
    }

    public function testFallbackRenderedViewUsesTheViewerTheme(): void
    {
        foreach (['dark' => 'dark', 'light' => 'light', 'auto' => 'light dark'] as $theme => $scheme) {
            [, $html] = $this->visit('viewer', [], $theme);
            $document = $this->srcdoc($html);
            $this->assertStringContainsString('<html class="theme-'.$theme.'">', $document);
            $this->assertStringContainsString('name="color-scheme" content="'.$scheme.'"', $document);
            $this->assertStringContainsString("default-src 'none'; style-src 'unsafe-inline'; img-src data:", $document);
            $this->assertStringContainsString('font-family: system-ui', $document);
            $this->assertStringContainsString('var(--background, Canvas)', $document);
            $this->assertStringContainsString('var(--foreground, CanvasText)', $document);
        }
    }

    public function testRenderedViewUsesBroadsideForTheExactBundleInReadOnlyMode(): void
    {
        $renderer = new class {
            public array $calls = [];

            public function render(string $body, string $type, string $theme, string $preset, bool $readOnly): string
            {
                $this->calls[] = [$body, $type, $theme, $preset, $readOnly];

                return '<!doctype html><html class="theme-dark"><head><style>body { font-family: system-ui }</style></head>'
                    .'<body><main>Rendered by Broadside</main></body></html>';
            }
        };
        $this->container['broadsideRenderer'] = $renderer;
        [, $html] = $this->visit('viewer', [], 'dark');
        $bundle = (new PrimerProcedure(new PrimerApiModel($this->container)))->contextGet(task_id: $this->task);
        $this->assertSame([[$bundle['markdown'], 'markdown', 'dark', 'newburgh', true]], $renderer->calls);
        $document = $this->srcdoc($html);
        $this->assertStringStartsWith('<!doctype html><html class="theme-dark"><head>', $document);
        $this->assertStringContainsString('<main>Rendered by Broadside</main>', $document);
        $this->assertStringContainsString("default-src 'none'; style-src 'unsafe-inline'; img-src data:", $document);
        $this->assertLessThan(strpos($document, '<style>'), strpos($document, 'Content-Security-Policy'));
    }

    public function testMalformedReplayIsReportedAndOutsidersCannotRequestBundles(): void
    {
        [$status, $html] = $this->visit('viewer', ['as_of' => ['2026-01-01']]);
        $this->assertSame(400, $status);
        $this->assertStringNotContainsString('data-primer-markdown', $html);

        $this->expectException(AccessForbiddenException::class);
        $this->visit('outsider', ['project_id' => $this->otherProject, 'as_of' => 'invalid']);
    }

    private function srcdoc(string $html): string
    {
        $this->assertSame(1, preg_match('~<iframe sandbox[^>]* srcdoc="([^"]*)"~', $html, $matches));

        return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
    }

    private function signIn(string $user, string $theme = 'auto'): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
        $_SESSION['user']['theme'] = $theme;
    }

    private function visit(string $user, array $query, string $theme = 'auto'): array
    {
        $this->signIn($user, $theme);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/primer/task/'.$this->task.'/preview',
        ], $query);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;

        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame('PreviewController', $router->getController());
        (new PreviewController($this->container))->{$router->getAction()}();

        return array_map(static fn (string $key) => (new ReflectionProperty(Response::class, $key))->getValue($response),
            ['httpStatusCode', 'httpBody']);
    }
}
