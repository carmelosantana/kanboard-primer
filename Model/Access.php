<?php

namespace Kanboard\Plugin\Primer\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

class Access extends Base
{
    public function can(int $userId, ?int $projectId, string $action): bool
    {
        $user = $this->userModel->getById($userId);
        if ((int) ($user['is_active'] ?? 0) !== 1) {
            return false;
        }

        $isAdmin = $user['role'] === Role::APP_ADMIN;
        if ($projectId === null && ! $isAdmin) {
            return $action === 'read' && $this->projectUserRoleModel->getProjectsByUser($userId) !== [];
        }
        if ($projectId !== null && ! $this->projectModel->exists($projectId)) {
            return false;
        }

        $role = $isAdmin ? Role::PROJECT_MANAGER : $this->projectUserRoleModel->getUserRole($projectId, $userId);
        if ($this->role->isCustomProjectRole($role)) {
            $role = Role::PROJECT_MEMBER;
        }

        return match ($action) {
            'read', 'note' => in_array($role, [Role::PROJECT_VIEWER, Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true),
            'curate', 'promote', 'export', 'audit' => in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true),
            'attach', 'import' => $role === Role::PROJECT_MANAGER,
            'global_curate' => $isAdmin,
            default => false,
        };
    }
}
