<?php

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Plugin;

trait PrimerHarness
{
    private const NOW = 1764000000;

    private int $project;
    private int $otherProject;
    private array $swimlanes = [];
    private array $users = [];

    private function setUpPrimer(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Primer\Schema\version_1($this->container['db']->getConnection());

        $this->container['primerClock'] = $this->container->protect(static fn (): int => self::NOW);
        (new Plugin($this->container))->initialize();

        $this->project = $this->container['projectModel']->create(['name' => 'Ops']);
        $this->otherProject = $this->container['projectModel']->create(['name' => 'Other']);
        $swimlaneModel = $this->container['swimlaneModel'];
        $this->swimlanes['Default'] = (int) $swimlaneModel->getFirstActiveSwimlaneId($this->project);
        $swimlaneModel->update($this->swimlanes['Default'], ['name' => 'Default']);
        $this->swimlanes['Design'] = (int) $swimlaneModel->create($this->project, 'Design');

        foreach ([
            'viewer' => Role::PROJECT_VIEWER,
            'member' => Role::PROJECT_MEMBER,
            'manager' => Role::PROJECT_MANAGER,
            'bot' => Role::PROJECT_VIEWER,
        ] as $name => $role) {
            $this->users[$name] = (int) $this->container['userModel']->create(['username' => $name]);
            $this->container['projectUserRoleModel']->addUser($this->project, $this->users[$name], $role);
        }
        $this->users['outsider'] = (int) $this->container['userModel']->create(['username' => 'outsider']);
        $this->container['projectUserRoleModel']->addUser($this->otherProject, $this->users['outsider'], Role::PROJECT_MANAGER);
    }
}
