<?php

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Controller\AdminController;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class AdminControllerTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        $this->setUpPrimer();
        $this->users['admin'] = (int) $this->container['userModel']->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
    }

    public function testAdminListsOnlyGlobalDocsAndUsesTheExistingEditor(): void
    {
        $id = $this->doc('Global <handbook>', null);
        $this->doc('Project-only guide', $this->project);

        [$status, $html] = $this->visit('admin', 'primer/admin');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Global &lt;handbook&gt;', $html);
        $this->assertStringNotContainsString('Project-only guide', $html);
        $this->assertStringContainsString('/primer/admin/doc/'.$id.'/edit', $html);
        $this->assertStringContainsString('name="primer_default_budget" value="8000"', $html);
        $this->assertStringContainsString('/primer/admin/new', $html);
        $this->assertMatchesRegularExpression('~<a href="/primer/admin"[^>]*>Primer</a>~', $html);

        [$status, $html] = $this->visit('admin', 'primer/admin/doc/'.$id.'/edit');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('action="/primer/admin/doc/'.$id.'/edit"', $html);
        $this->assertStringContainsString('Assets/js/editor.js', $html);
        $this->assertStringContainsString('data-preview-url="/primer/admin/preview"', $html);
        $this->assertStringContainsString('data-titles-url="/primer/admin/titles"', $html);
        $this->assertStringContainsString('name="valid_until"', $html);

        [$status, $html] = $this->visit('admin', 'primer/admin/preview', [
            'body' => '**Global draft**',
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<strong>Global draft</strong>', $html);
        [, $json] = $this->visit('admin', 'primer/admin/titles');
        $this->assertSame(['Global <handbook>'], json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAdminSavesGlobalDocAndValidityUsingCsrf(): void
    {
        $id = $this->doc('Global handbook', null);
        $path = 'primer/admin/doc/'.$id.'/edit';
        $this->assertForbidden('admin', $path, ['body' => 'No token']);
        $values = [
            'title' => 'Updated handbook', 'body' => 'Updated text', 'expected_revision' => '1',
            'valid_until' => gmdate('Y-m-d\TH:i:s', self::NOW + 60),
        ];
        [$status] = $this->visit('admin', $path, $values + $this->csrf());
        $this->assertSame(302, $status);
        $doc = $this->container['primerDocModel']->get($id);
        $this->assertSame('Updated handbook', $doc['title']);
        $this->assertSame('Updated text', $doc['revision']['body']);
        $this->assertSame(self::NOW + 60, (int) $doc['valid_until']);
        $this->assertSame(2, (int) $doc['current_revision']);
        [$status, $html] = $this->visit('admin', $path, $values + $this->csrf());
        $this->assertSame(409, $status);
        $this->assertStringContainsString('Updated text', $html);

        [$status] = $this->visit('admin', 'primer/admin/new', [
            'title' => 'New global handbook', 'expected_revision' => '0',
        ] + $this->csrf());
        $this->assertSame(302, $status);
        $new = (int) $this->container['db']->table('primer_docs')->eq('title', 'New global handbook')->findOneColumn('id');
        $this->assertGreaterThan(0, $new);
        $this->assertNull($this->container['primerDocModel']->get($new)['project_id']);
        $attachment = $this->container['db']->table('primer_attachments')->eq('doc_id', $new)->findOne();
        $this->assertSame('global', $attachment['scope_type']);
    }

    public function testGlobalPreviewUsesTheAdminThemeAndLinksOnlyGlobalDocs(): void
    {
        $globalDoc = $this->doc('Suite Guide', null);
        $this->doc('Project Guide', $this->project);
        $post = [
            'body' => '[[Suite Guide]] and [[Project Guide]]',
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ];
        [, $html] = $this->visit('admin', 'primer/admin/preview', $post, 'dark');
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);
        $this->assertMatchesRegularExpression('~<a [^>]*href="/primer/admin/doc/'.$globalDoc.'/edit"[^>]*>Suite Guide</a>~', $html);
        $this->assertStringContainsString('<span class="primer-wikilink--missing">[[Project Guide]]</span>', $html);
    }

    public function testManagerCannotUseSettingsOrEditGlobalDocs(): void
    {
        $id = $this->doc('Global handbook', null);
        $path = 'primer/admin/doc/'.$id.'/edit';
        $this->assertForbidden('manager', 'primer/admin');
        $this->assertForbidden('manager', 'primer/admin', ['primer_default_budget' => '1000'] + $this->csrf());
        $this->assertForbidden('manager', $path);
        $this->assertForbidden('manager', $path, ['expected_revision' => '1', 'body' => 'Changed'] + $this->csrf());
        $this->assertSame(1, (int) $this->container['primerDocModel']->get($id)['current_revision']);
        $sidebar = $this->container['helper']->hook->render('template:config:sidebar');
        $this->assertStringNotContainsString('/primer/admin', $sidebar);
        $this->assertForbidden('admin', 'primer/admin/doc/'.$this->doc('Project', $this->project).'/edit');
    }

    public function testBudgetAcceptsOnlyIntegersInRangeWithCsrf(): void
    {
        $path = 'primer/admin';
        $this->assertForbidden('admin', $path, ['primer_default_budget' => '1000']);
        foreach (['1000', '200000'] as $value) {
            [$status] = $this->visit('admin', $path, ['primer_default_budget' => $value] + $this->csrf());
            $this->assertSame(302, $status);
            $this->assertSame($value, (string) $this->container['configModel']->getOption('primer_default_budget'));
            [, $html] = $this->visit('admin', $path);
            $this->assertStringContainsString('name="primer_default_budget" value="'.$value.'"', $html);
        }

        foreach (['999', '200001', '8000.5', ['8000']] as $value) {
            [$status, $html] = $this->visit('admin', $path, ['primer_default_budget' => $value] + $this->csrf());
            $this->assertSame(400, $status);
            $this->assertStringContainsString('1000 and 200000', $html);
            $this->assertSame('200000', (string) $this->container['configModel']->getOption('primer_default_budget'));
        }
    }

    public function testAdminRetentionSetting(): void
    {
        $path = 'primer/admin';
        $key = 'primer_delivery_retention_days';
        $config = $this->container['configModel'];
        [$status, $html] = $this->visit('admin', $path);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('>Delivery log retention</label>', $html);
        $this->assertStringContainsString('0 keeps deliveries forever.', $html);
        $this->assertStringContainsString('name="'.$key.'" value="180"', $html);

        $values = ['primer_default_budget' => '9000', $key => '30'];
        $this->assertForbidden('admin', $path, $values);
        [$status] = $this->visit('admin', $path, $values + $this->csrf());
        $this->assertSame(302, $status);
        $this->assertSame('30', (string) $config->getOption($key));
        $this->assertSame('9000', (string) $config->getOption('primer_default_budget'));

        foreach (['-1', 'abc'] as $value) {
            [$status, $html] = $this->visit('admin', $path, [$key => $value, 'primer_default_budget' => '10000'] + $this->csrf());
            $this->assertSame(400, $status);
            $this->assertStringContainsString('role="alert"', $html);
            $this->assertStringContainsString('name="'.$key.'" value="30"', $html);
            $this->assertSame('30', (string) $config->getOption($key));
            $this->assertSame('9000', (string) $config->getOption('primer_default_budget'));
        }

        $values[$key] = '0';
        $this->assertForbidden('member', $path, $values + $this->csrf());
        $this->assertSame('30', (string) $config->getOption($key));
        [$status] = $this->visit('admin', $path, $values + $this->csrf());
        $this->assertSame(302, $status);
        $this->assertSame('0', (string) $config->getOption($key));
    }

    private function doc(string $title, ?int $project): int
    {
        return $this->container['primerDocModel']->create($project, ['title' => $title], $this->users['admin']);
    }

    private function csrf(): array
    {
        return ['csrf_token' => $this->container['token']->getCSRFToken()];
    }

    private function assertForbidden(string $user, string $path, ?array $post = null): void
    {
        try {
            $this->visit($user, $path, $post);
            $this->fail("$user reached $path");
        } catch (AccessForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }

    private function visit(string $user, string $path, ?array $post = null, string $theme = 'auto'): array
    {
        $this->container['memoryCache']->flush();
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
        $_SESSION['user']['theme'] = $theme;
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/'.$path,
        ], [], $post ?? []);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;

        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame('AdminController', $router->getController());
        (new AdminController($this->container))->{$router->getAction()}();

        return array_map(static fn (string $key) => (new ReflectionProperty(Response::class, $key))->getValue($response),
            ['httpStatusCode', 'httpBody']);
    }
}
