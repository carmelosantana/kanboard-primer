<?php

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Controller\AdminController;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class SettingsContractTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        $this->setUpPrimer();
    }

    public function testAdminRendersTheSettingsContract(): void
    {
        $admin = $this->signInAsAdmin();
        $this->container['configModel']->save([
            'primer_default_budget' => '9000',
            'primer_delivery_retention_days' => '30',
        ]);
        $doc = $this->container['primerDocModel']->create(null, ['title' => 'Global handbook'], $admin);
        $this->container['memoryCache']->flush();

        $html = $this->renderAdmin(200);

        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector('#config-section .sidebar-content');
        $this->assertCount(1, $content->querySelectorAll('.page-header'));
        $form = $content->querySelector('form[data-settings-form]');
        $defaults = $form->querySelector('section[data-slot="settings-section"]');
        $this->assertSame('Defaults', trim($defaults->querySelector('h3')->textContent));
        foreach ([
            'primer_default_budget' => ['sm', 'tokens', '1000 to 200000', '9000'],
            'primer_delivery_retention_days' => ['xs', 'days', '0 keeps deliveries forever.', '30'],
        ] as $name => [$width, $unit, $help, $value]) {
            $row = $defaults->querySelector('[data-slot="setting"]:has(input[name="'.$name.'"])');
            $this->assertNotNull($row, $name);
            $this->assertSame($width, $row->getAttribute('data-width'), $name);
            $label = $row->querySelector('label[for]');
            $this->assertNotNull($label, $name);
            $control = $row->querySelector('[data-part="control"] [data-part="with-unit"]');
            $this->assertNotNull($control, $name);
            $input = $control->querySelector('input[name="'.$name.'"]');
            $this->assertNotNull($input, $name);
            $this->assertSame($input->id, $label->getAttribute('for'));
            $this->assertSame($value, $input->getAttribute('value'));
            $this->assertSame($unit, trim($control->textContent));
            $this->assertStringContainsString($help, $row->querySelector('[data-part="desc"]')->textContent);
            $this->assertContains($row->querySelector('[data-part="error"][hidden]')->id, explode(' ', $input->getAttribute('aria-describedby')));
        }
        $this->assertSame('All changes saved', trim($form->querySelector('[data-slot="save-bar"] [data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('[data-slot="save-bar"] button[data-action="discard"]')->textContent));

        $docs = $content->querySelector('form[data-settings-form] + section[data-slot="settings-section"][data-own-actions]');
        $this->assertNotNull($docs);
        $this->assertSame('Global docs', trim($docs->querySelector('h3')->textContent));
        $create = $docs->querySelector('[data-slot="toolbar"] a');
        $this->assertNotNull($create);
        $this->assertSame('/primer/admin/new', $create->getAttribute('href'));
        $link = $docs->querySelector('table a');
        $this->assertNotNull($link);
        $this->assertSame('/primer/admin/doc/'.$doc.'/edit', $link->getAttribute('href'));
        $this->assertSame('Global handbook', $link->textContent);
    }

    /** @dataProvider invalidSettings */
    public function testAdminRendersInlineErrorsAfterFailedSave(string $budget, string $retention, array $errors, string $state): void
    {
        $this->signInAsAdmin();
        $html = $this->renderAdmin(400, [
            'primer_default_budget' => $budget,
            'primer_delivery_retention_days' => $retention,
            'csrf_token' => $this->container['token']->getCSRFToken(),
        ]);
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->querySelector('form[data-settings-form]');
        $this->assertSame($state, trim($form->querySelector('[data-slot="save-bar"] [data-part="state"]')->textContent));
        $this->assertCount(count($errors), $form->querySelectorAll('input[aria-invalid="true"]'));
        $this->assertCount(count($errors), $form->querySelectorAll('[data-part="error"]:not([hidden])'));
        foreach ($errors as $name => $message) {
            $row = $form->querySelector('[data-slot="setting"]:has(input[name="'.$name.'"])');
            $input = $row->querySelector('input');
            $error = $row->querySelector('[data-part="error"]:not([hidden])');
            $this->assertSame('true', $input->getAttribute('aria-invalid'), $name);
            $this->assertNotNull($error, $name);
            $this->assertSame($message, trim($error->textContent));
            $descriptions = explode(' ', $input->getAttribute('aria-describedby'));
            $this->assertContains($error->id, $descriptions);
            $this->assertContains($row->querySelector('[data-part="desc"]')->id, $descriptions);
        }
    }

    public static function invalidSettings(): iterable
    {
        $budgetError = ['primer_default_budget' => 'Enter an integer between 1000 and 200000.'];
        $retentionError = ['primer_delivery_retention_days' => 'Enter a nonnegative integer for delivery log retention.'];
        yield 'budget' => ['999', '30', $budgetError, '1 field needs fixing'];
        yield 'retention' => ['9000', '-1', $retentionError, '1 field needs fixing'];
        yield 'both' => ['999', '-1', $budgetError + $retentionError, '2 fields need fixing'];
    }

    private function signInAsAdmin(): int
    {
        $admin = $this->container['userModel']->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
        $_SESSION['user'] = $this->container['userModel']->getById($admin);

        return $admin;
    }

    private function renderAdmin(int $status, ?array $post = null): string
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/primer/admin',
        ], [], $post ?? []);
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame(['AdminController', 'index', 'Primer'], [
            $router->getController(), $router->getAction(), $router->getPlugin(),
        ]);

        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;
        (new AdminController($this->container))->index();
        $this->assertSame($status, (new ReflectionProperty(Response::class, 'httpStatusCode'))->getValue($response));

        return (new ReflectionProperty(Response::class, 'httpBody'))->getValue($response);
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        $this->assertSame(['settings'], $this->modules('AdminController', 'index', 'Primer'));
        $this->assertSame([], $this->modules('AdminController', 'edit', 'Primer'));
        $this->assertSame([], $this->modules('ContextController', 'index', 'Primer'));
        $this->assertSame([], $this->modules('DashboardController', 'show', null));
        $this->assertSame([], $this->modules('AdminController', 'index', 'Other'));
    }

    private function modules(string $controller, string $action, ?string $plugin): array
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [
            'controller' => $controller,
            'action' => $action,
            'plugin' => $plugin ?? '',
        ]);
        $router = $this->container['router'];
        $router->dispatch();
        $requested = [];
        $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);

        return $requested;
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
