<?php

namespace Kanboard\Plugin\Primer\Controller;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use Kanboard\Plugin\Primer\Model\SecretLint;
use Throwable;

class ContextController extends BaseController
{
    private const LAYERS = ['global', 'project', 'swimlane', 'task'];

    public function index(): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $groups = array_fill_keys(self::LAYERS, []);
        $docs = $this->curatedDocs($projectId);
        $now = ($this->primerClock)();
        $projectDocs = array_fill_keys($this->db->table('primer_docs')->eq('project_id', $projectId)->findAllByColumn('id'), true);
        foreach ($docs as $doc) {
            $isProjectDoc = isset($projectDocs[$doc['id']]);
            $types = array_column($doc['attachments'], 'scope_type');
            $layer = match (true) {
                (bool) array_intersect($types, ['task', 'tag', 'column', 'category']) => 'task',
                in_array('swimlane', $types, true) => 'swimlane',
                default => $isProjectDoc ? 'project' : 'global',
            };
            $groups[$layer][] = $doc + [
                'editable' => $isProjectDoc,
                'expired' => $doc['valid_until'] !== null && $doc['valid_until'] <= $now,
                'scheduled' => $doc['valid_from'] > $now,
            ];
        }

        $warnings = session_get('primer_lint_'.$projectId);
        session_remove('primer_lint_'.$projectId);
        $this->renderProject('index', $projectId, [
            'title' => t('Context'),
            'groups' => $groups,
            'canCurate' => $this->can($projectId, 'curate'),
            'warnings' => $warnings,
        ]);
    }

    public function create(): void
    {
        $this->editor($this->request->getIntegerParam('project_id'), null);
    }

    public function edit(): void
    {
        $doc = $this->primerDocModel->get($this->request->getIntegerParam('doc_id'));
        if ($doc === null || $doc['project_id'] === null || $doc['kind'] !== 'curated' || (int) $doc['is_removed'] !== 0) {
            throw new AccessForbiddenException();
        }
        $this->editor((int) $doc['project_id'], $doc);
    }

    public function titles(): void
    {
        $docs = $this->curatedDocs($this->request->getIntegerParam('project_id'));
        $this->response->withHeader('Cache-Control', 'no-store')->json(array_values(array_unique(array_column($docs, 'title'))));
    }

    public function preview(): void
    {
        $projectId = filter_var($this->request->getRawValue('project_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$this->request->isPost() || $projectId === false) {
            throw new AccessForbiddenException();
        }
        $this->requireAccess($projectId, 'curate');
        $this->checkReusableCSRFParam();

        $body = $this->request->getRawValue('body');
        if (!is_string($body)) {
            $this->response->html('', 400);
            return;
        }
        $html = isset($this->container['broadsideRenderer'])
            ? $this->container['broadsideRenderer']->render($body, 'markdown', $this->userSession->getTheme(), 'newburgh', true)
            : $this->helper->text->markdown($body);
        $this->response->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:")
            ->html($html);
    }

    private function editor(int $projectId, ?array $doc): void
    {
        $this->requireAccess($projectId, 'curate');
        $canAttach = $this->can($projectId, 'attach');
        $userId = (int) $this->userSession->getId();
        $docId = $doc === null ? null : (int) $doc['id'];
        $now = ($this->primerClock)();
        $attachmentModel = new AttachmentModel($this->container);
        $default = ['scope_type' => 'project', 'scope_id' => (string) $projectId];
        $currentRows = $docId === null ? [$default] : $attachmentModel->liveAt($docId, $now);
        $values = [
            'title' => $doc['title'] ?? '',
            'description' => $doc['description'] ?? '',
            'tier' => $doc['tier'] ?? 'optional',
            'body' => $doc['revision']['body'] ?? '',
            'replaces_id' => $doc['replaces_id'] ?? '',
            'expected_revision' => $doc['current_revision'] ?? 0,
            'valid_from' => gmdate('Y-m-d\TH:i:s', $doc['valid_from'] ?? $now),
            'valid_until' => isset($doc['valid_until']) ? gmdate('Y-m-d\TH:i:s', $doc['valid_until']) : '',
        ];
        $rows = $currentRows;
        $error = '';
        $warnings = [];
        $status = 200;

        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            try {
                foreach ($values as $name => $value) {
                    $submitted = $this->request->getRawValue($name);
                    if ($submitted !== null && !is_string($submitted)) {
                        throw new InvalidArgumentException();
                    }
                    $values[$name] = $submitted ?? $value;
                }
                $warnings = SecretLint::scan($values['body']);
                $submitted = $this->request->getRawValue('attachments');
                $current = $this->attachmentSet($currentRows);
                $desired = $submitted === null ? $current : $this->attachmentSet($submitted);
                $add = array_diff_key($desired, $current);
                $remove = array_diff_key($current, $desired);
                if (($add !== [] || $remove !== []) && !$canAttach) {
                    throw new AccessForbiddenException();
                }
                $rows = array_values($desired);
                foreach ($add as $row) {
                    $this->validateAttachment($row, $projectId);
                }

                $expected = $this->integer($this->request->getRawValue('expected_revision'), 0);
                $currentFrom = (int) ($doc['valid_from'] ?? $now);
                $currentUntil = isset($doc['valid_until']) ? (int) $doc['valid_until'] : null;
                $validFrom = $this->date($values['valid_from']) ?? $currentFrom;
                $validUntil = $this->date($values['valid_until']);
                $validityChanged = $validFrom !== $currentFrom || $validUntil !== $currentUntil;
                if ($validityChanged && $validUntil !== null && $validUntil < $validFrom) {
                    throw new InvalidArgumentException();
                }
                $fields = array_intersect_key($values, array_flip(['title', 'description', 'tier', 'replaces_id']));
                $fields['replaces_id'] = $fields['replaces_id'] === '' ? null : $this->integer($fields['replaces_id'], 1);
                if ($docId === null) {
                    if ($expected !== 0) {
                        throw new InvalidArgumentException();
                    }
                    $savedId = $this->primerDocModel->create($projectId, $fields + ['body' => $values['body']], $userId);
                    $revision = 1;
                } else {
                    $savedId = $docId;
                    $revision = $this->primerDocModel->save($docId, $values['body'], $fields, $userId, $expected);
                }

                $attachmentsChanged = $add !== [] || $remove !== [];
                if ($attachmentsChanged || $validityChanged) {
                    $this->saveScope(
                        $attachmentModel,
                        $savedId,
                        $revision,
                        $attachmentsChanged ? $desired : null,
                        $validityChanged ? [$validFrom, $validUntil] : null,
                        $userId
                    );
                }

                $this->flash->success(t('Context doc saved.'));
                session_set('primer_lint_'.$projectId, $warnings);
                $this->response->withStatusCode(302)->redirect($this->helper->url->to('ContextController', 'index', [
                    'plugin' => 'Primer', 'project_id' => $projectId,
                ]));
                return;
            } catch (RevisionConflict $conflict) {
                $status = 409;
                $values['expected_revision'] = $conflict->currentRevision;
                $error = t('This doc changed since you opened it (now r%d). Your text is kept below.', $conflict->currentRevision);
            } catch (InvalidArgumentException) {
                $status = 400;
                $error = t('Check the title, description, replacement, validity and attachment scopes, then try again.');
            }
        }

        $this->renderProject('edit', $projectId, [
            'title' => $docId === null ? t('New doc') : t('Edit doc'),
            'docId' => $docId,
            'values' => $values,
            'attachments' => $rows,
            'canAttach' => $canAttach,
            'error' => $error,
            'warnings' => $warnings,
            'previewToken' => $this->token->getReusableCSRFToken(),
        ], $status);
    }

    private function attachmentSet(mixed $rows): array
    {
        if (!is_array($rows)) {
            throw new InvalidArgumentException();
        }
        $set = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['scope_type'] ?? null)) {
                throw new InvalidArgumentException();
            }
            $type = $row['scope_type'];
            $id = $row['scope_id'] ?? '';
            if (!is_string($id) && !is_int($id)) {
                throw new InvalidArgumentException();
            }
            if ($type === '') {
                continue;
            }
            $set[$type.':'.$id] = $row;
        }
        return $set;
    }

    private function validateAttachment(array $row, int $projectId): void
    {
        $type = $row['scope_type'];
        $scope = (string) ($row['scope_id'] ?? '');
        if ($type === 'tag' && trim($scope) !== '' && mb_strlen($scope, 'UTF-8') <= 255) {
            return;
        }

        $id = $this->integer($scope, 1);
        $owner = match ($type) {
            'project' => $id,
            'swimlane' => $this->swimlaneModel->getById($id)['project_id'] ?? null,
            'task' => $this->taskFinderModel->getById($id)['project_id'] ?? null,
            'column' => $this->columnModel->getById($id)['project_id'] ?? null,
            'category' => $this->categoryModel->getById($id)['project_id'] ?? null,
            default => null,
        };
        if ((int) $owner !== $projectId) {
            throw new InvalidArgumentException();
        }
    }

    private function saveScope(
        AttachmentModel $attachments,
        int $docId,
        int $revision,
        ?array $desired,
        ?array $validity,
        int $userId
    ): void {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // Lock the doc before comparing its revision and changing scope.
            $lock = $pdo->prepare('UPDATE primer_docs SET current_revision = current_revision WHERE id = ?');
            $lock->execute([$docId]);
            $table = $this->db->table('primer_docs')->eq('id', $docId);
            $currentRevision = (int) $table->findOneColumn('current_revision');
            if ($currentRevision !== $revision) {
                throw new RevisionConflict($currentRevision);
            }
            if ($desired !== null) {
                $current = $this->attachmentSet($attachments->liveAt($docId, ($this->primerClock)()));
                foreach (array_diff_key($desired, $current) as $row) {
                    $attachments->attach($docId, $row['scope_type'], $row['scope_id'] ?? null, $userId);
                }
                foreach (array_diff_key($current, $desired) as $row) {
                    $attachments->detach((int) $row['id']);
                }
            }
            if ($validity !== null) {
                $update = $pdo->prepare('UPDATE primer_docs SET valid_from = ?, valid_until = ? WHERE id = ?');
                $update->execute([...$validity, $docId]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private function integer(mixed $value, int $min): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
        if ($number === false) {
            throw new InvalidArgumentException();
        }
        return $number;
    }

    private function date(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            throw new InvalidArgumentException();
        }
        $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format($format) !== $value) {
            throw new InvalidArgumentException();
        }
        return $date->getTimestamp();
    }

    private function curatedDocs(int $projectId): array
    {
        $this->requireAccess($projectId, 'read');
        $docs = (new PrimerApiModel($this->container))->listDocs($projectId, '');
        return array_filter($docs, static fn (array $doc): bool => $doc['kind'] === 'curated');
    }

    private function can(int $projectId, string $action): bool
    {
        return (new Access($this->container))->can((int) $this->userSession->getId(), $projectId, $action);
    }

    private function requireAccess(int $projectId, string $action): void
    {
        if (!$this->can($projectId, $action)) {
            throw new AccessForbiddenException();
        }
    }

    private function renderProject(string $template, int $projectId, array $params, int $status = 200): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->html($this->helper->layout->project('Primer:context/'.$template, $params + [
            'project' => $this->projectModel->getById($projectId),
        ]), $status);
    }
}
