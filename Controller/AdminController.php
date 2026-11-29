<?php

namespace Kanboard\Plugin\Primer\Controller;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\PreviewRenderer;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use Kanboard\Plugin\Primer\Model\SecretLint;

final class AdminController extends BaseController
{
    private const BUDGET_KEY = 'primer_default_budget';
    private const RETENTION_KEY = 'primer_delivery_retention_days';

    public function index(): void
    {
        $this->requireAdmin();
        $budget = $this->configModel->get(self::BUDGET_KEY, 8000);
        $retention = $this->configModel->get(self::RETENTION_KEY, 180);
        $error = '';
        $fieldErrors = [];
        $status = 200;
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $submitted = filter_var($this->request->getRawValue(self::BUDGET_KEY), FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1000, 'max_range' => PrimerApiModel::MAX_BUDGET]]);
            $submittedRetention = filter_var($this->request->getRawValue(self::RETENTION_KEY) ?? $retention,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($submitted === false) {
                $fieldErrors[self::BUDGET_KEY] = t('Enter an integer between 1000 and %d.', PrimerApiModel::MAX_BUDGET);
            }
            if ($submittedRetention === false) {
                $fieldErrors[self::RETENTION_KEY] = t('Enter a nonnegative integer for delivery log retention.');
            }
            if ($fieldErrors !== []) {
                $status = 400;
            } elseif (!$this->configModel->save([
                self::BUDGET_KEY => (string) $submitted,
                self::RETENTION_KEY => (string) $submittedRetention,
            ])) {
                $status = 500;
                $error = t('Could not save Primer settings.');
            } else {
                $this->redirectToSettings();
                return;
            }
        }

        $warnings = session_get('primer_global_lint') ?? [];
        session_remove('primer_global_lint');
        $this->renderSettings([
            'docs' => $this->globalDocs(),
            'budget' => $budget,
            'maxBudget' => PrimerApiModel::MAX_BUDGET,
            'retention' => $retention,
            'warnings' => $warnings,
            'error' => $error,
            'fieldErrors' => $fieldErrors,
        ], $status);
    }

    public function create(): void
    {
        $this->requireAdmin();
        $this->editor(null);
    }

    public function edit(): void
    {
        $this->requireAdmin();
        $id = $this->request->getIntegerParam('doc_id');
        $doc = $this->primerDocModel->get($id);
        if ($doc === null || $doc['project_id'] !== null || $doc['kind'] !== 'curated' || (int) $doc['is_removed'] !== 0) {
            throw new AccessForbiddenException();
        }
        $this->editor($doc);
    }

    public function titles(): void
    {
        $this->requireAdmin();
        $this->response->withHeader('Cache-Control', 'no-store')->json(array_values(array_column($this->globalDocs(), 'title')));
    }

    public function preview(): void
    {
        $this->requireAdmin();
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();
        $body = $this->request->getRawValue('body');
        if (!is_string($body)) {
            $this->response->html('', 400);
            return;
        }

        (new PreviewRenderer($this->container))->show($body);
    }

    private function editor(?array $doc): void
    {
        $now = ($this->primerClock)();
        $docId = $doc === null ? null : (int) $doc['id'];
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
        $status = 200;
        $error = '';
        $warnings = [];
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            try {
                foreach ($values as $key => $value) {
                    if ($key === 'expected_revision') {
                        continue;
                    }
                    $submitted = $this->request->getRawValue($key);
                    if ($submitted !== null && !is_string($submitted)) {
                        throw new InvalidArgumentException();
                    }
                    $values[$key] = $submitted ?? $value;
                }
                $warnings = SecretLint::scan($values['body']);
                $this->saveDoc($docId, $values, $now);
                $this->flash->success(t('Context doc saved.'));
                session_set('primer_global_lint', $warnings);
                $this->redirectToSettings();
                return;
            } catch (RevisionConflict $conflict) {
                $status = 409;
                $values['expected_revision'] = $conflict->currentRevision;
                $error = t('This doc changed since you opened it (now r%d). Your text is kept below.', $conflict->currentRevision);
            } catch (InvalidArgumentException) {
                $status = 400;
                $error = t('Check the title, description, replacement and validity, then try again.');
            }
        }

        $this->renderSettings(['editor' => [
            'docId' => $docId,
            'values' => $values,
            'canAttach' => false,
            'attachments' => $docId === null
                ? [['scope_type' => 'global', 'scope_id' => null]]
                : (new AttachmentModel($this->container))->liveAt($docId, $now),
            'previewToken' => $this->token->getReusableCSRFToken(),
            'warnings' => $warnings,
            'error' => $error,
        ]], $status);
    }

    private function saveDoc(?int $docId, array $values, int $now): void
    {
        $expected = filter_var($this->request->getRawValue('expected_revision'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $docId === null ? 0 : 1, 'max_range' => $docId === null ? 0 : PHP_INT_MAX],
        ]);
        $replaces = $values['replaces_id'] === '' ? null
            : filter_var($values['replaces_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($expected === false || $replaces === false) {
            throw new InvalidArgumentException();
        }

        $fields = array_intersect_key($values, array_flip(['title', 'description', 'tier', 'body']));
        $fields['replaces_id'] = $replaces;
        $userId = (int) $this->userSession->getId();
        $model = $this->primerDocModel;
        $model->transaction(function () use ($model, $docId, $expected, $fields, $values, $now, $userId): void {
            $current = $docId === null ? null : $model->get($docId);
            if ($docId !== null && ($current === null || $current['project_id'] !== null
                || $current['kind'] !== 'curated' || (int) $current['is_removed'] !== 0)) {
                throw new AccessForbiddenException();
            }
            $from = $this->date($values['valid_from']) ?? (int) ($current['valid_from'] ?? $now);
            $until = $this->date($values['valid_until']);
            $existingUntil = isset($current['valid_until']) ? (int) $current['valid_until'] : null;
            $changed = $from !== (int) ($current['valid_from'] ?? $now) || $until !== $existingUntil;
            if (($changed && $until !== null && $until < $from)
                || (isset($current['invalidated_by']) && $until !== $existingUntil)) {
                throw new InvalidArgumentException();
            }
            if ($docId === null) {
                $docId = $model->create(null, $fields, $userId);
            } else {
                $model->save($docId, $fields['body'], $fields, $userId, $expected);
            }
            if ($changed) {
                $statement = $this->db->getConnection()->prepare('UPDATE primer_docs SET valid_from = ?, valid_until = ? WHERE id = ?');
                $statement->execute([$from, $until, $docId]);
            }
        });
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

    private function globalDocs(): array
    {
        return array_filter((new PrimerApiModel($this->container))->listDocs(0, ''),
            static fn (array $doc): bool => $doc['kind'] === 'curated');
    }

    private function requireAdmin(): void
    {
        if (!(new Access($this->container))->can((int) $this->userSession->getId(), null, 'global_curate')) {
            throw new AccessForbiddenException();
        }
    }

    private function renderSettings(array $params, int $status): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
        $this->response->withHeader('Cache-Control', 'no-store')->html(
            $this->helper->layout->config('Primer:admin/index', $params + ['title' => t('Primer')]),
            $status
        );
    }

    private function redirectToSettings(): void
    {
        $this->response->withStatusCode(302)->redirect($this->helper->url->to('AdminController', 'index', ['plugin' => 'Primer']));
    }
}
