<?php

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Model\Access;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class AccessTest extends Base
{
    use PrimerHarness;

    public function testAccessMatrix(): void
    {
        $this->setUpPrimer();
        $userModel = $this->container['userModel'];
        $projectRoles = $this->container['projectUserRoleModel'];
        $this->users['admin'] = (int) $userModel->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
        $this->users['inactive'] = (int) $userModel->create(['username' => 'inactive', 'is_active' => 0]);
        $projectRoles->addUser($this->project, $this->users['inactive'], Role::PROJECT_MEMBER);
        $this->users['custom'] = (int) $userModel->create(['username' => 'contributor']);
        $this->container['projectRoleModel']->create($this->project, 'Contributor');
        $projectRoles->addUser($this->project, $this->users['custom'], 'Contributor');
        $this->users['unassigned'] = (int) $userModel->create(['username' => 'unassigned']);

        $viewer = ['read', 'note'];
        $member = [...$viewer, 'curate', 'promote', 'export'];
        $manager = [...$member, 'attach', 'import'];
        $admin = [...$manager, 'global_curate'];
        $allowed = [
            // User, allowed actions on Ops, allowed actions on the global layer.
            ['viewer', $viewer, ['read']],
            ['member', $member, ['read']],
            ['manager', $manager, ['read']],
            ['admin', $admin, $admin],
            ['outsider', [], ['read']],
            ['inactive', [], []],
            ['custom', $member, ['read']],
            ['unassigned', [], []],
        ];

        $access = new Access($this->container);
        $missingProject = $this->otherProject + 1;
        foreach ($allowed as [$name, $projectActions, $globalActions]) {
            $userId = $this->users[$name];
            foreach ([...$admin, 'unknown'] as $action) {
                $this->assertSame(in_array($action, $projectActions, true), $access->can($userId, $this->project, $action), "$name / $action on Ops");
                $this->assertSame(in_array($action, $globalActions, true), $access->can($userId, null, $action), "$name / $action on the global layer");
                $this->assertFalse($access->can($userId, $missingProject, $action), "$name / $action on a missing project");
            }
        }
    }
}
