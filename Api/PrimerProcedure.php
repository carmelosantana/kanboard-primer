<?php

namespace Kanboard\Plugin\Primer\Api;

use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\Primer\Model\ContextOverflow;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;

final class PrimerProcedure
{
    public function __construct(private readonly PrimerApiModel $model)
    {
    }

    public function contextGet($project_id = 0, $swimlane_id = 0, $task_id = 0, $budget = 0, $as_of = ''): array
    {
        try {
            return $this->model->bundle($project_id, $swimlane_id, $task_id, $budget, $as_of);
        } catch (ContextOverflow $error) {
            throw new ResponseException('context_overflow', -32001, null, $error->data);
        }
    }

    public function contextDocGet($doc_id = 0, $project_id = 0, $title = '', $revision = 0): ?array
    {
        return $this->model->doc($doc_id, $project_id, $title, $revision);
    }

    public function contextDocList($project_id, $query = ''): array
    {
        return $this->model->listDocs($project_id, $query);
    }

    public function contextNoteAppend($scope_type, $scope_id, $body, $expected_revision = 0): array
    {
        return $this->model->appendNote($scope_type, $scope_id, $body, $expected_revision);
    }

    public function contextExport($project_id): array
    {
        return $this->model->contextExport($project_id);
    }

    public function contextDeliveries($project_id, $task_id = 0, $user_id = 0, $since = '', $until = '', $limit = 0, $offset = 0): array
    {
        return $this->model->deliveries($project_id, $task_id, $user_id, $since, $until, $limit, $offset);
    }
}
