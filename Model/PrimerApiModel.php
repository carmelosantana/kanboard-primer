<?php

namespace Kanboard\Plugin\Primer\Model;

use BadFunctionCallException;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

final class PrimerApiModel extends Base
{
    public function bundle(mixed $projectId, mixed $swimlaneId, mixed $taskId, mixed $budget, mixed $asOf): array
    {
        $userId = $this->requireUser();
        $projectId = $this->integer($projectId, 'project_id');
        $swimlaneId = $this->integer($swimlaneId, 'swimlane_id');
        $taskId = $this->integer($taskId, 'task_id');

        if ($taskId !== 0) {
            $task = $this->taskFinderModel->getById($taskId);
            if (empty($task) || ($projectId !== 0 && $projectId !== (int) $task['project_id'])) {
                throw new AccessDeniedException();
            }
            $projectId = (int) $task['project_id'];
        }
        if ($projectId === 0) {
            throw new InvalidArgumentException('project_id or task_id is required.');
        }
        $this->requireRead($userId, $projectId);

        $scope = ['project_id' => $projectId];
        if ($taskId !== 0) {
            $scope['swimlane_id'] = (int) $task['swimlane_id'];
            $scope['task_id'] = $taskId;
        } elseif ($swimlaneId !== 0) {
            $swimlane = $this->swimlaneModel->getById($swimlaneId);
            if ((int) ($swimlane['project_id'] ?? 0) !== $projectId) {
                throw new InvalidArgumentException('swimlane_id must belong to the selected project.');
            }
            $scope['swimlane_id'] = $swimlaneId;
        }

        $budget = $this->integer($budget, 'budget') ?: (int) $this->configModel->get('primer_default_budget', 8000);
        $replay = $asOf !== '';
        $asOf = $this->timestamp($asOf);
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

        return $this->primerPacker->pack($resolved, $budget, $scope, $replay) + ['as_of' => $asOf];
    }

    public function doc(mixed $docId, mixed $projectId, mixed $title, mixed $revision): ?array
    {
        $userId = $this->requireUser();
        $docId = $this->integer($docId, 'doc_id');
        $projectId = $this->integer($projectId, 'project_id') ?: null;
        $revision = $this->integer($revision, 'revision') ?: null;

        if ($docId !== 0) {
            if ($projectId !== null) {
                $this->requireRead($userId, $projectId);
            }
            $metadata = $this->db->table('primer_docs')->eq('id', $docId)->eq('is_removed', 0)->findOne();
            if (empty($metadata)) {
                return null;
            }
            $this->requireRead($userId, isset($metadata['project_id']) ? (int) $metadata['project_id'] : null);
        } else {
            $this->requireRead($userId, $projectId);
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
            'frontmatter' => $this->frontmatter($doc, $attachments->liveAt($docId, ($this->primerClock)())),
            'body' => $doc['kind'] === 'notes'
                ? NoteModel::UNVERIFIED_HEADER."\n\n".$revision['body']
                : $revision['body'],
        ];
    }

    public function listDocs(mixed $projectId, mixed $query): array
    {
        $userId = $this->requireUser();
        $projectId = $this->integer($projectId, 'project_id') ?: null;
        $this->requireRead($userId, $projectId);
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
        foreach ($matches as $doc) {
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

        return (new NoteModel($this->container))->append(
            $scopeType,
            $this->integer($scopeId, 'scope_id'),
            $body,
            $this->integer($expectedRevision, 'expected_revision'),
            $userId
        );
    }

    public function unavailable(): never
    {
        $this->requireUser();
        throw new BadFunctionCallException('Unable to find the procedure');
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

    private function timestamp(mixed $asOf): int
    {
        if ($asOf === '') {
            return ($this->primerClock)();
        }
        if (is_int($asOf)) {
            return $asOf;
        }
        $message = 'as_of must be an ISO 8601 date or Unix timestamp.';
        if (!is_string($asOf) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/D', $asOf)) {
            throw new InvalidArgumentException($message);
        }
        try {
            $date = new DateTimeImmutable($asOf, new DateTimeZone('UTC'));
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

    private function frontmatter(array $doc, array $attachments): array
    {
        $attach = [];
        foreach ($attachments as $attachment) {
            $type = $attachment['scope_type'];
            $id = $attachment['scope_id'];
            if ($type === 'global' || $type === 'project') {
                $attach[] = $type;
                continue;
            }
            $item = match ($type) {
                'swimlane' => $this->swimlaneModel->getById($id)['name'] ?? null,
                'column' => $this->columnModel->getById($id)['title'] ?? null,
                'category' => $this->categoryModel->getById($id)['name'] ?? null,
                'task', 'tag' => $id,
            };
            if ($item !== null) {
                $attach[] = $type.':'.$item;
            }
        }

        $replacement = isset($doc['replaces_id'])
            ? $this->db->table('primer_docs')->eq('id', $doc['replaces_id'])->findOneColumn('title')
            : null;

        return [
            'primer_id' => (int) $doc['id'],
            'revision' => (int) $doc['revision']['number'],
            'title' => $doc['title'],
            'description' => $doc['description'],
            'tier' => $doc['tier'],
            'attach' => $attach,
            'replaces' => is_string($replacement) ? '[['.$replacement.']]' : null,
            'valid_from' => (int) $doc['valid_from'],
            'valid_until' => isset($doc['valid_until']) ? (int) $doc['valid_until'] : null,
        ];
    }
}
