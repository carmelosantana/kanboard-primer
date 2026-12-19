<?php

namespace Kanboard\Plugin\Primer\Model;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

final class PrimerApiModel extends Base
{
    public const MAX_BUDGET = 200000;

    public function bundle(mixed $projectId, mixed $swimlaneId, mixed $taskId, mixed $budget, mixed $asOf, bool $record = true): array
    {
        $userId = $this->requireUser();
        $budget = $this->integer($budget ?? 0, 'budget') ?: (int) $this->configModel->get('primer_default_budget', 8000);
        if ($budget > self::MAX_BUDGET) {
            throw new InvalidArgumentException('budget must be at most '.self::MAX_BUDGET);
        }

        $projectId = $this->integer($projectId ?? 0, 'project_id');
        $swimlaneId = $this->integer($swimlaneId ?? 0, 'swimlane_id');
        $taskId = $this->integer($taskId ?? 0, 'task_id');
        $requestedProjectId = $projectId;

        if ($taskId !== 0) {
            $task = $this->taskFinderModel->getById($taskId);
            if (empty($task)) {
                throw new AccessDeniedException();
            }
            $projectId = (int) $task['project_id'];
        }
        if ($projectId === 0) {
            throw new InvalidArgumentException('project_id or task_id is required.');
        }
        $this->requireRead($userId, $projectId);
        if ($requestedProjectId !== 0 && $requestedProjectId !== $projectId) {
            $this->requireRead($userId, $requestedProjectId);
            throw new InvalidArgumentException('task does not belong to project');
        }

        $scope = ['project_id' => $projectId];
        if ($taskId !== 0) {
            $taskSwimlaneId = (int) $task['swimlane_id'];
            if ($swimlaneId !== 0 && $swimlaneId !== $taskSwimlaneId) {
                throw new InvalidArgumentException('task is not in swimlane');
            }
            $scope['swimlane_id'] = $taskSwimlaneId;
            $scope['task_id'] = $taskId;
        } elseif ($swimlaneId !== 0) {
            $swimlane = $this->swimlaneModel->getById($swimlaneId);
            if ((int) ($swimlane['project_id'] ?? 0) !== $projectId) {
                throw new InvalidArgumentException('swimlane_id must belong to the selected project.');
            }
            $scope['swimlane_id'] = $swimlaneId;
        }

        $asOf = $this->timestamp($asOf, 'as_of', zeroIsUnset: true);
        $now = ($this->primerClock)();
        if ($asOf !== null && ($asOf < 0 || $asOf > $now)) {
            throw new InvalidArgumentException('as_of must be a past time');
        }
        $resolved = (new ScopeResolver($this->container))->resolve($scope, $asOf);

        // The resolver rereads the task. A concurrent move must not expose docs from its new project.
        if ($taskId !== 0) {
            foreach ([...$resolved['docs'], ...$resolved['notes'], ...$resolved['replaced']] as $entry) {
                foreach ([$entry['doc'], $entry['by'] ?? []] as $doc) {
                    if (isset($doc['project_id']) && (int) $doc['project_id'] !== $projectId) {
                        throw new AccessDeniedException();
                    }
                }
            }
        }

        $started = ($this->primerTimer)();
        $overflow = null;
        try {
            $result = $this->primerPacker->pack($resolved, $budget, $scope, $asOf !== null);
        } catch (ContextOverflow $error) {
            $result = null;
            $overflow = $error;
        }

        if ($record) {
            $elapsed = ($this->primerTimer)() - $started;
            $this->primerDeliveryLog->record($scope, $userId, $asOf, $budget, $result, $overflow?->data, $elapsed);
        }

        if ($overflow !== null) {
            throw $overflow;
        }

        return $result + ['as_of' => $asOf ?? $now];
    }

    public function doc(mixed $docId, mixed $projectId, mixed $title, mixed $revision): ?array
    {
        $userId = $this->requireUser();
        $docId = $this->integer($docId ?? 0, 'doc_id');
        $projectId = $this->integer($projectId ?? 0, 'project_id') ?: null;
        $revision = $this->integer($revision ?? 0, 'revision') ?: null;

        // Missing titles or revisions return null only after the read check. Missing doc IDs are denied to prevent probing.
        if ($docId !== 0) {
            if ($projectId !== null) {
                $this->requireRead($userId, $projectId);
            }
            $metadata = $this->db->table('primer_docs')->eq('id', $docId)->eq('is_removed', 0)->findOne();
            if (empty($metadata)) {
                throw new AccessDeniedException();
            }
            $docProjectId = isset($metadata['project_id']) ? (int) $metadata['project_id'] : null;
            $this->requireRead($userId, $docProjectId);
            if ($projectId !== null && $projectId !== $docProjectId) {
                throw new InvalidArgumentException('doc_id does not belong to project_id.');
            }
        } else {
            $this->requireRead($userId, $projectId);
            $title ??= '';
            if (!is_string($title) || trim($title) === '') {
                throw new InvalidArgumentException('doc_id or title is required.');
            }
            $docId = $this->findByTitle($projectId, trim($title));
            if ($docId === null) {
                return null;
            }
        }

        $doc = $this->primerDocModel->get($docId, $revision);
        if ($doc === null) {
            return null;
        }
        $revision = $doc['revision'];
        $attachments = new AttachmentModel($this->container);

        return [
            'id' => $docId,
            'title' => $doc['title'],
            'revision' => (int) $revision['number'],
            'hash' => $revision['hash'],
            'frontmatter' => (new Porter($this->container))->frontmatter($doc, $attachments->liveAt($docId, ($this->primerClock)())),
            'body' => $doc['kind'] === 'notes'
                ? NoteModel::UNVERIFIED_HEADER."\n\n".$revision['body']
                : $revision['body'],
        ];
    }

    public function listDocs(mixed $projectId, mixed $query, ?int $limit = null, int $offset = 0): array
    {
        $userId = $this->requireUser();
        $projectId = $this->integer($projectId, 'project_id') ?: null;
        $this->requireRead($userId, $projectId);
        $query ??= '';
        if (!is_string($query)) {
            throw new InvalidArgumentException('query must be a string.');
        }
        $query = trim($query);
        $matches = $this->namespaceDocs($projectId, $query);
        if ($projectId !== null) {
            $matches = [...$matches, ...$this->namespaceDocs(null, $query)];
        }
        usort($matches, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']) ?: $a['id'] <=> $b['id']);

        $now = ($this->primerClock)();
        $attachments = new AttachmentModel($this->container);
        $rows = [];
        foreach (array_slice($matches, $offset, $limit) as $doc) {
            $rows[] = [
                'id' => (int) $doc['id'],
                'title' => $doc['title'],
                'description' => $doc['description'],
                'tier' => $doc['tier'],
                'kind' => $doc['kind'],
                'revision' => (int) $doc['current_revision'],
                'valid_from' => (int) $doc['valid_from'],
                'valid_until' => isset($doc['valid_until']) ? (int) $doc['valid_until'] : null,
                'attachments' => $attachments->liveAt((int) $doc['id'], $now),
            ];
        }

        return $rows;
    }

    public function appendNote(mixed $scopeType, mixed $scopeId, mixed $body, mixed $expectedRevision): array
    {
        $userId = $this->requireUser();
        if (!is_string($scopeType) || !is_string($body)) {
            throw new InvalidArgumentException('scope_type and body must be strings.');
        }

        $scopeId = $this->integer($scopeId, 'scope_id');
        $notes = new NoteModel($this->container);
        $result = $notes->append($scopeType, $scopeId, $body, $this->integer($expectedRevision ?? 0, 'expected_revision'), $userId);

        return $result + ['review_url' => $this->helper->url->to('NoteController', 'panel', [
            'plugin' => 'Primer', 'project_id' => $notes->scopeProject($scopeType, $scopeId),
            'scope_type' => $scopeType, 'scope_id' => $scopeId,
        ], '', true)];
    }

    /** The revisions of a live curated project doc, as on its history page. */
    public function history(mixed $docId, int $limit, int $offset): array
    {
        $userId = $this->requireUser();
        $doc = $this->primerDocModel->projectDoc($this->integer($docId, 'doc_id'));
        if ($doc === null) {
            throw new AccessDeniedException();
        }
        $this->requireRead($userId, (int) $doc['project_id']);

        return $this->primerDocModel->history((int) $doc['id'], $limit, $offset);
    }

    public function contextExport(mixed $projectId): array
    {
        return (new Porter($this->container))->export($this->exportProject($projectId));
    }

    public function exportPage(mixed $projectId, int $limit, int $offset, int $maxBytes): array
    {
        return (new Porter($this->container))->page($this->exportProject($projectId), $limit, $offset, $maxBytes);
    }

    private function exportProject(mixed $projectId): int
    {
        $userId = $this->requireUser();
        $projectId = $this->integer($projectId, 'project_id');
        if ($projectId === 0) {
            throw new InvalidArgumentException('project_id is required.');
        }
        if (!(new Access($this->container))->can($userId, $projectId, 'export')) {
            throw new AccessDeniedException();
        }

        return $projectId;
    }

    public function deliveries(
        mixed $projectId,
        mixed $taskId,
        mixed $userId,
        mixed $since,
        mixed $until,
        mixed $limit,
        mixed $offset
    ): array {
        $callerId = $this->requireUser();
        $projectId = $this->integer($projectId, 'project_id');
        if ($projectId === 0) {
            throw new InvalidArgumentException('project_id is required.');
        }
        $taskId = $this->integer($taskId ?? 0, 'task_id');
        $userId = $this->integer($userId ?? 0, 'user_id');
        $since = $this->timestamp($since, 'since', zeroIsUnset: true);
        $until = $this->timestamp($until, 'until', zeroIsUnset: true);
        $limit = $this->integer($limit ?? 0, 'limit') ?: 100;
        $offset = $this->integer($offset ?? 0, 'offset');
        if ($limit > 500) {
            throw new InvalidArgumentException('limit must be at most 500.');
        }
        if ($offset > DeliveryLog::MAX_OFFSET) {
            throw new InvalidArgumentException('offset must be at most '.DeliveryLog::MAX_OFFSET.'; narrow with since or until.');
        }
        if (!(new Access($this->container))->can($callerId, $projectId, 'audit')) {
            throw new AccessDeniedException();
        }
        if ($taskId !== 0) {
            $task = $this->taskFinderModel->getById($taskId);
            if ((int) ($task['project_id'] ?? 0) !== $projectId) {
                throw new InvalidArgumentException('task_id must belong to the selected project.');
            }
        }

        return $this->primerDeliveryLog->query($projectId, [
            'task_id' => $taskId ?: null,
            'user_id' => $userId ?: null,
            'since' => $since,
            'until' => $until,
        ], $limit, $offset);
    }

    private function requireUser(): int
    {
        $userId = (int) $this->userSession->getId();
        if ($userId <= 0 || (isset($this->container['api']) && $this->api->getUsername() === 'jsonrpc')) {
            throw new AccessDeniedException();
        }

        return $userId;
    }

    private function requireRead(int $userId, ?int $projectId): void
    {
        if (!(new Access($this->container))->can($userId, $projectId, 'read')) {
            throw new AccessDeniedException();
        }
    }

    private function integer(mixed $value, string $name): int
    {
        $int = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($int === false || $int < 0) {
            throw new InvalidArgumentException($name.' must be a nonnegative integer.');
        }

        return $int;
    }

    private function timestamp(mixed $value, string $name, bool $zeroIsUnset): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $unix = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($unix !== false) {
            return $zeroIsUnset && $unix === 0 ? null : $unix;
        }
        $message = $name.' must be an ISO 8601 date or Unix timestamp.';
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/D', $value)) {
            throw new InvalidArgumentException($message);
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (DateMalformedStringException) {
            throw new InvalidArgumentException($message);
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException($message);
        }

        return $date->getTimestamp();
    }

    private function findByTitle(?int $projectId, string $title): ?int
    {
        $folded = mb_convert_case($title, MB_CASE_FOLD, 'UTF-8');
        $namespaces = $projectId === null ? [null] : [$projectId, null];
        foreach ($namespaces as $namespace) {
            foreach ($this->namespaceDocs($namespace, '') as $doc) {
                if (mb_convert_case($doc['title'], MB_CASE_FOLD, 'UTF-8') === $folded) {
                    return (int) $doc['id'];
                }
            }
        }

        return null;
    }

    private function namespaceDocs(?int $projectId, string $query): array
    {
        if ($query !== '') {
            return $this->primerDocModel->search($projectId, $query);
        }

        $table = $this->db->table('primer_docs')->eq('is_removed', 0);
        return ($projectId === null ? $table->isNull('project_id') : $table->eq('project_id', $projectId))->findAll();
    }
}
