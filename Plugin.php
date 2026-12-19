<?php

namespace Kanboard\Plugin\Primer;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Primer\Api\PrimerProcedure;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\Clock;
use Kanboard\Plugin\Primer\Model\DeliveryLog;
use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\McpContext;
use Kanboard\Plugin\Primer\Model\Packer;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use Kanboard\Plugin\Primer\Model\Providers;

class Plugin extends Base
{
    public function initialize(): void
    {
        if (!isset($this->container['primerClock'])) {
            $this->container['primerClock'] = $this->container->protect(new Clock(static fn (): int => time()));
        }
        if (!isset($this->container['primerTimer'])) {
            $this->container['primerTimer'] = $this->container->protect(static fn (): int => intdiv(hrtime(true), 1_000_000));
        }
        $this->container['primerDeliveryLog'] = static fn ($container): DeliveryLog => new DeliveryLog($container);
        $this->container['primerDocModel'] = static fn ($container): DocModel => new DocModel($container);
        $this->container['primerPacker'] = static fn ($container): Packer => new Packer(new Providers($container));

        foreach ([
            'index' => 'primer/project/:project_id',
            'edit' => 'primer/doc/:doc_id/edit',
            'history' => 'primer/doc/:doc_id/history',
            'invalidate' => 'primer/doc/:doc_id/invalidate',
            'create' => 'primer/project/:project_id/new',
            'preview' => 'primer/preview',
            'titles' => 'primer/project/:project_id/titles',
        ] as $action => $path) {
            $this->route->addRoute($path, 'ContextController', $action, 'Primer');
        }

        foreach (['export', 'import'] as $action) {
            $this->route->addRoute('primer/project/:project_id/'.$action, 'PortController', $action, 'Primer');
        }

        $notes = 'primer/project/:project_id/notes/:scope_type/:scope_id';
        foreach ([
            'panel' => $notes,
            'promote' => $notes.'/promote',
            'confirmRemove' => $notes.'/confirm-remove',
            'remove' => $notes.'/remove',
        ] as $action => $path) {
            $this->route->addRoute($path, 'NoteController', $action, 'Primer');
        }

        $this->route->addRoute('primer/task/:task_id/preview', 'PreviewController', 'show', 'Primer');
        $this->route->addRoute('primer/task/:task_id/deliveries', 'DeliveryController', 'task', 'Primer');
        $this->route->addRoute('primer/project/:project_id/deliveries', 'DeliveryController', 'project', 'Primer');
        $this->route->addRoute('primer/project/:project_id/deliveries/export', 'DeliveryController', 'export', 'Primer');
        foreach ([
            'index' => 'primer/admin',
            'create' => 'primer/admin/new',
            'edit' => 'primer/admin/doc/:doc_id/edit',
            'preview' => 'primer/admin/preview',
            'titles' => 'primer/admin/titles',
        ] as $action => $path) {
            $this->route->addRoute($path, 'AdminController', $action, 'Primer');
        }
        $this->hook->on('kit:modules', fn (string $controller, ?string $plugin): array =>
            $controller === 'AdminController' && $plugin === 'Primer' && $this->router->getAction() === 'index'
                ? ['settings']
                : []
        );

        $access = new Access($this->container);
        $this->helper->hook->attachCallable('template:primer:context:tabs', 'Primer:delivery/project',
            fn (array $project): array => [
                'navigationOnly' => true,
                'canAudit' => $access->can((int) $this->userSession->getId(), (int) $project['id'], 'audit'),
            ]);
        foreach (['template:project:dropdown', 'template:project-header:view-switcher', 'template:project:sidebar'] as $hook) {
            $this->helper->hook->attachCallable($hook, 'Primer:project/menu_item', fn (array $project): array => [
                'canReadContext' => $access->can((int) $this->userSession->getId(), (int) $project['id'], 'read'),
                'showIcon' => $hook !== 'template:project:sidebar',
            ]);
        }

        $this->helper->hook->attachCallable('template:project:sidebar', 'Primer:context/import',
            function (array $project) use ($access): array {
                $userId = (int) $this->userSession->getId();
                $projectId = (int) $project['id'];

                return [
                    'showPortLinks' => true,
                    'canExport' => $access->can($userId, $projectId, 'export'),
                    'canImport' => $access->can($userId, $projectId, 'import'),
                ];
            });

        $notesMenu = function (int $projectId, string $type, int $id) use ($access): array {
            return ['menuScope' => $access->can((int) $this->userSession->getId(), $projectId, 'read')
                ? ['project_id' => $projectId, 'scope_type' => $type, 'scope_id' => $id]
                : []];
        };
        $this->helper->hook->attachCallable('template:project:sidebar', 'Primer:note/panel',
            static fn (array $project): array => $notesMenu((int) $project['id'], 'project', (int) $project['id']));
        $this->helper->hook->attachCallable('template:task:sidebar:information', 'Primer:note/panel',
            static fn (array $task): array => $notesMenu((int) $task['project_id'], 'task', (int) $task['id']));

        $this->helper->hook->attachCallable('template:task:sidebar:information', 'Primer:task/sidebar',
            fn (array $task): array => [
                'canReadPrimer' => $access->can((int) $this->userSession->getId(), (int) $task['project_id'], 'read'),
                'canAuditPrimer' => $access->can((int) $this->userSession->getId(), (int) $task['project_id'], 'audit'),
            ]);
        $this->helper->hook->attachCallable('template:config:sidebar', 'Primer:admin/index',
            fn (): array => [
                'showPrimerSettingsLink' => $access->can((int) $this->userSession->getId(), null, 'global_curate'),
            ]);

        if (isset($this->container['api'])) {
            $procedure = new PrimerProcedure(new PrimerApiModel($this->container));
            $handler = $this->api->getProcedureHandler();
            foreach (['contextGet', 'contextDocGet', 'contextDocList', 'contextNoteAppend', 'contextExport', 'contextDeliveries'] as $method) {
                $handler->withClassAndMethod($method, $procedure);
            }
        }
    }

    /** Called by McpServer, which checks the caller's token first. See mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        $context = new McpContext($this->container);

        return [
            'contextGet' => $context->get(...),
            'contextDoc' => $context->doc(...),
            'contextList' => $context->list(...),
            'contextHistory' => $context->history(...),
            'contextExport' => $context->export(...),
            'contextDeliveries' => $context->deliveries(...),
        ];
    }

    public function getPluginName(): string
    {
        return 'Primer';
    }

    public function getPluginVersion(): string
    {
        return '1.3.0';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginDescription(): string
    {
        return 'Curate and bundle Markdown context for Kanboard tasks.';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-primer';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
