<?php

namespace Kanboard\Plugin\Primer\Controller;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use Kanboard\Plugin\Primer\Model\SecretLint;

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
        $doc = $this->projectDoc('curate');
        $this->editor((int) $doc['project_id'], $doc);
    }

    public function history(): void
    {
        $this->renderHistory($this->projectDoc('read'));
    }

    public function invalidate(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $doc = $this->projectDoc('curate');
        $this->checkCSRFForm();

        $reason = $this->request->getRawValue('reason');
        try {
            $this->primerDocModel->invalidate((int) $doc['id'], (int) $this->userSession->getId(), is_string($reason) ? $reason : '');
        } catch (InvalidArgumentException) {
            $this->renderHistory($doc, t('An invalidation reason is required.'), 400);
            return;
        }

        $this->response->withStatusCode(302)->redirect($this->helper->url->to('ContextController', 'history', [
            'plugin' => 'Primer', 'doc_id' => $doc['id'],
        ]));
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

    private function projectDoc(string $action): array
    {
        $doc = $this->primerDocModel->get($this->request->getIntegerParam('doc_id'));
        if ($doc === null || $doc['project_id'] === null || $doc['kind'] !== 'curated' || (int) $doc['is_removed'] !== 0) {
            throw new AccessForbiddenException();
        }
        $this->requireAccess((int) $doc['project_id'], $action);

        return $doc;
    }

    private function renderHistory(array $doc, string $error = '', int $status = 200): void
    {
        $projectId = (int) $doc['project_id'];
        $docId = (int) $doc['id'];
        $revisions = $this->primerDocModel->history($docId);
        $numbers = array_map('intval', array_column($revisions, 'number'));
        $from = $this->request->getIntegerParam('from');
        $to = $this->request->getIntegerParam('to');
        $from = in_array($from, $numbers, true) ? $from : ($numbers[1] ?? $numbers[0]);
        $to = in_array($to, $numbers, true) ? $to : $numbers[0];

        $this->renderProject('history', $projectId, [
            'title' => t('Revision history'),
            'doc' => $doc,
            'canCurate' => $this->can($projectId, 'curate'),
            'revisions' => $revisions,
            'comparison' => [
                'from' => $this->primerDocModel->get($docId, $from)['revision'],
                'to' => $this->primerDocModel->get($docId, $to)['revision'],
            ],
            'invalidationError' => $error,
        ], $status);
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
                $attachmentsChanged = array_diff_key($desired, $current) !== [] || array_diff_key($current, $desired) !== [];
                if ($attachmentsChanged && !$canAttach) {
                    throw new AccessForbiddenException();
                }
                $rows = array_values($desired);
                if ($desired === []) {
                    throw new InvalidArgumentException();
                }

                $expected = $this->integer($this->request->getRawValue('expected_revision'), 0);
                $validFrom = $this->date($values['valid_from']) ?? (int) ($doc['valid_from'] ?? $now);
                $validUntil = $this->date($values['valid_until']);
                $fields = array_intersect_key($values, array_flip(['title', 'description', 'tier', 'body', 'replaces_id']));
                $fields['replaces_id'] = $fields['replaces_id'] === '' ? null : $this->integer($fields['replaces_id'], 1);
                $this->primerDocModel->saveCurated(
                    $projectId,
                    $docId,
                    $fields,
                    $userId,
                    $expected,
                    $attachmentsChanged ? $desired : null,
                    $validFrom,
                    $validUntil
                );

                $this->flash->success(t('Context doc saved.'));
                session_set('primer_lint_'.$projectId, $warnings);
                $this->response->withStatusCode(302)->redirect($this->helper->url->to('ContextController', 'index', [
                    'plugin' => 'Primer', 'project_id' => $projectId,
                ]));
                return;
            } catch (RevisionConflict $conflict) {
                $status = 409;
                $values['expected_revision'] = $docId === null ? 0 : $conflict->currentRevision;
                $error = t('This doc changed since you opened it (now r%d). Your text is kept below.', $conflict->currentRevision);
            } catch (InvalidArgumentException $invalid) {
                $status = 400;
                $error = $invalid->getCode() === DocModel::INVALIDATED_END_DATE
                    ? t('Invalidated docs keep their end date')
                    : t('Check the title, description, replacement, validity and attachment scopes, then try again.');
            }
        }

        $editor = [
            'title' => $docId === null ? t('New doc') : t('Edit doc'),
            'docId' => $docId,
            'values' => $values,
            'attachments' => $rows,
            'canAttach' => $canAttach,
            'error' => $error,
            'warnings' => $warnings,
            'previewToken' => $this->token->getReusableCSRFToken(),
        ];
        if ($doc === null) {
            $this->renderProject('edit', $projectId, $editor, $status);
            return;
        }
        $this->renderProject('history', $projectId, [
            'title' => $editor['title'],
            'doc' => $doc,
            'canCurate' => true,
            'editor' => $editor,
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
