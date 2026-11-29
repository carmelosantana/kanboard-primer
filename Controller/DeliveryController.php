<?php

namespace Kanboard\Plugin\Primer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\DeliveryLog;
use PDO;

final class DeliveryController extends BaseController
{
    private const PAGE_SIZE = 50;

    public function task(): void
    {
        $task = $this->getTask();
        $projectId = (int) $task['project_id'];
        $this->requireAudit($projectId);

        $page = $this->page();
        $result = $this->primerDeliveryLog->query(
            $projectId, ['task_id' => (int) $task['id']], self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE
        );

        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->withHeader('Cache-Control', 'no-store')->html($this->helper->layout->task('Primer:delivery/task', [
            'task' => $task,
            'project' => $this->projectModel->getById($projectId),
            'deliveries' => $result['deliveries'],
            'page' => $page,
            'lastPage' => $this->lastPage($result['total']),
        ]));
    }

    public function project(): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $this->requireAudit($projectId);
        $filters = $this->filters();
        $page = $this->page();
        $result = $this->primerDeliveryLog->query($projectId, $filters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);

        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->withHeader('Cache-Control', 'no-store')->html($this->helper->layout->project('Primer:delivery/project', [
            'title' => t('Deliveries'),
            'project' => $this->projectModel->getById($projectId),
            'deliveries' => $result['deliveries'],
            'users' => $this->projectUserRoleModel->getAllUsers($projectId),
            'tasks' => $this->tasksWithDeliveries($projectId),
            'filters' => $filters,
            'page' => $page,
            'lastPage' => $this->lastPage($result['total']),
        ]));
    }

    public function export(): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $this->requireAudit($projectId);
        $filters = $this->filters();

        $this->response->withFileDownload('primer-deliveries-'.$projectId.'.jsonl')
            ->withContentType('application/x-ndjson; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->send();

        $max = DeliveryLog::EXPORT_MAX_ROWS;
        foreach ($this->primerDeliveryLog->stream($projectId, $filters, $max + 1) as $row => $delivery) {
            if ($row === $max) {
                echo json_encode(['truncated' => true, 'max_rows' => $max], JSON_THROW_ON_ERROR), "\n";
                break;
            }
            echo json_encode($delivery, JSON_THROW_ON_ERROR), "\n";
        }
    }

    private function requireAudit(int $projectId): void
    {
        if (!(new Access($this->container))->can((int) $this->userSession->getId(), $projectId, 'audit')) {
            throw new AccessForbiddenException();
        }
    }

    private function page(): int
    {
        return filter_var($this->request->getStringParam('page'), FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1,
            'max_range' => intdiv(DeliveryLog::MAX_OFFSET, self::PAGE_SIZE) + 1,
        ]]) ?: 1;
    }

    private function lastPage(int $total): int
    {
        return min(intdiv(DeliveryLog::MAX_OFFSET, self::PAGE_SIZE) + 1, max(1, intdiv($total - 1, self::PAGE_SIZE) + 1));
    }

    private function filters(): array
    {
        $filters = [];
        foreach (['user_id', 'task_id'] as $name) {
            $value = filter_var($this->request->getStringParam($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value !== false) {
                $filters[$name] = $value;
            }
        }

        return $filters;
    }

    private function tasksWithDeliveries(int $projectId): array
    {
        $statement = $this->db->getConnection()->prepare('SELECT DISTINCT d.task_id, t.title
            FROM primer_deliveries d
            LEFT JOIN tasks t ON t.id = d.task_id AND t.project_id = d.project_id
            WHERE d.project_id = ? AND d.task_id IS NOT NULL
            ORDER BY d.task_id');
        $statement->execute([$projectId]);
        $tasks = [];
        foreach ($statement->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $title) {
            $tasks[$id] = $title === null ? '#'.$id : '#'.$id.' '.$title;
        }

        return $tasks;
    }
}
