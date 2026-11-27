<?php

namespace Kanboard\Plugin\Primer\Controller;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Markdown;
use Kanboard\Plugin\Primer\Model\ContextOverflow;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;

final class PreviewController extends BaseController
{
    private const BUDGET_OPTIONS = [4000, 8000, 16000, 32000];

    public function show(): void
    {
        $task = $this->getTask();
        $budget = $this->request->getStringParam('budget', '0');
        $asOf = $this->request->getStringParam('as_of');
        $bundle = $overflow = null;
        $rendered = $error = '';
        $status = 200;

        try {
            $bundle = (new PrimerApiModel($this->container))->bundle($task['project_id'], 0, $task['id'], $budget, $asOf);
            $markdown = new Markdown($this->container, false);
            $markdown->setSafeMode(true)->setBreaksEnabled(true);
            $rendered = $markdown->text($bundle['markdown']);
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        } catch (ContextOverflow $exception) {
            $overflow = $exception->data;
        } catch (InvalidArgumentException) {
            $error = t('Choose a valid token budget and replay date.');
            $status = 400;
        }

        $this->response->withHeader('Cache-Control', 'no-store')->html($this->helper->layout->task('Primer:preview/show', [
            'task' => $task,
            'project' => $this->projectModel->getById($task['project_id']),
            'title' => t('Agent context'),
            'bundle' => $bundle,
            'overflow' => $overflow,
            'rendered' => $rendered,
            'error' => $error,
            'budget' => is_string($budget) ? $budget : '0',
            'asOf' => is_string($asOf) ? $asOf : '',
            'defaultBudget' => (int) $this->configModel->get('primer_default_budget', 8000),
            'budgetOptions' => self::BUDGET_OPTIONS,
        ]), $status);
    }
}
