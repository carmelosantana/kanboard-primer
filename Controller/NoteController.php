<?php

namespace Kanboard\Plugin\Primer\Controller;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Markdown;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\NoteModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use Kanboard\Plugin\Primer\Model\SecretLint;

final class NoteController extends BaseController
{
    public function panel(): void
    {
        $this->renderPanel($this->scope('read'));
    }

    public function promote(): void
    {
        $scope = $this->scope('promote');
        $this->requirePost();
        $notes = new NoteModel($this->container);

        try {
            $selection = [];
            foreach (['doc_id', 'entry', 'note_revision', 'target_id'] as $field) {
                $selection[$field] = $this->formId($field);
            }

            if ($this->request->getRawValue('target_revision') === null) {
                [, $entry, $target] = $notes->preparePromotion($scope, $selection);
                $original = $target['revision']['body'];
                $this->render($scope, [
                    'draft' => $selection + [
                        'target_revision' => (int) $target['current_revision'],
                        'body' => $original.($original === '' ? '' : "\n\n").$entry['text'],
                    ],
                    'targetTitle' => $target['title'],
                ]);
                return;
            }

            $body = $this->request->getRawValue('body');
            if (!is_string($body)) {
                throw new InvalidArgumentException('Invalid promotion draft.');
            }
            $notes->promote($scope, $selection, $this->formId('target_revision'),
                str_replace("\r\n", "\n", $body), (int) $this->userSession->getId());
            session_set('primer_lint_'.$scope['project_id'], SecretLint::scan($body));
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage() === NoteModel::FULL_MESSAGE
                ? t(NoteModel::FULL_MESSAGE)
                : t('Select a valid notes entry and curated doc.');
            $this->renderPanel($scope, $message, 400);
            return;
        } catch (RevisionConflict) {
            $this->renderPanel($scope, t('The notes or curated doc changed. Select the entry again to review the current text.'), 409);
            return;
        }

        $this->flash->success(t('Notes entry promoted.'));
        $this->response->withStatusCode(302)->redirect($this->helper->url->to('ContextController', 'index', [
            'plugin' => 'Primer',
            'project_id' => $scope['project_id'],
        ]));
    }

    public function confirmRemove(): void
    {
        $scope = $this->scope('read');
        $note = $this->removableNote($scope, $this->request->getIntegerParam('doc_id'));
        $this->render($scope, [
            'removeId' => (int) $note['id'],
            'removeLabel' => $this->removalLabel($note),
        ]);
    }

    public function remove(): void
    {
        $scope = $this->scope('read');
        $this->requirePost();
        $id = filter_var($this->request->getRawValue('doc_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $note = $this->removableNote($scope, $id === false ? 0 : $id);
        $this->primerDocModel->remove((int) $note['id']);
        $this->response->withStatusCode(302)->redirect($this->helper->url->to('NoteController', 'panel', $scope + [
            'plugin' => 'Primer',
        ]));
    }

    private function removableNote(array $scope, int $id): array
    {
        $note = (new NoteModel($this->container))->scopeDocs($scope, $id)[0] ?? null;
        $userId = (int) $this->userSession->getId();
        if ($note === null || ((int) $note['owner_id'] !== $userId && !$this->can($scope['project_id'], 'attach'))) {
            throw new AccessForbiddenException();
        }

        return $note;
    }

    private function removalLabel(array $note): string
    {
        $username = $this->userModel->getById($note['owner_id'])['username'] ?? null;

        return $username === null ? t('Remove all entries in %s', $note['title']) : t("Remove all of %s's notes", $username);
    }

    private function scope(string $action): array
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $type = $this->request->getStringParam('scope_type');
        $id = $this->request->getIntegerParam('scope_id');
        if ($projectId < 1 || $id < 1 || !in_array($type, ['project', 'swimlane', 'task'], true)
            || !$this->can($projectId, $action)
            || (new NoteModel($this->container))->scopeProject($type, $id) !== $projectId) {
            throw new AccessForbiddenException();
        }

        return ['project_id' => $projectId, 'scope_type' => $type, 'scope_id' => $id];
    }

    private function can(int $projectId, string $action): bool
    {
        return (new Access($this->container))->can((int) $this->userSession->getId(), $projectId, $action);
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function formId(string $field): int
    {
        $id = filter_var($this->request->getRawValue($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid form ID.');
        }

        return $id;
    }

    private function renderPanel(array $scope, string $error = '', int $status = 200): void
    {
        $projectId = $scope['project_id'];
        $userId = (int) $this->userSession->getId();
        $notes = new NoteModel($this->container);
        $canManage = $this->can($projectId, 'attach');
        $markdown = (new Markdown($this->container, false))->setSafeMode(true)->setBreaksEnabled(true);
        $entries = [];
        $removalLabels = [];
        foreach ($notes->scopeDocs($scope) as $note) {
            if ($canManage || (int) $note['owner_id'] === $userId) {
                $removalLabels[$note['id']] = $this->removalLabel($note);
            }
            foreach ($notes->entries($note) as $number => $entry) {
                $entries[] = $entry + [
                    'number' => $number,
                    'note' => $note,
                    'html' => preg_replace(['~<h[1-6]>~', '~</h[1-6]>~'],
                        ['<p><strong>', '</strong></p>'], $markdown->text($entry['text'])),
                ];
            }
        }
        usort($entries, static fn (array $a, array $b): int =>
            [$b['created_at'], (int) $b['note']['id'], $b['number']]
            <=> [$a['created_at'], (int) $a['note']['id'], $a['number']]);

        $targets = [];
        if ($this->can($projectId, 'promote')) {
            $now = ($this->primerClock)();
            $curated = $this->db->table('primer_docs')->columns('id', 'title', 'valid_from', 'valid_until')
                ->eq('project_id', $projectId)->eq('kind', 'curated')->eq('is_removed', 0)->asc('title')->findAll();
            $targets = array_filter($curated, fn (array $doc): bool => $this->primerDocModel->isValidAt($doc, $now));
        }
        $this->render($scope, [
            'entries' => $entries,
            'removalLabels' => $removalLabels,
            'targets' => $targets,
            'swimlanes' => $this->swimlaneModel->getAll($projectId),
            'scopeName' => match ($scope['scope_type']) {
                'swimlane' => $this->swimlaneModel->getById($scope['scope_id'])['name'],
                'task' => $this->taskFinderModel->getById($scope['scope_id'])['title'],
                default => $this->projectModel->getById($projectId)['name'],
            },
            'unverified' => substr(NoteModel::UNVERIFIED_HEADER, 2),
            'error' => $error,
        ], $status);
    }

    private function render(array $scope, array $params, int $status = 200): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->html($this->helper->layout->project('Primer:note/panel', $params + [
            'title' => t('Notes'),
            'project' => $this->projectModel->getById($scope['project_id']),
            'scope' => $scope + ['plugin' => 'Primer'],
        ]), $status);
    }
}
