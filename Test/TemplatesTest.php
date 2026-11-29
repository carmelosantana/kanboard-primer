<?php

use KanboardTests\units\Base;

final class TemplatesTest extends Base
{
    public function testPreviewStylesWrapRawMarkdownAndIndentLists(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/primer.css');
        $this->assertSame(1, preg_match('/\[data-primer-markdown\]\s*\{([^}]+)\}/', $css, $rule));
        $this->assertMatchesRegularExpression('/white-space:\s*pre-wrap\s*;/', $rule[1]);
        $this->assertMatchesRegularExpression('/overflow-wrap:\s*anywhere\s*;/', $rule[1]);
        $this->assertMatchesRegularExpression('/\.primer-preview-list\s*\{[^}]*padding-inline-start:\s*[1-9]/', $css);
    }

    public function testPrimerTemplatesUseExternalScriptsAndEventListeners(): void
    {
        $root = __DIR__.'/../Template';
        foreach (['project/menu_item.php', 'context/index.php', 'context/edit.php', 'delivery/task.php', 'delivery/_rows.php'] as $name) {
            $this->assertFileExists($root.'/'.$name);
        }
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($templates as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $markup = file_get_contents($file->getPathname());
            $markup = preg_replace('~<script type="module" src="[^"\r\n]*">\s*</script>~i', '', $markup);
            $this->assertDoesNotMatchRegularExpression('/<script\b/i', $markup, $file->getFilename());
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $markup, $file->getFilename());
        }
    }
}
