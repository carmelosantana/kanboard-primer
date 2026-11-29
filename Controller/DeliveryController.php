<?php

namespace Kanboard\Plugin\Primer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;

final class DeliveryController extends BaseController
{
    private const PAGE_SIZE = 50;

    public function task(): void
    {
        $task = $this->getTask();
        $projectId = (int) $task['project_id'];
        if (!(new Access($this->container))->can((int) $this->userSession->getId(), $projectId, 'audit')) {
            throw new AccessForbiddenException();
        }

        $page = filter_var($this->request->getStringParam('page'), FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1,
            'max_range' => intdiv(PHP_INT_MAX, self::PAGE_SIZE),
        ]]) ?: 1;
        $result = $this->primerDeliveryLog->query(
            $projectId, ['task_id' => (int) $task['id']], self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE
        );

        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->withHeader('Cache-Control', 'no-store')->html($this->helper->layout->task('Primer:delivery/task', [
            'task' => $task,
            'project' => $this->projectModel->getById($projectId),
            'deliveries' => $result['deliveries'],
            'page' => $page,
            'lastPage' => max(1, intdiv($result['total'] - 1, self::PAGE_SIZE) + 1),
        ]));
    }
}
