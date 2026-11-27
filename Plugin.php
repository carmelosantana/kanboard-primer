<?php

namespace Kanboard\Plugin\Primer;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Primer\Api\PrimerProcedure;
use Kanboard\Plugin\Primer\Model\Clock;
use Kanboard\Plugin\Primer\Model\DocModel;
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
        $this->container['primerDocModel'] = static fn ($container): DocModel => new DocModel($container);
        $this->container['primerPacker'] = static fn ($container): Packer => new Packer(new Providers($container));

        if (isset($this->container['api'])) {
            $procedure = new PrimerProcedure(new PrimerApiModel($this->container));
            $handler = $this->api->getProcedureHandler();
            foreach (['contextGet', 'contextDocGet', 'contextDocList', 'contextNoteAppend', 'contextExport'] as $method) {
                $handler->withClassAndMethod($method, $procedure);
            }
        }
    }

    public function getPluginName(): string
    {
        return 'Primer';
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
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
