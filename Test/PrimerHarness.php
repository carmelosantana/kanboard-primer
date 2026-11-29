<?php

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Plugin;

trait PrimerHarness
{
    private const NOW = 1764000000;
    private const TIMER_STEP_MS = 10;

    private int $project;
    private int $otherProject;
    private array $swimlanes = [];
    private array $users = [];

    private function setUpPrimer(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\Primer\Schema\version_1($pdo);
        \Kanboard\Plugin\Primer\Schema\version_2($pdo);

        $this->container['primerClock'] = $this->container->protect(static fn (): int => self::NOW);
        $milliseconds = 0;
        $this->container['primerTimer'] = $this->container->protect(static function () use (&$milliseconds): int {
            $milliseconds += self::TIMER_STEP_MS;

            return $milliseconds;
        });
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
