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
            $bundle = (new PrimerApiModel($this->container))->bundle($task['project_id'], 0, $task['id'], $budget, $asOf, record: false);
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        } catch (ContextOverflow $exception) {
            $overflow = $exception->data;
        } catch (InvalidArgumentException) {
            $error = t('Choose a valid token budget and replay date.');
            $status = 400;
        }

        if ($bundle !== null) {
            $rendered = $this->renderMarkdown($bundle['markdown']);
        }

        $this->hook->on('template:layout:css', ['template' => 'plugins/Primer/Assets/css/primer.css']);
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

    private function renderMarkdown(string $body): string
    {
        $theme = $this->userSession->getTheme();
        $head = <<<'HTML'
            <meta charset="utf-8">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:">
            HTML;

        if (isset($this->container['broadsideRenderer'])) {
            $rendered = $this->container['broadsideRenderer']->render($body, 'markdown', $theme, 'newburgh', true);
            $document = str_replace('<head>', '<head>'.$head, $rendered, $heads);
            if ($heads > 0) {
                return $document;
            }
        } else {
            $parser = (new Markdown($this->container, false))->setSafeMode(true)->setBreaksEnabled(true);
            $rendered = $parser->text($body);
        }

        $theme = in_array($theme, ['light', 'dark'], true) ? $theme : 'auto';
        $scheme = $theme === 'auto' ? 'light dark' : $theme;
        $styles = <<<'HTML'
            <style>
                html {
                    background-color: var(--background, Canvas);
                    color: var(--foreground, CanvasText);
                    font-family: system-ui, sans-serif;
                    overflow-wrap: anywhere;
                }
                a { color: var(--primary, currentColor); }
                pre { white-space: pre-wrap; }
            </style>
            HTML;

        return '<!doctype html><html class="theme-'.$theme.'"><head>'.$head
            .'<meta name="color-scheme" content="'.$scheme.'">'.$styles.'</head><body>'.$rendered.'</body></html>';
    }
}
