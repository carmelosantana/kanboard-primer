<?php

namespace Kanboard\Plugin\Primer\Model;

use Dom\HTMLDocument;
use Dom\XPath;
use Kanboard\Core\Base;
use Throwable;

final class PreviewRenderer extends Base
{
    private const POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'";
    private const WIKILINK = '/\[\[([^\[\]\r\n]+)\]\]/u';

    public function show(string $body, ?int $projectId = null): void
    {
        $theme = $this->userSession->getTheme();
        $theme = in_array($theme, ['light', 'dark'], true) ? $theme : 'auto';
        $html = $this->renderDocument($body, $theme);
        $document = HTMLDocument::createFromString($html ?: '<!doctype html>', LIBXML_NOERROR, 'UTF-8');
        $policy = $document->createElement('meta');
        $policy->setAttribute('http-equiv', 'Content-Security-Policy');
        $policy->setAttribute('content', self::POLICY);
        $document->head->prepend($policy);

        if (preg_match(self::WIKILINK, $body)) {
            $this->linkDocs($document, $projectId);
        }

        $this->response->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', 'sandbox; '.self::POLICY)
            ->html(($document->doctype === null ? '<!doctype html>' : '').$document->saveHtml());
    }

    private function renderDocument(string $body, string $theme): string
    {
        if (isset($this->container['broadsideRenderer'])) {
            $systemTheme = $this->request->getRawValue('system_theme');
            $renderTheme = $theme === 'auto' && in_array($systemTheme, ['light', 'dark'], true) ? $systemTheme : $theme;
            try {
                return $this->container['broadsideRenderer']->render($body, 'markdown', $renderTheme, 'newburgh', true);
            } catch (Throwable $error) {
                $this->logger->warning('Primer: Broadside preview failed ('.get_class($error).')');
            }
        }

        return $this->fallbackDocument($body, $theme);
    }

    private function fallbackDocument(string $body, string $theme): string
    {
        $scheme = $theme === 'auto' ? 'light dark' : $theme;
        $styles = <<<'HTML'
            <style>
                html {
                    background-color: var(--background, Canvas);
                    color: var(--foreground, CanvasText);
                    font-family: system-ui, sans-serif;
                    overflow-wrap: anywhere;
                }
                a { color: var(--primary, LinkText); }
                pre { white-space: pre-wrap; }
            </style>
            HTML;

        return '<!doctype html><html class="theme-'.$theme.'"><head><meta charset="utf-8">'
            .'<meta name="color-scheme" content="'.$scheme.'">'.$styles.'</head><body>'
            .$this->helper->text->markdown($body).'</body></html>';
    }

    private function linkDocs(HTMLDocument $document, ?int $projectId): void
    {
        $canEditGlobal = (new Access($this->container))->can((int) $this->userSession->getId(), null, 'global_curate');
        $targets = [];
        $docs = fn () => $this->db->table('primer_docs')->columns('id', 'title')->eq('kind', 'curated')->eq('is_removed', 0);
        $scopes = ['AdminController' => $docs()->isNull('project_id')->findAll()];
        if ($projectId !== null) {
            $scopes['ContextController'] = $docs()->eq('project_id', $projectId)->findAll();
        }
        foreach ($scopes as $controller => $rows) {
            foreach ($rows as $row) {
                $targets[mb_convert_case($row['title'], MB_CASE_FOLD, 'UTF-8')] = [$controller, (int) $row['id']];
            }
        }

        $xpath = new XPath($document);
        $xpath->registerNamespace('h', 'http://www.w3.org/1999/xhtml');
        $nodes = $xpath->query(<<<'XPATH'
            //h:body//text()[contains(., '[[') and not(
                ancestor::h:a or ancestor::h:code or ancestor::h:pre or
                ancestor::h:script or ancestor::h:style or ancestor::h:textarea
            )]
            XPATH);
        foreach ($nodes as $text) {
            $parts = preg_split(self::WIKILINK, $text->data, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (count($parts) === 1) {
                continue;
            }
            $fragment = $document->createDocumentFragment();
            foreach ($parts as $i => $part) {
                if ($i % 2 === 0) {
                    $fragment->append($part);
                    continue;
                }
                $target = $targets[mb_convert_case(trim($part), MB_CASE_FOLD, 'UTF-8')] ?? null;
                if ($target === null) {
                    $element = $document->createElement('span');
                    $element->className = 'primer-wikilink--missing';
                    $element->textContent = '[['.$part.']]';
                } elseif ($target[0] === 'AdminController' && !$canEditGlobal) {
                    $element = $document->createElement('span');
                    $element->className = 'primer-wikilink primer-wikilink--global';
                    $element->textContent = $part;
                } else {
                    [$controller, $id] = $target;
                    $element = $document->createElement('a');
                    $element->setAttribute('href', $this->helper->url->to($controller, 'edit', [
                        'plugin' => 'Primer', 'doc_id' => $id,
                    ]));
                    $element->setAttribute('target', '_blank');
                    $element->setAttribute('rel', 'noopener noreferrer');
                    $element->textContent = $part;
                }
                $fragment->append($element);
            }
            $text->replaceWith($fragment);
        }
    }
}
